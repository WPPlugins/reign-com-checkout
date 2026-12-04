<?php
/**
 * Turns a draft order into the body of POST /v1/checkout-sessions.
 *
 * Reign charges what this body says, so its amounts are integers in Money objects, and their parts
 * add up to the total WooCommerce recorded. The gateway refuses a whole create over one field it
 * cannot take, so an optional value it would refuse is left out and a required one is replaced. No
 * value is rewritten to make it pass: an empty prefill is better than one the shopper never typed.
 *
 * Lengths are measured by Reign_Card_Scan::checkout_length(), as checkout's cart parser counts them:
 * the length of a JavaScript string, in which a character above U+FFFF counts twice. That is never
 * less than the gateway's count of characters, so a value within a limit passes both, and it reads
 * the text as UTF-8 whatever the site's charset. An email is ASCII once is_email() takes it, so
 * mb_strlen() counts it the same way.
 *
 * amounts() writes the only log line here: two integers, never an id, a name or an address.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Reign_Payload {

	/** The gateway's limit on any one amount, in minor units. */
	const MAX_AMOUNT = 10000000;

	/** Seconds a return token outlives its session, so a shopper who pays at the last minute can still come back. */
	const TOKEN_MARGIN = 3600;

	/**
	 * How a cart is priced: by a quote when shipping or tax can depend on the address the shopper
	 * gives on the hosted page, and at a fixed price otherwise.
	 *
	 * @param WC_Cart $cart The cart.
	 * @return string
	 */
	public static function pricing_mode_for( WC_Cart $cart ): string {
		return $cart->needs_shipping() || wc_tax_enabled() ? 'platform_quote' : 'fixed';
	}

	/**
	 * The signer of the return tokens. The return routes verify through this too.
	 *
	 * @return Reign_Return_Token
	 */
	public static function return_tokens(): Reign_Return_Token {
		return new Reign_Return_Token( Reign_Secrets::derive_key( 'return-token' ) );
	}

	/**
	 * When a session's return tokens expire. A stored expiry that still covers the session is kept,
	 * so a retry signs the same URLs and its body hashes the same.
	 *
	 * @param int      $minutes The session's life in minutes.
	 * @param int      $stored  An earlier expiry, or 0.
	 * @param int|null $now     The time to count from, or null for time().
	 * @return int
	 */
	public static function token_expiry( $minutes, $stored = 0, $now = null ): int {
		$now     = null === $now ? time() : (int) $now;
		$minimum = $now + (int) $minutes * 60;

		return (int) $stored >= $minimum ? (int) $stored : $minimum + self::TOKEN_MARGIN;
	}

	/**
	 * Where the shopper lands after paying: WooCommerce's order received page, which carries the
	 * order key itself, with a signed token.
	 *
	 * @param WC_Order $order      The order.
	 * @param int      $expires_at When the token expires.
	 * @return string
	 */
	public static function success_url( WC_Order $order, $expires_at ): string {
		return add_query_arg(
			Reign_Keys::QUERY_RETURN_TOKEN,
			self::return_tokens()->make( Reign_Return_Token::PURPOSE_SUCCESS, $order->get_id(), $order->get_order_key(), $expires_at ),
			$order->get_checkout_order_received_url()
		);
	}

	/**
	 * Where the shopper lands after leaving the hosted page: the store's back route, with a signed token.
	 *
	 * @param WC_Order $order      The order.
	 * @param int      $expires_at When the token expires.
	 * @return string
	 */
	public static function cancel_url( WC_Order $order, $expires_at ): string {
		return add_query_arg(
			array(
				'wc-api'                     => Reign_Keys::WC_API_BACK,
				Reign_Keys::QUERY_BACK_ORDER => $order->get_id(),
				Reign_Keys::QUERY_BACK_TOKEN => self::return_tokens()->make( Reign_Return_Token::PURPOSE_BACK, $order->get_id(), $order->get_order_key(), $expires_at ),
			),
			home_url( '/' )
		);
	}

	/**
	 * Makes the parts of a total add up to it, by moving rounding into tax.
	 *
	 * Each line, each fee line and shipping can round by a cent, which is the bound. The total is
	 * what Reign must charge, so within the bound the parts give way to it. Beyond the bound, or when
	 * tax would go below zero, something other than rounding differs. The quote calls this with
	 * WC_Cart's getters, so it stays pure: no WooCommerce call, no option read and no log.
	 *
	 * @param array $parts line_totals (a list of int minor units, one per line item), fee_lines (the
	 *                     number of fee lines), and the ints discount, shipping, fees, tax and total.
	 * @return array|WP_Error The parts with tax balanced and a new key residual, 0 when nothing moved.
	 */
	public static function balance_parts( array $parts ) {
		$lines = array_map( 'intval', $parts['line_totals'] );
		$tax   = (int) $parts['tax'];
		$total = (int) $parts['total'];

		$sum      = array_sum( $lines ) - (int) $parts['discount'] + (int) $parts['shipping'] + (int) $parts['fees'] + $tax;
		$residual = $total - $sum;
		$bound    = count( $lines ) + (int) $parts['fee_lines'] + 1;

		if ( 0 !== $residual && ( abs( $residual ) > $bound || $tax + $residual < 0 ) ) {
			return new WP_Error(
				'reign_totals_mismatch',
				'The order totals do not add up.',
				array(
					'sum'   => $sum,
					'total' => $total,
				)
			);
		}

		$parts['tax']      = $tax + $residual;
		$parts['residual'] = $residual;

		return $parts;
	}

	/**
	 * An order's amounts in minor units, with the parts balanced to its total.
	 *
	 * A line's total is its subtotal: before coupons, which discount carries, and without tax, which
	 * tax carries. A unit price times a quantity cannot always reach it, so the unit price is only
	 * the nearest cent, which keeps it within the quantity minus 1 of the line total as the gateway
	 * requires. A negative fee is a discount WooCommerce priced its own way, with its own tax and its
	 * own order against coupons, so moving it into discount would send parts nobody priced.
	 *
	 * @param WC_Order $order The order.
	 * @return array|WP_Error lines (item, quantity, line_total, unit_price), discount, shipping, tax,
	 *                        fees, total and residual; or reign_negative_fee or reign_totals_mismatch.
	 */
	public static function amounts( WC_Order $order ) {
		$lines = array();
		foreach ( $order->get_items( 'line_item' ) as $item ) {
			$quantity   = (int) $item->get_quantity();
			$line_total = Reign_Money::to_minor( $item->get_subtotal() );

			$lines[] = array(
				'item'       => $item,
				'quantity'   => $quantity,
				'line_total' => $line_total,
				'unit_price' => intdiv( $line_total * 2 + $quantity, $quantity * 2 ),
			);
		}

		$fees      = 0;
		$fee_lines = 0;
		foreach ( $order->get_fees() as $fee ) {
			$minor = Reign_Money::to_minor( $fee->get_total() );
			if ( $minor < 0 ) {
				return new WP_Error( 'reign_negative_fee', 'A negative fee cannot be sent.' );
			}
			$fees += $minor;
			++$fee_lines;
		}

		$balanced = self::balance_parts(
			array(
				'line_totals' => array_column( $lines, 'line_total' ),
				'fee_lines'   => $fee_lines,
				'discount'    => Reign_Money::to_minor( $order->get_discount_total() ),
				'shipping'    => Reign_Money::to_minor( $order->get_shipping_total() ),
				'fees'        => $fees,
				'tax'         => Reign_Money::to_minor( $order->get_total_tax() ),
				'total'       => Reign_Money::to_minor( $order->get_total() ),
			)
		);
		if ( is_wp_error( $balanced ) ) {
			$data = $balanced->get_error_data();
			Reign_Logger::warning(
				'reign_totals_mismatch',
				array(
					'sum'   => $data['sum'],
					'total' => $data['total'],
				)
			);

			return $balanced;
		}

		return array(
			'lines'    => $lines,
			'discount' => $balanced['discount'],
			'shipping' => $balanced['shipping'],
			'tax'      => $balanced['tax'],
			'fees'     => $balanced['fees'],
			'total'    => $balanced['total'],
			'residual' => $balanced['residual'],
		);
	}

	/**
	 * The create body of a draft order. The gateway's whitelist refuses a key it does not know and a
	 * null, so an optional key with nothing to send is left out.
	 *
	 * @param WC_Order $order The draft order.
	 * @param array    $args  mode (default checkout), pricing_mode (default the order's stored mode,
	 *                        else platform_quote), token_expires_at (default token_expiry() of the
	 *                        session's life). A retry passes a stable expiry, so its body is byte-equal.
	 * @return array|WP_Error The body; or reign_currency_not_supported, reign_amount_over_limit or an
	 *                        error of amounts().
	 */
	public static function from_order( WC_Order $order, array $args = array() ) {
		if ( Reign_Money::CURRENCY !== $order->get_currency() ) {
			return new WP_Error( 'reign_currency_not_supported', 'The order currency is not supported.' );
		}

		$amounts = self::amounts( $order );
		if ( is_wp_error( $amounts ) ) {
			return $amounts;
		}

		$largest = max(
			array_merge(
				array( $amounts['total'], $amounts['discount'], $amounts['shipping'], $amounts['tax'], $amounts['fees'] ),
				array_column( $amounts['lines'], 'unit_price' ),
				array_column( $amounts['lines'], 'line_total' )
			)
		);
		if ( $largest > self::MAX_AMOUNT ) {
			return new WP_Error( 'reign_amount_over_limit', 'An amount is over the limit.' );
		}

		$line_items = array();
		foreach ( $amounts['lines'] as $line ) {
			$line_items[] = self::line_item( $line );
		}

		$minutes      = (int) Reign_Settings::get( 'expires_minutes' );
		$expires_at   = isset( $args['token_expires_at'] ) ? (int) $args['token_expires_at'] : self::token_expiry( $minutes );
		$pricing_mode = isset( $args['pricing_mode'] ) ? (string) $args['pricing_mode'] : (string) $order->get_meta( Reign_Keys::META_PRICING_MODE );

		$payload = array(
			'platform'    => 'woocommerce',
			'currency'    => Reign_Money::CURRENCY,
			'mode'        => isset( $args['mode'] ) ? (string) $args['mode'] : 'checkout',
			'pricingMode' => '' !== $pricing_mode ? $pricing_mode : 'platform_quote',
			'lineItems'   => $line_items,
			'discount'    => Reign_Money::money( $amounts['discount'] ),
			'shipping'    => Reign_Money::money( $amounts['shipping'] ),
			'tax'         => Reign_Money::money( $amounts['tax'] ),
			'fees'        => Reign_Money::money( $amounts['fees'] ),
			'total'       => Reign_Money::money( $amounts['total'] ),
		);

		$customer = self::customer( $order );
		if ( array() !== $customer ) {
			$payload['customer'] = $customer;
		}

		$payload['returnUrls']       = array(
			'success' => self::success_url( $order, $expires_at ),
			'cancel'  => self::cancel_url( $order, $expires_at ),
		);
		$payload['reference']        = array(
			'platformOrderId'  => (string) $order->get_id(),
			'platformOrderKey' => $order->get_order_key(),
		);
		$payload['expiresInMinutes'] = $minutes;

		return $payload;
	}

	/**
	 * The fingerprint of a body. The takeover compares it to tell a retry of the same body from a new one.
	 *
	 * @param array $payload The body.
	 * @return string
	 */
	public static function hash( array $payload ): string {
		return hash( 'sha256', wp_json_encode( $payload ) );
	}

	/**
	 * One line of the body. The name and the SKU are required, so neither is ever dropped. An
	 * over-long SKU takes the id rather than being cut, because a cut SKU could name another product.
	 * The gateway refuses a variation id of "0", so a simple product's line has no such key.
	 *
	 * @param array $line A line of amounts().
	 * @return array
	 */
	private static function line_item( array $line ): array {
		$item         = $line['item'];
		$product      = $item->get_product();
		$product_id   = (int) $item->get_product_id();
		$variation_id = (int) $item->get_variation_id();

		$raw     = $product ? (string) $product->get_sku() : '';
		$length  = Reign_Card_Scan::checkout_length( trim( $raw ) );
		$raw_sku = null === $length || $length > 255 ? '' : $raw;
		$sku     = Reign_Card_Scan::sku_for( $raw_sku, $variation_id > 0 ? $variation_id : $product_id );
		$name    = trim( Reign_Card_Scan::clean_name( $item->get_name(), $raw_sku ) );

		$body = array(
			'sku'       => $sku,
			'name'      => '' !== $name ? $name : $sku,
			'quantity'  => $line['quantity'],
			'unitPrice' => Reign_Money::money( $line['unit_price'] ),
			'lineTotal' => Reign_Money::money( $line['line_total'] ),
		);

		$image = $product ? self::image_url( $product ) : '';
		if ( '' !== $image ) {
			$body['imageUrl'] = $image;
		}

		$body['platformProductId'] = (string) $product_id;
		if ( $variation_id > 0 ) {
			$body['platformVariationId'] = (string) $variation_id;
		}

		return $body;
	}

	/**
	 * A product's image, or '' when it has none the gateway and checkout would take.
	 *
	 * @param WC_Product $product The product.
	 * @return string
	 */
	private static function image_url( WC_Product $product ): string {
		// WordPress reads an empty attachment id as the global post, whose image is not this product's.
		$image_id = (int) $product->get_image_id();
		if ( 0 >= $image_id ) {
			return '';
		}

		$url = Reign_Card_Scan::clean_image_url( (string) wp_get_attachment_image_url( $image_id, 'woocommerce_thumbnail' ) );

		$length = Reign_Card_Scan::checkout_length( $url );

		return null === $length || $length > 2048 ? '' : $url;
	}

	/**
	 * What the hosted page fills in for the shopper. All of it is optional, so what the gateway would
	 * refuse is left out and the shopper types it there.
	 *
	 * @param WC_Order $order The order.
	 * @return array Empty when nothing is left to send.
	 */
	private static function customer( WC_Order $order ): array {
		$customer = self::present(
			array(
				'email'     => self::email( $order->get_billing_email() ),
				'firstName' => self::optional_text( $order->get_billing_first_name(), 100 ),
				'lastName'  => self::optional_text( $order->get_billing_last_name(), 100 ),
				'phone'     => self::phone( $order->get_billing_phone() ),
			)
		);

		$address = self::shipping_address( $order );
		if ( array() !== $address ) {
			$customer['shippingAddress'] = $address;
		}

		return $customer;
	}

	/**
	 * The shipping fields, or the billing fields when the shipping country is empty. The gateway
	 * requires a country inside an address, so without a valid one no part of the address is sent.
	 *
	 * @param WC_Order $order The order.
	 * @return array
	 */
	private static function shipping_address( WC_Order $order ): array {
		$prefix  = '' !== trim( (string) $order->get_shipping_country() ) ? 'get_shipping_' : 'get_billing_';
		$country = trim( (string) $order->{$prefix . 'country'}() );
		if ( 1 !== preg_match( '/\A[A-Z]{2}\z/', $country ) ) {
			return array();
		}

		return self::present(
			array(
				'line1'      => self::optional_text( $order->{$prefix . 'address_1'}(), 255 ),
				'line2'      => self::optional_text( $order->{$prefix . 'address_2'}(), 255 ),
				'city'       => self::optional_text( $order->{$prefix . 'city'}(), 100 ),
				'state'      => self::optional_text( $order->{$prefix . 'state'}(), 100 ),
				'postalCode' => self::optional_text( $order->{$prefix . 'postcode'}(), 20 ),
				'country'    => $country,
			)
		);
	}

	/**
	 * The billing email, or '' when the gateway or checkout would refuse it. is_email() has no length
	 * limit; the gateway takes at most 64 characters before the @ and 190 after it, and checkout's
	 * cart parser at most 254 in all. A value either refuses would send the whole create to native
	 * checkout, so the stricter limit holds.
	 *
	 * @param string $raw The email.
	 * @return string
	 */
	private static function email( $raw ): string {
		$email = trim( (string) $raw );

		if ( ! is_email( $email ) || mb_strlen( $email, 'UTF-8' ) > 254 ) {
			return '';
		}
		if ( 1 !== preg_match( '/\A[^\s@\p{Cc}]{1,64}@[^\s@\p{Cc}]{1,190}\z/u', $email ) || Reign_Card_Scan::might_hold_card( $email ) ) {
			return '';
		}

		return $email;
	}

	/**
	 * The phone, or '' when it could be a card number, falls outside the gateway's pattern, or runs
	 * past the 32 characters checkout's cart parser takes with the + counted.
	 *
	 * @param string $raw The phone.
	 * @return string
	 */
	private static function phone( $raw ): string {
		$phone = Reign_Card_Scan::clean_phone( (string) $raw );

		return 1 === preg_match( '/\A\+?[0-9 ()-]{4,32}\z/', $phone ) && strlen( $phone ) <= 32 ? $phone : '';
	}

	/**
	 * A name or an address part, trimmed, or '' when the gateway would refuse it.
	 *
	 * The gateway answers 400 INVALID_ARGUMENT naming the field for a control character. preg_match()
	 * answers false on text that is not valid UTF-8, so that text is dropped too. Card-shaped text
	 * would cost the whole create, so it is dropped as well.
	 *
	 * @param string $raw The value as stored.
	 * @param int    $max The field's limit, measured as the header says.
	 * @return string
	 */
	private static function optional_text( $raw, $max ): string {
		$raw = (string) $raw;
		if ( 0 !== preg_match( '/\p{Cc}/u', $raw ) ) {
			return '';
		}

		$value  = trim( $raw );
		$length = Reign_Card_Scan::checkout_length( $value );
		if ( null === $length || $length > $max || Reign_Card_Scan::might_hold_card( $value ) ) {
			return '';
		}

		return $value;
	}

	/**
	 * The values that hold text. array_filter()'s default callback would also drop the text '0'.
	 *
	 * @param array $values Key => text.
	 * @return array
	 */
	private static function present( array $values ): array {
		return array_filter(
			$values,
			function ( $value ) {
				return '' !== $value;
			}
		);
	}
}
