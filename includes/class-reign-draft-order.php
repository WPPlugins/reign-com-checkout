<?php
/**
 * The draft order of a WooCommerce session: one checkout-draft order per session, built from the
 * live cart with WooCommerce's own line builders, so the draft carries exactly what the cart priced.
 *
 * The draft holds the stock of its lines and one use of each limited coupon for the store's hold
 * window, as WooCommerce's own checkout does. Every save moves date_modified, so WooCommerce's daily
 * cleanup of old drafts (DraftOrders::delete_expired_draft_orders(),
 * src/Blocks/Domain/Services/DraftOrders.php:179) passes over a draft in use. The draft keeps every
 * Reign session it had, the Idempotency-Key of each create attempt, and a short summary of its
 * current session, cached in the WooCommerce session.
 *
 * Every method but fill_from_cart() runs where WooCommerce loaded the shopper's session, customer
 * and cart. Orders are read and written through WooCommerce's CRUD only, so the posts store and the
 * orders tables both work. No card data passes here, and no buyer field is cached, logged or put in
 * an error.
 *
 * Lock rule: another request can pay an existing draft at any moment. For an existing draft, the
 * caller holds Reign_Lock::acquire( Reign_Order_Writer::lock_name( $order_id ) ) across every save,
 * and reads the draft with Reign_Order_Lookup::fresh() after taking the lock, because a stale copy
 * saved over a paid order turns it back into checkout-draft. No method here takes the lock itself,
 * but move_to_user(): WooCommerce calls it from its own hook, where no caller can hold the lock.
 * A fresh draft needs no lock: no other request knows its id.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Reign_Draft_Order {

	/** The created_via of every draft, so the store's order screens show where it came from. */
	const CREATED_VIA = 'reign-checkout';

	/** The address fields copied from the shopper to the draft, for billing and for shipping. */
	const ADDRESS_FIELDS = array( 'first_name', 'last_name', 'company', 'address_1', 'address_2', 'city', 'state', 'postcode', 'country' );

	/**
	 * The session's draft, while it is still a draft this session may refresh.
	 *
	 * The order is read with Reign_Order_Lookup::fresh(), past every copy this request keeps, so a
	 * draft another request paid or moved is never answered as a draft. The order is answered only
	 * while its status is checkout-draft, it carries this session's customer id, and no Reign order
	 * paid it.
	 *
	 * @return WC_Order|null
	 */
	public static function current(): ?WC_Order {
		$order = Reign_Order_Lookup::fresh( WC()->session->get( Reign_Keys::WC_SESSION_DRAFT ) );
		if ( null === $order || 'checkout-draft' !== $order->get_status() ) {
			return null;
		}

		if ( (string) WC()->session->get_customer_id() !== (string) $order->get_meta( Reign_Keys::META_WC_SESSION ) ) {
			return null;
		}

		if ( '' !== (string) $order->get_meta( Reign_Keys::META_ORDER_ID ) ) {
			return null;
		}

		return $order;
	}

	/**
	 * Keep the session's draft with the shopper when WooCommerce moves a guest's session to the user
	 * who logged in.
	 *
	 * WooCommerce fires woocommerce_guest_session_to_user_id once the session answers the user id and
	 * still holds the guest's data, so the session still names its draft. The draft keeps the id of
	 * the session that built it, and every owner check compares that id with the session's, so a
	 * draft left on the guest id is never refreshed again and the next Checkout builds a second one.
	 * The draft moves whatever its status, so a paid or unfinished order stays findable as well.
	 *
	 * The draft is written under the order lock and read again once the lock is taken, so a payment
	 * another request records meanwhile is never saved over. While another request holds the lock,
	 * or when the draft names another session, nothing is written.
	 *
	 * @param string $guest_session_id The session id of the guest.
	 * @param string $user_session_id  The session id the guest's session moved to.
	 * @return void
	 */
	public static function move_to_user( $guest_session_id, $user_session_id ) {
		$guest = is_scalar( $guest_session_id ) ? (string) $guest_session_id : '';
		$user  = is_scalar( $user_session_id ) ? (string) $user_session_id : '';
		if ( '' === $guest || '' === $user || $guest === $user || ! isset( WC()->session ) ) {
			return;
		}

		$order = Reign_Order_Lookup::fresh( WC()->session->get( Reign_Keys::WC_SESSION_DRAFT ) );
		if ( null === $order || (string) $order->get_meta( Reign_Keys::META_WC_SESSION ) !== $guest ) {
			return;
		}

		$lock  = Reign_Order_Writer::lock_name( $order->get_id() );
		$token = Reign_Lock::acquire( $lock );
		if ( ! is_string( $token ) ) {
			return;
		}

		try {
			$fresh = Reign_Order_Lookup::fresh( $order->get_id() );
			if ( null !== $fresh && (string) $fresh->get_meta( Reign_Keys::META_WC_SESSION ) === $guest ) {
				$fresh->update_meta_data( Reign_Keys::META_WC_SESSION, $user );
				$fresh->save();
			}
		} finally {
			Reign_Lock::release( $lock, $token );
		}
	}

	/**
	 * Build the session's draft from the cart, or refresh the draft it has, then hold the draft's
	 * stock and coupons.
	 *
	 * An existing draft lets go of its coupon holds before the cart is priced: WC_Discounts counts
	 * every tentative hold against a coupon's limits, the draft's own included
	 * (includes/class-wc-discounts.php:628 and :677), so a coupon at its last use would price at
	 * zero. The coupons are held again last, once the stock is held.
	 *
	 * Lock rule: for an existing draft, the caller holds
	 * Reign_Lock::acquire( Reign_Order_Writer::lock_name( $order_id ) ) across this call, taken
	 * before the call, so current() reads the draft with Reign_Order_Lookup::fresh() under the lock.
	 * A stale copy saved over a paid order turns it back into checkout-draft. This method never takes
	 * the lock itself. A fresh draft needs no lock.
	 *
	 * @param WC_Cart $cart The shopper's cart.
	 * @return array|WP_Error array( 'order' => WC_Order, 'fresh' => bool ), fresh being true when
	 *                        this call created the draft. On a failure, reign_draft_failed,
	 *                        reign_stock_unavailable or reign_coupon_unavailable, and a fresh draft
	 *                        is deleted first.
	 */
	public static function for_cart( WC_Cart $cart ) {
		$order = self::current();
		$fresh = null === $order;

		if ( ! $fresh ) {
			self::release_coupons( $order );
		}

		$cart->calculate_totals();

		if ( $fresh ) {
			$order = new WC_Order();
			$order->set_status( 'checkout-draft' );
			$order->set_created_via( self::CREATED_VIA );
			$order->update_meta_data( Reign_Keys::META_WC_SESSION, (string) WC()->session->get_customer_id() );
		}

		// WC_Abstract_Order::save() catches only an Exception
		// (includes/abstracts/abstract-wc-order.php:304), so an Error thrown by a save hook reaches
		// this catch.
		try {
			self::fill_from_cart( $order, $cart, (array) WC()->session->get( 'chosen_shipping_methods' ), WC()->shipping()->get_packages() );
			self::fill_customer( $order );
			$order->set_date_modified( time() );
			Reign_Order_Writer::record_quote( $order, 'handoff' );
			$order->save();
		} catch ( Throwable $e ) {
			return self::failed( $order, $fresh, get_class( $e ) );
		}

		// save() logs an Exception itself and returns. When the Exception stopped the create, the new
		// order has no id.
		if ( 0 >= (int) $order->get_id() ) {
			return self::failed( $order, $fresh, 'not_saved' );
		}

		if ( $fresh ) {
			WC()->session->set( Reign_Keys::WC_SESSION_DRAFT, $order->get_id() );
			WC()->session->set_customer_session_cookie( true );
		}

		$stock = self::hold_stock( $order );
		if ( is_wp_error( $stock ) ) {
			if ( $fresh ) {
				self::discard_fresh( $order );
			}

			return $stock;
		}

		$coupons = self::hold_coupons( $order );
		if ( is_wp_error( $coupons ) ) {
			if ( $fresh ) {
				self::discard_fresh( $order );
			} else {
				self::release( $order );
			}

			return $coupons;
		}

		return array(
			'order' => $order,
			'fresh' => $fresh,
		);
	}

	/**
	 * Fill an order from a cart as WooCommerce's checkout fills one (WC_Checkout::create_order() and
	 * set_data_from_cart(), includes/class-wc-checkout.php:545), with WooCommerce's own line
	 * builders, so the order carries the cart's amounts as WooCommerce computed them. Nothing is
	 * priced, recalculated or rounded here, and create_order() is never called.
	 *
	 * The shipping choice and packages come from the caller: this method reads neither WC()->session
	 * nor WC()->shipping(), so a quote on a REST request can use it. An order that has an id loses
	 * its lines first. The order is not saved.
	 *
	 * @param WC_Order $order          The order to fill.
	 * @param WC_Cart  $cart           A cart whose totals are calculated.
	 * @param array    $chosen_methods The chosen rate id of each package, by package key.
	 * @param array    $packages       The shipping packages with their rates, by package key.
	 * @return void
	 */
	public static function fill_from_cart( WC_Order $order, WC_Cart $cart, array $chosen_methods, array $packages ) {
		if ( $order->get_id() ) {
			$order->remove_order_items();
		}

		// WooCommerce's checkout records whether the cart priced the customer as tax exempt
		// (class-wc-checkout.php:546). A request without a session has no cart customer.
		$customer = $cart->get_customer();
		$order->update_meta_data( 'is_vat_exempt', $customer instanceof WC_Customer && $customer->get_is_vat_exempt() ? 'yes' : 'no' );

		$order->set_currency( get_woocommerce_currency() );
		$order->set_prices_include_tax( 'yes' === get_option( 'woocommerce_prices_include_tax' ) );
		$order->set_cart_hash( $cart->get_cart_hash() );
		$order->set_shipping_total( $cart->get_shipping_total() );
		$order->set_discount_total( $cart->get_discount_total() );
		$order->set_discount_tax( $cart->get_discount_tax() );
		$order->set_cart_tax( $cart->get_cart_contents_tax() + $cart->get_fee_tax() );
		$order->set_shipping_tax( $cart->get_shipping_tax() );
		$order->set_total( $cart->get_total( 'edit' ) );

		$checkout = WC()->checkout();
		$checkout->create_order_line_items( $order, $cart );
		$checkout->create_order_fee_lines( $order, $cart );
		$checkout->create_order_shipping_lines( $order, $chosen_methods, $packages );
		$checkout->create_order_tax_lines( $order, $cart );
		$checkout->create_order_coupon_lines( $order, $cart );
	}

	/**
	 * Hold the stock of the draft's lines for the store's hold window, as WooCommerce's checkout
	 * holds it.
	 *
	 * What the draft held is let go first, so a line that left the cart stops holding and a line
	 * whose quantity changed holds its new quantity once. Stock other orders hold is never taken.
	 * When a line cannot be held, WooCommerce lets go of the whole order's hold and throws a
	 * ReserveStockException, an Exception (src/Checkout/Helpers/ReserveStock.php:153-155).
	 *
	 * @param WC_Order $order A saved draft.
	 * @return true|WP_Error reign_stock_unavailable when a line cannot be held.
	 */
	public static function hold_stock( WC_Order $order ) {
		wc_release_stock_for_order( $order );

		try {
			wc_reserve_stock_for_order( $order );

			return true;
		} catch ( Exception $e ) {
			return new WP_Error( 'reign_stock_unavailable', 'Not enough stock to hold.' );
		}
	}

	/**
	 * Hold one use of each of the draft's coupons that has a usage limit, in all or per customer, so
	 * the shopper keeps the coupon while paying on Reign.
	 *
	 * Everything is read from the draft: the customer is its customer id, or its billing email for a
	 * guest. WC_Order::hold_applied_coupons() is not used, because it reads WC()->cart and the
	 * current user (includes/abstracts/abstract-wc-order.php:1548). The keys of the holds go on the
	 * draft, where release_coupons() finds them. The caller lets go of the draft's earlier holds
	 * first. When a coupon cannot be held, every hold of the draft is let go.
	 *
	 * @param WC_Order $order A saved draft.
	 * @return true|WP_Error reign_coupon_unavailable when a coupon is at its limit. The error names no
	 *                       coupon and no buyer.
	 */
	public static function hold_coupons( WC_Order $order ) {
		$store          = WC_Data_Store::load( 'coupon' );
		$held           = array();
		$held_for_users = array();
		$failed         = false;

		$customer_id = (int) $order->get_customer_id();
		$email       = sanitize_email( $order->get_billing_email() );
		$alias       = 0 < $customer_id ? (string) $customer_id : $email;
		$aliases     = array();
		if ( 0 < $customer_id ) {
			$aliases[] = (string) $customer_id;
		}
		if ( '' !== $email ) {
			$aliases[] = $email;
		}
		$aliases = array_values( array_unique( array_map( 'strtolower', $aliases ) ) );

		// Each check returns the key of the hold it took, null when the coupon needs no hold, 0 when
		// the coupon is at its limit, and false when the insert failed
		// (includes/data-stores/class-wc-coupon-data-store-cpt.php:648 and :745).
		foreach ( $order->get_coupon_codes() as $code ) {
			$coupon = new WC_Coupon( $code );
			if ( 0 === (int) $coupon->get_id() ) {
				continue;
			}

			if ( 0 < $coupon->get_usage_limit() ) {
				$result = $store->check_and_hold_coupon( $coupon );
				if ( is_string( $result ) ) {
					$held[ $coupon->get_id() ] = $result;
				} elseif ( null !== $result ) {
					$failed = true;
					break;
				}
			}

			if ( 0 < $coupon->get_usage_limit_per_user() && '' !== $alias ) {
				$result = $store->check_and_hold_coupon_for_user( $coupon, $aliases, $alias );
				if ( is_string( $result ) ) {
					$held_for_users[ $coupon->get_id() ] = $result;
				} elseif ( null !== $result ) {
					$failed = true;
					break;
				}
			}
		}

		if ( ! empty( $held ) || ! empty( $held_for_users ) ) {
			$order->get_data_store()->set_coupon_held_keys( $order, $held, $held_for_users );
			$order->save_meta_data();
		}

		if ( $failed ) {
			self::release_coupons( $order );

			return new WP_Error( 'reign_coupon_unavailable', 'A coupon on this cart cannot be held.' );
		}

		return true;
	}

	/**
	 * Let go of the coupon uses the order holds, and drop their keys from the order.
	 *
	 * The order's data store does it in both stores. wc_release_coupons_for_order() is never used:
	 * WooCommerce added it in 9.5.2 (includes/wc-stock-functions.php:506), and an older version the
	 * plugin supports would stop on it with a fatal error.
	 *
	 * @param WC_Order $order The order.
	 * @return void
	 */
	public static function release_coupons( WC_Order $order ) {
		$order->get_data_store()->release_held_coupons( $order, true );
	}

	/**
	 * Let go of every hold of the draft: its stock and its coupon uses.
	 *
	 * Every path that sends the shopper to the store's own checkout calls this first: a create that
	 * failed or that Reign refused, and each other fallback. WooCommerce's cart stock check
	 * leaves out only the hold of the order named in order_awaiting_payment or store_api_draft_order
	 * (WC_Cart::check_cart_item_stock(), includes/class-wc-cart.php:890-891), and WC_Discounts counts
	 * the draft's coupon holds against the same shopper, so a draft that kept its holds would block
	 * its own shopper there.
	 *
	 * @param WC_Order $order The draft.
	 * @return void
	 */
	public static function release( WC_Order $order ) {
		wc_release_stock_for_order( $order );
		self::release_coupons( $order );
	}

	/**
	 * Delete a draft this request created and could not finish: its holds go, the order goes, and
	 * the session forgets its draft.
	 *
	 * @param WC_Order $order The fresh draft.
	 * @return void
	 */
	public static function discard_fresh( WC_Order $order ) {
		self::release( $order );
		$order->delete( true );
		WC()->session->set( Reign_Keys::WC_SESSION_DRAFT, null );
	}

	/**
	 * Move the draft's date_modified to the time of the call and save the draft, so WooCommerce's
	 * daily cleanup of old drafts passes over a draft in use.
	 *
	 * Lock rule: for an existing draft, the caller holds
	 * Reign_Lock::acquire( Reign_Order_Writer::lock_name( $order_id ) ) across this call, having read
	 * the draft with Reign_Order_Lookup::fresh() after taking it, because a stale copy saved over a
	 * paid order turns it back into checkout-draft. This method never takes the lock itself.
	 *
	 * @param WC_Order $order The draft.
	 * @return void
	 */
	public static function touch( WC_Order $order ) {
		$order->set_date_modified( time() );
		$order->save();
	}

	/**
	 * Record a Reign session the draft opened. It becomes the draft's current session and joins the
	 * draft's list of sessions, one meta row each, which Reign_Order_Lookup::by_session() searches.
	 *
	 * The hosted page's URL is never stored: its query holds the cart's possession token. The lines
	 * the session handed off are remembered under the quote id handoff:<session id>, so a payment of
	 * this session rebuilds the draft from its own lines, never from the lines another tab handed off
	 * in a later session.
	 *
	 * Lock rule: for an existing draft, the caller holds
	 * Reign_Lock::acquire( Reign_Order_Writer::lock_name( $order_id ) ) across this call, having read
	 * the draft with Reign_Order_Lookup::fresh() after taking it, because a stale copy saved over a
	 * paid order turns it back into checkout-draft. This method never takes the lock itself.
	 *
	 * @param WC_Order $order   The draft.
	 * @param array    $session The session as Reign created it; its id and expiresAt are kept.
	 * @return void
	 */
	public static function remember_session( WC_Order $order, array $session ) {
		$session_id = isset( $session['id'] ) && is_scalar( $session['id'] ) ? (string) $session['id'] : '';
		$expires_at = isset( $session['expiresAt'] ) && is_scalar( $session['expiresAt'] ) ? (string) $session['expiresAt'] : '';

		$order->update_meta_data( Reign_Keys::META_SESSION_ID, $session_id );
		$order->add_meta_data( Reign_Keys::META_SESSION, $session_id, false );
		$order->update_meta_data( Reign_Keys::META_SESSION_EXPIRES_AT, (int) strtotime( $expires_at ) );
		$order->update_meta_data( Reign_Keys::META_SESSION_STATE, 'open' );

		if ( '' !== $session_id ) {
			Reign_Order_Writer::record_quote( $order, 'handoff:' . $session_id );
		}

		self::touch( $order );
	}

	/**
	 * The Idempotency-Key of the create attempt for a payload.
	 *
	 * The same payload, sent again before Reign answers it, keeps its key, so a retry after a
	 * timeout cannot open a second session. Another payload, or the same payload once Reign answered
	 * it, starts a new attempt with a new key.
	 *
	 * Lock rule: for an existing draft, the caller holds
	 * Reign_Lock::acquire( Reign_Order_Writer::lock_name( $order_id ) ) across this call, having read
	 * the draft with Reign_Order_Lookup::fresh() after taking it, because a stale copy saved over a
	 * paid order turns it back into checkout-draft. This method never takes the lock itself.
	 *
	 * @param WC_Order $order        The draft.
	 * @param string   $payload_hash A hash of the create payload.
	 * @return string A version 4 UUID.
	 */
	public static function idempotency_key( WC_Order $order, $payload_hash ): string {
		$payload_hash = (string) $payload_hash;
		$key          = (string) $order->get_meta( Reign_Keys::META_IDEM_KEY );

		if ( '' !== $key
			&& (string) $order->get_meta( Reign_Keys::META_IDEM_HASH ) === $payload_hash
			&& 'pending' === $order->get_meta( Reign_Keys::META_IDEM_STATE ) ) {
			return $key;
		}

		$key = wp_generate_uuid4();
		$order->update_meta_data( Reign_Keys::META_IDEM_KEY, $key );
		$order->update_meta_data( Reign_Keys::META_IDEM_HASH, $payload_hash );
		$order->update_meta_data( Reign_Keys::META_IDEM_STATE, 'pending' );
		$order->save();

		return $key;
	}

	/**
	 * Record that Reign answered the current create attempt, so its key is never sent again.
	 *
	 * Lock rule: for an existing draft, the caller holds
	 * Reign_Lock::acquire( Reign_Order_Writer::lock_name( $order_id ) ) across this call, having read
	 * the draft with Reign_Order_Lookup::fresh() after taking it, because a stale copy saved over a
	 * paid order turns it back into checkout-draft. This method never takes the lock itself.
	 *
	 * @param WC_Order $order The draft.
	 * @return void
	 */
	public static function mark_answered( WC_Order $order ) {
		$order->update_meta_data( Reign_Keys::META_IDEM_STATE, 'answered' );
		$order->save();
	}

	/**
	 * A short summary of the draft's current Reign session, read at most once per $max_age seconds
	 * and cached in the WooCommerce session.
	 *
	 * The summary keeps the session id, the time of the read, the status and the product lines, and
	 * never a buyer field. A failed read is cached too, as status unknown with no lines, so a failing
	 * gateway is asked at most once per $max_age seconds. Callers treat unknown as no change.
	 *
	 * A read of the same session again, a failed one included, keeps the base the cart page's last
	 * pull of the session stored, so a change the shopper made on Reign is taken from the cart once.
	 * A read of another session starts without one.
	 *
	 * @param WC_Order $order   The draft.
	 * @param int      $max_age Seconds a cached summary stays usable.
	 * @return array|WP_Error array( 'id' => string, 'at' => int, 'status' => string, 'lines' => array ),
	 *                        each line array( 'product' => string, 'variation' => string,
	 *                        'quantity' => int ), and 'base' => array once a pull of the session stored
	 *                        one: the session's quantities by "<product id>|<variation id or 0>" as
	 *                        that pull applied them; or reign_no_session when the draft has no
	 *                        session, which is never cached.
	 */
	public static function read_session_cached( WC_Order $order, $max_age = 60 ) {
		$session_id = (string) $order->get_meta( Reign_Keys::META_SESSION_ID );
		if ( '' === $session_id ) {
			return new WP_Error( 'reign_no_session', 'The draft order has no Reign session.' );
		}

		$at     = time();
		$cached = WC()->session->get( Reign_Keys::WC_SESSION_PULL );
		if ( is_array( $cached ) && isset( $cached['id'], $cached['at'] ) && $session_id === $cached['id'] && $at - (int) $cached['at'] <= (int) $max_age ) {
			return $cached;
		}

		$summary = array(
			'id'     => $session_id,
			'at'     => $at,
			'status' => 'unknown',
			'lines'  => array(),
		);

		if ( is_array( $cached ) && isset( $cached['id'], $cached['base'] ) && $session_id === $cached['id'] && is_array( $cached['base'] ) ) {
			$summary['base'] = $cached['base'];
		}

		$read = Reign_Plugin::read_session( $session_id );
		if ( ! is_wp_error( $read ) && is_array( $read ) ) {
			if ( isset( $read['status'] ) && is_string( $read['status'] ) && '' !== $read['status'] ) {
				$summary['status'] = $read['status'];
			}

			$items = isset( $read['lineItems'] ) && is_array( $read['lineItems'] ) ? $read['lineItems'] : array();
			foreach ( $items as $item ) {
				if ( ! is_array( $item ) ) {
					continue;
				}

				$summary['lines'][] = array(
					'product'   => isset( $item['platformProductId'] ) && is_scalar( $item['platformProductId'] ) ? (string) $item['platformProductId'] : '',
					'variation' => isset( $item['platformVariationId'] ) && is_scalar( $item['platformVariationId'] ) ? (string) $item['platformVariationId'] : '',
					'quantity'  => isset( $item['quantity'] ) && is_numeric( $item['quantity'] ) ? (int) $item['quantity'] : 0,
				);
			}
		}

		WC()->session->set( Reign_Keys::WC_SESSION_PULL, $summary );

		return $summary;
	}

	/**
	 * Copy the shopper's details from WooCommerce's customer to the draft, as WooCommerce's checkout
	 * does with the fields it posts.
	 *
	 * @param WC_Order $order The draft.
	 * @return void
	 */
	private static function fill_customer( WC_Order $order ) {
		$customer = WC()->customer;

		$order->set_customer_id( get_current_user_id() );
		$order->set_customer_ip_address( WC_Geolocation::get_ip_address() );
		$order->set_customer_user_agent( wc_get_user_agent() );

		foreach ( self::ADDRESS_FIELDS as $field ) {
			$order->{'set_billing_' . $field}( $customer->{'get_billing_' . $field}() );
			$order->{'set_shipping_' . $field}( $customer->{'get_shipping_' . $field}() );
		}

		$order->set_billing_email( $customer->get_billing_email() );
		$order->set_billing_phone( $customer->get_billing_phone() );
	}

	/**
	 * End a build that could not save the draft. A fresh draft that reached the database is deleted.
	 *
	 * @param WC_Order $order The draft.
	 * @param bool     $fresh Whether this call created it.
	 * @param string   $error The class of what the save threw, or not_saved.
	 * @return WP_Error reign_draft_failed, naming only the error class.
	 */
	private static function failed( WC_Order $order, $fresh, $error ): WP_Error {
		$order_id = (int) $order->get_id();
		if ( $fresh && 0 < $order_id ) {
			self::discard_fresh( $order );
		}

		Reign_Logger::error(
			'reign_draft_failed',
			array(
				'order_id' => $order_id,
				'error'    => $error,
			)
		);

		return new WP_Error( 'reign_draft_failed', 'The draft order could not be saved.', array( 'error' => $error ) );
	}
}
