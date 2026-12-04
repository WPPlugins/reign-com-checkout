<?php
/**
 * The hold that keeps the store's own checkout closed while a payment for a draft may be in flight.
 *
 * Reign answers a create or an expire with a 409 CONFLICT, or the gateway with PAYMENT_IN_PROGRESS,
 * while a payment for the order may be under way. The plugin must never take payment for that order
 * on the store's checkout then: it records the newest stored session when that one is complete, and
 * otherwise tells the shopper the payment is being confirmed and keeps them off the store's checkout
 * for a minute. The next try after the minute creates again with a new Idempotency-Key, because the
 * gateway answers a repeated key with the same 409.
 *
 * The hold lives in the shopper's WooCommerce session, so it names one order and one shopper. Logs
 * carry ids, sources and answers only.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Reign_Payment_Hold {

	/** Seconds the store's checkout stays closed after a payment in flight. */
	const SECONDS = 60;

	/** The writer's answers that mean the order is paid, or settled on hold, so nothing is pending. */
	const PAID_ANSWERS = array( 'paid', 'already_paid', 'on_hold' );

	/** The codes of a 409 that means a payment for the order may be in flight. */
	const CONFLICT_CODES = array( 'CONFLICT', 'PAYMENT_IN_PROGRESS' );

	/**
	 * Whether a gateway answer says a payment for the order may be in flight.
	 *
	 * CHECKOUT_SESSION_COMPLETE says a session is paid, and IDEMPOTENCY_IN_FLIGHT may go again under
	 * the same key, so neither is a conflict.
	 *
	 * @param Reign_Api_Result $result The answer to a create or an expire.
	 * @return bool
	 */
	public static function is_conflict( Reign_Api_Result $result ): bool {
		return ! $result->ok
			&& 409 === (int) $result->status
			&& in_array( (string) $result->code, self::CONFLICT_CODES, true );
	}

	/**
	 * Settle an order after a payment in flight: record a paid session it has, or start the hold.
	 *
	 * The caller must not hold the order lock: Reign_Order_Writer::complete_any() takes it, and
	 * answers locked while another holder has it.
	 *
	 * @param WC_Order $order  The order the conflict was about.
	 * @param string   $source The calling path, one of Reign_Order_Writer::SOURCES.
	 * @return bool True when the order is paid or settled on hold; false when the hold started.
	 */
	public static function after_conflict( WC_Order $order, $source ): bool {
		$answer = Reign_Order_Writer::complete_any( $order, $source );
		if ( is_string( $answer ) && in_array( $answer, self::PAID_ANSWERS, true ) ) {
			return true;
		}

		self::start( $order );
		Reign_Logger::warning(
			'reign_payment_in_flight',
			array(
				'order_id' => $order->get_id(),
				'source'   => $source,
				'answer'   => is_wp_error( $answer ) ? $answer->get_error_code() : (string) $answer,
			)
		);

		return false;
	}

	/**
	 * Whether the hold stands for an order in this shopper's session.
	 *
	 * @param int $order_id The order id.
	 * @return bool True only while the stored hold names this order and its minute is not over.
	 */
	public static function stands( $order_id ): bool {
		if ( ! isset( WC()->session ) || (int) $order_id <= 0 ) {
			return false;
		}

		$hold = WC()->session->get( Reign_Keys::WC_SESSION_PAYMENT_HOLD );

		return is_array( $hold )
			&& isset( $hold['order_id'], $hold['until'] )
			&& (int) $hold['order_id'] === (int) $order_id
			&& (int) $hold['until'] > time();
	}

	/**
	 * Start the hold for an order, for SECONDS from now.
	 *
	 * @param WC_Order $order The order.
	 * @return void
	 */
	public static function start( WC_Order $order ) {
		if ( ! isset( WC()->session ) ) {
			return;
		}

		WC()->session->set(
			Reign_Keys::WC_SESSION_PAYMENT_HOLD,
			array(
				'order_id' => $order->get_id(),
				'until'    => time() + self::SECONDS,
			)
		);
	}

	/**
	 * Tell the shopper the payment is being confirmed and send them to the cart.
	 *
	 * The notice is added once, however often the shopper presses Checkout within the minute.
	 *
	 * @return void
	 */
	public static function confirming() {
		$text = self::confirming_text();
		if ( ! wc_has_notice( $text, 'notice' ) ) {
			wc_add_notice( $text, 'notice' );
		}

		wp_safe_redirect( wc_get_cart_url() );
		exit;
	}

	/**
	 * Refuse an order from the store's classic checkout while the hold stands for this shopper.
	 *
	 * A checkout page opened before the hold started can still be submitted, and its order would be
	 * paid a second time. WC_Checkout::process_checkout() fires woocommerce_checkout_process and
	 * creates the order only when the session holds no error notice
	 * (includes/class-wc-checkout.php:1392 and :1423).
	 *
	 * @return void
	 */
	public static function refuse_classic_checkout() {
		if ( self::stands_for_shopper() ) {
			wc_add_notice( self::confirming_text(), 'error' );
		}
	}

	/**
	 * Refuse an order from the store's block checkout while the hold stands for this shopper.
	 *
	 * The Store API fires woocommerce_store_api_checkout_update_order_from_request before payment
	 * (src/StoreApi/Utilities/CheckoutTrait.php:254) and answers a RouteException with its error.
	 *
	 * @param WC_Order        $order   The order the checkout is filling.
	 * @param WP_REST_Request $request The checkout request.
	 * @return void
	 * @throws \Automattic\WooCommerce\StoreApi\Exceptions\RouteException While the hold stands.
	 */
	public static function refuse_blocks_checkout( $order, $request ) {
		unset( $order, $request );

		if ( self::stands_for_shopper() ) {
			throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException( 'reign_payment_in_flight', esc_html( self::confirming_text() ), 409 );
		}
	}

	/**
	 * Whether the hold stands for the draft this shopper's session names, as the takeover asks.
	 *
	 * @return bool
	 */
	private static function stands_for_shopper(): bool {
		return isset( WC()->session ) && self::stands( (int) WC()->session->get( Reign_Keys::WC_SESSION_DRAFT ) );
	}

	/**
	 * What the shopper is told while a payment for their order is being confirmed.
	 *
	 * @return string
	 */
	public static function confirming_text(): string {
		return __( 'Your payment is being confirmed. Please wait a minute, then try again.', 'reign-com-checkout' );
	}
}
