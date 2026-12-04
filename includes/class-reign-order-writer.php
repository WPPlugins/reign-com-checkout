<?php
/**
 * Completes a WooCommerce order from a paid Reign checkout session, exactly once.
 *
 * Every path that learns of a payment calls complete(): the shopper's return, a Reign event, the
 * reconciler, a second press of Checkout and the back link. One lock per order serializes them,
 * so whichever arrives first writes the order and the others find the paid marker it leaves.
 *
 * The order is written only after Reign reports the session complete, and it is paid only when
 * Reign charged its total for the lines it holds. When the draft changed after the shopper paid,
 * the quote Reign charged rebuilds it first. An order that still differs goes on hold with both
 * totals in a note, and is flagged for the merchant.
 *
 * Three more cases end on hold, each with a note and a flag. An order whose lines the store can no
 * longer supply is kept on hold, since the stock of a draft is held for an hour and a session lives
 * longer. An order whose payment step in WooCommerce keeps failing is kept on hold two hours after
 * the first failure. And once that payment step answers true, the payment is recorded whatever
 * status the store's filters or hooks left, so the event stops resending and refunds find the
 * order; a status that lets the shopper pay again goes on hold.
 *
 * Logs carry ids, totals and outcomes, never buyer fields.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Reign_Order_Writer {

	/** The paths that complete an order. */
	const SOURCES = array( 'return', 'event', 'reconciler', 'takeover', 'back' );

	/** The kinds of flag kept in OPTION_STUCK. */
	const FLAG_KINDS = array( 'stuck', 'mismatch' );

	/** Orders kept per flag kind; the oldest flag goes first. */
	const FLAG_LIMIT = 50;

	/** Quotes remembered per order; the oldest goes first. */
	const QUOTE_LIMIT = 20;

	/** Sessions of one order that complete_any() tries at most, newest first. */
	const SESSION_LIMIT = 10;

	/** Seconds after the first failure of WooCommerce's payment step at which a paid order goes on hold. */
	const PAY_RETRY_SECONDS = 7200;

	/** Payment method title written on every order Reign paid. */
	const PAYMENT_TITLE = 'Reign.com Checkout';

	/** Address fields of a session read, and the WooCommerce address fields they fill. */
	const ADDRESS_FIELDS = array(
		'line1'      => 'address_1',
		'line2'      => 'address_2',
		'city'       => 'city',
		'state'      => 'state',
		'postalCode' => 'postcode',
		'country'    => 'country',
	);

	/**
	 * Name of the lock that serializes the writes to one order.
	 *
	 * The lock belongs to the order, not to a session: a draft can have several sessions, two of
	 * them can be paid, and only one may write the order.
	 *
	 * @param int $order_id The order id.
	 * @return string
	 */
	public static function lock_name( $order_id ): string {
		return 'order_' . (int) $order_id;
	}

	/**
	 * Whether a completion of this order started and never finished: the write moved the draft on,
	 * and stopped before the paid marker went on, as when a payment hook throws.
	 *
	 * True only when the plugin stored a session on the order, the order has no paid marker, its
	 * payment method is this plugin's, and its status is pending or one of WooCommerce's paid
	 * statuses. A checkout draft is never unfinished: it is a draft, and the paths that complete
	 * drafts take it as one.
	 *
	 * The payment method counts for a pending order too. write() sets it before pay() saves the
	 * order pending, so every completion that stopped carries it. WooCommerce's own checkout can
	 * place an order on the same draft with another gateway, and the paths that ask this must never
	 * complete or redirect that order.
	 *
	 * Reads the order only.
	 *
	 * @param WC_Order $order The order.
	 * @return bool
	 */
	public static function is_unfinished( WC_Order $order ): bool {
		$session_id = $order->get_meta( Reign_Keys::META_SESSION_ID );
		if ( ! is_string( $session_id ) || '' === $session_id ) {
			return false;
		}

		if ( '' !== (string) $order->get_meta( Reign_Keys::META_ORDER_ID ) ) {
			return false;
		}

		if ( Reign_Keys::GATEWAY_ID !== $order->get_payment_method() ) {
			return false;
		}

		// A store can filter the paid statuses, so a draft is refused by name before they are asked.
		$status = $order->get_status();
		if ( 'checkout-draft' === $status ) {
			return false;
		}

		return 'pending' === $status || in_array( $status, wc_get_is_paid_statuses(), true );
	}

	/**
	 * Flag an order for the merchant: stuck when the order waits for the merchant (the reconciler
	 * cannot settle it, the stock is gone, the payment step keeps failing, a renewal's lines can't be
	 * written, or a renewal order can't keep its subscription marker), mismatch when Reign charged
	 * something other than the order.
	 *
	 * Each kind keeps the newest FLAG_LIMIT orders, and flagging an order again moves it last.
	 *
	 * @param string $kind     stuck or mismatch.
	 * @param int    $order_id The order id.
	 * @return void
	 */
	public static function flag( $kind, $order_id ) {
		$order_id = (int) $order_id;
		if ( ! in_array( $kind, self::FLAG_KINDS, true ) || $order_id <= 0 ) {
			return;
		}

		$flags = self::flags();
		$list  = $flags[ $kind ];
		unset( $list[ $order_id ] );
		$list[ $order_id ] = time();

		// Keys are order ids, so the cut keeps them; array_shift() would renumber them.
		$flags[ $kind ] = array_slice( $list, -self::FLAG_LIMIT, null, true );
		update_option( Reign_Keys::OPTION_STUCK, $flags, false );
	}

	/**
	 * Clear the flag of an order.
	 *
	 * @param string $kind     stuck or mismatch.
	 * @param int    $order_id The order id.
	 * @return void
	 */
	public static function unflag( $kind, $order_id ) {
		$order_id = (int) $order_id;
		if ( ! in_array( $kind, self::FLAG_KINDS, true ) ) {
			return;
		}

		$flags = self::flags();
		if ( ! array_key_exists( $order_id, $flags[ $kind ] ) ) {
			return;
		}

		unset( $flags[ $kind ][ $order_id ] );
		update_option( Reign_Keys::OPTION_STUCK, $flags, false );
	}

	/**
	 * The flagged orders of a kind.
	 *
	 * @param string $kind stuck or mismatch.
	 * @return array Order id => time of the flag, oldest first.
	 */
	public static function flagged( $kind ): array {
		if ( ! in_array( $kind, self::FLAG_KINDS, true ) ) {
			return array();
		}

		$flags = self::flags();

		return $flags[ $kind ];
	}

	/**
	 * Remember what a quote priced on the draft: its product lines and its shipping rate.
	 *
	 * When the shopper pays a quote and the draft changes afterwards, complete() rebuilds the draft
	 * from this entry. Entries keep the order they are recorded in: recording an id again moves it
	 * last, and the oldest goes while more than QUOTE_LIMIT remain. Only the meta is set; the caller
	 * saves the order.
	 *
	 * @param WC_Order $order    The draft.
	 * @param string   $quote_id The quote id; anything but a non-empty string records nothing.
	 * @return void
	 */
	public static function record_quote( WC_Order $order, $quote_id ) {
		if ( ! is_string( $quote_id ) || '' === $quote_id ) {
			return;
		}

		$lines = array();
		foreach ( $order->get_items( 'line_item' ) as $item ) {
			if ( $item instanceof WC_Order_Item_Product ) {
				$lines[] = array(
					'productId'   => (int) $item->get_product_id(),
					'variationId' => (int) $item->get_variation_id(),
					'quantity'    => (int) $item->get_quantity(),
				);
			}
		}

		$rate_id  = null;
		$rate     = null;
		$shipping = $order->get_items( 'shipping' );
		$first    = reset( $shipping );
		if ( $first instanceof WC_Order_Item_Shipping ) {
			$instance_id = (string) $first->get_instance_id();
			$rate_id     = $first->get_method_id() . ( '' !== $instance_id && '0' !== $instance_id ? ':' . $instance_id : '' );
			$rate        = array(
				'methodId'   => $first->get_method_id(),
				'instanceId' => (int) $instance_id,
				'label'      => $first->get_method_title(),
				'cost'       => self::minor( $first->get_total() ),
			);
		}

		$quotes = self::quotes( $order );
		unset( $quotes[ $quote_id ] );
		$quotes[ $quote_id ] = array(
			'lines'   => $lines,
			'rateId'  => $rate_id,
			'rate'    => $rate,
			'savedAt' => time(),
		);

		$order->update_meta_data( Reign_Keys::META_QUOTES, array_slice( $quotes, -self::QUOTE_LIMIT, null, true ) );
	}

	/**
	 * What record_quote() remembered for a quote.
	 *
	 * @param WC_Order $order    The draft.
	 * @param string   $quote_id The quote id.
	 * @return array|null The entry, or null when the order has none for that id.
	 */
	public static function quote_entry( WC_Order $order, $quote_id ): ?array {
		if ( ! is_string( $quote_id ) || '' === $quote_id ) {
			return null;
		}

		$quotes = self::quotes( $order );

		return isset( $quotes[ $quote_id ] ) && is_array( $quotes[ $quote_id ] ) ? $quotes[ $quote_id ] : null;
	}

	/**
	 * Complete an order from one of its Reign checkout sessions.
	 *
	 * @param WC_Order $order      The order.
	 * @param string   $session_id A session id the order had at any time.
	 * @param string   $source     The path that calls, one of SOURCES.
	 * @return string|WP_Error paid, already_paid, on_hold, locked (another path holds the order
	 *                         lock), open, expired or not_ours; or the WP_Error of a failed read, of
	 *                         a session the plugin cannot read, or of a failed write.
	 */
	public static function complete( WC_Order $order, $session_id, $source ) {
		if ( ! in_array( $source, self::SOURCES, true ) ) {
			return new WP_Error( 'reign_bad_source', 'Unknown source for an order write.' );
		}

		$order_id   = (int) $order->get_id();
		$session_id = is_string( $session_id ) ? $session_id : '';

		// Every session the draft ever had counts, not only the current one: a newer session can
		// expire while the shopper pays an older one.
		if ( ! Reign_Order_Lookup::has_meta_value( $order, Reign_Keys::META_SESSION, $session_id ) ) {
			Reign_Logger::warning(
				'reign_writer_session_mismatch',
				array(
					'order_id'   => $order_id,
					'session_id' => $session_id,
					'source'     => $source,
				)
			);

			return 'not_ours';
		}

		$lock  = self::lock_name( $order_id );
		$token = Reign_Lock::acquire( $lock );
		if ( false === $token ) {
			return 'locked';
		}

		try {
			return self::write( $order_id, $session_id, $source );
		} catch ( Throwable $e ) {
			return self::fail( $order_id, $session_id, $source, get_class( $e ) );
		} finally {
			Reign_Lock::release( $lock, $token );
		}
	}

	/**
	 * Complete an order from whichever of its stored Reign checkout sessions the shopper paid (seat
	 * contract C19).
	 *
	 * Reign answers 409 CHECKOUT_SESSION_COMPLETE when any session of the order is complete, which
	 * need not be the session the plugin asked about: a draft can have several sessions, and the
	 * shopper may have paid an older one. The order must never go to another checkout while one of
	 * its sessions may be paid, so the sessions stored on the order are tried through complete(),
	 * newest first, each once, and at most SESSION_LIMIT (10) of them. paid, already_paid, on_hold
	 * and locked end the loop with that answer, and so does a WP_Error: a session that could not be
	 * read may be the paid one, so no older session is tried after a failed read. open and expired go
	 * on to the next session.
	 *
	 * The reconciler reads the order's current session last. An expired answer for the current
	 * session is what takes a draft off the reconciler's list, so it must land only after every older
	 * session has answered: a draft whose older session could not be read stays listed, and the next
	 * check reads that session again. The current session is the one in the order's META_SESSION_ID.
	 * The others keep their order, newest first, and the current one goes last. When the stored rows
	 * lack it, it is tried last all the same, and complete() answers not_ours for it without a read.
	 * At most SESSION_LIMIT sessions are tried in either order.
	 *
	 * An older session that cannot be read must not hide a paid current session, so when an older
	 * session answers a WP_Error, the current session is read once, with no write. When Reign reports
	 * it complete, complete() records it and its answer is the call's. Otherwise the call answers the
	 * older error, and the draft stays listed. A current session without a stored row is not read.
	 *
	 * @param WC_Order $order        The order. Its sessions are read from the database, not from this copy.
	 * @param string   $source       The path that calls, one of SOURCES.
	 * @param bool     $current_last Whether the order's current session is tried after all the others.
	 * @return string|WP_Error The answer that ended the loop, or complete()'s answer for the current
	 *                         session when an older read failed and Reign reports the current one
	 *                         complete; else the answer of the newest session, or of the current session
	 *                         when it is tried last. A WP_Error with code reign_no_session when the
	 *                         database holds no such order or no session for it; nothing is read then.
	 */
	public static function complete_any( WC_Order $order, $source, $current_last = false ) {
		$stored = Reign_Order_Lookup::fresh( $order->get_id() );
		$ids    = null === $stored ? array() : self::session_ids( $stored );
		if ( empty( $ids ) ) {
			return new WP_Error( 'reign_no_session', 'The order has no Reign checkout session.' );
		}

		$current = '';
		if ( $current_last ) {
			$current = $stored->get_meta( Reign_Keys::META_SESSION_ID );
			$current = is_string( $current ) ? $current : '';
			$ids     = self::current_session_last( $ids, $current );
		}

		$answer = null;
		foreach ( $ids as $session_id ) {
			$result = self::complete( $stored, $session_id, $source );

			// A failed older read must not hide a paid current session. That session is only read here,
			// so an expired answer for it writes no state and the draft stays listed.
			if ( is_wp_error( $result ) && '' !== $current && $current !== $session_id && self::reads_complete( $stored, $current ) ) {
				return self::complete( $stored, $current, $source );
			}

			if ( is_wp_error( $result ) || in_array( $result, array( 'paid', 'already_paid', 'on_hold', 'locked' ), true ) ) {
				return $result;
			}

			// The first session tried answers for the call, or the last one when the current session goes last.
			if ( null === $answer || $current_last ) {
				$answer = $result;
			}
		}

		return $answer;
	}

	/**
	 * The session ids with the order's current session moved to the end.
	 *
	 * @param string[] $ids     The session ids, newest first, at most SESSION_LIMIT.
	 * @param string   $current The order's current session; '' when it has none.
	 * @return string[] The same ids, the current session last and added when the list lacks it; at
	 *                  most SESSION_LIMIT of them.
	 */
	private static function current_session_last( array $ids, $current ): array {
		if ( '' === $current ) {
			return $ids;
		}

		$others   = array_slice( array_values( array_diff( $ids, array( $current ) ) ), 0, self::SESSION_LIMIT - 1 );
		$others[] = $current;

		return $others;
	}

	/**
	 * Whether Reign reports a session of the order complete. It only reads, and a session without a
	 * stored row on the order is not read.
	 *
	 * @param WC_Order $stored     The order, as loaded from the database.
	 * @param string   $session_id The session id.
	 * @return bool
	 */
	private static function reads_complete( WC_Order $stored, $session_id ): bool {
		if ( ! Reign_Order_Lookup::has_meta_value( $stored, Reign_Keys::META_SESSION, $session_id ) ) {
			return false;
		}

		$session = Reign_Plugin::read_session( $session_id );

		return is_array( $session ) && isset( $session['status'] ) && 'complete' === $session['status'];
	}

	/**
	 * The ids of the Reign checkout sessions stored on an order: newest first, each once, at most
	 * SESSION_LIMIT.
	 *
	 * The newest is the row added last, which has the highest meta id. The posts store reads meta
	 * rows by meta id (includes/data-stores/class-wc-data-store-wp.php:92 in WooCommerce 11.2.1), but
	 * the orders tables read them without an ORDER BY (src/Internal/DataStores/CustomMetaDataStore.php:283),
	 * so the order the rows come in cannot tell.
	 *
	 * @param WC_Order $order The order, as loaded from the database.
	 * @return string[]
	 */
	private static function session_ids( WC_Order $order ): array {
		$rows = array();
		foreach ( (array) $order->get_meta( Reign_Keys::META_SESSION, false ) as $meta ) {
			$value = $meta instanceof WC_Meta_Data ? $meta->value : $meta;
			if ( is_string( $value ) && '' !== $value ) {
				$rows[] = array(
					'meta_id'  => $meta instanceof WC_Meta_Data ? (int) $meta->id : 0,
					'position' => count( $rows ),
					'value'    => $value,
				);
			}
		}

		// usort() is not stable before PHP 8, so two rows with the same meta id keep their order
		// through their position, the later one first.
		usort(
			$rows,
			function ( $a, $b ) {
				return ( $b['meta_id'] <=> $a['meta_id'] ) ?: ( $b['position'] <=> $a['position'] );
			}
		);

		$ids = array();
		foreach ( $rows as $row ) {
			if ( ! in_array( $row['value'], $ids, true ) ) {
				$ids[] = $row['value'];
			}

			if ( self::SESSION_LIMIT === count( $ids ) ) {
				break;
			}
		}

		return $ids;
	}

	/**
	 * The write itself, run under the order lock.
	 *
	 * @param int    $order_id   The order id.
	 * @param string $session_id The session id.
	 * @param string $source     The calling path.
	 * @return string|WP_Error
	 */
	private static function write( $order_id, $session_id, $source ) {
		// Another path may have written the order while the caller held its copy.
		$order = Reign_Order_Lookup::fresh( $order_id );
		if ( ! $order instanceof WC_Order ) {
			return self::fail( $order_id, $session_id, $source, 'order_missing' );
		}

		if ( '' !== (string) $order->get_meta( Reign_Keys::META_ORDER_ID ) ) {
			if ( (string) $order->get_meta( Reign_Keys::META_PAID_SESSION_ID ) !== $session_id ) {
				self::note_extra_paid( $order, $session_id );
			}

			return 'already_paid';
		}

		if ( $order->is_paid() ) {
			self::recover_marker( $order, $session_id );

			return 'already_paid';
		}

		$session = Reign_Plugin::read_session( $session_id );
		if ( is_wp_error( $session ) ) {
			return $session;
		}

		$status = isset( $session['status'] ) ? $session['status'] : null;
		if ( 'expired' === $status ) {
			// The state meta describes the current session only, so an older one expiring changes nothing.
			if ( (string) $order->get_meta( Reign_Keys::META_SESSION_ID ) === $session_id ) {
				$order->update_meta_data( Reign_Keys::META_SESSION_STATE, 'expired' );
				$order->save();
			}

			return 'expired';
		}

		if ( 'complete' !== $status ) {
			return 'open';
		}

		$paid      = self::paid_amount( $session );
		$order_ref = self::order_ref( $session );
		if ( null === $paid || null === $order_ref ) {
			return new WP_Error( 'reign_session_malformed', 'Reign returned a complete session without a USD total or an order id.' );
		}

		self::apply_buyer( $order, $session );

		$lines_match = self::read_lines( $session ) === self::order_lines( $order );
		$total_match = self::minor( $order->get_total() ) === $paid;

		// The draft can change after the shopper paid, for example in a second tab. The quote Reign
		// charged then rebuilds it, so the order holds what the shopper bought. A draft that matches
		// is never rebuilt.
		if ( ! ( $lines_match && $total_match ) ) {
			$quote_id = self::paid_quote_id( $session );

			// Every hand-off records 'handoff' again, so a hand-off in another tab can rewrite that entry
			// while the shopper pays this session. The entry kept under this session's id holds the
			// lines its create sent. A draft without one falls back to 'handoff'.
			if ( 'handoff' === $quote_id && null !== self::quote_entry( $order, 'handoff:' . $session_id ) ) {
				$quote_id = 'handoff:' . $session_id;
			}

			$entry = null === $quote_id ? null : self::quote_entry( $order, $quote_id );

			if ( null !== $entry && self::rebuild( $order, $quote_id, $entry ) ) {
				$lines_match = self::read_lines( $session ) === self::order_lines( $order );
				$total_match = self::minor( $order->get_total() ) === $paid;
			}
		}

		$order->set_payment_method( Reign_Keys::GATEWAY_ID );
		$order->set_payment_method_title( self::PAYMENT_TITLE );
		$order->set_date_modified( time() );

		if ( ! ( $lines_match && $total_match ) ) {
			return self::hold( $order, $session_id, $source, $session, $paid, $order_ref, $lines_match );
		}

		// The hold on a draft's stock lapses after an hour, and a session lives longer, so the stock
		// can be gone by the time the shopper pays.
		$short = self::short_stock( $order );
		if ( null !== $short ) {
			return self::hold_for_stock( $order, $session_id, $source, $session, $paid, $order_ref, $short );
		}

		return self::pay( $order, $session_id, $source, $session, $paid, $order_ref );
	}

	/**
	 * Mark the order paid through WooCommerce, then leave the paid marker.
	 *
	 * Once payment_complete() answers true, Reign's payment is recorded whatever status the order is
	 * left in. A store's filter on the status after payment, or a hook that moves the order, can leave
	 * a status that is not a paid one; the marker still goes on, so the event stops resending, refunds
	 * find the order, and payment_complete() never runs twice. A note names the status. A status that
	 * WooCommerce offers to pay again, or its cleanup deletes, would let the shopper pay a second time
	 * or lose the order, so it goes on hold.
	 *
	 * When payment_complete() answers false, the write fails and the next path tries again. The first
	 * failure is remembered, and PAY_RETRY_SECONDS after it a failure ends on hold, so a payment hook
	 * that never recovers does not keep the order unfinished.
	 *
	 * @param WC_Order $order      The order.
	 * @param string   $session_id The session that paid.
	 * @param string   $source     The calling path.
	 * @param array    $session    The session read.
	 * @param int      $paid       What Reign charged, in minor units.
	 * @param string   $order_ref  The Reign order id.
	 * @return string|WP_Error paid, on_hold when the payment step kept failing, or the WP_Error of a failed write.
	 */
	private static function pay( WC_Order $order, $session_id, $source, array $session, $paid, $order_ref ) {
		$order_id = (int) $order->get_id();

		// payment_complete() accepts a draft as well, but WooCommerce's order mails listen for a
		// change from pending and never from a draft, and pending is where coupon usage is counted.
		if ( $order->has_status( 'checkout-draft' ) ) {
			$order->update_status( 'pending' );
		}

		// payment_complete() catches an Exception a hook throws and answers false
		// (WC_Order::payment_complete(), includes/class-wc-order.php:190). An Error is not caught
		// there, so it is caught here and read the same way. Without the marker, the next path that
		// arrives tries again.
		$thrown = '';
		try {
			$completed = (bool) $order->payment_complete( $order_ref );
		} catch ( Throwable $e ) {
			$completed = false;
			$thrown    = get_class( $e );
		}

		$reason = '' === $thrown ? 'payment_complete_failed' : $thrown;
		$order  = Reign_Order_Lookup::fresh( $order_id );
		if ( ! $order instanceof WC_Order ) {
			return self::fail( $order_id, $session_id, $source, $reason );
		}

		if ( ! $completed ) {
			// A false answer on an order that is paid all the same is a write that stopped after the
			// payment: the next path finds the paid order and leaves the marker.
			if ( ! $order->is_paid() && self::payment_step_stalled( $order ) ) {
				return self::hold_for_payment_step( $order, $session_id, $source, $session, $paid, $order_ref );
			}

			return self::fail( $order_id, $session_id, $source, $reason );
		}

		$note = null;
		$hold = false;
		if ( ! $order->is_paid() ) {
			$note = self::unpaid_status_note( $order, $session_id, $paid, $order_ref );
			$hold = self::asks_for_payment( $order );

			if ( '' === (string) $order->get_transaction_id() ) {
				$order->set_transaction_id( $order_ref );
			}
		}

		$order->update_meta_data( Reign_Keys::META_ORDER_ID, $order_ref );
		$order->update_meta_data( Reign_Keys::META_PAID_SESSION_ID, $session_id );
		$order->update_meta_data( Reign_Keys::META_PAID_AT, time() );
		$order->set_date_modified( time() );

		if ( $hold ) {
			// The marker goes on in the same save as the change of status.
			self::put_on_hold( $order, $note . ' The order was put on hold.' );
		} else {
			$order->save();

			if ( null !== $note ) {
				$order->add_order_note( $note );
			}
		}

		Reign_Logger::info(
			'woo_order_written',
			array(
				'order_id'   => $order_id,
				'session_id' => $session_id,
				'source'     => $source,
				'total'      => self::minor( $order->get_total() ),
			)
		);
		self::unflag( 'stuck', $order_id );

		do_action( Reign_Keys::ACTION_ORDER_PAID, $order, $session, $source );

		return 'paid';
	}

	/**
	 * The note for a payment that WooCommerce's payment step left on an order that is not paid.
	 *
	 * @param WC_Order $order      The order, in the status the payment step left.
	 * @param string   $session_id The session that paid.
	 * @param int      $paid       What Reign charged, in minor units.
	 * @param string   $order_ref  The Reign order id.
	 * @return string
	 */
	private static function unpaid_status_note( WC_Order $order, $session_id, $paid, $order_ref ): string {
		return sprintf(
			'Reign charged %1$s (session %2$s, Reign order %3$s), but the payment step of WooCommerce left this order with the status %4$s instead of a paid one. The payment is recorded. Check the order before shipping.',
			Reign_Money::from_minor( $paid ),
			$session_id,
			$order_ref,
			wc_get_order_status_name( $order->get_status() )
		);
	}

	/**
	 * Whether the order is in a status that lets the shopper pay it again, or that WooCommerce deletes.
	 *
	 * The statuses WooCommerce offers to pay again are read as WC_Order::needs_payment() reads them
	 * (includes/class-wc-order.php:1856), without its test of the total. WooCommerce adds the checkout
	 * draft to them, and a draft is named here as well in case that hook is gone, because the daily
	 * cleanup deletes a draft a day after its last change.
	 *
	 * Reign_Renewals asks the same of a renewal order Reign charged.
	 *
	 * @param WC_Order $order The order.
	 * @return bool
	 */
	public static function asks_for_payment( WC_Order $order ): bool {
		if ( $order->has_status( 'checkout-draft' ) ) {
			return true;
		}

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core or WooCommerce filter, applied the way core applies it.
		$statuses = apply_filters( 'woocommerce_valid_order_statuses_for_payment', array( 'pending', 'failed' ), $order );

		return $order->has_status( $statuses );
	}

	/**
	 * Whether the payment step of WooCommerce has been failing for PAY_RETRY_SECONDS or more, for an
	 * order Reign charged.
	 *
	 * The first failure is remembered on the order, which is saved under the order lock. A hook that
	 * stopped the step every time for that long is not going to recover by itself.
	 *
	 * Reign_Renewals asks the same of a renewal order Reign charged, under the renewal's lock.
	 *
	 * @param WC_Order $order The order, read again after the failed step; not paid.
	 * @return bool
	 */
	public static function payment_step_stalled( WC_Order $order ): bool {
		$since = (int) $order->get_meta( Reign_Keys::META_PAY_FAILED_AT );
		if ( $since <= 0 ) {
			$order->update_meta_data( Reign_Keys::META_PAY_FAILED_AT, time() );
			$order->save();

			return false;
		}

		return time() - $since >= self::PAY_RETRY_SECONDS;
	}

	/**
	 * Keep an order Reign charged on hold because the payment step of WooCommerce keeps failing.
	 *
	 * @param WC_Order $order      The order.
	 * @param string   $session_id The session that paid.
	 * @param string   $source     The calling path.
	 * @param array    $session    The session read.
	 * @param int      $paid       What Reign charged, in minor units.
	 * @param string   $order_ref  The Reign order id.
	 * @return string on_hold.
	 */
	private static function hold_for_payment_step( WC_Order $order, $session_id, $source, array $session, $paid, $order_ref ) {
		return self::settle_on_hold(
			$order,
			$session_id,
			$source,
			$session,
			$order_ref,
			sprintf(
				'Reign charged %1$s for this order (session %2$s), but a payment hook stopped the payment step of WooCommerce for more than two hours, so the order was kept on hold. Fix the hook and set the order to Processing, or refund the shopper in Reign.',
				Reign_Money::from_minor( $paid ),
				$session_id
			),
			'stuck',
			'woo_order_payment_step_stalled'
		);
	}

	/**
	 * The first product of the order that the store can no longer supply.
	 *
	 * The rule of Reign_Quote::short_line(), applied to the order's own lines: a product that is not in
	 * stock, or one that manages stock without backorders and whose stock, less what other orders
	 * hold, is below what the order's lines ask for. The order's own hold is left out, because it is
	 * the stock the order asks about (wc_get_held_stock_quantity(), includes/wc-stock-functions.php:422).
	 *
	 * An order that reduced its stock already, as an order on hold does, takes nothing more, so its
	 * lines are not checked. The check only reads.
	 *
	 * @param WC_Order $order The order.
	 * @return WC_Product|null Null when every line can be supplied.
	 */
	private static function short_stock( WC_Order $order ): ?WC_Product {
		$order_id = (int) $order->get_id();
		if ( $order->get_data_store()->get_stock_reduced( $order_id ) ) {
			return null;
		}

		$products = array();
		$required = array();
		foreach ( $order->get_items( 'line_item' ) as $item ) {
			$product = $item instanceof WC_Order_Item_Product ? $item->get_product() : null;
			if ( ! $product instanceof WC_Product ) {
				continue;
			}

			$products[] = $product;
			if ( $product->managing_stock() && ! $product->backorders_allowed() ) {
				$id              = $product->get_stock_managed_by_id();
				$required[ $id ] = ( isset( $required[ $id ] ) ? $required[ $id ] : 0 ) + (int) $item->get_quantity();
			}
		}

		foreach ( $products as $product ) {
			if ( ! $product->is_in_stock() ) {
				return $product;
			}

			if ( $product->managing_stock() && ! $product->backorders_allowed() ) {
				$available = (int) $product->get_stock_quantity() - (int) wc_get_held_stock_quantity( $product, $order_id );

				if ( $available < $required[ $product->get_stock_managed_by_id() ] ) {
					return $product;
				}
			}
		}

		return null;
	}

	/**
	 * Keep an order Reign charged on hold because the store can no longer supply one of its lines.
	 *
	 * @param WC_Order   $order      The order.
	 * @param string     $session_id The session that paid.
	 * @param string     $source     The calling path.
	 * @param array      $session    The session read.
	 * @param int        $paid       What Reign charged, in minor units.
	 * @param string     $order_ref  The Reign order id.
	 * @param WC_Product $short      The product the store cannot supply.
	 * @return string on_hold.
	 */
	private static function hold_for_stock( WC_Order $order, $session_id, $source, array $session, $paid, $order_ref, WC_Product $short ) {
		return self::settle_on_hold(
			$order,
			$session_id,
			$source,
			$session,
			$order_ref,
			sprintf(
				'Reign charged %1$s for this order (session %2$s), but %3$s is no longer in stock for it, so the order was kept on hold. Ship it when the stock is there and set the order to Processing, or refund the shopper in Reign.',
				Reign_Money::from_minor( $paid ),
				$session_id,
				$short->get_name()
			),
			'stuck',
			'woo_order_stock_short',
			array( 'product_id' => (int) $short->get_id() )
		);
	}

	/**
	 * Put a paid order that differs from what Reign charged on hold, with both totals in a note.
	 *
	 * The paid marker goes on as well, so no later path writes the order again; the merchant
	 * settles it by hand.
	 *
	 * @param WC_Order $order       The order.
	 * @param string   $session_id  The session that paid.
	 * @param string   $source      The calling path.
	 * @param array    $session     The session read.
	 * @param int      $paid        What Reign charged, in minor units.
	 * @param string   $order_ref   The Reign order id.
	 * @param bool     $lines_match Whether the order's lines are the lines Reign sold.
	 * @return string on_hold.
	 */
	private static function hold( WC_Order $order, $session_id, $source, array $session, $paid, $order_ref, $lines_match ) {
		$total = self::minor( $order->get_total() );

		$note = sprintf(
			'Reign charged %1$s but this order totals %2$s (session %3$s). Check the order before shipping.',
			Reign_Money::from_minor( $paid ),
			Reign_Money::from_minor( $total ),
			$session_id
		);
		if ( ! $lines_match ) {
			$note .= ' Lines differ from what Reign sold.';
		}

		return self::settle_on_hold(
			$order,
			$session_id,
			$source,
			$session,
			$order_ref,
			$note,
			'mismatch',
			'woo_order_amount_mismatch',
			array(
				'paid'        => $paid,
				'order_total' => $total,
			)
		);
	}

	/**
	 * Record Reign's payment on an order and keep the order on hold for the merchant.
	 *
	 * The paid marker goes on, so no later path writes the order again, and the order never goes
	 * through payment_complete(): it is not marked paid and takes no mail for a paid order. The merchant
	 * reads the note and settles the order by hand. The listeners of the paid action get the order as
	 * they do for a paid one, since Reign charged the shopper.
	 *
	 * @param WC_Order $order      The order.
	 * @param string   $session_id The session that paid.
	 * @param string   $source     The calling path.
	 * @param array    $session    The session read.
	 * @param string   $order_ref  The Reign order id.
	 * @param string   $note       The order note that says why.
	 * @param string   $kind       The flag kind to set, one of FLAG_KINDS.
	 * @param string   $event      The event to log, as an error.
	 * @param array    $context    Fields to log with the order and session ids; ids and amounts only.
	 * @return string on_hold.
	 */
	private static function settle_on_hold( WC_Order $order, $session_id, $source, array $session, $order_ref, $note, $kind, $event, array $context = array() ) {
		$order_id = (int) $order->get_id();

		$order->set_transaction_id( $order_ref );
		$order->update_meta_data( Reign_Keys::META_ORDER_ID, $order_ref );
		$order->update_meta_data( Reign_Keys::META_PAID_SESSION_ID, $session_id );
		$order->update_meta_data( Reign_Keys::META_PAID_AT, time() );

		self::put_on_hold( $order, $note );

		Reign_Logger::error(
			$event,
			array_merge(
				array(
					'order_id'   => $order_id,
					'session_id' => $session_id,
				),
				$context
			)
		);
		self::flag( $kind, $order_id );

		do_action( Reign_Keys::ACTION_ORDER_PAID, $order, $session, $source );

		return 'on_hold';
	}

	/**
	 * Put an order on hold with a note, and save it with every change made to it.
	 *
	 * Reign_Renewals holds a renewal order whose payment step keeps failing the same way.
	 *
	 * @param WC_Order $order The order.
	 * @param string   $note  The order note.
	 * @return void
	 */
	public static function put_on_hold( WC_Order $order, $note ) {
		if ( $order->has_status( 'on-hold' ) ) {
			// update_status() writes its note only with a change of status.
			$order->add_order_note( $note );
			$order->save();

			return;
		}

		// WooCommerce writes no status note for a change from a draft
		// (WC_Order::status_transition(), includes/class-wc-order.php:463), so a draft goes
		// through pending and the note goes on with the change from pending to on hold.
		if ( $order->has_status( 'checkout-draft' ) ) {
			$order->update_status( 'pending' );
		}
		$order->update_status( 'on-hold', $note );
	}

	/**
	 * Note a second paid session on an order another session paid, once per session.
	 *
	 * The order is not written again; the merchant refunds one of the two charges in Reign.
	 *
	 * @param WC_Order $order      The paid order.
	 * @param string   $session_id The other session.
	 * @return void
	 */
	private static function note_extra_paid( WC_Order $order, $session_id ) {
		$extra = $order->get_meta( Reign_Keys::META_EXTRA_PAID );
		$extra = is_array( $extra ) ? array_values( $extra ) : array();
		if ( in_array( $session_id, $extra, true ) ) {
			return;
		}

		$session = Reign_Plugin::read_session( $session_id );
		if ( is_wp_error( $session ) || ! isset( $session['status'] ) || 'complete' !== $session['status'] ) {
			return;
		}

		$paid    = self::paid_amount( $session );
		$extra[] = $session_id;
		$order->update_meta_data( Reign_Keys::META_EXTRA_PAID, $extra );
		$order->add_order_note(
			null === $paid
				? sprintf( 'Reign reports a second paid checkout session %1$s for this order. Refund one of them in Reign.', $session_id )
				: sprintf( 'Reign reports a second paid checkout session %1$s (%2$s) for this order. Refund one of them in Reign.', $session_id, Reign_Money::from_minor( $paid ) )
		);
		$order->save();

		Reign_Logger::error(
			'woo_order_double_paid',
			array(
				'order_id'   => (int) $order->get_id(),
				'session_id' => $session_id,
				'paid'       => $paid,
			)
		);
	}

	/**
	 * Leave the paid marker on an order WooCommerce counts as paid but this plugin never marked,
	 * as happens when a write stops between payment_complete() and the marker.
	 *
	 * write() sets the payment method before payment_complete() saves the order, so an order paid
	 * another way is not one a write left behind: a paid session on it is a second charge. It is
	 * noted once, as note_extra_paid() notes any second paid session, and no marker goes on, so
	 * Reign's refunds are never booked against a payment another gateway took.
	 *
	 * @param WC_Order $order      The paid order.
	 * @param string   $session_id The session to ask Reign about.
	 * @return void
	 */
	private static function recover_marker( WC_Order $order, $session_id ) {
		if ( Reign_Keys::GATEWAY_ID !== $order->get_payment_method() ) {
			self::note_extra_paid( $order, $session_id );

			return;
		}

		$session = Reign_Plugin::read_session( $session_id );
		if ( is_wp_error( $session ) || ! isset( $session['status'] ) || 'complete' !== $session['status'] ) {
			return;
		}

		$order_ref = self::order_ref( $session );
		if ( null === $order_ref ) {
			return;
		}

		$order->update_meta_data( Reign_Keys::META_ORDER_ID, $order_ref );
		$order->update_meta_data( Reign_Keys::META_PAID_SESSION_ID, $session_id );
		$order->save();
	}

	/**
	 * Copy the buyer Reign collected onto the order.
	 *
	 * Only non-empty fields are copied, so a field Reign did not collect keeps what the draft holds.
	 * Totals are not recalculated. Reign_Renewals fills a renewal order through here as well, from
	 * the renewal read, whose buyer fields have the session read's keys and shape.
	 *
	 * @param WC_Order $order   The order.
	 * @param array    $session The session read, or a renewal read.
	 * @return void
	 */
	public static function apply_buyer( WC_Order $order, array $session ) {
		$customer = self::section( $session, 'customer' );

		// set_billing_email() throws on an address it refuses (WC_Order::set_billing_email(),
		// includes/class-wc-order.php:1382), so only an address is_email() accepts is copied.
		if ( isset( $customer['email'] ) && is_string( $customer['email'] ) && is_email( $customer['email'] ) ) {
			$order->set_billing_email( $customer['email'] );
		}
		self::copy( $order, 'set_billing_first_name', $customer, 'firstName' );
		self::copy( $order, 'set_billing_last_name', $customer, 'lastName' );
		self::copy( $order, 'set_billing_phone', $customer, 'phone' );

		$billing = self::section( $session, 'billingAddress' );
		foreach ( self::ADDRESS_FIELDS as $from => $to ) {
			self::copy( $order, 'set_billing_' . $to, $billing, $from );
		}

		if ( isset( $session['shippingAddress'] ) && is_array( $session['shippingAddress'] ) ) {
			foreach ( self::ADDRESS_FIELDS as $from => $to ) {
				self::copy( $order, 'set_shipping_' . $to, $session['shippingAddress'], $from );
			}
			self::copy( $order, 'set_shipping_first_name', $customer, 'firstName' );
			self::copy( $order, 'set_shipping_last_name', $customer, 'lastName' );
		}
	}

	/**
	 * Copy one text field onto the order through its setter, when the field holds text.
	 *
	 * @param WC_Order $order  The order.
	 * @param string   $setter The WC_Order setter.
	 * @param array    $fields The section of the read the field sits in.
	 * @param string   $field  The field name.
	 * @return void
	 */
	private static function copy( WC_Order $order, $setter, array $fields, $field ) {
		if ( ! isset( $fields[ $field ] ) || ! is_string( $fields[ $field ] ) ) {
			return;
		}

		$value = wc_clean( $fields[ $field ] );
		if ( '' !== $value ) {
			$order->$setter( $value );
		}
	}

	/**
	 * Rebuild the draft's products and shipping from the quote the shopper paid.
	 *
	 * Every product loads before anything changes, so a quote naming a product that is gone leaves
	 * the draft as it is. Fee items stay.
	 *
	 * @param WC_Order $order    The draft.
	 * @param string   $quote_id The quote id.
	 * @param array    $entry    What record_quote() remembered for it.
	 * @return bool True when the draft is rebuilt and saved.
	 */
	private static function rebuild( WC_Order $order, $quote_id, array $entry ): bool {
		$lines    = isset( $entry['lines'] ) && is_array( $entry['lines'] ) ? $entry['lines'] : array();
		$products = array();

		foreach ( $lines as $line ) {
			$product_id   = is_array( $line ) && isset( $line['productId'] ) ? (int) $line['productId'] : 0;
			$variation_id = is_array( $line ) && isset( $line['variationId'] ) ? (int) $line['variationId'] : 0;
			$quantity     = is_array( $line ) && isset( $line['quantity'] ) ? (int) $line['quantity'] : 0;
			$product      = $product_id > 0 && $quantity > 0 ? wc_get_product( $variation_id > 0 ? $variation_id : $product_id ) : null;

			if ( ! $product instanceof WC_Product || ( $variation_id > 0 && (int) $product->get_parent_id() !== $product_id ) ) {
				$products = array();
				break;
			}

			$products[] = array( $product, $quantity );
		}

		if ( empty( $products ) ) {
			Reign_Logger::warning(
				'reign_quote_rebuild_skipped',
				array(
					'order_id' => (int) $order->get_id(),
					'quote_id' => $quote_id,
				)
			);

			return false;
		}

		$order->remove_order_items( 'line_item' );
		$order->remove_order_items( 'shipping' );

		foreach ( $products as $pair ) {
			$order->add_product( $pair[0], $pair[1] );
		}

		$rate = isset( $entry['rate'] ) && is_array( $entry['rate'] ) ? $entry['rate'] : null;
		if ( null !== $rate ) {
			$shipping = new WC_Order_Item_Shipping();
			$shipping->set_method_title( isset( $rate['label'] ) ? (string) $rate['label'] : '' );
			$shipping->set_method_id( isset( $rate['methodId'] ) ? (string) $rate['methodId'] : '' );
			$shipping->set_instance_id( isset( $rate['instanceId'] ) ? (int) $rate['instanceId'] : 0 );
			$shipping->set_total( Reign_Money::from_minor( isset( $rate['cost'] ) ? (int) $rate['cost'] : 0 ) );
			$order->add_item( $shipping );
		}

		// recalculate_coupons() applies the coupons to the new lines and ends in calculate_totals().
		if ( ! empty( $order->get_coupon_codes() ) ) {
			$order->recalculate_coupons();
		} else {
			$order->calculate_totals( true );
		}
		$order->save();

		Reign_Logger::info(
			'reign_quote_rebuilt',
			array(
				'order_id'    => (int) $order->get_id(),
				'quote_id'    => $quote_id,
				'order_total' => self::minor( $order->get_total() ),
			)
		);

		return true;
	}

	/**
	 * The lines Reign sold, as a sorted list of product|variation|quantity.
	 *
	 * A line in a shape the plugin cannot read still counts, as text no order line matches, so the
	 * lists differ and the order goes on hold.
	 *
	 * @param array $session The session read.
	 * @return array
	 */
	private static function read_lines( array $session ): array {
		$items = isset( $session['lineItems'] ) && is_array( $session['lineItems'] ) ? $session['lineItems'] : array();
		$lines = array();

		foreach ( $items as $item ) {
			$item      = is_array( $item ) ? $item : array();
			$product   = isset( $item['platformProductId'] ) && is_scalar( $item['platformProductId'] ) ? (string) $item['platformProductId'] : '';
			$variation = isset( $item['platformVariationId'] ) && is_scalar( $item['platformVariationId'] ) && '' !== (string) $item['platformVariationId'] ? (string) $item['platformVariationId'] : '0';
			$quantity  = isset( $item['quantity'] ) && is_int( $item['quantity'] ) ? (string) $item['quantity'] : '';
			$lines[]   = $product . '|' . $variation . '|' . $quantity;
		}

		sort( $lines, SORT_STRING );

		return $lines;
	}

	/**
	 * The order's product lines, as a sorted list of product|variation|quantity.
	 *
	 * @param WC_Order $order The order.
	 * @return array
	 */
	private static function order_lines( WC_Order $order ): array {
		$lines = array();

		foreach ( $order->get_items( 'line_item' ) as $item ) {
			if ( $item instanceof WC_Order_Item_Product ) {
				$lines[] = (int) $item->get_product_id() . '|' . (int) $item->get_variation_id() . '|' . (int) $item->get_quantity();
			}
		}

		sort( $lines, SORT_STRING );

		return $lines;
	}

	/**
	 * What Reign charged, in minor units: the total of the amounts, else the session total.
	 *
	 * @param array $session The session read.
	 * @return int|null Null when neither is USD money.
	 */
	private static function paid_amount( array $session ) {
		$paid = null;
		if ( isset( $session['amounts'] ) && is_array( $session['amounts'] ) && array_key_exists( 'total', $session['amounts'] ) ) {
			$paid = Reign_Money::amount_of( $session['amounts']['total'] );
		}

		if ( null === $paid && array_key_exists( 'total', $session ) ) {
			$paid = Reign_Money::amount_of( $session['total'] );
		}

		return $paid;
	}

	/**
	 * The Reign order id of a complete session.
	 *
	 * @param array $session The session read.
	 * @return string|null
	 */
	private static function order_ref( array $session ) {
		return isset( $session['orderId'] ) && is_string( $session['orderId'] ) && '' !== $session['orderId'] ? $session['orderId'] : null;
	}

	/**
	 * The id of the quote the shopper paid, when the read names one.
	 *
	 * @param array $session The session read.
	 * @return string|null
	 */
	private static function paid_quote_id( array $session ) {
		if ( ! isset( $session['quote'] ) || ! is_array( $session['quote'] ) ) {
			return null;
		}

		$quote_id = isset( $session['quote']['quoteId'] ) ? $session['quote']['quoteId'] : null;

		return is_string( $quote_id ) && '' !== $quote_id ? $quote_id : null;
	}

	/**
	 * One section of a session read, such as customer or billingAddress.
	 *
	 * @param array  $session The session read.
	 * @param string $key     The section.
	 * @return array Empty when the read has no such section.
	 */
	private static function section( array $session, $key ): array {
		return isset( $session[ $key ] ) && is_array( $session[ $key ] ) ? $session[ $key ] : array();
	}

	/**
	 * Every flag kind with its orders, as OPTION_STUCK holds them.
	 *
	 * @return array Kind => ( order id => time of the flag ).
	 */
	private static function flags(): array {
		$stored = get_option( Reign_Keys::OPTION_STUCK, array() );
		$flags  = array();

		foreach ( self::FLAG_KINDS as $kind ) {
			$flags[ $kind ] = is_array( $stored ) && isset( $stored[ $kind ] ) && is_array( $stored[ $kind ] ) ? $stored[ $kind ] : array();
		}

		return $flags;
	}

	/**
	 * The quotes the draft remembers.
	 *
	 * @param WC_Order $order The draft.
	 * @return array Quote id => entry, oldest first.
	 */
	private static function quotes( WC_Order $order ): array {
		$quotes = $order->get_meta( Reign_Keys::META_QUOTES );

		return is_array( $quotes ) ? $quotes : array();
	}

	/**
	 * Minor units of a WooCommerce amount, rounded to the store's price decimals first.
	 *
	 * wc_format_decimal() with a number of decimals always answers a plain decimal, so to_minor()
	 * never refuses it.
	 *
	 * @param mixed $value A WooCommerce amount.
	 * @return int
	 */
	private static function minor( $value ): int {
		return Reign_Money::to_minor( wc_format_decimal( $value, wc_get_price_decimals() ) );
	}

	/**
	 * Log a failed write and answer it.
	 *
	 * @param int    $order_id   The order id.
	 * @param string $session_id The session id.
	 * @param string $source     The calling path.
	 * @param string $error      What failed: a class name or a short reason, never a message.
	 * @return WP_Error
	 */
	private static function fail( $order_id, $session_id, $source, $error ): WP_Error {
		Reign_Logger::error(
			'woo_order_write_failed',
			array(
				'order_id'   => (int) $order_id,
				'session_id' => $session_id,
				'source'     => $source,
				'error'      => $error,
			)
		);

		return new WP_Error( 'reign_write_failed', 'The order could not be written.', array( 'order_id' => (int) $order_id ) );
	}
}
