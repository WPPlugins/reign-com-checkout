<?php
/**
 * Whether a cart can be sold on Reign.
 *
 * A payment session carries plain product lines in USD inside the gateway's limits, and a quote has
 * to be able to rebuild each line. Any other cart stays on WooCommerce's own checkout, so this is
 * asked before any draft exists and before any request leaves the store.
 *
 * Read-only: no notice, no session write and no log, because the takeover logs the reason itself.
 * It reads the totals, fees and shipping packages the last calculate_totals() left, so the caller
 * calculates first.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Reign_Eligibility {

	/**
	 * Most lines, quantity per line and amount in minor units that a payment session accepts:
	 * SESSION_LIMITS in be/apps/server/src/payments-api/sessions/payment-sessions.constants.ts.
	 */
	const MAX_LINES    = 50;
	const MAX_QUANTITY = 1000;
	const MAX_AMOUNT   = 10000000;

	/**
	 * The keys WooCommerce itself writes on a cart item, in WC_Cart::add_to_cart() and WC_Cart_Totals.
	 * Any other key belongs to an extension and can change a price in a way a quote could not rebuild.
	 */
	const CORE_ITEM_KEYS = array( 'key', 'product_id', 'variation_id', 'variation', 'quantity', 'data', 'data_hash', 'line_tax_data', 'line_subtotal', 'line_subtotal_tax', 'line_total', 'line_tax' );

	/**
	 * Keys that bundle, composite and mix-and-match extensions put on cart items. A bundled child can
	 * be a plain simple product, so its product type alone does not reveal it.
	 */
	const BUNDLE_ITEM_KEYS = array( 'bundled_by', 'bundled_items', 'composite_parent', 'composite_children', 'mnm_container', 'mnm_contents', 'woosb_parent_id', 'woosb_ids' );

	/**
	 * Why a product type cannot be sold on Reign.
	 *
	 * @param string $type A product type, from WC_Product::get_type().
	 * @return string The refusal reason, or '' when the type is fine.
	 */
	public static function reason_for_product_type( $type ): string {
		if ( in_array( $type, array( 'subscription', 'variable-subscription', 'subscription_variation' ), true ) ) {
			return 'subscription';
		}

		if ( in_array( $type, array( 'bundle', 'composite', 'mix-and-match', 'woosb' ), true ) ) {
			return 'bundle';
		}

		return '';
	}

	/**
	 * Whether this cart can be sold on Reign, and if not, why.
	 *
	 * The first check that fails names the reason. A site can refuse a cart every check accepts
	 * through the reign_checkout_cart_eligibility filter: an array with a bool ok and a string reason
	 * replaces the result, and any other value is ignored. A cart a check refused never reaches the
	 * filter, so no filter can send Reign a cart it cannot price.
	 *
	 * @param WC_Cart|mixed $cart The cart; anything else reads as an empty cart.
	 * @return array{ok:bool,reason:string} The reason is '' when ok is true.
	 */
	public static function check_cart( $cart ): array {
		$reason = self::first_refusal( $cart );
		if ( '' !== $reason ) {
			return array(
				'ok'     => false,
				'reason' => $reason,
			);
		}

		$result = array(
			'ok'     => true,
			'reason' => '',
		);

		/**
		 * Filters whether a cart every check accepts can be sold on Reign.
		 *
		 * @param array   $result ok true and reason ''.
		 * @param WC_Cart $cart   The cart passed to check_cart().
		 */
		$filtered = apply_filters( Reign_Keys::FILTER_CART_ELIGIBILITY, $result, $cart );

		if ( ! is_array( $filtered ) || ! isset( $filtered['ok'], $filtered['reason'] ) || ! is_bool( $filtered['ok'] ) || ! is_string( $filtered['reason'] ) ) {
			return $result;
		}

		return array(
			'ok'     => $filtered['ok'],
			'reason' => $filtered['ok'] ? '' : $filtered['reason'],
		);
	}

	/**
	 * Why the store's money cannot be sold on Reign right now: a currency other than USD, a currency
	 * switcher, or prices not shown to the cent. The quote asks this again, because the store's
	 * settings can change after the cart was handed off.
	 *
	 * @return string The refusal reason, or '' when the store's money is fine.
	 */
	public static function money_refusal(): string {
		$currency = get_woocommerce_currency();
		if ( Reign_Money::CURRENCY !== $currency ) {
			return 'currency_not_supported';
		}

		// A currency switcher filters the currency and leaves the option alone, so the two disagree.
		if ( get_option( 'woocommerce_currency' ) !== $currency ) {
			return 'multi_currency';
		}

		if ( 2 !== wc_get_price_decimals() ) {
			return 'decimals_not_supported';
		}

		return '';
	}

	/**
	 * The reason of the first check that fails.
	 *
	 * @param WC_Cart|mixed $cart The cart.
	 * @return string The refusal reason, or '' when every check passes.
	 */
	private static function first_refusal( $cart ): string {
		if ( ! $cart instanceof WC_Cart || $cart->is_empty() ) {
			return 'empty_cart';
		}

		$reason = self::money_refusal();
		if ( '' !== $reason ) {
			return $reason;
		}

		// Hosted checkout never sends a billing address, so a tax on that address could not be quoted.
		if ( self::taxes_by_billing_address() ) {
			return 'tax_by_billing_address';
		}

		$items = $cart->get_cart();
		foreach ( $items as $item ) {
			$reason = self::item_refusal( $item );
			if ( '' !== $reason ) {
				return $reason;
			}
		}

		// The hosted page asks no address for a cart that ships nothing, so its tax would be quoted on none.
		if ( self::taxes_an_address_never_asked( $cart ) ) {
			return 'tax_needs_address';
		}

		// The quote, the cart pull and the writer tell lines apart by product and variation ids alone.
		if ( self::has_duplicate_lines( $items ) ) {
			return 'duplicate_lines';
		}

		if ( count( $items ) > self::MAX_LINES ) {
			return 'lines_over_limit';
		}

		if ( self::has_negative_fee( $cart ) ) {
			return 'negative_fee';
		}

		// A quote has no current user and places no checkout, so it cannot judge a coupon by email.
		if ( self::has_coupon_judged_by_email( $cart ) ) {
			return 'coupon_needs_email';
		}

		// A total that cannot be read gives nothing to charge, the same as a free order.
		$total = self::minor( $cart->get_total( 'edit' ) );
		if ( null === $total || $total <= 0 ) {
			return 'free_order';
		}

		if ( $total > self::MAX_AMOUNT || self::has_line_over_limit( $items ) ) {
			return 'amount_over_limit';
		}

		// A quote carries one shipping rate, so a second package could not be priced.
		if ( count( WC()->shipping()->get_packages() ) > 1 ) {
			return 'multiple_packages';
		}

		return '';
	}

	/**
	 * Why one cart item cannot be sold on Reign.
	 *
	 * @param array|mixed $item The cart item. A plugin's filter can leave anything here, so nothing
	 *                          is called on it before its shape is checked.
	 * @return string The refusal reason, or '' when the item is fine.
	 */
	private static function item_refusal( $item ): string {
		if ( ! is_array( $item ) ) {
			return 'custom_cart_item_data';
		}

		if ( array_intersect_key( $item, array_flip( self::BUNDLE_ITEM_KEYS ) ) ) {
			return 'bundle';
		}

		$product = isset( $item['data'] ) ? $item['data'] : null;
		if ( ! $product instanceof WC_Product ) {
			return 'custom_cart_item_data';
		}

		$reason = self::reason_for_product_type( $product->get_type() );
		if ( '' !== $reason ) {
			return $reason;
		}

		if ( class_exists( 'WC_Subscriptions_Product' ) && WC_Subscriptions_Product::is_subscription( $product ) ) {
			return 'subscription';
		}

		// An item with a bundle key returned above, so any key outside the core list is extra data.
		if ( array_diff( array_keys( $item ), self::CORE_ITEM_KEYS ) ) {
			return 'custom_cart_item_data';
		}

		return self::quantity_refusal( isset( $item['quantity'] ) ? $item['quantity'] : null );
	}

	/**
	 * Why one quantity cannot be sold on Reign. The gateway takes whole numbers only, and WooCommerce
	 * stores whatever a plugin sets.
	 *
	 * @param mixed $quantity The quantity of a cart item.
	 * @return string The refusal reason, or '' when the quantity is fine.
	 */
	private static function quantity_refusal( $quantity ): string {
		if ( ! is_int( $quantity ) && ! is_float( $quantity ) && ! is_string( $quantity ) ) {
			return 'quantity_not_integer';
		}

		$text = trim( (string) $quantity );
		if ( (string) (int) $text !== $text || (int) $text < 1 ) {
			return 'quantity_not_integer';
		}

		return (int) $text > self::MAX_QUANTITY ? 'quantity_over_limit' : '';
	}

	/**
	 * Whether the store taxes by the billing address. Hosted checkout never sends one and the quote
	 * prices the shipping address, so Reign could charge a tax the store's own checkout would not.
	 *
	 * @return bool
	 */
	private static function taxes_by_billing_address(): bool {
		return wc_tax_enabled() && 'billing' === get_option( 'woocommerce_tax_based_on' );
	}

	/**
	 * Whether a cart that needs no shipping is taxed by a customer address. The hosted page asks for
	 * an address only when the cart ships, while WooCommerce's own checkout copies the billing address
	 * into shipping for such a cart and taxes the address the buyer types, so a quote would price its
	 * tax on no address at all. A store that taxes by its base address needs none.
	 *
	 * It runs after the item loop, because WC_Cart::needs_shipping() calls a method on every item's
	 * product and an item a plugin left unreadable would make that call fatal.
	 *
	 * @param WC_Cart $cart The cart, its items already checked.
	 * @return bool
	 */
	private static function taxes_an_address_never_asked( WC_Cart $cart ): bool {
		if ( ! wc_tax_enabled() || 'base' === get_option( 'woocommerce_tax_based_on' ) ) {
			return false;
		}

		return ! $cart->needs_shipping();
	}

	/**
	 * Whether two lines share a product and a variation, as one variation with an "any" attribute
	 * bought with two values does. The quote, the cart pull and the writer match lines by those two
	 * ids, so they could not tell such lines apart.
	 *
	 * @param array $items The cart items, already checked to be arrays.
	 * @return bool
	 */
	private static function has_duplicate_lines( array $items ): bool {
		$seen = array();
		foreach ( $items as $item ) {
			$product_id   = isset( $item['product_id'] ) ? (int) $item['product_id'] : 0;
			$variation_id = isset( $item['variation_id'] ) ? (int) $item['variation_id'] : 0;
			$ids          = $product_id . ':' . $variation_id;

			if ( isset( $seen[ $ids ] ) ) {
				return true;
			}
			$seen[ $ids ] = true;
		}

		return false;
	}

	/**
	 * Whether any fee is negative or cannot be read. The fees a session carries are one sum that
	 * cannot go below zero, so a discount sold as a fee could not reach the gateway.
	 *
	 * @param WC_Cart $cart The cart.
	 * @return bool
	 */
	private static function has_negative_fee( WC_Cart $cart ): bool {
		foreach ( $cart->get_fees() as $fee ) {
			$minor = self::minor( is_object( $fee ) && isset( $fee->amount ) ? $fee->amount : null );
			if ( null === $minor || $minor < 0 ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether a coupon on the cart can be judged only by the buyer's email. WooCommerce checks a
	 * per-user limit against the current user while the cart is priced, and against the billing
	 * email only when its own checkout is placed. A quote runs with no current user and never places
	 * that checkout, and it cannot check an email restriction against the email the buyer pays with.
	 *
	 * @param WC_Cart $cart The cart.
	 * @return bool
	 */
	private static function has_coupon_judged_by_email( WC_Cart $cart ): bool {
		foreach ( $cart->get_coupons() as $coupon ) {
			if ( ! $coupon instanceof WC_Coupon ) {
				continue;
			}

			// The quote cannot check a restriction, so even one holding the shopper's own email is refused.
			if ( ! empty( $coupon->get_email_restrictions() ) ) {
				return true;
			}

			if ( $coupon->get_usage_limit_per_user() <= 0 || 0 !== get_current_user_id() ) {
				continue;
			}

			// The draft holds a per-user coupon under the user id, else the billing email, else not at all.
			$customer = WC()->customer;
			$email    = $customer instanceof WC_Customer ? sanitize_email( $customer->get_billing_email() ) : '';
			if ( '' === $email ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether any line is over the limit or cannot be read. The gateway limits a unit price as well
	 * as the total, and a coupon can bring the total inside the limit while a price stays over it. A
	 * line's subtotal is before discounts and at least its unit price, so it finds that price.
	 *
	 * @param array $items The cart items, already checked to be arrays.
	 * @return bool
	 */
	private static function has_line_over_limit( array $items ): bool {
		foreach ( $items as $item ) {
			$subtotal = self::minor( isset( $item['line_subtotal'] ) ? $item['line_subtotal'] : null );
			if ( null === $subtotal || $subtotal > self::MAX_AMOUNT ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * An amount in minor units, or null when it cannot be read.
	 *
	 * to_minor() throws InvalidArgumentException on text that is not a decimal and TypeError when the
	 * digits do not fit an int, and check_cart() answers with a refusal instead of an exception. It
	 * also casts its input to a string, so an array or an object must not reach it.
	 *
	 * @param mixed $amount The amount as WooCommerce or a filter gave it.
	 * @return int|null
	 */
	private static function minor( $amount ): ?int {
		if ( ! is_int( $amount ) && ! is_float( $amount ) && ! is_string( $amount ) ) {
			return null;
		}

		try {
			return Reign_Money::to_minor( $amount );
		} catch ( InvalidArgumentException | TypeError $e ) {
			return null;
		}
	}
}
