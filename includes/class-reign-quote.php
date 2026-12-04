<?php
/**
 * Answers checkout's signed POST reign/v1/quote with WooCommerce's own prices.
 *
 * A WC_Cart is rebuilt from the draft's products at the requested quantities, takes the draft's
 * coupons again, is priced for the requested address and shipping rate, and the answer reads the
 * cart's getters. The draft is then rewritten from that same cart and its stock hold renewed, so the
 * order WooCommerce completes equals the quote checkout charges.
 *
 * The draft's lines and totals are written only after the cart gave a full answer, so a refused quote
 * leaves the draft at the last good quote, which is what checkout keeps charging. The one thing that
 * moves on the way is the draft's coupon holds, let go while the cart prices and taken again after.
 *
 * A quote is a server call with no shopper, and it prices as the customer who built the draft, as the
 * store's own checkout prices that customer: member, wholesale and role prices read the current user,
 * and the draft records whether its customer was tax exempt. While the cart is built, answered and
 * saved, the current user is the draft's own customer id, never a value from the request, and the
 * user the request had is put back on every way out. The cart still runs in a guest session made
 * before that switch, so the quote never takes over the shopper's session, and a rule that reads the
 * shopper's session or cookies rather than the user still prices as a guest.
 *
 * A quote creates no WooCommerce session row, sends no cookie, never writes the user's persistent
 * cart and makes no call out of the site, so it answers well inside checkout's 4-second budget. Logs
 * carry the order id, session id, codes, totals and milliseconds, never an address, email or name.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Reign_Quote {

	/** Seconds a quote stays good, inside checkout's 24-hour ceiling. */
	const TTL = 1800;

	/** Most lines a request can name. */
	const MAX_LINES = 50;

	/** Largest quantity of a line. */
	const MAX_QUANTITY = 1000;

	/** Largest amount in cents, the limit of a Reign payment session. */
	const MAX_AMOUNT = 10000000;

	/** Most shipping rates checkout's parse takes. */
	const MAX_RATES = 50;

	/** Milliseconds above which a quote is logged as slow. */
	const SLOW_MS = 2000;

	/** A Reign checkout session id. */
	const SESSION_PATTERN = '/\Achs_[a-z2-7]{26}\z/';

	/** An order, product or variation id on the wire. */
	const ID_PATTERN = '/\A[1-9][0-9]{0,19}\z/';

	/**
	 * Capabilities that make a user staff: anyone holding one is never priced as, so a call from
	 * Reign never runs as them. Core's editing, user, plugin, theme and site capabilities, and
	 * WooCommerce's shop, order, product, coupon and report ones, so a custom staff role is caught by
	 * what it can do and not by its name.
	 */
	const STAFF_CAPABILITIES = array(
		'edit_posts',
		'edit_pages',
		'upload_files',
		'moderate_comments',
		'unfiltered_html',
		'manage_options',
		'list_users',
		'create_users',
		'edit_users',
		'promote_users',
		'delete_users',
		'activate_plugins',
		'install_plugins',
		'edit_plugins',
		'switch_themes',
		'edit_theme_options',
		'update_core',
		'import',
		'export',
		'manage_woocommerce',
		'view_woocommerce_reports',
		'edit_shop_orders',
		'edit_others_shop_orders',
		'edit_products',
		'edit_others_products',
		'edit_shop_coupons',
		'manage_product_terms',
	);

	/**
	 * One part of an address in its canonical form.
	 *
	 * Whitespace is exactly these six ASCII bytes and only ASCII letters change case, so other bytes
	 * pass unchanged and checkout computes the same hash: locale tables can make \s match bytes inside
	 * UTF-8 letters, and strtoupper() depends on the locale before PHP 8.2.
	 *
	 * @param mixed $value         The part.
	 * @param bool  $remove_spaces Whether whitespace goes away, or collapses to one space.
	 * @return string
	 */
	public static function canonical_part( $value, $remove_spaces ): string {
		$value = (string) preg_replace( '/[ \t\n\r\x0B\x0C]+/', $remove_spaces ? '' : ' ', (string) $value );

		return strtr( trim( $value, ' ' ), 'abcdefghijklmnopqrstuvwxyz', 'ABCDEFGHIJKLMNOPQRSTUVWXYZ' );
	}

	/**
	 * The canonical hash of an address, which binds a quote to the address it priced.
	 *
	 * @param mixed $address The address array; anything else reads as an empty address.
	 * @return string sha256: and 64 hex characters.
	 */
	public static function address_hash( $address ): string {
		$a     = is_array( $address ) ? $address : array();
		$parts = array();

		foreach ( array( 'country', 'state', 'postalCode', 'city' ) as $field ) {
			$value   = isset( $a[ $field ] ) && ( is_string( $a[ $field ] ) || is_int( $a[ $field ] ) || is_float( $a[ $field ] ) ) ? $a[ $field ] : '';
			$parts[] = self::canonical_part( $value, 'postalCode' === $field );
		}

		return 'sha256:' . hash( 'sha256', implode( "\n", $parts ) );
	}

	/**
	 * Read a quote request. Unknown keys are ignored.
	 *
	 * @param mixed $body The decoded JSON body.
	 * @return array|WP_Error The normalized request: sessionId, platformOrderId, currency,
	 *                        shippingAddress, billingAddress, lines (each with platformProductId,
	 *                        platformVariationId and quantity) and selectedRateId.
	 */
	public static function parse_request( $body ) {
		if ( ! is_array( $body ) ) {
			return self::invalid( 'body' );
		}

		if ( ! isset( $body['sessionId'] ) || ! is_string( $body['sessionId'] ) || 1 !== preg_match( self::SESSION_PATTERN, $body['sessionId'] ) ) {
			return self::invalid( 'sessionId' );
		}

		if ( ! isset( $body['platformOrderId'] ) || ! is_string( $body['platformOrderId'] ) || 1 !== preg_match( self::ID_PATTERN, $body['platformOrderId'] ) ) {
			return self::invalid( 'platformOrderId' );
		}

		if ( ! isset( $body['currency'] ) || ! is_string( $body['currency'] ) ) {
			return self::invalid( 'currency' );
		}

		if ( 'USD' !== $body['currency'] ) {
			return self::refusal( 'reign_quote_currency', 'The quote currency is not supported.', 400 );
		}

		if ( ! array_key_exists( 'shippingAddress', $body ) || ( null !== $body['shippingAddress'] && ! self::is_address( $body['shippingAddress'] ) ) ) {
			return self::invalid( 'shippingAddress' );
		}

		$billing = isset( $body['billingAddress'] ) ? $body['billingAddress'] : null;
		if ( null !== $billing && ! self::is_address( $billing ) ) {
			return self::invalid( 'billingAddress' );
		}

		$lines = self::parse_lines( isset( $body['lines'] ) ? $body['lines'] : null );
		if ( is_wp_error( $lines ) ) {
			return $lines;
		}

		$rate = isset( $body['selectedRateId'] ) ? $body['selectedRateId'] : null;
		if ( null !== $rate && ( ! is_string( $rate ) || '' === $rate || strlen( $rate ) > 128 ) ) {
			return self::invalid( 'selectedRateId' );
		}

		return array(
			'sessionId'       => $body['sessionId'],
			'platformOrderId' => $body['platformOrderId'],
			'currency'        => 'USD',
			'shippingAddress' => $body['shippingAddress'],
			'billingAddress'  => $billing,
			'lines'           => $lines,
			'selectedRateId'  => $rate,
		);
	}

	/**
	 * Answer a quote request whose callback signature passed.
	 *
	 * Checkout treats every answer but 200 and the OUT_OF_STOCK 409 as a failed quote and keeps the
	 * last good one.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function handle( WP_REST_Request $request ) {
		$started = microtime( true );

		$req = self::parse_request( json_decode( (string) $request->get_body(), true ) );
		if ( is_wp_error( $req ) ) {
			return self::refused( 0, $req );
		}

		$order_id = (int) $req['platformOrderId'];

		// The key comes from the signature. Nothing signs the delivery header, so a new header on the
		// same signed body is the same delivery.
		$key = Reign_Rest::replay_key( $request );
		if ( '' !== $key ) {
			if ( Reign_Rest::delivery_seen( $key ) ) {
				return self::refused( $order_id, self::refusal( 'reign_quote_replayed', 'This quote request has already been received.', 409 ) );
			}

			Reign_Rest::remember_delivery( $key );
		}

		try {
			$out = self::quote( $req );
		} catch ( Throwable $e ) {
			Reign_Logger::error(
				'reign_quote_failed',
				array(
					'order_id' => $order_id,
					'error'    => get_class( $e ),
				)
			);

			$out = self::refusal( 'reign_quote_failed', 'The quote could not be computed.', 500 );
		}

		$ms = (int) ( ( microtime( true ) - $started ) * 1000 );

		// The plugin's own code calls nobody, but a merchant's live-rate shipping plugin may.
		if ( $ms > self::SLOW_MS ) {
			Reign_Logger::warning(
				'reign_quote_slow',
				array(
					'order_id' => $order_id,
					'ms'       => $ms,
				)
			);
		}

		if ( is_wp_error( $out ) ) {
			return self::refused( $order_id, $out );
		}

		if ( $out instanceof WP_REST_Response ) {
			return $out;
		}

		Reign_Logger::info(
			'reign_quote_answered',
			array(
				'order_id'   => $order_id,
				'session_id' => $req['sessionId'],
				'total'      => $out['total'],
				'ms'         => $ms,
			)
		);

		$response = new WP_REST_Response( $out, 200 );
		$response->header( 'Cache-Control', 'no-store' );

		return $response;
	}

	/**
	 * The refusal of a request that cannot be read.
	 *
	 * @param string $field The field that failed.
	 * @return WP_Error
	 */
	private static function invalid( $field ): WP_Error {
		return new WP_Error(
			'reign_quote_invalid',
			'The quote request is not valid.',
			array(
				'status' => 400,
				'field'  => $field,
			)
		);
	}

	/**
	 * A refusal with a status.
	 *
	 * @param string $code    The code.
	 * @param string $message A short text.
	 * @param int    $status  The HTTP status.
	 * @return WP_Error
	 */
	private static function refusal( $code, $message, $status ): WP_Error {
		return new WP_Error( $code, $message, array( 'status' => $status ) );
	}

	/**
	 * Log a refusal and give it back.
	 *
	 * @param int      $order_id The order id, 0 when the request names none.
	 * @param WP_Error $error    The refusal.
	 * @return WP_Error
	 */
	private static function refused( $order_id, WP_Error $error ): WP_Error {
		$data = $error->get_error_data();

		Reign_Logger::warning(
			'reign_quote_refused',
			array(
				'order_id' => $order_id,
				'code'     => $error->get_error_code(),
				'status'   => is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 0,
			)
		);

		return $error;
	}

	/**
	 * Whether a value is an address the request can carry.
	 *
	 * @param mixed $address The value.
	 * @return bool
	 */
	private static function is_address( $address ): bool {
		if ( ! is_array( $address ) || ! isset( $address['country'] ) || ! is_string( $address['country'] ) || strlen( $address['country'] ) > 64 ) {
			return false;
		}

		foreach ( array( 'state', 'postalCode', 'city' ) as $field ) {
			if ( isset( $address[ $field ] ) && ( ! is_string( $address[ $field ] ) || strlen( $address[ $field ] ) > 255 ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Read the lines of a request.
	 *
	 * @param mixed $lines The value of lines.
	 * @return array|WP_Error The lines, each with platformProductId, platformVariationId (null when
	 *                        absent) and quantity.
	 */
	private static function parse_lines( $lines ) {
		if ( ! is_array( $lines ) || array_values( $lines ) !== $lines || array() === $lines || count( $lines ) > self::MAX_LINES ) {
			return self::invalid( 'lines' );
		}

		$out  = array();
		$seen = array();
		foreach ( $lines as $line ) {
			if ( ! is_array( $line ) ) {
				return self::invalid( 'lines' );
			}

			$product   = isset( $line['platformProductId'] ) ? $line['platformProductId'] : null;
			$variation = isset( $line['platformVariationId'] ) ? $line['platformVariationId'] : null;
			$quantity  = isset( $line['quantity'] ) ? $line['quantity'] : null;

			if ( ! is_string( $product ) || 1 !== preg_match( self::ID_PATTERN, $product ) ) {
				return self::invalid( 'lines' );
			}

			if ( null !== $variation && ( ! is_string( $variation ) || 1 !== preg_match( self::ID_PATTERN, $variation ) ) ) {
				return self::invalid( 'lines' );
			}

			if ( ! is_int( $quantity ) || $quantity < 1 || $quantity > self::MAX_QUANTITY ) {
				return self::invalid( 'lines' );
			}

			$key = $product . '|' . (string) $variation;
			if ( isset( $seen[ $key ] ) ) {
				return self::invalid( 'lines' );
			}
			$seen[ $key ] = true;

			$out[] = array(
				'platformProductId'   => $product,
				'platformVariationId' => $variation,
				'quantity'            => $quantity,
			);
		}

		return $out;
	}

	/**
	 * Price a request. The session binds the call to the order.
	 *
	 * @param array $req The normalized request.
	 * @return array|WP_REST_Response|WP_Error The answer, the out of stock answer, or a refusal.
	 */
	private static function quote( array $req ) {
		$order = wc_get_order( (int) $req['platformOrderId'] );
		if ( ! $order instanceof WC_Order || 'shop_order' !== $order->get_type()
			|| ! Reign_Order_Lookup::has_meta_value( $order, Reign_Keys::META_SESSION, $req['sessionId'] ) ) {
			return self::refusal( 'reign_quote_unknown_order', 'The order is not known.', 404 );
		}

		if ( $req['sessionId'] !== (string) $order->get_meta( Reign_Keys::META_SESSION_ID ) ) {
			return self::refusal( 'reign_quote_session_superseded', 'A newer session replaced this one.', 409 );
		}

		// Rewriting a draft's items while another path completes it would delete a paid order's lines,
		// so a quote takes the one lock every path that writes the draft takes.
		$lock  = Reign_Order_Writer::lock_name( $order->get_id() );
		$token = Reign_Lock::acquire( $lock );
		if ( false === $token ) {
			return self::refusal( 'reign_quote_busy', 'The order is busy.', 409 );
		}

		try {
			return self::quote_locked( $req, $order->get_id() );
		} finally {
			Reign_Lock::release( $lock, $token );
		}
	}

	/**
	 * Price a request while holding the order lock.
	 *
	 * @param array $req      The normalized request.
	 * @param int   $order_id The order id.
	 * @return array|WP_REST_Response|WP_Error The answer, the out of stock answer, or a refusal.
	 */
	private static function quote_locked( array $req, $order_id ) {
		// The store's currency or decimals can change after the hand-off, and the request's currency
		// says nothing about the store's. Eligibility's own checks decide, so the two cannot differ.
		if ( '' !== Reign_Eligibility::money_refusal() ) {
			return self::refusal( 'reign_quote_currency', 'The store currency is not supported.', 422 );
		}

		$order = Reign_Order_Lookup::fresh( $order_id );
		if ( null === $order || 'checkout-draft' !== $order->get_status() || '' !== (string) $order->get_meta( Reign_Keys::META_ORDER_ID ) ) {
			return self::refusal( 'reign_quote_order_closed', 'The order is closed.', 409 );
		}

		if ( $req['sessionId'] !== (string) $order->get_meta( Reign_Keys::META_SESSION_ID ) ) {
			return self::refusal( 'reign_quote_session_superseded', 'A newer session replaced this one.', 409 );
		}

		if ( 'expired' === $order->get_meta( Reign_Keys::META_SESSION_STATE ) ) {
			return self::refusal( 'reign_quote_session_expired', 'The session has expired.', 409 );
		}

		// A fixed session keeps the prices it opened with.
		if ( 'fixed' === $order->get_meta( Reign_Keys::META_PRICING_MODE ) ) {
			return self::refusal( 'reign_quote_fixed_pricing', 'This session has fixed pricing.', 409 );
		}

		$matched = self::match_lines( $order, $req['lines'] );
		if ( is_wp_error( $matched ) ) {
			return $matched;
		}

		$short = self::short_line( $order, $matched );
		if ( null !== $short ) {
			return self::out_of_stock( $short );
		}

		if ( ! self::address_accepted( $req ) ) {
			return self::address_refused();
		}

		// WooCommerce counts every hold against a coupon's usage limit, the draft's own included, so
		// a coupon with a limit of 1 would stop applying when the cart below applies it again.
		Reign_Draft_Order::release_coupons( $order );

		// The quote runs as a guest, whoever the request's own user is, and build_cart() then makes the
		// draft's customer the current user when may_price_as() allows it, so the cart prices as the
		// store's own checkout prices that customer. The request's user goes back on every way out below.
		$user_id = get_current_user_id();

		try {
			wp_set_current_user( 0 );

			$cart = self::build_cart( $order, $matched, $req );
			if ( is_wp_error( $cart ) ) {
				return $cart;
			}

			// Only the calculated cart knows whether it needs shipping.
			if ( ! self::shipping_country_accepted( $cart, $req ) ) {
				return self::address_refused();
			}

			$answer = self::answer( $cart, $req, $matched );
			if ( is_wp_error( $answer ) ) {
				return $answer;
			}

			$saved = self::save_draft( $order, $cart, $req, $answer, $matched );

			return true === $saved ? $answer : $saved;
		} finally {
			// First, so that every exit of the try, a refusal and a throw included, gives the user back
			// before anything else here runs.
			wp_set_current_user( $user_id );

			// A failed hold is logged and never answered. Refusing would not help: the last good quote
			// already carries the discount and checkout keeps charging it.
			if ( is_wp_error( Reign_Draft_Order::hold_coupons( $order ) ) ) {
				Reign_Logger::warning( 'reign_quote_coupon_hold_failed', array( 'order_id' => $order->get_id() ) );
			}
		}
	}

	/**
	 * Find each requested line among the draft's items. Hosted checkout only lowers or removes the
	 * lines it received, so a line the draft does not hold is refused, and an item the request leaves
	 * out is dropped by the rewrite.
	 *
	 * @param WC_Order $order The draft.
	 * @param array    $lines The request's lines.
	 * @return array|WP_Error In request order, each with line, item, product and quantity.
	 */
	private static function match_lines( WC_Order $order, array $lines ) {
		$items = array();
		foreach ( $order->get_items( 'line_item' ) as $item ) {
			if ( $item instanceof WC_Order_Item_Product ) {
				$items[ $item->get_product_id() . '|' . $item->get_variation_id() ] = $item;
			}
		}

		$matched = array();
		foreach ( $lines as $line ) {
			$key = $line['platformProductId'] . '|' . ( null === $line['platformVariationId'] ? '0' : $line['platformVariationId'] );
			if ( ! isset( $items[ $key ] ) ) {
				return self::refusal( 'reign_quote_unknown_line', 'A line is not in the order.', 400 );
			}

			$product = $items[ $key ]->get_product();
			if ( ! $product instanceof WC_Product ) {
				return self::refusal( 'reign_quote_line_refused', 'A line cannot be bought.', 422 );
			}

			$matched[] = array(
				'line'     => $line,
				'item'     => $items[ $key ],
				'product'  => $product,
				'quantity' => $line['quantity'],
			);
		}

		return $matched;
	}

	/**
	 * The first line the store cannot supply.
	 *
	 * The formula of WC_Cart::check_cart_item_stock() (includes/class-wc-cart.php:882-928), with this
	 * draft's own hold left out, because the draft's hold is the stock it is asking about
	 * (wc_get_held_stock_quantity(), includes/wc-stock-functions.php:422).
	 *
	 * @param WC_Order $order   The draft.
	 * @param array    $matched The matched lines.
	 * @return array|null Null when every line can be supplied, else its line and what is available.
	 */
	private static function short_line( WC_Order $order, array $matched ) {
		$required = array();
		foreach ( $matched as $m ) {
			if ( $m['product']->managing_stock() && ! $m['product']->backorders_allowed() ) {
				$id              = $m['product']->get_stock_managed_by_id();
				$required[ $id ] = ( isset( $required[ $id ] ) ? $required[ $id ] : 0 ) + $m['quantity'];
			}
		}

		foreach ( $matched as $m ) {
			$product = $m['product'];

			if ( ! $product->is_in_stock() ) {
				return array(
					'line'      => $m['line'],
					'available' => 0,
				);
			}

			if ( $product->managing_stock() && ! $product->backorders_allowed() ) {
				$available = (int) $product->get_stock_quantity() - (int) wc_get_held_stock_quantity( $product, $order->get_id() );

				if ( $available < $required[ $product->get_stock_managed_by_id() ] ) {
					return array(
						'line'      => $m['line'],
						'available' => max( 0, $available ),
					);
				}
			}
		}

		return null;
	}

	/**
	 * The answer for a short line. It is a response of its own because a WP_Error would nest the fields
	 * under data, which checkout's parse does not read.
	 *
	 * @param array $short What short_line() found.
	 * @return WP_REST_Response
	 */
	private static function out_of_stock( array $short ): WP_REST_Response {
		$response = new WP_REST_Response(
			array(
				'code'                => 'OUT_OF_STOCK',
				'platformProductId'   => $short['line']['platformProductId'],
				'platformVariationId' => $short['line']['platformVariationId'],
				'available'           => (int) $short['available'],
			),
			409
		);
		$response->header( 'Cache-Control', 'no-store' );

		return $response;
	}

	/**
	 * Load a cart for a server call with no shopper, so that it creates no WooCommerce session row,
	 * sends no cookie, touches no persistent cart and does not geolocate.
	 *
	 * REST requests are not front-end requests, so WooCommerce has not loaded a cart
	 * (includes/class-woocommerce.php:713-714, :1013-1015). wc_load_cart()
	 * (includes/wc-core-functions.php:2539-2552) builds the session, a session customer and the cart.
	 * A new session customer looks up the default location, which calls outside IP services when that
	 * option is geolocation (includes/data-stores/class-wc-customer-data-store-session.php:143,
	 * :152-158, wc-core-functions.php:1224-1256, includes/class-wc-geolocation.php:108-142, :204-210).
	 *
	 * Adding to a cart fires woocommerce_set_cart_cookies (includes/class-wc-cart-session.php:93,
	 * :396-406, :569-595), which would mark the session as having a cookie, and save_data() then writes
	 * a row at shutdown (includes/class-wc-session-handler.php:91, :94, :340-351, :551-578).
	 *
	 * The current user is not set here, and never before this runs. A session made for a logged in user
	 * takes the user's id and reads the user's own session row, which holds the cart the shopper keeps
	 * on the store, so the session and its customer are made as a guest's, and build_cart() makes the
	 * draft's customer the current user once they exist. That user is why the persistent cart is turned
	 * off for the rest of the request: WooCommerce rewrites a user's persistent cart on every change of
	 * the cart (WC_Cart_Session::persistent_cart_update()), and the quote's cart must never replace the
	 * one the shopper keeps.
	 *
	 * @return void
	 */
	private static function isolate_session() {
		add_filter( 'woocommerce_set_cookie_enabled', '__return_false' );
		add_filter( 'woocommerce_persistent_cart_enabled', '__return_false' );

		add_filter( 'pre_option_woocommerce_default_customer_address', array( __CLASS__, 'base_customer_address' ) );
		wc_load_cart();
		remove_filter( 'pre_option_woocommerce_default_customer_address', array( __CLASS__, 'base_customer_address' ) );

		if ( WC()->session instanceof WC_Session_Handler ) {
			remove_action( 'woocommerce_set_cart_cookies', array( WC()->session, 'set_customer_session_cookie' ), 10 );
			remove_action( 'shutdown', array( WC()->session, 'save_data' ), 20 );
		}

		// The cart's first load from the session runs here, as the request's own user: that load reads and clears
		// the current user's "merge the saved cart after login" flag, which must stay the customer's.
		WC()->cart->get_cart();
	}

	/**
	 * The default customer address while a quote loads its cart: the store's base, never a lookup.
	 *
	 * @return string
	 */
	public static function base_customer_address(): string {
		return 'base';
	}

	/**
	 * The address a quote prices. WooCommerce's country and state codes are uppercase, and a state the
	 * country lists is priced and stored as its code, as the store's own checkout stores it.
	 *
	 * @param array $req The normalized request.
	 * @return array country, state, postalCode and city; all empty for a null shippingAddress.
	 */
	private static function priced_address( array $req ): array {
		$a       = is_array( $req['shippingAddress'] ) ? $req['shippingAddress'] : array();
		$country = self::canonical_part( isset( $a['country'] ) ? $a['country'] : '', false );
		$state   = self::canonical_part( isset( $a['state'] ) ? $a['state'] : '', false );
		$code    = self::state_code( $country, $state );

		return array(
			'country'    => $country,
			'state'      => null === $code ? $state : $code,
			'postalCode' => trim( isset( $a['postalCode'] ) ? (string) $a['postalCode'] : '' ),
			'city'       => trim( isset( $a['city'] ) ? (string) $a['city'] : '' ),
		);
	}

	/**
	 * A state as the store's checkout reads it: a name or a code, in any case, stands for the code
	 * (includes/class-wc-checkout.php:986-1001).
	 *
	 * @param string $country The priced country.
	 * @param string $state   The state in its canonical form.
	 * @return string|null The state to price, unchanged when it is empty or the country lists no
	 *                     states; null when the country lists states and this is none of them.
	 */
	private static function state_code( $country, $state ) {
		if ( '' === $state ) {
			return '';
		}

		$states = WC()->countries->get_states( $country );
		if ( ! is_array( $states ) || array() === $states ) {
			return $state;
		}

		$valid = array_map( 'wc_strtoupper', array_flip( array_map( 'wc_strtoupper', $states ) ) );
		$upper = wc_strtoupper( $state );
		if ( isset( $valid[ $upper ] ) ) {
			return $valid[ $upper ];
		}

		return in_array( $upper, $valid, true ) ? $upper : null;
	}

	/**
	 * Whether the store's checkout would take the address whatever the cart holds: a country it sells
	 * to, a state the country lists, and a state wherever the country requires one (the state rules
	 * are includes/class-wc-checkout.php:986-1009). Reign charges what the quote prices, so a quote
	 * for any other address would sell what the store itself refuses.
	 *
	 * @param array $req The normalized request.
	 * @return bool True for a null shippingAddress, which has nothing to check.
	 */
	private static function address_accepted( array $req ): bool {
		if ( ! is_array( $req['shippingAddress'] ) ) {
			return true;
		}

		$a       = self::priced_address( $req );
		$allowed = WC()->countries->get_allowed_countries();
		if ( ! isset( $allowed[ $a['country'] ] ) ) {
			return false;
		}

		if ( '' === $a['state'] ) {
			$fields = WC()->countries->get_address_fields( $a['country'], 'shipping_' );

			return empty( $fields['shipping_state']['required'] );
		}

		return null !== self::state_code( $a['country'], $a['state'] );
	}

	/**
	 * Whether the store's checkout would ship this cart to the address. A country can be one the store
	 * sells to and does not ship to, and a cart that needs no shipping may go to it.
	 *
	 * @param WC_Cart $cart The calculated cart.
	 * @param array   $req  The normalized request.
	 * @return bool True for a null shippingAddress, which has nothing to check.
	 */
	private static function shipping_country_accepted( WC_Cart $cart, array $req ): bool {
		if ( ! is_array( $req['shippingAddress'] ) || ! $cart->needs_shipping() ) {
			return true;
		}

		$a         = self::priced_address( $req );
		$countries = WC()->countries->get_shipping_countries();

		return isset( $countries[ $a['country'] ] );
	}

	/**
	 * The refusal of an address. Hosted checkout reads it as a failed quote, like any other refusal.
	 *
	 * @return WP_Error
	 */
	private static function address_refused(): WP_Error {
		return self::refusal( 'reign_quote_address_refused', 'The store does not accept the address.', 422 );
	}

	/**
	 * The variation attributes of an item, as add_to_cart() needs them.
	 *
	 * An "any" attribute reads empty on the variation (wc_get_product_variation_attributes(),
	 * includes/wc-product-functions.php:1194), and add_to_cart() refuses a variation whose "any"
	 * attribute is missing (includes/class-wc-cart.php:1224-1310). Checkout stores the chosen value on
	 * the item under the key without attribute_ (includes/class-wc-order-item-product.php:238-244).
	 *
	 * @param WC_Order_Item_Product $item The item.
	 * @return array
	 */
	private static function variation_for( WC_Order_Item_Product $item ): array {
		$variation_id = (int) $item->get_variation_id();
		if ( 0 === $variation_id ) {
			return array();
		}

		$attributes = wc_get_product_variation_attributes( $variation_id );
		foreach ( $attributes as $key => $value ) {
			if ( '' === (string) $value ) {
				$attributes[ $key ] = (string) $item->get_meta( substr( $key, strlen( 'attribute_' ) ) );
			}
		}

		return $attributes;
	}

	/**
	 * Whether a quote may be priced as this draft customer.
	 *
	 * Only a plain customer qualifies. A call from Reign never runs as anyone who can edit content or
	 * manage the site or the shop, so a draft an administrator or shop manager placed is priced as a
	 * guest. Member, wholesale and role prices are given to customer roles, which hold none of
	 * STAFF_CAPABILITIES.
	 *
	 * @param int $user_id The draft's customer id.
	 * @return bool
	 */
	public static function may_price_as( int $user_id ): bool {
		if ( $user_id <= 0 || false === get_userdata( $user_id ) ) {
			return false;
		}

		foreach ( self::STAFF_CAPABILITIES as $capability ) {
			if ( user_can( $user_id, $capability ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Rebuild the cart from the draft for the request, and price it.
	 *
	 * A draft whose customer still exists makes that customer the current user from the switch on,
	 * when this throws or refuses after it as well, and quote_locked() puts the request's user back.
	 *
	 * @param WC_Order $order   The draft.
	 * @param array    $matched The matched lines.
	 * @param array    $req     The normalized request.
	 * @return WC_Cart|WP_Error
	 */
	private static function build_cart( WC_Order $order, array $matched, array $req ) {
		// A fee or rate callback that applies only on the checkout must see the quote as the checkout,
		// or the store would charge what the quote left out. WooCommerce defines this before it
		// calculates a checkout (includes/class-wc-checkout.php:1381), and is_checkout() reads it
		// (includes/wc-conditional-functions.php:133).
		wc_maybe_define_constant( 'WOOCOMMERCE_CHECKOUT', true );

		self::isolate_session();

		// The cart is priced for the customer who built the draft, as the store's own checkout priced it.
		// A tax exempt customer is priced with no tax, and the draft records whether its customer was
		// exempt. A member, wholesale or role price reads the current user, so the draft's own customer
		// id becomes the current user, never an id from the request, and only if that user still exists.
		// Both come after isolate_session(), so the session and its customer are this request's own
		// guest ones and never the user's. quote_locked() puts the request's user back.
		WC()->customer->set_is_vat_exempt( 'yes' === $order->get_meta( 'is_vat_exempt' ) );

		$customer_id = (int) $order->get_customer_id();
		if ( self::may_price_as( $customer_id ) ) {
			wp_set_current_user( $customer_id );
		}

		$cart = WC()->cart;
		$cart->empty_cart( false );

		// A virtual cart never calculates packages, so packages left by an earlier cart would be
		// answered as this cart's rates. The reset does not rely on empty_cart() doing it
		// (includes/class-wc-cart.php:720), because the plugin also supports older WooCommerce.
		WC()->shipping()->reset_shipping();

		foreach ( array( 'chosen_shipping_methods', 'previous_shipping_methods', 'shipping_method_counts' ) as $key ) {
			WC()->session->set( $key, null );
		}

		// Whichever address the store taxes by, it is the priced one. The email is for per-customer
		// coupon limits. This customer is never written to the draft.
		$a = self::priced_address( $req );
		WC()->customer->set_shipping_location( $a['country'], $a['state'], $a['postalCode'], $a['city'] );
		WC()->customer->set_billing_location( $a['country'], $a['state'], $a['postalCode'], $a['city'] );
		WC()->customer->set_billing_email( $order->get_billing_email() );

		// One calculation per line would not fit the budget on a 50-line cart
		// (includes/class-wc-cart.php:133).
		remove_action( 'woocommerce_add_to_cart', array( $cart, 'calculate_totals' ), 20 );
		try {
			foreach ( $matched as $m ) {
				$added = $cart->add_to_cart( $m['item']->get_product_id(), $m['quantity'], $m['item']->get_variation_id(), self::variation_for( $m['item'] ) );
				if ( false === $added ) {
					wc_clear_notices();

					return self::refusal( 'reign_quote_line_refused', 'A line cannot be bought.', 422 );
				}
			}
		} finally {
			add_action( 'woocommerce_add_to_cart', array( $cart, 'calculate_totals' ), 20, 0 );
		}

		// WC_Discounts judges a minimum or maximum spend by the cart's subtotal
		// (includes/class-wc-discounts.php:735, :768, :1203), which stays 0 until the cart is
		// calculated, so the first coupon would be judged against an empty cart. A coupon WooCommerce
		// does not accept for this cart, a minimum spend after a lowered quantity for example, is
		// dropped, as its own checkout would drop it.
		$codes = $order->get_coupon_codes();
		if ( array() !== $codes ) {
			$cart->calculate_totals();
		}
		foreach ( $codes as $code ) {
			$cart->apply_coupon( $code );
		}

		$changed = self::pass_changed_the_method( $cart );

		// On a session's first sight of a package's rates WooCommerce replaces the chosen method with
		// its default (wc_get_chosen_shipping_method_for_package(), includes/wc-cart-functions.php:452-492,
		// :591-605), so the requested rate is chosen after a first pass has shown the rates.
		$rate_id  = $req['selectedRateId'];
		$packages = WC()->shipping()->get_packages();
		$chosen   = WC()->session->get( 'chosen_shipping_methods' );

		// Hosted checkout names no rate for a fresh hand-off cart, and the store's own checkout keeps the
		// method the shopper chose in the cart, so a quote that names none asks for the rate the draft
		// holds. It is chosen below as a sent rate is, so a pass of its own taxes the items for it.
		if ( null === $rate_id && isset( $packages[0]['rates'] ) && is_array( $packages[0]['rates'] ) ) {
			$rate_id = self::draft_rate_id( $order, $packages[0]['rates'] );
		}

		if ( null !== $rate_id && isset( $packages[0]['rates'][ $rate_id ] ) && ( ! isset( $chosen[0] ) || $rate_id !== $chosen[0] ) ) {
			WC()->session->set( 'chosen_shipping_methods', array( 0 => $rate_id ) );
			$changed = self::pass_changed_the_method( $cart );
		}

		// WooCommerce taxes the items before it calculates shipping (includes/class-wc-cart-totals.php:154-155),
		// and a chosen local pickup makes the store's base the taxable address
		// (includes/class-wc-customer.php:198). A pass that changed the method taxed its items for the
		// method before it, so the answer would show one method and charge the tax of another.
		if ( $changed ) {
			$cart->calculate_totals();
		}

		wc_clear_notices();

		return $cart;
	}

	/**
	 * Calculate the cart once.
	 *
	 * @param WC_Cart $cart The cart.
	 * @return bool Whether the pass changed the chosen shipping methods.
	 */
	private static function pass_changed_the_method( WC_Cart $cart ): bool {
		$before = WC()->session->get( 'chosen_shipping_methods' );

		$cart->calculate_totals();

		return WC()->session->get( 'chosen_shipping_methods' ) !== $before;
	}

	/**
	 * The package's rate that made the draft's one shipping item.
	 *
	 * WooCommerce keeps a rate's method, instance and label on the shipping item but not the rate's
	 * id (WC_Checkout::create_order_shipping_lines()), so the rate is found by its method and
	 * instance. A table rate method or the blocks pickup locations give one method and instance
	 * several rates, and then the label tells them apart.
	 *
	 * @param WC_Order $order The draft.
	 * @param array    $rates The package's rates, by rate id.
	 * @return string|null The rate id, or null when no single offered rate is the draft's.
	 */
	private static function draft_rate_id( WC_Order $order, array $rates ): ?string {
		$items = $order->get_items( 'shipping' );
		$item  = 1 === count( $items ) ? reset( $items ) : null;
		if ( ! $item instanceof WC_Order_Item_Shipping || '' === (string) $item->get_method_id() ) {
			return null;
		}

		$candidates = array();
		foreach ( $rates as $rate ) {
			if ( $rate instanceof WC_Shipping_Rate
				&& (string) $rate->get_method_id() === (string) $item->get_method_id()
				&& (string) $rate->get_instance_id() === (string) $item->get_instance_id() ) {
				$candidates[] = $rate;
			}
		}

		if ( count( $candidates ) > 1 ) {
			$labelled = array();
			foreach ( $candidates as $rate ) {
				if ( (string) $rate->get_label() === (string) $item->get_method_title() ) {
					$labelled[] = $rate;
				}
			}
			$candidates = $labelled;
		}

		return 1 === count( $candidates ) ? (string) $candidates[0]->get_id() : null;
	}

	/**
	 * The answer, read from the calculated cart, in the shape checkout's strict parse accepts.
	 *
	 * @param WC_Cart $cart    The calculated cart.
	 * @param array   $req     The normalized request.
	 * @param array   $matched The matched lines.
	 * @return array|WP_Error
	 */
	private static function answer( WC_Cart $cart, array $req, array $matched ) {
		$lines = self::answer_lines( $cart, $matched );
		if ( is_wp_error( $lines ) ) {
			return $lines;
		}

		// A cart with a negative fee is not eligible: checkout's parse has no negative part.
		foreach ( $cart->get_fees() as $fee ) {
			if ( (float) $fee->amount < 0 ) {
				return self::refusal( 'reign_quote_negative_fee', 'The cart carries a negative fee.', 422 );
			}
		}

		$discount = Reign_Money::to_minor( $cart->get_discount_total() );
		$fees     = Reign_Money::to_minor( $cart->get_fee_total() );
		$tax      = Reign_Money::to_minor( $cart->get_total_tax() );
		$total    = Reign_Money::to_minor( $cart->get_total( 'edit' ) );

		$shipping = self::answer_shipping( $cart );
		if ( is_wp_error( $shipping ) ) {
			return $shipping;
		}

		// WooCommerce's total is what Reign charges, and the cent or two of rounding goes into tax, so
		// the parts sum exactly to the total.
		$line_totals = array_column( $lines, 'lineTotal' );
		$parts       = Reign_Payload::balance_parts(
			array(
				'line_totals' => $line_totals,
				'fee_lines'   => count( $cart->get_fees() ),
				'discount'    => $discount,
				'shipping'    => $shipping['amount'],
				'fees'        => $fees,
				'tax'         => $tax,
				'total'       => $total,
			)
		);
		if ( is_wp_error( $parts ) ) {
			$data = $parts->get_error_data();

			Reign_Logger::error(
				'reign_quote_totals_mismatch',
				array(
					'order_id' => (int) $req['platformOrderId'],
					'sum'      => $data['sum'],
					'total'    => $data['total'],
				)
			);

			return self::refusal( 'reign_quote_totals_mismatch', 'The cart totals do not add up.', 422 );
		}

		$tax = (int) $parts['tax'];

		foreach ( array_merge( $line_totals, array( $discount, $fees, $tax ) ) as $amount ) {
			if ( $amount < 0 || $amount > self::MAX_AMOUNT ) {
				return self::refusal( 'reign_quote_amount_out_of_range', 'An amount is out of range.', 422 );
			}
		}

		if ( $total < 1 || $total > self::MAX_AMOUNT ) {
			return self::refusal( 'reign_quote_amount_out_of_range', 'An amount is out of range.', 422 );
		}

		return array(
			'quoteId'     => 'q_' . rtrim( strtr( base64_encode( random_bytes( 18 ) ), '+/', '-_' ), '=' ),
			'currency'    => 'USD',
			'addressHash' => self::address_hash( $req['shippingAddress'] ),
			'lines'       => $lines,
			'discount'    => $discount,
			'fees'        => $fees,
			'tax'         => $tax,
			'shipping'    => array(
				'selectedRateId' => $shipping['selectedRateId'],
				'rates'          => $shipping['rates'],
			),
			'total'       => $total,
			'expiresAt'   => gmdate( 'Y-m-d\TH:i:s\Z', time() + self::TTL ),
		);
	}

	/**
	 * The answer's lines. lineTotal is the line before coupons and before tax
	 * (includes/class-wc-cart-totals.php:759-781), and unitPrice is its nearest cent per unit.
	 *
	 * @param WC_Cart $cart    The calculated cart.
	 * @param array   $matched The matched lines.
	 * @return array|WP_Error
	 */
	private static function answer_lines( WC_Cart $cart, array $matched ) {
		$contents = array_values( $cart->get_cart() );
		if ( count( $contents ) !== count( $matched ) ) {
			return self::refusal( 'reign_quote_line_refused', 'A line cannot be bought.', 422 );
		}

		$lines = array();
		foreach ( $matched as $index => $m ) {
			$cart_item = $contents[ $index ];

			if ( (int) $cart_item['product_id'] !== (int) $m['item']->get_product_id()
				|| (int) $cart_item['variation_id'] !== (int) $m['item']->get_variation_id() ) {
				return self::refusal( 'reign_quote_line_refused', 'A line cannot be bought.', 422 );
			}

			$q = $m['quantity'];
			if ( (int) $cart_item['quantity'] !== $q ) {
				return self::refusal( 'reign_quote_quantity_changed', 'A line cannot be bought at that quantity.', 422 );
			}

			$line_total = Reign_Money::to_minor( $cart_item['line_subtotal'] );

			$lines[] = array(
				'platformProductId'   => $m['line']['platformProductId'],
				'platformVariationId' => $m['line']['platformVariationId'],
				'quantity'            => $q,
				'unitPrice'           => intdiv( $line_total * 2 + $q, $q * 2 ),
				'lineTotal'           => $line_total,
			);
		}

		return $lines;
	}

	/**
	 * The answer's shipping: the rates of the one package, and the chosen one.
	 *
	 * @param WC_Cart $cart The calculated cart.
	 * @return array|WP_Error selectedRateId, rates and amount, the selected rate's amount or 0.
	 */
	private static function answer_shipping( WC_Cart $cart ) {
		$packages = WC()->shipping()->get_packages();
		if ( count( $packages ) > 1 ) {
			return self::refusal( 'reign_quote_multiple_packages', 'The cart ships in more than one package.', 422 );
		}

		$package_rates = isset( $packages[0]['rates'] ) && is_array( $packages[0]['rates'] ) ? $packages[0]['rates'] : array();

		// WooCommerce's own checkout refuses such an order, and answering no rates would let checkout
		// drop the shipping address.
		if ( $cart->needs_shipping() && array() === $package_rates ) {
			return self::refusal( 'reign_quote_no_shipping', 'No shipping rate covers the address.', 422 );
		}

		if ( count( $package_rates ) > self::MAX_RATES ) {
			return self::refusal( 'reign_quote_rate_invalid', 'A shipping rate is not valid.', 422 );
		}

		$rates   = array();
		$amounts = array();
		foreach ( $package_rates as $rate ) {
			$id     = (string) $rate->get_id();
			$amount = Reign_Money::to_minor( $rate->get_cost() );

			// Checkout sends the id back to pick the rate, so an id the gateway's own rule flags cannot be
			// renamed the way a label is.
			if ( '' === $id || strlen( $id ) > 128 || isset( $amounts[ $id ] ) || $amount < 0 || $amount > self::MAX_AMOUNT
				|| Reign_Card_Scan::holds_luhn_run( $id ) ) {
				return self::refusal( 'reign_quote_rate_invalid', 'A shipping rate is not valid.', 422 );
			}

			$amounts[ $id ] = $amount;
			$rates[]        = array(
				'id'     => $id,
				'label'  => self::rate_label( $rate, $id ),
				'amount' => $amount,
			);
		}

		if ( array() === $rates ) {
			return array(
				'selectedRateId' => null,
				'rates'          => array(),
				'amount'         => 0,
			);
		}

		$chosen   = WC()->session->get( 'chosen_shipping_methods' );
		$selected = is_array( $chosen ) && isset( $chosen[0] ) ? (string) $chosen[0] : '';
		if ( ! isset( $amounts[ $selected ] ) ) {
			return self::refusal( 'reign_quote_rate_invalid', 'A shipping rate is not valid.', 422 );
		}

		return array(
			'selectedRateId' => $selected,
			'rates'          => $rates,
			'amount'         => $amounts[ $selected ],
		);
	}

	/**
	 * A rate's label as checkout may take it. Checkout keeps the label as the shipping method's name
	 * and shows it on the hosted page, so this is the only check on it, and it is judged as
	 * Reign_Card_Scan::clean_name() judges a product's name: a label the gateway's own rule flags,
	 * whole or in the part that is sent, becomes "Shipping", so no part of a card-shaped run leaves.
	 * The cut to 127 characters keeps checkout's limit of 255 even when every character counts
	 * twice, as a character above U+FFFF does in a JavaScript string.
	 *
	 * @param WC_Shipping_Rate $rate The rate.
	 * @param string           $id   The rate's id, used when the label is empty or not valid UTF-8.
	 * @return string
	 */
	private static function rate_label( WC_Shipping_Rate $rate, $id ): string {
		$label = trim( wp_strip_all_tags( (string) $rate->get_label() ) );
		if ( '' === $label ) {
			$label = $id;
		}

		if ( 1 !== preg_match( '/\A.{0,127}/us', $label, $cut ) ) {
			return $id;
		}

		$sent = trim( $cut[0] );
		if ( Reign_Card_Scan::holds_luhn_run( $label ) || ( $sent !== $label && Reign_Card_Scan::holds_luhn_run( $sent ) ) ) {
			return 'Shipping';
		}

		return $sent;
	}

	/**
	 * Rewrite the draft from the cart that gave the answer, and renew its stock hold.
	 *
	 * @param WC_Order $order   The draft.
	 * @param WC_Cart  $cart    The calculated cart.
	 * @param array    $req     The normalized request.
	 * @param array    $answer  The answer.
	 * @param array    $matched The matched lines.
	 * @return true|WP_REST_Response|WP_Error
	 */
	private static function save_draft( WC_Order $order, WC_Cart $cart, array $req, array $answer, array $matched ) {
		// The buyer fields stay as they are: this request's customer is not the shopper.
		Reign_Draft_Order::fill_from_cart( $order, $cart, (array) WC()->session->get( 'chosen_shipping_methods' ), WC()->shipping()->get_packages() );

		if ( is_array( $req['shippingAddress'] ) ) {
			$a = self::priced_address( $req );
			$order->set_shipping_country( $a['country'] );
			$order->set_shipping_state( $a['state'] );
			$order->set_shipping_postcode( $a['postalCode'] );
			$order->set_shipping_city( $a['city'] );
		}

		// Recorded before the stock hold, so a quote the hold refuses stays recorded: the draft already
		// holds its lines, and when the shopper pays an older quote the writer rebuilds the draft from
		// that quote's own entry.
		Reign_Order_Writer::record_quote( $order, $answer['quoteId'] );

		$order->update_meta_data( Reign_Keys::META_QUOTE_ID, $answer['quoteId'] );
		$order->update_meta_data( Reign_Keys::META_QUOTE_TOTAL, (int) $answer['total'] );
		$order->update_meta_data( Reign_Keys::META_QUOTE_HASH, $answer['addressHash'] );
		$order->update_meta_data( Reign_Keys::META_QUOTE_EXPIRES_AT, time() + self::TTL );
		$order->set_date_modified( time() );
		$order->save();

		if ( true === Reign_Draft_Order::hold_stock( $order ) ) {
			return true;
		}

		// Another order took the stock between the check and the hold. The draft already holds the new
		// lines. If the shopper still pays the last good quote, the writer's total and line check puts
		// the order on hold with both totals, so a difference is never silent.
		$short = self::short_line( $order, $matched );

		return null === $short
			? self::refusal( 'reign_quote_stock_hold_failed', 'The stock could not be held.', 503 )
			: self::out_of_stock( $short );
	}
}
