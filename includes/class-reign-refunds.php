<?php
/**
 * Records the refunds Reign made on a paid checkout session as WooCommerce refunds, once each, and
 * the refunds it made on a paid renewal on the order Reign_Renewals wrote for it, from the renewal
 * read, the same way.
 *
 * Reign holds the money, so a refund here is bookkeeping: the order shows what Reign gave back and
 * no gateway is asked to move anything. Each refund is keyed by its Reign refund id, which is saved
 * with the WooCommerce refund in the same save, so a refund never exists without its key and a
 * second delivery finds the first.
 *
 * One lock per order lets one request record at a time, because wc_create_refund() has no
 * idempotency of its own. Under that lock the refunds already recorded are read past every cache
 * this request holds, so a refund another request recorded since is never recorded a second time.
 *
 * WooCommerce refuses a refund above what the order has left (wc_create_refund(),
 * includes/wc-order-functions.php:584), so such a refund gets one order note and is left to the
 * merchant.
 *
 * Logs carry ids, amounts and outcomes, never a body, a header or a buyer field.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Reign_Refunds {

	/** A Reign refund id. */
	const REFUND_ID_PATTERN = '/\Atxn_[a-z2-7]{26}\z/';

	/**
	 * Save the Reign refund id with the refund WooCommerce is about to create.
	 *
	 * Hooked to woocommerce_create_refund, which wc_create_refund() fires before it saves the refund
	 * (includes/wc-order-functions.php:674). That function keeps the argument keys it does not know
	 * (wp_parse_args(), :571), so the id travels in the arguments and is saved with the refund
	 * itself. A crash can never leave a refund without its id.
	 *
	 * @param mixed $refund The refund about to be saved.
	 * @param mixed $args   The arguments passed to wc_create_refund().
	 * @return void
	 */
	public static function stamp_refund( $refund, $args ) {
		if ( ! $refund instanceof WC_Order_Refund || ! is_array( $args ) ) {
			return;
		}

		if ( isset( $args['reign_refund_id'] ) && is_string( $args['reign_refund_id'] ) && '' !== $args['reign_refund_id'] ) {
			$refund->update_meta_data( Reign_Keys::META_REFUND_ID, $args['reign_refund_id'] );
		}
	}

	/**
	 * The Reign refund ids the order already holds.
	 *
	 * @param WC_Order $order The order.
	 * @return array Reign refund id => true, for each refund of the order that carries one.
	 */
	public static function recorded_ids( WC_Order $order ): array {
		$ids = array();

		foreach ( $order->get_refunds() as $refund ) {
			$id = $refund instanceof WC_Order_Refund ? (string) $refund->get_meta( Reign_Keys::META_REFUND_ID ) : '';
			if ( '' !== $id ) {
				$ids[ $id ] = true;
			}
		}

		return $ids;
	}

	/**
	 * Record each refund Reign lists for the order that the order does not hold yet: the refunds of its
	 * paid session, or of its renewal for a renewal order.
	 *
	 * Refunds recorded before an error stay, and the next call carries on after them.
	 *
	 * @param WC_Order $order The order. Only its id is used: the order is loaded again under the lock.
	 * @return int|WP_Error The number of refunds recorded; 0 as well for an order the merchant cancelled
	 *                      or trashed before any payment was recorded on it, which has nothing to
	 *                      mirror and is not an error to send again. A WP_Error when another request
	 *                      holds the refunds lock of the order (reign_refunds_locked), the order is
	 *                      gone (reign_order_missing), Reign did not pay it (reign_not_paid_here), the
	 *                      read failed (the read's own error) or carries no refunds list
	 *                      (reign_session_malformed, reign_renewal_malformed), or WooCommerce refused
	 *                      a refund.
	 */
	public static function mirror( WC_Order $order ) {
		$order_id = (int) $order->get_id();
		$name     = 'refunds_' . $order_id;

		$token = Reign_Lock::acquire( $name );
		if ( false === $token ) {
			return new WP_Error( 'reign_refunds_locked', 'Another request is recording refunds for this order.' );
		}

		try {
			return self::record( $order_id );
		} finally {
			Reign_Lock::release( $name, $token );
		}
	}

	/**
	 * The work of mirror(), run under the order's refunds lock.
	 *
	 * @param int $order_id The order id.
	 * @return int|WP_Error The number of refunds recorded, or why none could be.
	 */
	private static function record( $order_id ) {
		// The caller's copy and this request's caches can predate a refund another request recorded,
		// so nothing is read before they are dropped.
		self::forget_refund_caches();

		$order = Reign_Order_Lookup::fresh( $order_id );
		if ( null === $order ) {
			return self::missing();
		}

		// Reign_Renewals leaves a renewal order the merchant cancelled or trashed before its payment was
		// recorded as it is, so while it stays cancelled or trashed no payment is recorded on it and no refund
		// can be mirrored onto it. reign_not_paid_here would make Reign send the same event again for days.
		if ( self::dropped_before_payment( $order ) ) {
			return 0;
		}

		$read = self::refunds_read( $order );
		if ( is_wp_error( $read ) ) {
			return $read;
		}

		if ( false === has_action( 'woocommerce_create_refund', array( __CLASS__, 'stamp_refund' ) ) ) {
			add_action( 'woocommerce_create_refund', array( __CLASS__, 'stamp_refund' ), 10, 2 );
		}

		// Reign can take seconds to answer, and the merchant can refund by hand meanwhile, so the order
		// is loaded again before its refunds are read. Nothing has read them since the caches above
		// were dropped, so they come from the database.
		$order = Reign_Order_Lookup::fresh( $order_id );
		if ( null === $order ) {
			return self::missing();
		}

		$known = self::recorded_ids( $order );
		$count = 0;

		foreach ( array_values( $read['refunds'] ) as $index => $entry ) {
			$refund = self::readable( $entry );
			if ( null === $refund ) {
				Reign_Logger::warning(
					'reign_refund_skipped',
					array(
						'order_id' => $order_id,
						'index'    => $index,
					)
				);

				continue;
			}

			$id     = $refund['id'];
			$amount = $refund['amount'];
			if ( isset( $known[ $id ] ) ) {
				continue;
			}

			$left = self::minor( $order->get_remaining_refund_amount() );
			if ( $amount > $left ) {
				self::note_over_remaining( $order, $id, $amount, $left );

				continue;
			}

			// refund_payment false asks no gateway to move money, and restock_items false leaves the
			// stock alone, because a Reign refund names an amount and no items
			// (includes/wc-order-functions.php:677 and :689).
			$created = wc_create_refund(
				array(
					'order_id'        => $order_id,
					'amount'          => Reign_Money::from_minor( $amount ),
					'reason'          => sprintf( 'Refunded in Reign (%s).', $id ),
					'refund_payment'  => false,
					'restock_items'   => false,
					'reign_refund_id' => $id,
				)
			);
			if ( is_wp_error( $created ) ) {
				Reign_Logger::error(
					'reign_refund_failed',
					array(
						'order_id'  => $order_id,
						'refund_id' => $id,
						'code'      => $created->get_error_code(),
					)
				);

				return $created;
			}

			Reign_Logger::info(
				'woo_refund_recorded',
				array(
					'order_id'  => $order_id,
					'refund_id' => $id,
					'amount'    => $amount,
				)
			);

			$known[ $id ] = true;
			++$count;

			// The refund changed the order's totals and may have changed its status, and the next
			// refund has to fit into what is left.
			$order = Reign_Order_Lookup::fresh( $order_id );
			if ( null === $order ) {
				return self::missing();
			}
		}

		$reign = isset( $read['amountRefunded'] ) ? Reign_Money::amount_of( $read['amountRefunded'] ) : null;
		if ( null !== $reign ) {
			$recorded = self::minor( $order->get_total_refunded() );
			if ( $reign !== $recorded ) {
				Reign_Logger::warning(
					'reign_refund_totals_differ',
					array(
						'order_id'    => $order_id,
						'reign'       => $reign,
						'woocommerce' => $recorded,
					)
				);
			}
		}

		return $count;
	}

	/**
	 * The read that lists the order's refunds: its paid session's for an order a checkout paid, its
	 * renewal's for a renewal order Reign_Renewals wrote and paid. Both lists have the same shape.
	 *
	 * @param WC_Order $order The order, as loaded under the lock.
	 * @return array|WP_Error The read, with a refunds list. A WP_Error when Reign did not pay the order
	 *                        here (reign_not_paid_here; record() answers 0 first for an order cancelled
	 *                        or trashed before its payment was recorded), the read failed (the read's
	 *                        own error) or it carries no refunds list (reign_session_malformed,
	 *                        reign_renewal_malformed).
	 */
	private static function refunds_read( WC_Order $order ) {
		$session_id = (string) $order->get_meta( Reign_Keys::META_PAID_SESSION_ID );
		if ( '' !== $session_id ) {
			$session = Reign_Plugin::read_session( $session_id );
			if ( is_wp_error( $session ) ) {
				return $session;
			}

			// A read carries Money objects and no currency of its own. The currency of each refund is
			// enforced where its Money is read.
			if ( ! isset( $session['refunds'] ) || ! is_array( $session['refunds'] ) ) {
				return new WP_Error( 'reign_session_malformed', 'Reign returned a session without a refunds list.' );
			}

			return $session;
		}

		// A renewal order holds no session. Its refunds are listed by the renewal read, the read
		// Reign_Renewals wrote the order from.
		$renewal_id = self::paid_renewal( $order );
		if ( '' === $renewal_id ) {
			return new WP_Error( 'reign_not_paid_here', 'Reign did not pay this order.' );
		}

		$renewal = Reign_Renewals::read( $renewal_id );
		if ( is_wp_error( $renewal ) ) {
			return $renewal;
		}

		if ( ! isset( $renewal['refunds'] ) || ! is_array( $renewal['refunds'] ) ) {
			return new WP_Error( 'reign_renewal_malformed', 'Reign returned a renewal order without a refunds list.' );
		}

		return $renewal;
	}

	/**
	 * Whether the order is one the merchant cancelled or trashed before any payment was recorded on it:
	 * no paid session, no paid marker, and the status cancelled or trash.
	 *
	 * Reign_Renewals::settled() leaves such a renewal order as it is, so its payment is not recorded while it
	 * stays cancelled or trashed. An order a paid session marks is not one, whatever its status, because its
	 * refunds come from that session. An unpaid order in any other status, pending above all, can still have
	 * its payment recorded.
	 *
	 * @param WC_Order $order The order, as loaded under the lock.
	 * @return bool
	 */
	private static function dropped_before_payment( WC_Order $order ): bool {
		return '' === (string) $order->get_meta( Reign_Keys::META_PAID_SESSION_ID )
			&& '' === (string) $order->get_meta( Reign_Keys::META_PAID_AT )
			&& $order->has_status( array( 'cancelled', 'trash' ) );
	}

	/**
	 * The Reign order of a renewal order whose payment Reign_Renewals recorded.
	 *
	 * @param WC_Order $order The order.
	 * @return string The renewal's Reign order id. Empty for an order no renewal wrote, and for a
	 *                renewal order whose payment is not recorded yet: the next delivery of
	 *                subscription.renewed pays it, and the refund waits for that.
	 */
	private static function paid_renewal( WC_Order $order ): string {
		if ( '' === (string) $order->get_meta( Reign_Keys::META_RENEWAL_SUBSCRIPTION_ID ) || '' === (string) $order->get_meta( Reign_Keys::META_PAID_AT ) ) {
			return '';
		}

		return (string) $order->get_meta( Reign_Keys::META_ORDER_ID );
	}

	/**
	 * Drop the caches that can hold a refund list or a refunded total older than the database.
	 *
	 * @return void
	 */
	private static function forget_refund_caches() {
		// get_refunds() and get_total_refunded() keep their answers under keys that start with the
		// prefix of the orders group (includes/class-wc-order.php:2209 and :2261). A refund another
		// request records changes the prefix in the shared cache, but not the answers this request
		// loaded under the prefix it holds. A new prefix makes both read the database again
		// (WC_Cache_Helper::invalidate_cache_group(), src/Caching/CacheNameSpaceTrait.php:84; a save of
		// an order in this request does the same through wc_delete_shop_order_transients(),
		// includes/wc-order-functions.php:535).
		if ( method_exists( 'WC_Cache_Helper', 'invalidate_cache_group' ) ) {
			WC_Cache_Helper::invalidate_cache_group( 'orders' );
		}

		// On the posts store the refund ids come from a WP_Query, which keeps its result under the
		// last_changed value of the posts group (wp-includes/class-wp-query.php:3264 and :3275). A
		// new value makes that query run again (wp-includes/post.php:8641).
		if ( function_exists( 'wp_cache_set_posts_last_changed' ) ) {
			wp_cache_set_posts_last_changed();
		}
	}

	/**
	 * The refund id and the amount of one entry of a read's refunds.
	 *
	 * @param mixed $entry The entry.
	 * @return array|null The id and the amount in minor units above 0, as array( 'id' =>, 'amount' => ).
	 *                    Null when the entry has no Reign refund id or no USD amount above 0.
	 */
	private static function readable( $entry ): ?array {
		if ( ! is_array( $entry ) || ! isset( $entry['id'], $entry['amount'] ) || ! is_string( $entry['id'] ) ) {
			return null;
		}

		$amount = Reign_Money::amount_of( $entry['amount'] );
		if ( 1 !== preg_match( self::REFUND_ID_PATTERN, $entry['id'] ) || null === $amount || $amount <= 0 ) {
			return null;
		}

		return array(
			'id'     => $entry['id'],
			'amount' => $amount,
		);
	}

	/**
	 * Tell the merchant that a Reign refund is larger than what the order has left, once per refund.
	 *
	 * @param WC_Order $order  The order, as loaded under the lock.
	 * @param string   $id     The Reign refund id.
	 * @param int      $amount The refund in minor units.
	 * @param int      $left   What the order has left to refund, in minor units.
	 * @return void
	 */
	private static function note_over_remaining( WC_Order $order, $id, $amount, $left ) {
		$order_id = (int) $order->get_id();

		foreach ( wc_get_order_notes( array( 'order_id' => $order_id ) ) as $note ) {
			if ( isset( $note->content ) && false !== strpos( (string) $note->content, $id ) ) {
				return;
			}
		}

		$order->add_order_note(
			sprintf(
				'Reign refunded %1$s (%2$s), but this order has %3$s left to refund, so it was not recorded here. Check the order.',
				Reign_Money::from_minor( $amount ),
				$id,
				Reign_Money::from_minor( $left )
			)
		);

		Reign_Logger::error(
			'reign_refund_over_remaining',
			array(
				'order_id'  => $order_id,
				'refund_id' => $id,
				'amount'    => $amount,
				'left'      => $left,
			)
		);
	}

	/**
	 * The answer for an order the database does not hold.
	 *
	 * @return WP_Error
	 */
	private static function missing(): WP_Error {
		return new WP_Error( 'reign_order_missing', 'The order no longer exists.' );
	}

	/**
	 * Minor units of a WooCommerce amount, rounded to cents first.
	 *
	 * Reign money is in cents, so the amounts of the order are read in cents as well.
	 * wc_format_decimal() with a number of decimals always answers a plain decimal, so to_minor()
	 * never refuses it.
	 *
	 * @param mixed $value A WooCommerce amount.
	 * @return int
	 */
	private static function minor( $value ): int {
		return Reign_Money::to_minor( wc_format_decimal( $value, 2 ) );
	}
}
