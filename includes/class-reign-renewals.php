<?php
/**
 * Records Reign's subscription events on the WooCommerce orders they belong to.
 *
 * Reign runs the subscriptions that start at a WooCommerce checkout and charges each renewal. A paid
 * renewal that asks for a store order becomes one paid WooCommerce order, so WooCommerce ships it,
 * mails it and counts it as it did the first order. The order is built from the renewal read
 * (GET /v1/woocommerce/renewal-orders/{orderId}), whose fields have the formats of the checkout
 * session read, and never from the store's prices: WooCommerce does not price it again, its total is
 * what Reign charged, and its product lines, shipping, tax and discount add up to that total. When
 * the read's parts do not, one fee line named Adjustment makes up the difference and a note says so;
 * the total never moves.
 *
 * A renewal is recorded once. Its order carries the renewal's Reign order id under the meta key the
 * Reign-order lookup reads, the lookup runs before the create, and a lock on that id serializes the
 * deliveries that race. Under the lock the lookup runs again, past this request's query cache, and
 * the order it finds is read again from the database. WooCommerce saves an order's items after the
 * order itself, so an order a delivery wrote can be found without all its lines. It carries the built
 * marker only once every line has an id, and a pending order without the marker has its lines written
 * again from the read before it is paid; one that left Pending payment without it is not paid, and is
 * flagged for the merchant. It carries the renewal's subscription id as well, which the
 * mirror of its refunds needs, and an order that lacks it has it put back before it is linked or paid.
 * A renewal whose order a delivery found settled under the renewal's lock, or found or wrote holding the
 * subscription marker, is also remembered in a row of its own, apart from both orders, so a renewal order
 * the merchant deleted is not written again.
 * A renewal that asks for no store order is noted on the subscription's first order, once.
 *
 * A read Reign answers with its own 404, the problem code NOT_FOUND, is final: Reign answers it from
 * the paid attempt the event came from, so the order is no paid renewal of a subscription this
 * store's checkout started, and asking again changes nothing. Any other failed read is sent again,
 * a 404 without that code included, as a proxy or a wrong route answers it.
 *
 * subscription.created stores the subscription on the order that started it, and
 * subscription.renewal_failed and subscription.canceled are noted on that order. The
 * checkout_session.completed that stamps that order with its Reign order can land after
 * subscription.created, and an order whose payment step keeps failing is stamped only when it is put
 * on hold, on the first delivery two hours or more after the first failure. So a start whose order
 * the store does not hold yet is sent again until it is twelve hours old, which reaches Reign's resend
 * after that hold, and so is a failed renewal or a cancellation of a subscription that no order holds
 * yet.
 *
 * Logs carry ids, totals and outcomes, never buyer fields.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Reign_Renewals {

	/** What every renewal order is created via. */
	const CREATED_VIA = 'reign-renewal';

	/** A Reign subscription id. */
	const SUBSCRIPTION_PATTERN = '/\Asub_[a-z2-7]{26}\z/';

	/** A Reign order id. */
	const ORDER_PATTERN = '/\Aord_[a-z2-7]{26}\z/';

	/** A failure code of subscription.renewal_failed, checked before it goes into a note. */
	const FAILURE_CODE_PATTERN = '/\A[A-Za-z0-9_.-]{1,64}\z/';

	/** An ISO 8601 instant with its zone, as Reign writes occurredAt: the date and time, a fraction, the zone. */
	const INSTANT_PATTERN = '/\A(\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2})(?:\.\d+)?(Z|[+-]\d{2}:\d{2})\z/';

	/**
	 * How long after it occurred a start whose order the store does not hold yet is sent again, in seconds.
	 * The checkout path holds a stalled first order on its first resend past Reign_Order_Writer::PAY_RETRY_SECONDS,
	 * as late as about 3.1 hours with Reign's jitter. The next resend of subscription.created after that
	 * can come as late as about 10.3 hours, so the wait is twelve hours.
	 */
	const START_WAIT_SECONDS = 43200;

	/**
	 * How long the mark of a recorded renewal is kept, in seconds: fourteen days. Reign sends a renewal again
	 * for about three days after the charge, so a mark older than this is never read again, and each write of
	 * a mark deletes the ones past it.
	 */
	const RECORDED_KEEP_SECONDS = 1209600;

	/** Name of the fee line that makes up a difference between the read's parts and its total. */
	const ADJUSTMENT_NAME = 'Adjustment';

	/** Name of a product line when the read names nothing. */
	const UNNAMED_LINE = 'Item';

	/** Title of the shipping line when the first order has none to copy. */
	const SHIPPING_TITLE = 'Shipping';

	/** Label of the tax line. */
	const TAX_LABEL = 'Tax';

	/** Address fields that come from the first order only when the read has no address of that kind. */
	const ADDRESS_FIELDS = array( 'company', 'address_1', 'address_2', 'city', 'state', 'postcode', 'country' );

	/**
	 * Name of the lock that serializes the writes of one renewal.
	 *
	 * @param string $reign_order_id The renewal's Reign order id.
	 * @return string
	 */
	public static function lock_name( $reign_order_id ): string {
		return 'renewal_' . (string) $reign_order_id;
	}

	/**
	 * Record a paid renewal, from Reign's read of it.
	 *
	 * A renewal that asks for no store order is noted on the subscription's first order. One that asks for a
	 * store order becomes a paid WooCommerce order, unless an order already holds its Reign order id, in any
	 * status, the trash included. A renewal order the merchant deleted after a delivery remembered the
	 * renewal, as one does that finds the order settled under the renewal's lock, or writes or finds it
	 * holding its subscription marker, is not written again: the renewal is remembered apart from both
	 * orders, and the first order holds it once it is linked, so this holds for a first order the store does
	 * not hold or the merchant deleted too. Nothing links or pays an order before the renewal is remembered,
	 * so one that never kept the marker, or whose mark could not be written, was neither linked nor paid,
	 * and is written again; one that never keeps the marker is flagged for the merchant after
	 * Reign_Order_Writer::PAY_RETRY_SECONDS. A mark that cannot be read is no answer: the delivery fails and
	 * writes nothing. An order a delivery created and could not pay is paid by the next delivery, unless the
	 * merchant cancelled or trashed it first: that order is left as it is.
	 * A pending order whose lines WooCommerce had not saved in full gets them again from the read first,
	 * and one that left Pending payment before that is not paid: it is flagged for the merchant. A
	 * read Reign answers with its own 404, the problem code NOT_FOUND, writes nothing and is final. Any
	 * other 404, as a proxy or a wrong route answers, fails like any other read, so Reign sends the
	 * event again.
	 *
	 * @param string $reign_order_id The renewal's Reign order id (ord_...), as subscription.renewed names it.
	 * @return string|WP_Error created, on_hold (paid, but WooCommerce's payment step left a status in
	 *                         which the shopper could pay again, or kept failing for two hours),
	 *                         recorded (noted on the first order), already_recorded or ignored (no
	 *                         first order to note, or a read Reign answered with NOT_FOUND); or the
	 *                         WP_Error of any other failed read, of a malformed read, of a lock
	 *                         another request holds, of a read of the renewal's mark that failed, or
	 *                         of a failed write, an order WooCommerce did not save included
	 *                         (reign_renewal_order_unsaved).
	 */
	public static function renewed( $reign_order_id ) {
		$read = self::read( $reign_order_id );
		if ( is_wp_error( $read ) ) {
			return self::not_found( $read ) ? self::not_a_renewal( $reign_order_id ) : $read;
		}

		$renewal = self::parse( $read, $reign_order_id );
		if ( is_wp_error( $renewal ) ) {
			return $renewal;
		}

		$parent = Reign_Order_Lookup::by_reign_order( $renewal['parent_order_id'] );

		if ( $renewal['needs_store_order'] ) {
			$found = Reign_Order_Lookup::by_reign_order( $reign_order_id, true );
			if ( null !== $found && self::settled( $found ) ) {
				return 'already_recorded';
			}

			// The lookup found no order, the renewal was recorded before (the first order holds it, or its mark is
			// kept), and a fresh lookup finds none either: the merchant deleted it. A read of the mark that failed
			// shows neither, so the delivery fails at once and creates nothing, and Reign sends it again.
			if ( null === $found ) {
				$recorded = self::recorded_before( $parent, $reign_order_id );
				if ( null === $recorded ) {
					return self::fail( $renewal, 0, 'renewal_mark_unread' );
				}

				if ( $recorded && null === Reign_Order_Lookup::by_reign_order( $reign_order_id, true, true ) ) {
					return 'already_recorded';
				}
			}
		} elseif ( null === $parent ) {
			return self::unknown_parent( $renewal );
		} elseif ( Reign_Order_Lookup::has_meta_value( $parent, Reign_Keys::META_RENEWAL, $reign_order_id ) ) {
			return 'already_recorded';
		}

		$lock  = self::lock_name( $reign_order_id );
		$token = Reign_Lock::acquire( $lock );
		if ( false === $token ) {
			return new WP_Error( 'reign_renewal_locked', 'Another request is recording this renewal.' );
		}

		try {
			// Another delivery may have written to the first order between the lookup and the lock.
			if ( null !== $parent ) {
				$parent = Reign_Order_Lookup::fresh( (int) $parent->get_id() );
			}

			return $renewal['needs_store_order'] ? self::record( $renewal, $read, $parent ) : self::note_on_parent( $parent, $renewal );
		} catch ( Throwable $e ) {
			return self::fail( $renewal, 0, get_class( $e ) );
		} finally {
			Reign_Lock::release( $lock, $token );
		}
	}

	/**
	 * Store a new subscription on the order that started it, and note it there, once.
	 *
	 * The checkout_session.completed that stamps that order with its Reign order can land after this
	 * event. So while no order holds the Reign order and the event is under START_WAIT_SECONDS old, the
	 * answer is a WP_Error and Reign sends the event again. After that, or when occurredAt does not read
	 * as an instant, the answer is final.
	 *
	 * @param string   $subscription_id The subscription (sub_...).
	 * @param string   $reign_order_id  The Reign order of the order that started it (ord_...).
	 * @param string   $occurred_at     The event's occurredAt, an ISO 8601 instant with its zone; '' for none.
	 * @param int|null $now             The current time as a Unix timestamp; null reads the clock.
	 * @return string|WP_Error recorded, already_recorded, or unknown_order when no order holds that
	 *                         Reign order and the event is START_WAIT_SECONDS (twelve hours) old; the
	 *                         WP_Error reign_first_order_unknown when it is younger.
	 */
	public static function created( $subscription_id, $reign_order_id, $occurred_at = '', $now = null ) {
		$order = Reign_Order_Lookup::by_reign_order( $reign_order_id );
		if ( null === $order ) {
			if ( self::under_start_wait( $occurred_at, $now ) ) {
				return new WP_Error( 'reign_first_order_unknown', 'No order holds the Reign order that started this subscription yet.' );
			}

			Reign_Logger::warning(
				'woo_event_unknown_order',
				array(
					'reign_order_id'  => $reign_order_id,
					'subscription_id' => $subscription_id,
				)
			);

			return 'unknown_order';
		}

		if ( Reign_Order_Lookup::has_meta_value( $order, Reign_Keys::META_SUBSCRIPTION, $subscription_id ) ) {
			return 'already_recorded';
		}

		// Only the row is saved, so nothing else of this copy of the order is written over.
		$order->add_meta_data( Reign_Keys::META_SUBSCRIPTION, $subscription_id, false );
		$order->save_meta_data();
		$order->add_order_note(
			sprintf( 'Reign subscription %s started with this order. Reign charges each renewal.', $subscription_id )
		);

		Reign_Logger::info(
			'woo_subscription_recorded',
			array(
				'order_id'        => (int) $order->get_id(),
				'subscription_id' => $subscription_id,
			)
		);

		return 'recorded';
	}

	/**
	 * Note a failed renewal or a cancellation on the order that holds the subscription.
	 *
	 * Only created() stores the subscription on its first order, and its event can be delivered after
	 * this one, or wait for the first order itself. So while no order holds the subscription and this
	 * event is under START_WAIT_SECONDS old, the answer is a WP_Error and Reign sends the event again.
	 * A failed renewal or a cancellation occurs after the subscription's start, so this lasts as long
	 * as created() can still link. After that, or when occurredAt does not read as an instant, the
	 * answer is final.
	 *
	 * @param string   $type            subscription.renewal_failed or subscription.canceled.
	 * @param string   $subscription_id The subscription (sub_...).
	 * @param string   $failure_code    Reign's failure code of a failed renewal; '' for none.
	 * @param string   $occurred_at     The event's occurredAt, an ISO 8601 instant with its zone; '' for none.
	 * @param int|null $now             The current time as a Unix timestamp; null reads the clock.
	 * @return string|WP_Error recorded, or ignored when no order holds the subscription and the event is
	 *                         START_WAIT_SECONDS old; the WP_Error reign_subscription_unknown when it is
	 *                         younger.
	 */
	public static function noted( $type, $subscription_id, $failure_code = '', $occurred_at = '', $now = null ) {
		$order = Reign_Order_Lookup::by_meta( Reign_Keys::META_SUBSCRIPTION, $subscription_id );
		if ( null === $order ) {
			if ( self::under_start_wait( $occurred_at, $now ) ) {
				return new WP_Error( 'reign_subscription_unknown', 'No order holds this subscription yet.' );
			}

			Reign_Logger::warning(
				'woo_event_unknown_subscription',
				array(
					'type'            => $type,
					'subscription_id' => $subscription_id,
				)
			);

			return 'ignored';
		}

		if ( 'subscription.renewal_failed' === $type ) {
			$code = is_string( $failure_code ) && 1 === preg_match( self::FAILURE_CODE_PATTERN, $failure_code ) ? $failure_code : '';
			$note = '' === $code
				? sprintf( 'Reign could not charge a renewal of subscription %s.', $subscription_id )
				: sprintf( 'Reign could not charge a renewal of subscription %1$s (failure code %2$s).', $subscription_id, $code );
		} else {
			$note = sprintf( 'Reign subscription %s was canceled. Reign charges no more renewals for it.', $subscription_id );
		}

		$order->add_order_note( $note );

		Reign_Logger::info(
			'woo_subscription_noted',
			array(
				'type'            => $type,
				'order_id'        => (int) $order->get_id(),
				'subscription_id' => $subscription_id,
			)
		);

		return 'recorded';
	}

	/**
	 * Read a renewal from Reign.
	 *
	 * @param string $reign_order_id The renewal's Reign order id.
	 * @return array|WP_Error The read, or why there is none.
	 */
	public static function read( $reign_order_id ) {
		$client = Reign_Client::from_settings();
		if ( is_wp_error( $client ) ) {
			return $client;
		}

		$result = $client->renewal_order( $reign_order_id );
		if ( $result->ok && is_array( $result->data ) ) {
			return $result->data;
		}

		return new WP_Error(
			'reign_renewal_read_failed',
			'Reign did not return the renewal order.',
			array(
				'status' => $result->status,
				'code'   => $result->code,
			)
		);
	}

	/**
	 * Whether a failed read is Reign's own 404 for the renewal: status 404 with the problem code
	 * NOT_FOUND, which the renewal read answers for every order that is no paid renewal of this store.
	 * A 404 without that code, as a proxy or a wrong route answers (Reign_Client::from_response()
	 * names one with no problem body reign_http_404), fails like any other read.
	 *
	 * @param WP_Error $error What read() answered.
	 * @return bool
	 */
	private static function not_found( WP_Error $error ): bool {
		$data = $error->get_error_data();

		return 'reign_renewal_read_failed' === $error->get_error_code()
			&& is_array( $data )
			&& isset( $data['status'], $data['code'] )
			&& 404 === (int) $data['status']
			&& 'NOT_FOUND' === $data['code'];
	}

	/**
	 * Log a renewal read Reign answered with NOT_FOUND, and answer it: the order is no paid renewal of a
	 * subscription this store's checkout started, so nothing is written.
	 *
	 * @param string $reign_order_id The Reign order id that was read.
	 * @return string ignored.
	 */
	private static function not_a_renewal( $reign_order_id ): string {
		Reign_Logger::warning( 'woo_renewal_not_found', array( 'reign_order_id' => $reign_order_id ) );

		return 'ignored';
	}

	/**
	 * Whether an event is under START_WAIT_SECONDS old. A store clock behind Reign's gives an age
	 * below 0, which is under it as well.
	 *
	 * @param mixed    $occurred_at The event's occurredAt.
	 * @param int|null $now         The current time as a Unix timestamp; null reads the clock.
	 * @return bool False as well when occurredAt does not read as an instant.
	 */
	private static function under_start_wait( $occurred_at, $now ): bool {
		$at = self::instant( $occurred_at );
		if ( null === $at ) {
			return false;
		}

		$now = null === $now ? time() : (int) $now;

		return $now - $at < self::START_WAIT_SECONDS;
	}

	/**
	 * The Unix timestamp of an ISO 8601 instant with its zone, such as 2026-11-03T19:00:00.000Z. The
	 * fraction of a second is dropped.
	 *
	 * @param mixed $value The value.
	 * @return int|null Null for anything else, a date without a time or a zone included.
	 */
	private static function instant( $value ): ?int {
		if ( ! is_string( $value ) || 1 !== preg_match( self::INSTANT_PATTERN, $value, $parts ) ) {
			return null;
		}

		$at = strtotime( $parts[1] . $parts[2] );

		return false === $at ? null : $at;
	}

	/**
	 * Log a renewal that asks for no store order and whose first order the store does not hold, and
	 * answer it: there is nothing to note it on.
	 *
	 * @param array $renewal The parsed read.
	 * @return string ignored.
	 */
	private static function unknown_parent( array $renewal ): string {
		Reign_Logger::warning(
			'woo_event_unknown_order',
			array(
				'reign_order_id'        => $renewal['order_id'],
				'parent_reign_order_id' => $renewal['parent_order_id'],
				'subscription_id'       => $renewal['subscription_id'],
			)
		);

		return 'ignored';
	}

	/**
	 * Note on the subscription's first order a renewal that asks for no store order, once.
	 *
	 * @param WC_Order|null $parent  The subscription's first order; null when the store holds none.
	 * @param array         $renewal The parsed read.
	 * @return string recorded, already_recorded or ignored.
	 */
	private static function note_on_parent( ?WC_Order $parent, array $renewal ): string {
		if ( null === $parent ) {
			return self::unknown_parent( $renewal );
		}

		if ( Reign_Order_Lookup::has_meta_value( $parent, Reign_Keys::META_RENEWAL, $renewal['order_id'] ) ) {
			return 'already_recorded';
		}

		$parent->add_meta_data( Reign_Keys::META_RENEWAL, $renewal['order_id'], false );
		$parent->save_meta_data();
		$parent->add_order_note(
			null === $renewal['total']
				? sprintf(
					'Reign charged renewal %1$d of subscription %2$s (Reign order %3$s). The renewal asked for no store order, so none was created.',
					$renewal['renewal_number'],
					$renewal['subscription_id'],
					$renewal['order_id']
				)
				: sprintf(
					'Reign charged %1$s for renewal %2$d of subscription %3$s (Reign order %4$s). The renewal asked for no store order, so none was created.',
					Reign_Money::from_minor( $renewal['total'] ),
					$renewal['renewal_number'],
					$renewal['subscription_id'],
					$renewal['order_id']
				)
		);

		Reign_Logger::info(
			'woo_renewal_noted',
			array(
				'order_id'        => (int) $parent->get_id(),
				'reign_order_id'  => $renewal['order_id'],
				'subscription_id' => $renewal['subscription_id'],
				'renewal_number'  => $renewal['renewal_number'],
			)
		);

		return 'recorded';
	}

	/**
	 * Write the renewal's order, under the renewal's lock.
	 *
	 * The order is looked for again here, and read again when it is found: another delivery may have
	 * written it, or paid it, after this request ran its first lookup or loaded it, and a write by
	 * another PHP process does not reach the query cache or the copies this request holds. The lookup
	 * skips the query cache, and fresh() drops the copies, so a renewal that is recorded is never
	 * created or paid a second time. The lookup counts a trashed order, so the merchant's trash does
	 * not make the renewal's order look missing. A renewal order the merchant deleted after a delivery
	 * wrote or found it is not written again, unless it never kept its subscription marker or its mark was
	 * never written: the delivery that finds an order holding the renewal's Reign order id settled, or finds
	 * one that is not and reads it back holding the marker, or writes one that reads back with its Reign
	 * order id and the marker, remembers the renewal apart from both orders, and the first order holds it
	 * once it is linked. An order that does not keep the marker leaves no mark, so once the merchant deletes
	 * it the next delivery writes it again. A mark that is not written fails the delivery before the order is
	 * linked, written again or paid, so Reign sends it again and the next delivery writes the mark. For a
	 * settled order the failure is logged and the answer stays already_recorded: the check before the lock
	 * answers that order already_recorded without writing any mark, so a failed delivery would get no mark
	 * written either. When no order holds the Reign order id, a read of the mark that fails is not taken for
	 * a missing mark: nothing is created, and the delivery fails. A
	 * pending order that lacks the built marker is written again from the read before it is paid, and
	 * one that still lacks it afterwards is not paid: the delivery fails and Reign sends it again. That
	 * order is linked to the first order before the rewrite, so a rewrite that throws still leaves both
	 * orders noting the charge, and one still without the marker
	 * Reign_Order_Writer::PAY_RETRY_SECONDS after a delivery first found it so is flagged stuck, with
	 * one note. An order that lacks the marker and is no longer pending is not written again, since
	 * WooCommerce may have reduced its stock when it left Pending payment, and is not paid either:
	 * pay_when_written() flags it stuck, with one note, and the delivery fails until the merchant sets
	 * it back to Pending payment. A new order is linked to the first order only once it reads back
	 * by its id and holds its Reign order id: one WooCommerce did not save, or saved without that id, is
	 * neither linked nor paid, and the delivery fails. An order that is not settled, new or found, is also
	 * paid only after it reads back holding the renewal's subscription marker, which the mirror of its refunds
	 * needs: one that lacks it gets it put back, and is read again, before it is linked, written again or paid,
	 * and one that does not keep it is neither linked nor paid, and the delivery fails. The first such failure
	 * writes its time on the order, and one Reign_Order_Writer::PAY_RETRY_SECONDS or more after that time flags
	 * the order stuck, with one note; the delivery that then reads the order back holding the marker and writes
	 * the renewal's mark removes the time and the flag before the order is paid. The marker is not read again
	 * after the payment's own save. A settled order is left as it is, its marker included.
	 *
	 * @param array         $renewal The parsed read.
	 * @param array         $read    The read, for its buyer fields.
	 * @param WC_Order|null $parent  The subscription's first order; null when the store holds none.
	 * @return string|WP_Error
	 */
	private static function record( array $renewal, array $read, ?WC_Order $parent ) {
		// Another delivery may have written the renewal between the lookup and the lock.
		$found = Reign_Order_Lookup::by_reign_order( $renewal['order_id'], true, true );
		$order = null === $found ? null : Reign_Order_Lookup::fresh( (int) $found->get_id() );
		if ( null !== $order ) {
			if ( self::settled( $order ) ) {
				// A settled order holds the renewal, so it is remembered apart from both orders, which the merchant can delete.
				// A mark that was not written is logged as fail() logs it, and the answer stays already_recorded: the check
				// before the lock answers a settled order already_recorded without writing any mark, so failing this
				// delivery would get no mark written by Reign's next send either.
				if ( ! self::remember( $renewal['order_id'] ) ) {
					self::fail( $renewal, (int) $order->get_id(), 'renewal_mark_unsaved' );
				}

				return 'already_recorded';
			}

			// A refund of the order is mirrored only while it holds the subscription marker, so the marker is put
			// back before the order is linked, written again or paid, and the order is read again with it.
			$order_id = (int) $order->get_id();
			$order    = self::with_subscription_marker( $order_id, $renewal );
			if ( null === $order ) {
				return self::flag_subscription_unsaved( $order_id, $renewal );
			}

			// The order holds the renewal and its marker, so the renewal is remembered before it is linked, written again
			// or paid. One that did not keep the marker is neither linked nor paid and leaves no mark, so deleted it is written again.
			// A mark that was not written fails the delivery before any of that, so Reign sends it again.
			if ( ! self::remember( $renewal['order_id'] ) ) {
				return self::fail( $renewal, $order_id, 'renewal_mark_unsaved' );
			}

			// The order holds the marker and its mark is written, so it leaves the stuck list and forgets how long it waited for the marker.
			self::forget_subscription_unsaved( $order );

			// A delivery that stopped after the create may not have linked the two orders, and a rewrite that throws must not leave them unlinked.
			if ( null !== $parent && ! Reign_Order_Lookup::has_meta_value( $parent, Reign_Keys::META_RENEWAL, $renewal['order_id'] ) ) {
				self::link( $order, $parent, $renewal );
			}

			// A delivery that stopped before WooCommerce had saved all the lines left a pending order
			// without the built marker. Nothing pays a pending order before the marker is on, so its
			// stock was never reduced, and its lines are written again from the read before it is paid.
			// One that left Pending payment without the marker is not written again: pay_when_written() flags it.
			if ( ! self::built( $order ) && $order->has_status( 'pending' ) ) {
				$order = self::rebuild( $order, $renewal, $parent );
			}

			return self::pay_when_written( $order, $renewal );
		}

		// No order holds the Reign order id, and the renewal was recorded before (the first order holds it, or its
		// mark is kept): the merchant deleted it. A read of the mark that failed shows neither, so nothing is
		// created and the delivery fails.
		$recorded = self::recorded_before( $parent, $renewal['order_id'] );
		if ( null === $recorded ) {
			return self::fail( $renewal, 0, 'renewal_mark_unread' );
		}

		if ( $recorded ) {
			return 'already_recorded';
		}

		$order = self::create( $renewal, $read, $parent );

		// create() hands the order back whether or not WooCommerce saved it: save() catches an Exception
		// that a hook or the store throws and returns with no row, and a failed insert on the posts store
		// leaves the id at 0. Linking such an order marks the first order, and the next delivery reads that
		// mark as an order the merchant deleted. So nothing is linked or paid until the order reads back by its
		// id and holds its Reign order id, which is the only thing a lookup finds it by afterwards.
		$saved = Reign_Order_Lookup::fresh( (int) $order->get_id() );
		if ( null === $saved || ! Reign_Order_Lookup::has_meta_value( $saved, Reign_Keys::META_ORDER_ID, $renewal['order_id'] ) ) {
			return self::unsaved( $renewal );
		}

		// An order saved with its Reign order id and without the subscription marker would be paid here, and every
		// later delivery would find it settled and leave it as it is, so every refund of it would be refused.
		// The marker is put on it and read back first, and the order goes on from that read, not from this copy.
		$order_id = (int) $saved->get_id();
		$order    = self::with_subscription_marker( $order_id, $renewal );
		if ( null === $order ) {
			return self::flag_subscription_unsaved( $order_id, $renewal );
		}

		// The order reads back with its Reign order id and its marker, so the renewal is remembered before it
		// is linked or paid: a renewal of a first order the store does not hold gets no row on a first order.
		// A mark that was not written fails the delivery before either, and the next delivery finds the order.
		if ( ! self::remember( $renewal['order_id'] ) ) {
			return self::fail( $renewal, $order_id, 'renewal_mark_unsaved' );
		}

		self::link( $order, $parent, $renewal );

		return self::pay_when_written( $order, $renewal );
	}

	/**
	 * Whether the renewal was recorded before: the first order holds it, or remember() kept its mark. When no
	 * order holds the renewal's Reign order id, either one shows an order the merchant deleted.
	 *
	 * A first order that holds the renewal answers without a read of the mark. A read of the mark that failed
	 * answers neither yes nor no, and the caller fails the delivery instead of writing the order.
	 *
	 * @param WC_Order|null $parent         The subscription's first order; null when the store holds none.
	 * @param string        $reign_order_id The renewal's Reign order id.
	 * @return bool|null True when the first order holds the renewal or its mark is kept, false when neither
	 *                   does, and null when the first order does not hold it and the mark could not be read.
	 */
	private static function recorded_before( ?WC_Order $parent, $reign_order_id ): ?bool {
		if ( null !== $parent && Reign_Order_Lookup::has_meta_value( $parent, Reign_Keys::META_RENEWAL, $reign_order_id ) ) {
			return true;
		}

		return self::remembered( $reign_order_id );
	}

	/**
	 * Remember, apart from both orders, that a delivery found a settled order holding the renewal's Reign
	 * order id, or found or wrote one that reads back holding the renewal's subscription marker. Called under
	 * the renewal's lock.
	 *
	 * The first order's row for the renewal shows a renewal order the merchant deleted only while the store
	 * holds that first order: a renewal of a first order the store does not hold never gets one, and the
	 * merchant can delete the first order too. Then a resend, which comes whenever a delivery failed late or
	 * its answer was lost, would write and pay a second order for a renewal Reign charged once. This mark
	 * lasts past both orders. It is one row of the options table per renewal, under
	 * Reign_Keys::RECORDED_RENEWAL_PREFIX, so uninstall.php removes it with the plugin's other rows, and it
	 * holds the time it was written. As Reign_Lock does with its rows, it is never autoloaded and is written
	 * and read straight in the table, never through the options cache, so a mark another request wrote is
	 * seen at once; INSERT IGNORE leaves a mark that is there already as it is. Each write first deletes the
	 * marks older than RECORDED_KEEP_SECONDS. That delete is best effort: one that fails leaves those marks to
	 * the next write, and the mark is written all the same.
	 *
	 * @param string $reign_order_id The renewal's Reign order id, as Reign_Events checked it (ord_...).
	 * @return bool Whether the mark is there: false only when the insert failed. An insert that added no row
	 *              found the mark there already.
	 */
	private static function remember( $reign_order_id ): bool {
		global $wpdb;

		$now = time();

		// Best effort: what this delete answers is not read.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Sweep of expired renewal marks, the plugin's own prefixed rows, straight in the table as Reign_Lock does.
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s AND CAST(option_value AS UNSIGNED) < %d",
				$wpdb->esc_like( Reign_Keys::RECORDED_RENEWAL_PREFIX ) . '%',
				$now - self::RECORDED_KEEP_SECONDS
			)
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- INSERT IGNORE is atomic where add_option() is not, so two deliveries cannot both mark a renewal.
		$inserted = $wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
				self::recorded_name( $reign_order_id ),
				(string) $now
			)
		);

		return false !== $inserted;
	}

	/**
	 * Whether remember() kept a mark for the renewal, read straight from the table.
	 *
	 * A read that failed is told apart from a missing mark. $wpdb->query() answers a SELECT with the number of
	 * rows it found, and false whenever the read did not go through: an error of the database, and a query
	 * wpdb did not send, which leaves the error and the rows of the query before it in place, where get_var()
	 * would read them.
	 *
	 * @param string $reign_order_id The renewal's Reign order id.
	 * @return bool|null Whether the mark is kept; null when the read failed.
	 */
	private static function remembered( $reign_order_id ): ?bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Fresh read of the mark; a cached read would hide a mark another delivery just wrote.
		$rows = $wpdb->query(
			$wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::recorded_name( $reign_order_id ) )
		);
		if ( false === $rows ) {
			return null;
		}

		return $rows > 0;
	}

	/**
	 * The option row that holds the mark of a renewal.
	 *
	 * @param string $reign_order_id The renewal's Reign order id; ord_ and 26 characters, so the name fits the
	 *                               191 characters of the option_name column.
	 * @return string
	 */
	private static function recorded_name( $reign_order_id ): string {
		return Reign_Keys::RECORDED_RENEWAL_PREFIX . (string) $reign_order_id;
	}

	/**
	 * Make sure the renewal's order holds its subscription marker, as the database has it, before any payment
	 * is recorded on it.
	 *
	 * Reign_Refunds::paid_renewal() mirrors a refund onto a renewal order only when the order holds the
	 * subscription marker as well as its payment. An order saved without the marker but with its Reign order
	 * id is found by every later delivery, so paying it would answer every refund of it reign_not_paid_here,
	 * and the deliveries after that, finding the payment recorded, would answer already_recorded and never put
	 * the marker back. So the order is read again, and when it lacks the marker or holds another one, only
	 * that row is saved and the order is read again to see that it stayed.
	 *
	 * @param int   $order_id The renewal's order id, above 0.
	 * @param array $renewal  The parsed read.
	 * @return WC_Order|null The order as the database has it, holding the renewal's subscription id; null
	 *                       when it cannot be read or does not keep the marker.
	 */
	private static function with_subscription_marker( int $order_id, array $renewal ): ?WC_Order {
		$order = Reign_Order_Lookup::fresh( $order_id );
		if ( null === $order ) {
			return null;
		}

		if ( self::subscription_marked( $order, $renewal ) ) {
			return $order;
		}

		// Only the row is saved, so nothing else of this copy of the order is written over.
		$order->update_meta_data( Reign_Keys::META_RENEWAL_SUBSCRIPTION_ID, $renewal['subscription_id'] );
		$order->save_meta_data();

		$order = Reign_Order_Lookup::fresh( $order_id );

		return null !== $order && self::subscription_marked( $order, $renewal ) ? $order : null;
	}

	/**
	 * Whether the order holds the renewal's subscription id as its subscription marker, read as
	 * Reign_Refunds::paid_renewal() reads it.
	 *
	 * @param WC_Order $order   The order.
	 * @param array    $renewal The parsed read.
	 * @return bool
	 */
	private static function subscription_marked( WC_Order $order, array $renewal ): bool {
		return $renewal['subscription_id'] === (string) $order->get_meta( Reign_Keys::META_RENEWAL_SUBSCRIPTION_ID );
	}

	/**
	 * Answer a delivery whose renewal order did not keep its subscription marker, and flag the order stuck, with
	 * one note, once that has gone on for Reign_Order_Writer::PAY_RETRY_SECONDS. No payment is recorded on the
	 * order and the delivery fails, so Reign sends it again.
	 *
	 * Reign charged the renewal, and nothing pays an order without the marker, so the payment step's two-hour
	 * rule never reaches it and nothing else tells the merchant. The first such failure writes its time on the
	 * order, read again, and saves only that row, as unbuilt_since() does for the lines; a later one keeps that
	 * time. A failure Reign_Order_Writer::PAY_RETRY_SECONDS or more after it flags the order stuck, as
	 * flag_when_stalled() does: the note is written first and the flag after it, and an order that is flagged
	 * already gets neither. An order that cannot be read gets nothing. forget_subscription_unsaved() removes the
	 * time and the flag once a delivery reads the order back holding the marker and writes the renewal's mark.
	 *
	 * @param int   $order_id The renewal's order id, above 0.
	 * @param array $renewal  The parsed read.
	 * @return WP_Error
	 */
	private static function flag_subscription_unsaved( int $order_id, array $renewal ): WP_Error {
		$order = Reign_Order_Lookup::fresh( $order_id );
		if ( null !== $order ) {
			$since = (int) $order->get_meta( Reign_Keys::META_RENEWAL_SUBSCRIPTION_UNSAVED_AT );
			if ( $since <= 0 ) {
				// Only the row is saved, so nothing else of this copy of the order is written over.
				$order->update_meta_data( Reign_Keys::META_RENEWAL_SUBSCRIPTION_UNSAVED_AT, time() );
				$order->save_meta_data();
			} elseif ( time() - $since >= Reign_Order_Writer::PAY_RETRY_SECONDS && ! array_key_exists( $order_id, Reign_Order_Writer::flagged( 'stuck' ) ) ) {
				// The order can be in any status but cancelled and the trash, so the note names none.
				$order->add_order_note(
					sprintf(
						'Reign charged %1$s for this renewal (Reign order %2$s), but WooCommerce kept failing to save the renewal\'s subscription id, %3$s, on this order for two hours or more, so Reign\'s payment is not recorded on it. Reign sends this renewal again for about three days after the charge: fix what stops WooCommerce from saving it before then, and the next send saves it and records the payment. After that, cancel this order and refund the shopper in Reign.',
						Reign_Money::from_minor( $renewal['total'] ),
						$renewal['order_id'],
						$renewal['subscription_id']
					)
				);

				Reign_Logger::error(
					'woo_renewal_subscription_stalled',
					array(
						'order_id'        => $order_id,
						'reign_order_id'  => $renewal['order_id'],
						'subscription_id' => $renewal['subscription_id'],
						'renewal_number'  => $renewal['renewal_number'],
						'total'           => $renewal['total'],
					)
				);
				Reign_Order_Writer::flag( 'stuck', $order_id );
			}
		}

		return self::fail( $renewal, $order_id, 'renewal_subscription_unsaved' );
	}

	/**
	 * Forget how long the renewal's order went without its subscription marker, once a delivery reads it back
	 * holding the marker and writes the renewal's mark: the time comes off the order, only that row saved, and
	 * the order leaves the stuck list, as rebuild() does once the lines are written. On an order that holds that
	 * time the stuck flag comes off whichever wait set it, and a wait for the lines that goes on flags the order
	 * again in the same delivery. An order without that time is left as it is, so a stuck flag that another
	 * wait set stays.
	 *
	 * @param WC_Order $order The renewal's order, read back holding the marker.
	 * @return void
	 */
	private static function forget_subscription_unsaved( WC_Order $order ): void {
		if ( '' === (string) $order->get_meta( Reign_Keys::META_RENEWAL_SUBSCRIPTION_UNSAVED_AT ) ) {
			return;
		}

		$order->delete_meta_data( Reign_Keys::META_RENEWAL_SUBSCRIPTION_UNSAVED_AT );
		$order->save_meta_data();
		Reign_Order_Writer::unflag( 'stuck', (int) $order->get_id() );
	}

	/**
	 * Whether the order is a renewal order this plugin wrote whose payment is not recorded on it yet.
	 * Reign charged the renewal, so Reign_Return offers neither Pay nor Cancel on it, as on an
	 * unfinished checkout order, until a delivery records the payment or holds the order.
	 *
	 * @param WC_Order $order The order.
	 * @return bool
	 */
	public static function is_unrecorded( WC_Order $order ): bool {
		return self::CREATED_VIA === $order->get_created_via()
			&& Reign_Keys::GATEWAY_ID === $order->get_payment_method()
			&& '' === (string) $order->get_meta( Reign_Keys::META_PAID_AT );
	}

	/**
	 * Whether the order found under a renewal's Reign order id needs nothing more: the payment is
	 * recorded on it, no renewal created it, or the merchant cancelled or trashed it.
	 *
	 * A cancelled or trashed order is the merchant's decision about an order whose payment no delivery
	 * had recorded yet. It is not paid, which would send the mails of a paid order for an order the
	 * merchant dropped, and it is not written a second time under its Reign order id.
	 *
	 * @param WC_Order $order The order.
	 * @return bool
	 */
	private static function settled( WC_Order $order ): bool {
		return '' !== (string) $order->get_meta( Reign_Keys::META_PAID_AT )
			|| self::CREATED_VIA !== $order->get_created_via()
			|| $order->has_status( array( 'cancelled', 'trash' ) );
	}

	/**
	 * Create the renewal's order, pending, with Reign's lines and totals.
	 *
	 * WooCommerce writes the order row and its meta first, fires woocommerce_new_order, and saves the
	 * items last (WC_Abstract_Order::save()), so a hook that stops the save leaves an order that its
	 * Reign order id finds without all its lines, and an Exception a hook throws is caught by the
	 * order's save(), which skips the items and returns. So the built marker goes on only after the
	 * save, and only when every item has an id; pay_when_written() pays no order without it.
	 *
	 * @param array         $renewal The parsed read.
	 * @param array         $read    The read, for its buyer fields.
	 * @param WC_Order|null $parent  The subscription's first order; null when the store holds none.
	 * @return WC_Order The order. WooCommerce may not have saved it (its save() catches an Exception and
	 *                  returns with no row), so record() reads it back by its id and its Reign order id, and
	 *                  puts its subscription marker back when the read-back lacks it. It carries the built
	 *                  marker when every line was saved.
	 */
	private static function create( array $renewal, array $read, ?WC_Order $parent ): WC_Order {
		$order = new WC_Order();
		$order->set_status( 'pending' );
		$order->set_created_via( self::CREATED_VIA );
		$order->set_currency( Reign_Money::CURRENCY );
		$order->set_customer_id( null === $parent ? 0 : (int) $parent->get_customer_id() );

		// The first order's buyer goes first, and the read's fields replace it where the read has them.
		self::copy_parent_buyer( $order, $parent, $read );
		Reign_Order_Writer::apply_buyer( $order, $read );

		$order->set_payment_method( Reign_Keys::GATEWAY_ID );
		$order->set_payment_method_title( Reign_Order_Writer::PAYMENT_TITLE );
		$order->set_transaction_id( $renewal['order_id'] );

		list( $parts, $adjustment ) = self::fill( $order, $renewal, $parent );

		$order->update_meta_data( Reign_Keys::META_ORDER_ID, $renewal['order_id'] );
		$order->update_meta_data( Reign_Keys::META_RENEWAL_SUBSCRIPTION_ID, $renewal['subscription_id'] );
		$order->update_meta_data( Reign_Keys::META_RENEWAL_PARENT_ORDER_ID, $renewal['parent_order_id'] );
		$order->update_meta_data( Reign_Keys::META_RENEWAL_NUMBER, $renewal['renewal_number'] );
		$order->save();

		if ( 0 !== $adjustment ) {
			self::note_adjustment( $order, $renewal, $parts, $adjustment );
		}

		self::mark_built( $order );

		return $order;
	}

	/**
	 * Put Reign's lines and totals on the order, from the read, without saving it: the product lines,
	 * the shipping, the tax, the fee line that makes up a difference to the total, and every total.
	 *
	 * Nothing here prices the order: each line, the shipping, the tax and every total is set from the
	 * read, and calculate_totals() never runs. The discount is spread over the product lines in
	 * proportion to their amounts, so WooCommerce's discount is the read's, and the cents the split
	 * leaves go to the lines with the largest remainders.
	 *
	 * @param WC_Order      $order   The order, holding no items.
	 * @param array         $renewal The parsed read.
	 * @param WC_Order|null $parent  The subscription's first order; null when the store holds none.
	 * @return array array( $parts, $adjustment ): what the lines, the shipping and the tax add up to,
	 *               and the amount of the fee line that makes up the difference to the read's total,
	 *               0 when there is none. Both are in minor units.
	 */
	private static function fill( WC_Order $order, array $renewal, ?WC_Order $parent ): array {
		$shares = self::discount_shares( $renewal['lines'], $renewal['discount'] );
		$lines  = 0;
		foreach ( $renewal['lines'] as $index => $line ) {
			$total = $line['line_total'] - $shares[ $index ];
			$order->add_item( self::product_line( $line, $total ) );
			$lines += $total;
		}

		$first_shipping = null === $parent ? array() : $parent->get_items( 'shipping' );
		if ( 0 !== $renewal['shipping'] || ! empty( $first_shipping ) ) {
			$order->add_item( self::shipping_line( $renewal['shipping'], reset( $first_shipping ) ) );
		}

		if ( 0 !== $renewal['tax'] ) {
			$order->add_item( self::tax_line( $renewal['tax'] ) );
		}

		$parts      = $lines + $renewal['shipping'] + $renewal['tax'];
		$adjustment = $renewal['total'] - $parts;
		if ( 0 !== $adjustment ) {
			$order->add_item( self::adjustment_line( $adjustment ) );
		}

		$order->set_discount_total( Reign_Money::from_minor( array_sum( $shares ) ) );
		$order->set_discount_tax( '0' );
		$order->set_shipping_total( Reign_Money::from_minor( $renewal['shipping'] ) );
		$order->set_shipping_tax( '0' );
		$order->set_cart_tax( Reign_Money::from_minor( $renewal['tax'] ) );
		$order->set_total( Reign_Money::from_minor( $renewal['total'] ) );

		return array( $parts, $adjustment );
	}

	/**
	 * Note on the order, and log, the fee line that makes up a difference between the read's parts and
	 * its total.
	 *
	 * @param WC_Order $order      The order, saved.
	 * @param array    $renewal    The parsed read.
	 * @param int      $parts      What the lines, the shipping and the tax add up to, in minor units.
	 * @param int      $adjustment The amount of the fee line, in minor units; not 0.
	 * @return void
	 */
	private static function note_adjustment( WC_Order $order, array $renewal, $parts, $adjustment ) {
		$order->add_order_note(
			sprintf(
				'Reign charged %1$s for this renewal, and its lines, shipping, tax and discount add up to %2$s, so the fee line %3$s of %4$s makes up the difference. The total is what Reign charged.',
				Reign_Money::from_minor( $renewal['total'] ),
				Reign_Money::from_minor( $parts ),
				self::ADJUSTMENT_NAME,
				Reign_Money::from_minor( $adjustment )
			)
		);

		Reign_Logger::warning(
			'woo_renewal_adjusted',
			array(
				'order_id'       => (int) $order->get_id(),
				'reign_order_id' => $renewal['order_id'],
				'charged'        => $renewal['total'],
				'parts'          => $parts,
				'adjustment'     => $adjustment,
			)
		);
	}

	/**
	 * Mark the order built, and save it, when every one of its items has an id, so every line the read
	 * gave it has been written. An item without an id was not saved, and the order is left unmarked.
	 *
	 * @param WC_Order $order The renewal's order, saved.
	 * @return void
	 */
	private static function mark_built( WC_Order $order ): void {
		foreach ( $order->get_items( array( 'line_item', 'shipping', 'tax', 'fee' ) ) as $item ) {
			if ( (int) $item->get_id() <= 0 ) {
				return;
			}
		}

		$order->update_meta_data( Reign_Keys::META_RENEWAL_BUILT, time() );
		$order->save();
	}

	/**
	 * Whether every line of the read was saved on the order: the built marker is on it.
	 *
	 * @param WC_Order $order The renewal's order.
	 * @return bool
	 */
	private static function built( WC_Order $order ): bool {
		return '' !== (string) $order->get_meta( Reign_Keys::META_RENEWAL_BUILT );
	}

	/**
	 * Write the lines of a pending renewal order again from the read, where a delivery stopped before
	 * WooCommerce had saved them all.
	 *
	 * The order is kept, with its notes and its number: its items are removed and written again from
	 * the read, which sets the totals it already has. The marker goes on once every item has an id. The
	 * note and the log are written only then, so a rewrite that stops again writes none, and a later
	 * delivery finds the marker and does nothing here. The first delivery to find the order without the
	 * marker writes the time on it before the lines, so a rewrite that throws still counts, and a rewrite
	 * that leaves it without the marker Reign_Order_Writer::PAY_RETRY_SECONDS after that time flags it
	 * stuck, with one note, until the marker goes on and removes the flag and the time.
	 *
	 * @param WC_Order      $order   The pending renewal order without the marker, read again under the lock.
	 * @param array         $renewal The parsed read.
	 * @param WC_Order|null $parent  The subscription's first order; null when the store holds none.
	 * @return WC_Order The order, with the marker when every line was saved.
	 */
	private static function rebuild( WC_Order $order, array $renewal, ?WC_Order $parent ): WC_Order {
		$since = self::unbuilt_since( $order );

		try {
			$order->remove_order_items();
			list( $parts, $adjustment ) = self::fill( $order, $renewal, $parent );
			$order->save();
			self::mark_built( $order );
		} finally {
			self::flag_when_stalled( $order, $renewal, $since );
		}

		if ( ! self::built( $order ) ) {
			return $order;
		}

		// The lines are written, so the order leaves the stuck list and forgets how long it waited.
		$order->delete_meta_data( Reign_Keys::META_RENEWAL_UNBUILT_AT );
		$order->save_meta_data();
		Reign_Order_Writer::unflag( 'stuck', (int) $order->get_id() );

		$order->add_order_note( 'WooCommerce had not saved all the lines of this renewal order when the delivery that wrote it stopped, so they were written again from Reign\'s read.' );
		if ( 0 !== $adjustment ) {
			self::note_adjustment( $order, $renewal, $parts, $adjustment );
		}

		Reign_Logger::warning(
			'woo_renewal_lines_rewritten',
			array(
				'order_id'        => (int) $order->get_id(),
				'reign_order_id'  => $renewal['order_id'],
				'subscription_id' => $renewal['subscription_id'],
				'renewal_number'  => $renewal['renewal_number'],
				'total'           => $renewal['total'],
			)
		);

		return $order;
	}

	/**
	 * When a delivery first found the pending renewal order without the built marker. The time is written
	 * on the order the first time only, and before its lines are written, so a rewrite that throws still counts.
	 *
	 * @param WC_Order $order The pending renewal order without the marker, read again under the lock.
	 * @return int A Unix timestamp.
	 */
	private static function unbuilt_since( WC_Order $order ): int {
		$since = (int) $order->get_meta( Reign_Keys::META_RENEWAL_UNBUILT_AT );
		if ( $since > 0 ) {
			return $since;
		}

		$since = time();
		$order->update_meta_data( Reign_Keys::META_RENEWAL_UNBUILT_AT, $since );
		$order->save_meta_data();

		return $since;
	}

	/**
	 * Flag a renewal order stuck, and note it, once a rewrite of its lines has left it without the built
	 * marker for Reign_Order_Writer::PAY_RETRY_SECONDS after a delivery first found it so, as the payment
	 * step does for an order it keeps failing to pay. Reign charged the renewal, and nothing else tells
	 * the merchant.
	 *
	 * The note is written once: the flag is written after it, and an order that is flagged already gets neither.
	 *
	 * @param WC_Order $order   The order after the rewrite, or after the rewrite that threw.
	 * @param array    $renewal The parsed read.
	 * @param int      $since   When a delivery first found the order without the marker.
	 * @return void
	 */
	private static function flag_when_stalled( WC_Order $order, array $renewal, int $since ): void {
		$order_id = (int) $order->get_id();
		if ( self::built( $order ) || time() - $since < Reign_Order_Writer::PAY_RETRY_SECONDS || array_key_exists( $order_id, Reign_Order_Writer::flagged( 'stuck' ) ) ) {
			return;
		}

		$order->add_order_note(
			sprintf(
				'Reign charged %1$s for this renewal (Reign order %2$s), but WooCommerce could not write its lines for more than two hours, so the order is still pending and unpaid. Reign sends this renewal again for about three days after the charge: fix the hook that stops the lines before then and leave the order pending, and the next send writes them and pays the order. After that, cancel this order and refund the shopper in Reign.',
				Reign_Money::from_minor( $renewal['total'] ),
				$renewal['order_id']
			)
		);

		Reign_Logger::error(
			'woo_renewal_lines_stalled',
			array(
				'order_id'        => $order_id,
				'reign_order_id'  => $renewal['order_id'],
				'subscription_id' => $renewal['subscription_id'],
				'renewal_number'  => $renewal['renewal_number'],
				'total'           => $renewal['total'],
			)
		);
		Reign_Order_Writer::flag( 'stuck', $order_id );
	}

	/**
	 * Note on the renewal's order and on the subscription's first order where the other one is.
	 *
	 * @param WC_Order      $order   The renewal's order, saved.
	 * @param WC_Order|null $parent  The subscription's first order; null when the store holds none.
	 * @param array         $renewal The parsed read.
	 * @return void
	 */
	private static function link( WC_Order $order, ?WC_Order $parent, array $renewal ) {
		$order->add_order_note(
			null === $parent
				? sprintf(
					'Renewal %1$d of Reign subscription %2$s, paid in Reign order %3$s. The subscription\'s first order, Reign order %4$s, is not in this store.',
					$renewal['renewal_number'],
					$renewal['subscription_id'],
					$renewal['order_id'],
					$renewal['parent_order_id']
				)
				: sprintf(
					'Renewal %1$d of Reign subscription %2$s, paid in Reign order %3$s. The subscription started with order %4$s.',
					$renewal['renewal_number'],
					$renewal['subscription_id'],
					$renewal['order_id'],
					self::order_link( $parent )
				)
		);

		if ( null === $parent ) {
			return;
		}

		$parent->add_meta_data( Reign_Keys::META_RENEWAL, $renewal['order_id'], false );
		$parent->save_meta_data();
		$parent->add_order_note(
			sprintf(
				'Reign charged %1$s for renewal %2$d of subscription %3$s (Reign order %4$s), recorded as order %5$s.',
				Reign_Money::from_minor( $renewal['total'] ),
				$renewal['renewal_number'],
				$renewal['subscription_id'],
				$renewal['order_id'],
				self::order_link( $order )
			)
		);
	}

	/**
	 * Pay the renewal's order, unless its lines are not all saved.
	 *
	 * An order without the built marker is not paid. When it is pending the delivery fails, so Reign sends
	 * it again, and the next delivery writes the lines before it pays. When it is in any other status, the
	 * merchant or another plugin moved it off Pending payment before its lines were written again, and they
	 * are not written again there: WooCommerce reduces the stock when an order moves to on-hold, processing
	 * or completed, and removing and adding the items would leave that reduction wrong. Such an order is
	 * flagged stuck for the merchant, with one note, and the delivery fails; once the merchant sets it back
	 * to Pending payment, which gives the stock back, the next delivery writes the lines and pays it. An
	 * order that holds all its lines is paid.
	 *
	 * @param WC_Order $order   The renewal's order.
	 * @param array    $renewal The parsed read.
	 * @return string|WP_Error created, on_hold, or the WP_Error of a failed write or payment step, or of an
	 *                         order whose lines are not all saved.
	 */
	private static function pay_when_written( WC_Order $order, array $renewal ) {
		if ( ! self::built( $order ) ) {
			return $order->has_status( 'pending' )
				? self::fail( $renewal, (int) $order->get_id(), 'renewal_lines_unsaved' )
				: self::flag_unbuilt( $order, $renewal );
		}

		return self::pay( $order, $renewal );
	}

	/**
	 * Flag a renewal order stuck, and note it, once, when it has left Pending payment without all its lines
	 * saved, and answer that the delivery failed. No payment is recorded on it.
	 *
	 * The note is written once, as flag_when_stalled() writes its own: the flag is written after it, and an
	 * order that is flagged already gets neither the note nor the error line that goes with the flag; fail()
	 * still logs every delivery that fails. Reign sends the renewal again, so
	 * once the merchant sets the order back to Pending payment the next delivery writes its lines, which
	 * removes the flag, and pays it.
	 *
	 * @param WC_Order $order   The renewal's order, not pending and without the built marker.
	 * @param array    $renewal The parsed read.
	 * @return WP_Error
	 */
	private static function flag_unbuilt( WC_Order $order, array $renewal ): WP_Error {
		$order_id = (int) $order->get_id();

		if ( ! array_key_exists( $order_id, Reign_Order_Writer::flagged( 'stuck' ) ) ) {
			$order->add_order_note(
				sprintf(
					'Reign charged %1$s for this renewal (Reign order %2$s). WooCommerce had not saved all the lines of this order, and the order left Pending payment before they were written again, so Reign\'s payment is not recorded on it. Set it back to Pending payment, and the next send writes the lines and pays the order; Reign sends this renewal again for about three days after the charge. After that, cancel this order and refund the shopper in Reign.',
					Reign_Money::from_minor( $renewal['total'] ),
					$renewal['order_id']
				)
			);

			Reign_Logger::error(
				'woo_renewal_lines_unsaved_not_pending',
				array(
					'order_id'        => $order_id,
					'reign_order_id'  => $renewal['order_id'],
					'subscription_id' => $renewal['subscription_id'],
					'renewal_number'  => $renewal['renewal_number'],
					'total'           => $renewal['total'],
					'status'          => $order->get_status(),
				)
			);
			Reign_Order_Writer::flag( 'stuck', $order_id );
		}

		return self::fail( $renewal, $order_id, 'renewal_lines_unsaved_not_pending' );
	}

	/**
	 * Mark the renewal's order paid through WooCommerce, then record the payment on it.
	 *
	 * As for the first order, payment_complete() with the Reign order id reduces the stock, sends the
	 * mails of a paid order and counts the sale. When it answers false, the order stays as it is and
	 * the delivery fails, so Reign sends it again and the next delivery pays this order. The first
	 * such failure is remembered on the order, and one Reign_Order_Writer::PAY_RETRY_SECONDS or more
	 * after it ends the retries as on the checkout path: the payment is recorded and the order is kept
	 * on hold for the merchant. When it answers true, the payment is recorded whatever status it left;
	 * a status in which the shopper could pay again goes on hold, with a note.
	 *
	 * @param WC_Order $order   The renewal's order.
	 * @param array    $renewal The parsed read.
	 * @return string|WP_Error created, on_hold, or the WP_Error of a failed payment step.
	 */
	private static function pay( WC_Order $order, array $renewal ) {
		$order_id = (int) $order->get_id();

		// payment_complete() catches an Exception a hook throws and answers false
		// (WC_Order::payment_complete(), includes/class-wc-order.php:190). An Error is not caught
		// there, so it is caught here and read the same way.
		$thrown = '';
		try {
			$completed = (bool) $order->payment_complete( $renewal['order_id'] );
		} catch ( Throwable $e ) {
			$completed = false;
			$thrown    = get_class( $e );
		}

		$order = Reign_Order_Lookup::fresh( $order_id );
		if ( null === $order ) {
			return self::fail( $renewal, $order_id, 'order_missing' );
		}

		if ( ! $completed && ! $order->is_paid() ) {
			if ( Reign_Order_Writer::payment_step_stalled( $order ) ) {
				return self::hold_for_payment_step( $order, $renewal );
			}

			return self::fail( $renewal, $order_id, '' === $thrown ? 'payment_complete_failed' : $thrown );
		}

		$note = null;
		if ( ! $order->is_paid() ) {
			$note = sprintf(
				'Reign charged %1$s for this renewal (Reign order %2$s), but the payment step of WooCommerce left this order with the status %3$s instead of a paid one. The payment is recorded. Check the order before shipping.',
				Reign_Money::from_minor( $renewal['total'] ),
				$renewal['order_id'],
				wc_get_order_status_name( $order->get_status() )
			);

			if ( '' === (string) $order->get_transaction_id() ) {
				$order->set_transaction_id( $renewal['order_id'] );
			}
		}

		$order->update_meta_data( Reign_Keys::META_PAID_AT, time() );

		$hold = null !== $note && Reign_Order_Writer::asks_for_payment( $order );
		if ( $hold ) {
			// The payment is recorded in the same save as the change of status.
			$order->update_status( 'on-hold', $note . ' The order was put on hold.' );
		} else {
			$order->save();

			if ( null !== $note ) {
				$order->add_order_note( $note );
			}
		}

		Reign_Logger::info(
			'woo_renewal_order_written',
			array(
				'order_id'        => $order_id,
				'reign_order_id'  => $renewal['order_id'],
				'subscription_id' => $renewal['subscription_id'],
				'renewal_number'  => $renewal['renewal_number'],
				'total'           => $renewal['total'],
				'status'          => $order->get_status(),
			)
		);

		return $hold ? 'on_hold' : 'created';
	}

	/**
	 * Record Reign's payment on a renewal's order whose payment step of WooCommerce has kept failing
	 * for Reign_Order_Writer::PAY_RETRY_SECONDS, and keep the order on hold for the merchant.
	 *
	 * The checkout path's rule for an order it paid (Reign_Order_Writer::settle_on_hold()): the paid
	 * marker goes on, so later deliveries answer already_recorded and nothing runs the payment step
	 * again, and the order is flagged stuck. It never got through payment_complete(), so it is not
	 * marked paid and took no mail for a paid order; the merchant settles it by hand.
	 *
	 * @param WC_Order $order   The renewal's order, read again after the failed step; not paid.
	 * @param array    $renewal The parsed read.
	 * @return string on_hold.
	 */
	private static function hold_for_payment_step( WC_Order $order, array $renewal ): string {
		$order_id = (int) $order->get_id();

		// create() gave the order the Reign order id as its transaction id, so only the paid marker goes on.
		$order->update_meta_data( Reign_Keys::META_PAID_AT, time() );

		// The payment is recorded in the same save as the change of status.
		Reign_Order_Writer::put_on_hold(
			$order,
			sprintf(
				'Reign charged %1$s for this renewal (Reign order %2$s), but a payment hook stopped the payment step of WooCommerce for more than two hours, so the order was kept on hold. Fix the hook and set the order to Processing, or refund the shopper in Reign.',
				Reign_Money::from_minor( $renewal['total'] ),
				$renewal['order_id']
			)
		);

		Reign_Logger::error(
			'woo_renewal_payment_step_stalled',
			array(
				'order_id'        => $order_id,
				'reign_order_id'  => $renewal['order_id'],
				'subscription_id' => $renewal['subscription_id'],
				'renewal_number'  => $renewal['renewal_number'],
				'total'           => $renewal['total'],
			)
		);
		Reign_Order_Writer::flag( 'stuck', $order_id );

		return 'on_hold';
	}

	/**
	 * Copy the first order's buyer onto the renewal's order: the customer's names, email and phone,
	 * and each address the read does not carry.
	 *
	 * An address goes whole or not at all, so a read's new address never keeps a line of the old one.
	 *
	 * @param WC_Order      $order  The renewal's order.
	 * @param WC_Order|null $parent The subscription's first order; null when the store holds none.
	 * @param array         $read   The read.
	 * @return void
	 */
	private static function copy_parent_buyer( WC_Order $order, ?WC_Order $parent, array $read ) {
		if ( null === $parent ) {
			return;
		}

		foreach ( array( 'billing', 'shipping' ) as $type ) {
			$fields = 'billing' === $type ? array( 'first_name', 'last_name', 'email', 'phone' ) : array( 'first_name', 'last_name' );

			$address = isset( $read[ $type . 'Address' ] ) && is_array( $read[ $type . 'Address' ] ) ? $read[ $type . 'Address' ] : array();
			if ( empty( $address ) ) {
				$fields = array_merge( $fields, self::ADDRESS_FIELDS, 'shipping' === $type ? array( 'phone' ) : array() );
			}

			foreach ( $fields as $field ) {
				$getter = 'get_' . $type . '_' . $field;
				$setter = 'set_' . $type . '_' . $field;
				if ( ! is_callable( array( $parent, $getter ) ) || ! is_callable( array( $order, $setter ) ) ) {
					continue;
				}

				$value = (string) $parent->$getter();

				// set_billing_email() throws on an address it refuses (includes/class-wc-order.php:1382).
				if ( '' === $value || ( 'email' === $field && ! is_email( $value ) ) ) {
					continue;
				}

				$order->$setter( $value );
			}
		}
	}

	/**
	 * A product line of the renewal: linked to the store's product and variation when they are still
	 * there, a plain line with the read's name when they are not. Its amounts are the read's.
	 *
	 * @param array $line  The parsed line.
	 * @param int   $total The line's amount after its share of the discount, in minor units.
	 * @return WC_Order_Item_Product
	 */
	private static function product_line( array $line, $total ): WC_Order_Item_Product {
		$item    = new WC_Order_Item_Product();
		$product = self::product_of( $line );
		if ( null !== $product ) {
			$item->set_product( $product );
		}

		$name = $line['name'];
		if ( '' === $name ) {
			$name = null !== $product ? $product->get_name() : ( '' !== $line['sku'] ? $line['sku'] : self::UNNAMED_LINE );
		}

		$item->set_name( $name );
		$item->set_quantity( $line['quantity'] );
		$item->set_subtotal( Reign_Money::from_minor( $line['line_total'] ) );
		$item->set_total( Reign_Money::from_minor( $total ) );
		$item->set_subtotal_tax( '0' );
		$item->set_total_tax( '0' );

		return $item;
	}

	/**
	 * The store's product a line names, when it is still there.
	 *
	 * A line that names a variation resolves only to that variation of that product. A product in
	 * the trash counts as gone, and so does one whose post is gone while a cache still answers it
	 * (WC_Product::exists() reads the status a missing post leaves false).
	 *
	 * @param array $line The parsed line.
	 * @return WC_Product|null
	 */
	private static function product_of( array $line ): ?WC_Product {
		if ( $line['product_id'] <= 0 ) {
			return null;
		}

		$product = wc_get_product( $line['product_id'] );
		if ( ! self::present( $product ) ) {
			return null;
		}

		if ( $line['variation_id'] <= 0 ) {
			return $product;
		}

		$variation = wc_get_product( $line['variation_id'] );
		if ( ! $variation instanceof WC_Product_Variation || ! self::present( $variation ) || (int) $variation->get_parent_id() !== $line['product_id'] ) {
			return null;
		}

		return $variation;
	}

	/**
	 * Whether a product wc_get_product() answered is in the store: its post exists and is not in the trash.
	 *
	 * @param mixed $product What wc_get_product() answered.
	 * @return bool
	 */
	private static function present( $product ): bool {
		return $product instanceof WC_Product && $product->exists() && 'trash' !== $product->get_status();
	}

	/**
	 * The shipping line of the renewal, titled as the first order's.
	 *
	 * @param int                          $shipping The read's shipping, in minor units.
	 * @param WC_Order_Item_Shipping|false $first    The first order's shipping line, or false.
	 * @return WC_Order_Item_Shipping
	 */
	private static function shipping_line( $shipping, $first ): WC_Order_Item_Shipping {
		$item = new WC_Order_Item_Shipping();
		if ( $first instanceof WC_Order_Item_Shipping ) {
			$item->set_method_title( $first->get_method_title() );
			$item->set_method_id( $first->get_method_id() );
			$item->set_instance_id( (string) $first->get_instance_id() );
		} else {
			$item->set_method_title( self::SHIPPING_TITLE );
		}

		$item->set_total( Reign_Money::from_minor( $shipping ) );

		return $item;
	}

	/**
	 * The tax line of the renewal: the read's tax, on no rate of the store, since Reign charged it.
	 *
	 * @param int $tax The read's tax, in minor units.
	 * @return WC_Order_Item_Tax
	 */
	private static function tax_line( $tax ): WC_Order_Item_Tax {
		$item = new WC_Order_Item_Tax();
		$item->set_rate_id( 0 );
		$item->set_rate_code( strtoupper( self::TAX_LABEL ) );
		$item->set_label( self::TAX_LABEL );
		$item->set_compound( false );
		$item->set_tax_total( Reign_Money::from_minor( $tax ) );
		$item->set_shipping_tax_total( '0' );

		return $item;
	}

	/**
	 * The fee line that makes up a difference between the read's parts and its total.
	 *
	 * @param int $adjustment The difference, in minor units; negative when the parts are more.
	 * @return WC_Order_Item_Fee
	 */
	private static function adjustment_line( $adjustment ): WC_Order_Item_Fee {
		$item = new WC_Order_Item_Fee();
		$item->set_name( self::ADJUSTMENT_NAME );
		$item->set_tax_status( 'none' );
		$item->set_amount( Reign_Money::from_minor( $adjustment ) );
		$item->set_total( Reign_Money::from_minor( $adjustment ) );
		$item->set_total_tax( '0' );

		return $item;
	}

	/**
	 * Each product line's share of the discount, in minor units.
	 *
	 * The shares follow the lines' amounts and add up to the discount, rounded down first; the cents
	 * that leaves go one each to the lines with the largest remainders, the earlier line first on a
	 * tie. No share is more than its line's amount, so a discount over all the lines leaves the rest
	 * to the Adjustment.
	 *
	 * @param array $lines    The parsed lines, a list.
	 * @param int   $discount The read's discount, in minor units.
	 * @return int[] One share per line, in the lines' order.
	 */
	private static function discount_shares( array $lines, $discount ): array {
		$shares = array();
		$sum    = 0;
		foreach ( $lines as $index => $line ) {
			$shares[ $index ] = 0;
			$sum             += $line['line_total'];
		}

		if ( $discount <= 0 || $sum <= 0 ) {
			return $shares;
		}

		if ( $discount >= $sum ) {
			foreach ( $lines as $index => $line ) {
				$shares[ $index ] = $line['line_total'];
			}

			return $shares;
		}

		$given      = 0;
		$remainders = array();
		foreach ( $lines as $index => $line ) {
			$weighted         = $discount * $line['line_total'];
			$shares[ $index ] = intdiv( $weighted, $sum );
			$given           += $shares[ $index ];
			$remainders[]     = array( $index, $weighted % $sum );
		}

		// usort() is not stable before PHP 8, so a tie keeps the lines' order through the index.
		usort(
			$remainders,
			function ( $a, $b ) {
				return ( $b[1] <=> $a[1] ) ?: ( $a[0] <=> $b[0] );
			}
		);

		for ( $i = 0; $i < $discount - $given; $i++ ) {
			++$shares[ $remainders[ $i ][0] ];
		}

		return $shares;
	}

	/**
	 * The renewal read, checked and reduced to what the plugin writes.
	 *
	 * The read must be the renewal asked for, with its subscription, its first order, its number and
	 * whether it asks for a store order. One that asks for a store order must also carry its total and
	 * at least one product line, each with a whole quantity and a line total; a discount, shipping or
	 * tax it names must be money too. Money is USD in minor units, as Reign_Money reads it.
	 *
	 * @param array  $read           The read.
	 * @param string $reign_order_id The Reign order id that was read.
	 * @return array|WP_Error The renewal, or the WP_Error of a read the plugin cannot write.
	 */
	private static function parse( array $read, $reign_order_id ) {
		$subscription_id = isset( $read['subscriptionId'] ) ? $read['subscriptionId'] : null;
		$parent_order_id = isset( $read['parentOrderId'] ) ? $read['parentOrderId'] : null;
		$number          = isset( $read['renewalNumber'] ) ? $read['renewalNumber'] : null;
		$needs           = isset( $read['needsStoreOrder'] ) ? $read['needsStoreOrder'] : null;

		if ( ! isset( $read['orderId'] ) || $reign_order_id !== $read['orderId'] ) {
			return self::malformed( $reign_order_id, 'orderId' );
		}
		if ( ! is_string( $subscription_id ) || 1 !== preg_match( self::SUBSCRIPTION_PATTERN, $subscription_id ) ) {
			return self::malformed( $reign_order_id, 'subscriptionId' );
		}
		if ( ! is_string( $parent_order_id ) || 1 !== preg_match( self::ORDER_PATTERN, $parent_order_id ) ) {
			return self::malformed( $reign_order_id, 'parentOrderId' );
		}
		if ( ! is_int( $number ) || $number < 1 ) {
			return self::malformed( $reign_order_id, 'renewalNumber' );
		}
		if ( ! is_bool( $needs ) ) {
			return self::malformed( $reign_order_id, 'needsStoreOrder' );
		}
		if ( isset( $read['currency'] ) && Reign_Money::CURRENCY !== $read['currency'] ) {
			return self::malformed( $reign_order_id, 'currency' );
		}

		$amounts = isset( $read['amounts'] ) && is_array( $read['amounts'] ) ? $read['amounts'] : array();
		$total   = array_key_exists( 'total', $amounts ) ? Reign_Money::amount_of( $amounts['total'] ) : null;

		$renewal = array(
			'order_id'          => $reign_order_id,
			'subscription_id'   => $subscription_id,
			'parent_order_id'   => $parent_order_id,
			'renewal_number'    => $number,
			'needs_store_order' => $needs,
			'total'             => $total,
		);

		// A note on the first order needs nothing more, and names the total only when it reads.
		if ( ! $needs ) {
			return $renewal;
		}

		if ( null === $total || $total < 0 ) {
			return self::malformed( $reign_order_id, 'amounts.total' );
		}

		foreach ( array( 'discount', 'shipping', 'tax' ) as $part ) {
			$value = array_key_exists( $part, $amounts ) && null !== $amounts[ $part ] ? Reign_Money::amount_of( $amounts[ $part ] ) : 0;
			if ( null === $value || $value < 0 ) {
				return self::malformed( $reign_order_id, 'amounts.' . $part );
			}

			$renewal[ $part ] = $value;
		}

		$items = isset( $read['lineItems'] ) && is_array( $read['lineItems'] ) ? array_values( $read['lineItems'] ) : array();
		if ( empty( $items ) ) {
			return self::malformed( $reign_order_id, 'lineItems' );
		}

		$renewal['lines'] = array();
		foreach ( $items as $item ) {
			$line = self::parse_line( $item );
			if ( null === $line ) {
				return self::malformed( $reign_order_id, 'lineItems' );
			}

			$renewal['lines'][] = $line;
		}

		return $renewal;
	}

	/**
	 * One product line of the read, checked.
	 *
	 * @param mixed $item The read's line.
	 * @return array|null Null for a line without a whole quantity of at least 1 or a USD line total.
	 */
	private static function parse_line( $item ): ?array {
		if ( ! is_array( $item ) ) {
			return null;
		}

		$quantity   = isset( $item['quantity'] ) ? $item['quantity'] : null;
		$line_total = isset( $item['lineTotal'] ) ? Reign_Money::amount_of( $item['lineTotal'] ) : null;
		if ( ! is_int( $quantity ) || $quantity < 1 || null === $line_total || $line_total < 0 ) {
			return null;
		}

		return array(
			'name'         => isset( $item['name'] ) && is_string( $item['name'] ) ? wc_clean( $item['name'] ) : '',
			'sku'          => isset( $item['sku'] ) && is_string( $item['sku'] ) ? wc_clean( $item['sku'] ) : '',
			'quantity'     => $quantity,
			'line_total'   => $line_total,
			'product_id'   => self::platform_id( isset( $item['platformProductId'] ) ? $item['platformProductId'] : null ),
			'variation_id' => self::platform_id( isset( $item['platformVariationId'] ) ? $item['platformVariationId'] : null ),
		);
	}

	/**
	 * A WooCommerce product id the read names: a positive int, or a string of digits.
	 *
	 * @param mixed $value The read's platformProductId or platformVariationId.
	 * @return int The id; 0 for null or anything else.
	 */
	private static function platform_id( $value ): int {
		if ( is_int( $value ) ) {
			return max( 0, $value );
		}

		return is_string( $value ) && 1 === preg_match( '/\A[1-9][0-9]{0,18}\z/', $value ) ? (int) $value : 0;
	}

	/**
	 * A link to an order's screen, for a note.
	 *
	 * @param WC_Order $order The order.
	 * @return string
	 */
	private static function order_link( WC_Order $order ): string {
		return sprintf( '<a href="%1$s">#%2$s</a>', esc_url( $order->get_edit_order_url() ), esc_html( $order->get_order_number() ) );
	}

	/**
	 * Log a read the plugin cannot write and answer it. Reign sends the event again, so a read that
	 * is fixed on Reign's side is written then.
	 *
	 * @param string $reign_order_id The Reign order id that was read.
	 * @param string $field          The field that failed the check.
	 * @return WP_Error
	 */
	private static function malformed( $reign_order_id, $field ): WP_Error {
		Reign_Logger::error(
			'woo_renewal_malformed',
			array(
				'reign_order_id' => $reign_order_id,
				'field'          => $field,
			)
		);

		return new WP_Error( 'reign_renewal_malformed', 'Reign returned a renewal order the plugin cannot write.' );
	}

	/**
	 * Log a failed write and answer it.
	 *
	 * @param array  $renewal  The parsed read.
	 * @param int    $order_id The renewal's order id; 0 when none was saved.
	 * @param string $error    What failed: a class name or a short reason, never a message.
	 * @return WP_Error
	 */
	private static function fail( array $renewal, $order_id, $error ): WP_Error {
		Reign_Logger::error(
			'woo_renewal_write_failed',
			array(
				'order_id'       => (int) $order_id,
				'reign_order_id' => $renewal['order_id'],
				'error'          => $error,
			)
		);

		return new WP_Error( 'reign_renewal_write_failed', 'The renewal order could not be written.' );
	}

	/**
	 * Log a renewal order that WooCommerce did not save, which did not read back by its id, or without its
	 * Reign order id, after the create, and answer it. Nothing was linked or paid, so Reign sends the event
	 * again and the next delivery writes the order. An order saved without the id stays pending and unpaid.
	 *
	 * @param array $renewal The parsed read.
	 * @return WP_Error
	 */
	private static function unsaved( array $renewal ): WP_Error {
		Reign_Logger::error(
			'woo_renewal_write_failed',
			array(
				'order_id'       => 0,
				'reign_order_id' => $renewal['order_id'],
				'error'          => 'renewal_order_unsaved',
			)
		);

		return new WP_Error( 'reign_renewal_order_unsaved', 'WooCommerce did not save the renewal order.' );
	}
}
