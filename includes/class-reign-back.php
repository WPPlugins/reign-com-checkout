<?php
/**
 * The shopper's way back from Reign's hosted checkout.
 *
 * The cancel link and the cart page read the draft's Reign session in the shopper's own request and
 * lower or remove cart lines by what the shopper took off on Reign, keeping what they added or
 * raised in the cart since. A read is cached for a minute in the shopper's WooCommerce session, and
 * WooCommerce's session row is never written from outside the shopper's request.
 *
 * The way back keeps the draft and its session, so the next checkout opens a session of the same
 * platform order, which supersedes this one at Reign. The hosted checkout offers no way to the
 * store's checkout, and a link that still asks for it is the same way back. expire_session() closes
 * a session for the takeover before it sends a shopper on to the store's checkout. A cart page the
 * browser restores from its back-forward cache reloads once, so the pull runs.
 *
 * Logs carry ids and codes only.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Reign_Back {

	/** Seconds a cached session read serves the cart page. */
	const PULL_MAX_AGE = 60;

	/** Seconds the token of a success URL stays valid. */
	const SUCCESS_TOKEN_SECONDS = 3600;

	/** Reloads a page the browser restored from its back-forward cache. It calls nothing at Reign. */
	const BFCACHE_SCRIPT = "window.addEventListener('pageshow',function(e){if(e.persisted){window.location.reload();}});";

	/**
	 * Hook the back route, the cart-page pull, the back-forward cache script, and the move of the
	 * draft when a guest logs in.
	 *
	 * WooCommerce fires woocommerce_api_<name> for ?wc-api=<name> inside an output buffer after
	 * wc_nocache_headers(), then dies with -1 (src/Internal/Utilities/LegacyRestApiStub.php:133-173,
	 * the action at :166), so the handler always ends in a redirect and exit. These are front-end
	 * requests, so the shopper's cart is loaded (includes/class-woocommerce.php:713-714,1013-1015).
	 *
	 * WooCommerce fires woocommerce_guest_session_to_user_id with both session ids when a guest
	 * logs in (includes/class-wc-session-handler.php), and the shopper's way back to the draft must
	 * outlast that move.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'woocommerce_api_' . Reign_Keys::WC_API_BACK, array( __CLASS__, 'handle_back' ) );
		add_action( 'template_redirect', array( __CLASS__, 'maybe_pull_on_cart' ), 5 );
		add_action( 'wp_footer', array( __CLASS__, 'print_bfcache_script' ) );
		add_action( 'woocommerce_guest_session_to_user_id', array( 'Reign_Draft_Order', 'move_to_user' ), 10, 2 );
	}

	/**
	 * The cancel link of a hosted checkout: ?wc-api=reign_back with the order id and a signed back
	 * token. No other argument changes where it goes.
	 *
	 * Only an open session is pulled into the cart. A paid session sends the shopper to the order,
	 * and an expired or unreadable one changes nothing. Every way out is a redirect on this site.
	 *
	 * @return void This never returns: it ends the request.
	 */
	public static function handle_back() {
		// The signed back token authorizes the request, so there is no nonce.
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$order_id = isset( $_GET[ Reign_Keys::QUERY_BACK_ORDER ] ) && is_scalar( $_GET[ Reign_Keys::QUERY_BACK_ORDER ] )
			? absint( $_GET[ Reign_Keys::QUERY_BACK_ORDER ] )
			: 0;
		$token    = isset( $_GET[ Reign_Keys::QUERY_BACK_TOKEN ] ) && is_string( $_GET[ Reign_Keys::QUERY_BACK_TOKEN ] )
			? sanitize_text_field( wp_unslash( $_GET[ Reign_Keys::QUERY_BACK_TOKEN ] ) )
			: '';
		// phpcs:enable

		$order = $order_id ? wc_get_order( $order_id ) : false;
		if ( ! $order instanceof WC_Order
			|| '' === $token
			|| ! Reign_Payload::return_tokens()->verify( $token, Reign_Return_Token::PURPOSE_BACK, $order->get_id(), $order->get_order_key(), time() ) ) {
			self::go( wc_get_cart_url() );
		}

		if ( '' !== (string) $order->get_meta( Reign_Keys::META_ORDER_ID ) ) {
			self::go( self::success_url( $order ) );
		}

		$session_id = (string) $order->get_meta( Reign_Keys::META_SESSION_ID );
		if ( '' === $session_id || 'checkout-draft' !== $order->get_status() ) {
			self::go( wc_get_cart_url() );
		}

		if ( self::owned( $order ) ) {
			// A click always reads afresh, and the read refills the cache the cart page uses next.
			$summary = Reign_Draft_Order::read_session_cached( $order, 0 );
			if ( ! is_wp_error( $summary ) ) {
				if ( 'complete' === $summary['status'] ) {
					// A session of this order is paid, so the shopper goes to the order whatever the
					// write answered: the order received page retries a completion that did not land.
					Reign_Order_Writer::complete_any( $order, 'back' );
					self::go( self::success_url( $order ) );
				}

				if ( 'open' === $summary['status'] ) {
					self::pull_open( $order, $summary );
				}
			}
		}

		self::go( wc_get_cart_url() );
	}

	/**
	 * Expire the draft's session at Reign and let go of the draft's holds, so the shopper can pay on
	 * the store's own checkout. It never redirects, exits or adds a notice: the caller acts on the
	 * answer.
	 *
	 * The expire carries no key, so each call, and each try after a payment hold, sends a new one.
	 * Reign may answer that a session of the order is paid, which need not be the one asked to expire:
	 * the order is completed from whichever stored session is paid, and the answer is paid whatever
	 * the completion answered, so the shopper goes to the order, never to the store's checkout. A
	 * conflict means a payment for the order may be in flight: a paid session is recorded and the
	 * answer is paid, or the payment hold starts, the answer is held, and the draft keeps its holds
	 * for the payment that may be under way.
	 *
	 * The holds go under the order lock, which the writer, the takeover, the quote and the reconciler
	 * take as well, and the order is read after the lock is taken, so a payment another request
	 * recorded meanwhile is seen and the answer is paid. While another request holds the lock nothing
	 * is released or written: the holds stay until WooCommerce's hold time ends, and the answer is
	 * still released, since the shopper goes on to the store's checkout. A session Reign did not
	 * confirm expired, or one no client could ask, stays open, so the reconciler keeps checking it in
	 * case it is paid. One Reign did not confirm, or one a payment may be in flight on, is also
	 * remembered in the shopper's WooCommerce session, and the store's checkout asks again before it
	 * takes their order, as the takeover does before it opens a new session
	 * (Reign_Unclosed_Session); a confirmed or paid answer forgets it. No redirect may run while the
	 * lock is held: an exit there would skip the release and leave the lock held until its time to
	 * live.
	 *
	 * @param WC_Order $order      The draft.
	 * @param string   $session_id The draft's current session.
	 * @param string   $source     The calling path, one of Reign_Order_Writer::SOURCES.
	 * @return string paid when a session of the order is paid or the order records a payment; held
	 *                when a payment may be in flight and the hold started; released otherwise.
	 */
	public static function expire_session( WC_Order $order, $session_id, $source ): string {
		$confirmed = false;
		$client    = Reign_Client::from_settings();
		if ( ! is_wp_error( $client ) ) {
			$result = $client->expire_session( $session_id );
			if ( $result->ok || 'CHECKOUT_SESSION_EXPIRED' === $result->code ) {
				$confirmed = true;
				Reign_Unclosed_Session::forget( $order->get_id(), $session_id );
			} elseif ( 'CHECKOUT_SESSION_COMPLETE' === $result->code ) {
				// The detail may name another session of the order and is never parsed.
				Reign_Order_Writer::complete_any( $order, $source );
				Reign_Unclosed_Session::forget( $order->get_id() );

				return 'paid';
			} elseif ( Reign_Payment_Hold::is_conflict( $result ) ) {
				if ( Reign_Payment_Hold::after_conflict( $order, $source ) ) {
					Reign_Unclosed_Session::forget( $order->get_id() );

					return 'paid';
				}

				// A payment may still land on the session, so the store's checkout asks again first.
				Reign_Unclosed_Session::remember( $order, $session_id );

				return 'held';
			} else {
				// The shopper goes on to the store's checkout, so a failed expire does not stop them
				// here, and that checkout asks Reign again before it takes their order.
				Reign_Unclosed_Session::remember( $order, $session_id );
				Reign_Logger::warning(
					'reign_session_expire_failed',
					array(
						'order_id' => $order->get_id(),
						'code'     => $result->code,
						'status'   => $result->status,
					)
				);
			}
		}

		$lock   = Reign_Order_Writer::lock_name( $order->get_id() );
		$token  = Reign_Lock::acquire( $lock );
		$answer = 'released';
		if ( is_string( $token ) ) {
			try {
				$fresh = Reign_Order_Lookup::fresh( $order->get_id() );
				if ( null !== $fresh && '' !== (string) $fresh->get_meta( Reign_Keys::META_ORDER_ID ) ) {
					$answer = 'paid';
				} elseif ( null !== $fresh && 'checkout-draft' === $fresh->get_status() ) {
					// The store's checkout counts other orders' holds against the shopper
					// (includes/class-wc-cart.php:882-928).
					Reign_Draft_Order::release( $fresh );
					// The state is the draft's current session's, which an earlier one never sets.
					if ( $confirmed && (string) $fresh->get_meta( Reign_Keys::META_SESSION_ID ) === (string) $session_id ) {
						$fresh->update_meta_data( Reign_Keys::META_SESSION_STATE, 'expired' );
					}
					$fresh->save();
				}
			} finally {
				Reign_Lock::release( $lock, $token );
			}
		}

		if ( 'paid' === $answer ) {
			Reign_Unclosed_Session::forget( $order->get_id() );
		}

		return $answer;
	}

	/**
	 * Take from the shopper's cart what the shopper took off on Reign since the base: lower or
	 * remove cart lines, and never raise or add any.
	 *
	 * The cut of each product is what the base holds of it less what the session holds, and never
	 * below zero; a product the session lacks holds zero. It spreads over the cart's lines of the
	 * product in cart order: a line is lowered, or removed when the cut covers all of it. A product
	 * the base lacks is a line the shopper added after leaving Reign, and a quantity above the base
	 * is one they raised, so the cart keeps both. A read without line items, or a line without a
	 * product id, is no reason to empty the shopper's cart, so either changes nothing and adds no
	 * notice.
	 *
	 * @param array $lines Summary lines of Reign_Draft_Order::read_session_cached(): product
	 *                     (string), variation (string, '' when none) and quantity (int).
	 * @param array $base  What the session is measured against: the quantity of each
	 *                     "<product id>|<variation id or 0>".
	 * @return int The number of cart lines changed.
	 */
	public static function pull( array $lines, array $base ): int {
		if ( empty( $lines ) || ! WC()->cart instanceof WC_Cart ) {
			return 0;
		}

		$wanted = self::lines_by_key( $lines );
		if ( null === $wanted ) {
			return 0;
		}

		$cuts = array();
		foreach ( $base as $key => $quantity ) {
			$key = (string) $key;
			$cut = (int) $quantity - ( isset( $wanted[ $key ] ) ? $wanted[ $key ] : 0 );
			if ( $cut > 0 ) {
				$cuts[ $key ] = $cut;
			}
		}

		$changes = 0;
		foreach ( WC()->cart->get_cart() as $cart_item_key => $item ) {
			$key = (int) $item['product_id'] . '|' . (int) $item['variation_id'];
			if ( empty( $cuts[ $key ] ) ) {
				continue;
			}

			$have = (int) $item['quantity'];
			$cut  = min( max( 0, $have ), $cuts[ $key ] );

			$cuts[ $key ] -= $cut;

			if ( $cut >= $have ) {
				WC()->cart->remove_cart_item( $cart_item_key );
				++$changes;
			} elseif ( $cut > 0 ) {
				WC()->cart->set_quantity( $cart_item_key, $have - $cut, false );
				++$changes;
			}
		}

		if ( $changes > 0 ) {
			WC()->cart->calculate_totals();
			wc_add_notice( __( 'Your cart was updated to match your Reign checkout.', 'reign-com-checkout' ), 'notice' );
		}

		return $changes;
	}

	/**
	 * The cart page: pull the draft's open Reign session into the cart, at most one read a minute,
	 * while the takeover may run.
	 *
	 * A paid session sends the shopper to the order once the order records it. Every other status,
	 * unknown for a failed read included, changes nothing: the next Checkout press refreshes the draft.
	 *
	 * @return void
	 */
	public static function maybe_pull_on_cart() {
		if ( ! function_exists( 'is_cart' ) || ! is_cart() ) {
			return;
		}

		// Checked before anything is read, and after the page check because it opens the connection.
		if ( ! Reign_Settings::is_live() || ! isset( WC()->session ) || ! WC()->cart instanceof WC_Cart ) {
			return;
		}

		$order = self::open_draft();
		if ( null === $order ) {
			return;
		}

		$summary = Reign_Draft_Order::read_session_cached( $order, self::PULL_MAX_AGE );
		if ( is_wp_error( $summary ) ) {
			return;
		}

		if ( 'complete' === $summary['status'] ) {
			Reign_Order_Writer::complete_any( $order, 'back' );

			$fresh = Reign_Order_Lookup::fresh( $order->get_id() );
			if ( null !== $fresh && '' !== (string) $fresh->get_meta( Reign_Keys::META_ORDER_ID ) ) {
				self::go( self::success_url( $fresh ) );
			}

			return;
		}

		if ( 'open' === $summary['status'] ) {
			self::pull_open( $order, $summary );
		}
	}

	/**
	 * Pull an open session into the cart against its base, then keep the session's lines as the base
	 * of the session's next pull.
	 *
	 * The first pull of a session measures it against the lines it handed off, as remember_session()
	 * recorded them, and against the draft's own lines only when that entry is missing or unreadable.
	 * Each later pull measures it against the lines the pull before applied, so a change the shopper
	 * made on Reign is taken from the cart once, and a line the shopper added or raised in the cart
	 * since is kept. A read without line items, or with a line that names no product, keeps the base
	 * it had.
	 *
	 * @param WC_Order $order   The draft.
	 * @param array    $summary An open summary of Reign_Draft_Order::read_session_cached().
	 * @return void
	 */
	private static function pull_open( WC_Order $order, array $summary ) {
		$lines = isset( $summary['lines'] ) && is_array( $summary['lines'] ) ? $summary['lines'] : array();

		if ( isset( $summary['base'] ) && is_array( $summary['base'] ) ) {
			$base = $summary['base'];
		} else {
			// Every answered quote rewrites the draft's lines to the session's, so only the lines the
			// session handed off show a change made on Reign. The draft's own lines are the fallback
			// when that entry is gone (record_quote() keeps the newest QUOTE_LIMIT) or unreadable: a
			// requoted draft then shows no change, so that pull cuts nothing.
			$session_id = isset( $summary['id'] ) && is_string( $summary['id'] ) ? $summary['id'] : '';
			$base       = self::handoff_lines( $order, $session_id );
			if ( null === $base ) {
				$base = self::draft_lines( $order );
			}
		}

		self::pull( $lines, $base );

		$applied = self::lines_by_key( $lines );
		if ( ! empty( $applied ) ) {
			$summary['base'] = $applied;
			WC()->session->set( Reign_Keys::WC_SESSION_PULL, $summary );
		}
	}

	/**
	 * Summary lines summed by "<product id>|<variation id or 0>", the key pull() gives a cart line.
	 *
	 * @param array $lines Summary lines of Reign_Draft_Order::read_session_cached().
	 * @return array|null Key => quantity; null when a line is no array or names no product.
	 */
	private static function lines_by_key( array $lines ) {
		$by_key = array();
		foreach ( $lines as $line ) {
			if ( ! is_array( $line ) || ! isset( $line['product'] ) || '' === (string) $line['product'] ) {
				return null;
			}

			$variation = isset( $line['variation'] ) ? (string) $line['variation'] : '';
			$key       = (string) $line['product'] . '|' . ( '' === $variation ? '0' : $variation );
			$quantity  = isset( $line['quantity'] ) ? (int) $line['quantity'] : 0;

			$by_key[ $key ] = ( isset( $by_key[ $key ] ) ? $by_key[ $key ] : 0 ) + $quantity;
		}

		return $by_key;
	}

	/**
	 * The lines a session handed off, as remember_session() recorded them, summed by
	 * "<product id>|<variation id or 0>", the key pull() gives a cart line.
	 *
	 * record_quote() writes ints, so a value it would not write means the entry is damaged, and a
	 * damaged entry cannot show what the session handed off: one such line makes the whole entry
	 * unreadable, never a partial base.
	 *
	 * @param WC_Order $order      The draft.
	 * @param mixed    $session_id The session's id; anything but a non-empty string has no lines.
	 * @return array|null Key => quantity; null when the entry is missing or unreadable.
	 */
	private static function handoff_lines( WC_Order $order, $session_id ) {
		if ( ! is_string( $session_id ) || '' === $session_id ) {
			return null;
		}

		$entry = Reign_Order_Writer::quote_entry( $order, 'handoff:' . $session_id );
		if ( null === $entry || empty( $entry['lines'] ) || ! is_array( $entry['lines'] ) ) {
			return null;
		}

		$by_key = array();
		foreach ( $entry['lines'] as $line ) {
			if ( ! is_array( $line )
				|| ! isset( $line['productId'], $line['variationId'], $line['quantity'] )
				|| ! is_int( $line['productId'] ) || $line['productId'] <= 0
				|| ! is_int( $line['variationId'] ) || $line['variationId'] < 0
				|| ! is_int( $line['quantity'] ) || $line['quantity'] <= 0 ) {
				return null;
			}

			$key            = $line['productId'] . '|' . $line['variationId'];
			$by_key[ $key ] = ( isset( $by_key[ $key ] ) ? $by_key[ $key ] : 0 ) + $line['quantity'];
		}

		return $by_key;
	}

	/**
	 * The draft's product lines summed by "<product id>|<variation id or 0>", the key pull() gives
	 * a cart line.
	 *
	 * @param WC_Order $order The draft.
	 * @return array Key => quantity.
	 */
	private static function draft_lines( WC_Order $order ): array {
		$by_key = array();
		foreach ( $order->get_items( 'line_item' ) as $item ) {
			if ( ! $item instanceof WC_Order_Item_Product ) {
				continue;
			}

			$key            = (int) $item->get_product_id() . '|' . (int) $item->get_variation_id();
			$by_key[ $key ] = ( isset( $by_key[ $key ] ) ? $by_key[ $key ] : 0 ) + (int) $item->get_quantity();
		}

		return $by_key;
	}

	/**
	 * Print the back-forward cache script on the cart page while the store is connected to Reign.
	 *
	 * WooCommerce drops no-store from cart pages for logged-out visitors, so the back-forward cache
	 * can keep them (includes/class-wc-cache-helper.php:84-98). The shopper leaves for Reign from the
	 * cart page, before any draft exists, and a restored page runs no PHP, so the script reloads it
	 * once and maybe_pull_on_cart() runs. It reads no session and loads no draft here. The script
	 * calls nothing at Reign and only reloads a restored page.
	 *
	 * @return void
	 */
	public static function print_bfcache_script() {
		if ( ! function_exists( 'is_cart' ) || ! is_cart() || ! Reign_Secrets::is_connected() ) {
			return;
		}

		wp_print_inline_script_tag( self::BFCACHE_SCRIPT );
	}

	/**
	 * This WooCommerce session's unpaid draft, while its current Reign session is open.
	 *
	 * @return WC_Order|null
	 */
	private static function open_draft() {
		$order = Reign_Draft_Order::current();
		if ( null === $order
			|| '' === (string) $order->get_meta( Reign_Keys::META_SESSION_ID )
			|| 'open' !== $order->get_meta( Reign_Keys::META_SESSION_STATE ) ) {
			return null;
		}

		return $order;
	}

	/**
	 * Whether the order belongs to the WooCommerce session of this request.
	 *
	 * @param WC_Order $order The order.
	 * @return bool
	 */
	private static function owned( WC_Order $order ): bool {
		return isset( WC()->session )
			&& (string) $order->get_meta( Reign_Keys::META_WC_SESSION ) === (string) WC()->session->get_customer_id();
	}

	/**
	 * The order received page of an order, with a signed return token.
	 *
	 * @param WC_Order $order The order.
	 * @return string
	 */
	private static function success_url( WC_Order $order ): string {
		$loaded = wc_get_order( $order->get_id() );

		return Reign_Payload::success_url( $loaded instanceof WC_Order ? $loaded : $order, time() + self::SUCCESS_TOKEN_SECONDS );
	}

	/**
	 * Send the shopper to a page on this site and end the request.
	 *
	 * @param string $url The page.
	 * @return void This never returns.
	 */
	private static function go( $url ) {
		wp_safe_redirect( $url );
		exit;
	}
}
