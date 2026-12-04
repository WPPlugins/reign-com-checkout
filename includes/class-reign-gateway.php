<?php
/**
 * The payment gateway reign: it labels the orders Reign.com Checkout paid and never takes a payment.
 *
 * WooCommerce names an order's payment method after the gateway registered under the order's
 * payment method id, so a paid order reads "Payment via Reign.com Checkout" and its transaction id
 * (ord_...) can link to the Reign order. No shopper can choose this gateway: it is never
 * available, stored settings cannot switch it on, and process_payment() throws. It has no card
 * input, no payment fields and no script, because the shopper pays on Reign's hosted checkout.
 *
 * The autoloader loads this file from Reign_Plugin::boot() on plugins_loaded, after WooCommerce
 * is confirmed loaded. WooCommerce can build its gateways before the init action, so the
 * constructor translates nothing.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Reign_Gateway extends WC_Payment_Gateway {

	/**
	 * Hook the gateway into the list of gateway classes WooCommerce builds.
	 *
	 * @return void
	 */
	public static function init() {
		add_filter( 'woocommerce_payment_gateways', array( __CLASS__, 'register' ) );
	}

	/**
	 * Add the gateway to WooCommerce's gateway classes, except on the payment settings list.
	 *
	 * @param array $gateways Gateway class names and objects.
	 * @return array
	 */
	public static function register( $gateways ) {
		if ( self::on_payment_settings_screen() ) {
			return $gateways;
		}

		$gateways[] = __CLASS__;

		return $gateways;
	}

	/**
	 * Whether this request is the payment settings list in wc-admin, where the gateway is left out.
	 *
	 * The WooCommerce 9.2 list is built on this screen. WooCommerce 11's Payments settings page
	 * builds its list over the REST API, where is_admin() is false, so Reign.com Checkout can appear
	 * there. Its toggle changes nothing: the constructor ignores stored settings and
	 * is_available() is always false.
	 *
	 * @return bool
	 */
	private static function on_payment_settings_screen(): bool {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only check of which admin screen is open; nothing is saved.
		if ( ! is_admin() || ! isset( $_GET['page'], $_GET['tab'] ) ) {
			return false;
		}

		return 'wc-settings' === sanitize_key( wp_unslash( $_GET['page'] ) )
			&& 'checkout' === sanitize_key( wp_unslash( $_GET['tab'] ) );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
	}

	/**
	 * Set the gateway up without reading its stored settings.
	 *
	 * Neither init_form_fields() nor init_settings() runs, so the option woocommerce_reign_settings
	 * cannot switch the gateway on: enabled starts as 'no' whatever the option holds. Supports
	 * holds products only, so WooCommerce's order screen offers only a manual refund for these orders.
	 */
	public function __construct() {
		$this->id                 = Reign_Keys::GATEWAY_ID;
		$this->method_title       = 'Reign.com Checkout';
		$this->title              = 'Reign.com Checkout';
		$this->method_description = '';
		$this->description        = '';
		$this->has_fields         = false;
		$this->enabled            = 'no';
		$this->supports           = array( 'products' );
		$this->form_fields        = array();
	}

	/**
	 * What WooCommerce's Payments settings page says about the gateway (PaymentGateway::get_description(),
	 * src/Internal/Admin/Settings/PaymentsProviders/PaymentGateway.php:175 in WooCommerce 11.3.0).
	 *
	 * Built when asked, not in the constructor, so the translation loads after init.
	 *
	 * @return string
	 */
	public function get_method_description() {
		return __( "Sends shoppers to Reign's hosted checkout to pay. Set it up under WooCommerce > Reign.com Checkout.", 'reign-com-checkout' );
	}

	/**
	 * Where the Payments settings page's Manage link and setup link go (PaymentGateway::get_settings_url()
	 * and get_onboarding_url(), PaymentGateway.php:756 and :813 in WooCommerce 11.3.0).
	 *
	 * @return string
	 */
	public function get_settings_url() {
		return Reign_Admin_Page::url();
	}

	/**
	 * Whether the store is connected to Reign. The Payments settings page shows a gateway without a
	 * connected account as needing setup (PaymentGateway::needs_setup(), PaymentGateway.php:420).
	 *
	 * @return bool
	 */
	public function is_account_connected() {
		return Reign_Secrets::is_connected();
	}

	/**
	 * Never available, in admin or anywhere else. With enabled 'no' this keeps it off every
	 * checkout and keeps the Store API from labelling draft orders with it.
	 *
	 * @return bool
	 */
	public function is_available() {
		return false;
	}

	/**
	 * Refuse the payment: Reign.com Checkout takes payment on its hosted checkout.
	 *
	 * @param int $order_id The order WooCommerce asks this gateway to pay.
	 * @throws Exception Always.
	 */
	public function process_payment( $order_id ) {
		throw new Exception( esc_html__( 'Reign.com Checkout takes payment on its hosted checkout, not here.', 'reign-com-checkout' ) );
	}

	/**
	 * The link for the order's transaction id (ord_...).
	 *
	 * WooCommerce's order screen prints the transaction id as a link when this answers a URL, and
	 * as plain text when it answers an empty string (WC_Meta_Box_Order_Data::output(), WooCommerce
	 * includes/admin/meta-boxes/class-wc-meta-box-order-data.php:339).
	 *
	 * @param WC_Order $order The order.
	 * @return string The URL, or an empty string for no link.
	 */
	public function get_transaction_url( $order ) {
		return (string) apply_filters( Reign_Keys::FILTER_TRANSACTION_URL, '', $order );
	}
}
