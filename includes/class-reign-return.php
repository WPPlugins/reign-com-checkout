<?php
/**
 * The shopper's return from Reign's hosted checkout, on WooCommerce's order received page.
 *
 * The order is completed from a fresh read of its stored sessions before WooCommerce renders the
 * page, and the page then renders as WooCommerce renders it, so the merchant's thank-you page, mails
 * and pixels run as usual. A return that cannot confirm a payment renders too: Reign's event and the
 * reconciler finish the order.
 *
 * A shopper can come back logged out, or after WooCommerce's ten minute grace period for guests.
 * WooCommerce would then ask an account holder to log in and a guest to verify an email address. A
 * valid return token on the URL answers both, on this page only. The token is signed for the order
 * and its key, and it never relaxes the order pay page.
 *
 * An unfinished order (Reign charged it and its completion stopped before the paid marker) is offered
 * neither Pay nor Cancel until it is finished, and WooCommerce's order pay page refuses it: another
 * gateway must not take a second payment, and a cancel would take it out of the paths that finish it.
 *
 * Orders the plugin did not create are never touched. Logs carry an order id and an outcome, never a
 * token, an order key or a buyer field.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Reign_Return {

	/**
	 * Hook the return, the two checks of the order received page, and the guard on unfinished orders.
	 *
	 * Priority 5 runs before the page renders and before wc_clear_cart_after_payment at 20
	 * (includes/wc-cart-functions.php:231).
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'template_redirect', array( __CLASS__, 'maybe_complete' ), 5 );
		add_filter( 'woocommerce_order_email_verification_required', array( __CLASS__, 'skip_email_verification' ), 10, 3 );
		add_filter( 'woocommerce_order_received_verify_known_shoppers', array( __CLASS__, 'skip_known_shopper_login' ) );

		// Last, so another plugin's filter cannot offer Pay or Cancel on an order Reign charged again.
		add_filter( 'woocommerce_order_needs_payment', array( __CLASS__, 'refuse_payment_of_unfinished' ), PHP_INT_MAX, 2 );
		add_filter( 'woocommerce_valid_order_statuses_for_cancel', array( __CLASS__, 'refuse_cancel_of_unfinished' ), PHP_INT_MAX, 2 );
	}

	/**
	 * Complete the order the shopper came back for, then forget this session's paid draft.
	 *
	 * Only an expired checkout redirects. A paid or unconfirmed return renders WooCommerce's page.
	 *
	 * @return void
	 */
	public static function maybe_complete() {
		if ( ! is_wc_endpoint_url( 'order-received' ) ) {
			return;
		}

		$order = self::requested_order();
		if ( null === $order || '' === (string) $order->get_meta( Reign_Keys::META_SESSION_ID ) ) {
			return;
		}

		// An unfinished order is a completion that stopped after the draft moved on, before the paid
		// marker: a reload of this page finishes it.
		$unpaid_draft = '' === (string) $order->get_meta( Reign_Keys::META_ORDER_ID ) && 'checkout-draft' === $order->get_status();
		if ( $unpaid_draft || Reign_Order_Writer::is_unfinished( $order ) ) {
			// Every session of a draft returns to this URL, and the one the shopper paid can be an older
			// stored one, so the current session alone cannot answer.
			$result = Reign_Order_Writer::complete_any( $order, 'return' );

			if ( 'expired' === $result ) {
				wc_add_notice( __( 'Your Reign checkout ended before payment. Your cart is still here.', 'reign-com-checkout' ), 'notice' );
				wp_safe_redirect( wc_get_cart_url() );
				exit;
			}

			if ( is_wp_error( $result ) || ! in_array( $result, array( 'paid', 'already_paid', 'on_hold' ), true ) ) {
				Reign_Logger::info(
					'reign_return_unconfirmed',
					array(
						'order_id' => $order->get_id(),
						'result'   => is_wp_error( $result ) ? $result->get_error_code() : $result,
					)
				);

				return;
			}

			// The writer saved its own copy, which this one does not show, so the order is read again past
			// this request's caches. An order deleted since that save leaves no draft to forget, and
			// WooCommerce renders its page for an order it cannot find.
			$order = Reign_Order_Lookup::fresh( $order->get_id() );
			if ( null === $order ) {
				return;
			}
		}

		// The marker, not the answer above: an order another gateway paid answers already_paid without one.
		if ( '' !== (string) $order->get_meta( Reign_Keys::META_ORDER_ID ) ) {
			self::forget_paid_draft( $order );
		}
	}

	/**
	 * Whether the request carries a valid return token for an order the plugin created.
	 *
	 * @param WC_Order $order The order.
	 * @return bool
	 */
	public static function token_valid_for( WC_Order $order ): bool {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Return link from Reign; the token is checked against the order's stored session below.
		$token = isset( $_GET[ Reign_Keys::QUERY_RETURN_TOKEN ] ) && is_string( $_GET[ Reign_Keys::QUERY_RETURN_TOKEN ] )
			? sanitize_text_field( wp_unslash( $_GET[ Reign_Keys::QUERY_RETURN_TOKEN ] ) )
			: '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( '' === $token || '' === (string) $order->get_meta( Reign_Keys::META_SESSION_ID ) ) {
			return false;
		}

		return Reign_Payload::return_tokens()->verify( $token, Reign_Return_Token::PURPOSE_SUCCESS, $order->get_id(), $order->get_order_key(), time() );
	}

	/**
	 * Whether every line of the cart is a product and variation the order holds.
	 *
	 * Quantities are not compared.
	 *
	 * @param WC_Cart  $cart  The shopper's cart.
	 * @param WC_Order $order The order.
	 * @return bool
	 */
	public static function cart_matches( WC_Cart $cart, WC_Order $order ): bool {
		$lines = array();
		foreach ( $order->get_items( 'line_item' ) as $item ) {
			if ( $item instanceof WC_Order_Item_Product ) {
				$lines[] = (int) $item->get_product_id() . '|' . (int) $item->get_variation_id();
			}
		}

		foreach ( $cart->get_cart() as $cart_item ) {
			$product_id   = isset( $cart_item['product_id'] ) ? (int) $cart_item['product_id'] : 0;
			$variation_id = isset( $cart_item['variation_id'] ) ? (int) $cart_item['variation_id'] : 0;

			if ( ! in_array( $product_id . '|' . $variation_id, $lines, true ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Let a valid return token answer WooCommerce's guest email verification.
	 *
	 * The classic page asks through Users::should_user_verify_order_email()
	 * (src/Internal/Utilities/Users.php:151) and the block confirmation applies the same filter
	 * (src/Blocks/BlockTypes/OrderConfirmation/AbstractOrderConfirmationBlock.php:221). The order pay
	 * context asks through this filter too, and a return token answers nothing there.
	 *
	 * @param bool   $required Whether WooCommerce asks for the email address.
	 * @param mixed  $order    The order.
	 * @param string $context  The page that asks.
	 * @return bool
	 */
	public static function skip_email_verification( $required, $order, $context ) {
		if ( true !== $required || 'order-received' !== $context || ! $order instanceof WC_Order ) {
			return $required;
		}

		return self::token_valid_for( $order ) ? false : $required;
	}

	/**
	 * Let a valid return token answer WooCommerce's login prompt for a known shopper.
	 *
	 * The filter passes no order, so the order comes from the request.
	 *
	 * @param bool $verify Whether WooCommerce asks a known shopper to log in.
	 * @return bool
	 */
	public static function skip_known_shopper_login( $verify ) {
		if ( true !== $verify || ! is_wc_endpoint_url( 'order-received' ) ) {
			return $verify;
		}

		$order = self::requested_order();

		return null !== $order && self::token_valid_for( $order ) ? false : $verify;
	}

	/**
	 * Answer that an unfinished order, or a renewal order whose payment is not recorded yet, needs no
	 * payment.
	 *
	 * Reign charged the order, so a payment through another gateway would charge the shopper twice.
	 * WooCommerce reads this answer for the Pay action in My Account, the order pay page and its form,
	 * and the Store API route that pays for an order. Reign's event, the reconciler and a reload of the
	 * order received page finish a checkout order; the renewal's next delivery records the payment or
	 * holds the order. Every other order keeps WooCommerce's answer.
	 *
	 * @param bool  $needs_payment Whether WooCommerce asks for a payment.
	 * @param mixed $order         The order, when the caller passes one.
	 * @return bool
	 */
	public static function refuse_payment_of_unfinished( $needs_payment, $order = null ) {
		if ( $needs_payment && $order instanceof WC_Order && self::charged_unrecorded( $order ) ) {
			return false;
		}

		return $needs_payment;
	}

	/**
	 * Take pending out of the statuses a shopper may cancel, for an unfinished order or a renewal order
	 * whose payment is not recorded yet.
	 *
	 * A cancelled order leaves every path that finishes a Reign payment, since is_unfinished() and the
	 * reconciler skip it. WooCommerce reads this list for the Cancel action in My Account and for the
	 * cancel link itself (WC_Form_Handler::cancel_order()). Any other status in the list stays, and
	 * every other order keeps WooCommerce's list.
	 *
	 * @param array $statuses The statuses a shopper may cancel.
	 * @param mixed $order    The order, when the caller passes one.
	 * @return array
	 */
	public static function refuse_cancel_of_unfinished( $statuses, $order = null ) {
		if ( ! $order instanceof WC_Order || ! self::charged_unrecorded( $order ) ) {
			return $statuses;
		}

		return array_values(
			array_filter(
				(array) $statuses,
				static function ( $status ) {
					return 'pending' !== $status;
				}
			)
		);
	}

	/**
	 * Whether Reign charged the order and its payment is not recorded on it yet: an unfinished
	 * checkout order, or a renewal order waiting for the delivery that records its payment.
	 *
	 * @param WC_Order $order The order.
	 * @return bool
	 */
	private static function charged_unrecorded( WC_Order $order ): bool {
		return Reign_Order_Writer::is_unfinished( $order ) || Reign_Renewals::is_unrecorded( $order );
	}

	/**
	 * The order the order received URL names, when the URL holds that order's key.
	 *
	 * WooCommerce maps the endpoint to this query var whatever its slug, and it reads the same var and
	 * makes the same key check itself (includes/wc-cart-functions.php:183-191).
	 *
	 * @return WC_Order|null
	 */
	private static function requested_order(): ?WC_Order {
		global $wp;

		$id  = isset( $wp->query_vars['order-received'] ) ? absint( $wp->query_vars['order-received'] ) : 0;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- WooCommerce's order-received link; the key is matched against the order.
		$key = isset( $_GET['key'] ) && is_string( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : '';

		if ( 0 >= $id || '' === $key ) {
			return null;
		}

		$order = wc_get_order( $id );

		return $order instanceof WC_Order && hash_equals( $order->get_order_key(), $key ) ? $order : null;
	}

	/**
	 * Forget this WooCommerce session's paid draft, and any session of it the store's checkout still
	 * remembers (Reign_Unclosed_Session), and empty the cart when it holds nothing the order does not.
	 *
	 * The draft is always forgotten, so the takeover's redirect for a paid draft cannot loop. The
	 * store's checkout calls it too once it tells the shopper the cart is paid (Reign_Unclosed_Session).
	 * WooCommerce's own clearing compares cart hashes (includes/wc-cart-functions.php:214-217), which a
	 * quote changes, so it cannot be relied on here.
	 *
	 * This method never empties a cart that holds anything the order does not. WooCommerce's classic
	 * order received shortcode empties the cart itself afterwards, whatever it holds
	 * (includes/shortcodes/class-wc-shortcode-checkout.php:302 in 11.2.1, :292 in 9.2.5); the block
	 * order confirmation does not. That emptying belongs to WooCommerce and is left alone.
	 *
	 * @param WC_Order $order The paid order.
	 * @return void
	 */
	public static function forget_paid_draft( WC_Order $order ) {
		if ( ! isset( WC()->session ) ) {
			return;
		}

		// A draft whose session is still remembered may no longer be this session's draft, and its cart
		// is still the one Reign charged.
		$left  = Reign_Unclosed_Session::forget( $order->get_id() );
		$draft = (int) WC()->session->get( Reign_Keys::WC_SESSION_DRAFT ) === $order->get_id();
		if ( ! $draft && ! $left ) {
			return;
		}

		if ( $draft ) {
			WC()->session->set( Reign_Keys::WC_SESSION_DRAFT, null );
			WC()->session->set( Reign_Keys::WC_SESSION_PULL, null );
		}

		if ( WC()->cart instanceof WC_Cart && self::cart_matches( WC()->cart, $order ) ) {
			WC()->cart->empty_cart();
		}
	}
}
