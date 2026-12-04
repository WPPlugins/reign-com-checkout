<?php
/**
 * The check-up runner: it reads from this site the facts the check-up needs, runs the checks on
 * them, keeps the answer for ten minutes and handles the button that runs the check-up again.
 *
 * Reign_Checkup holds the rules and reads nothing, so every fact is gathered here and handed over as
 * a plain array. Two of the facts come from the network: a call from the site to its own REST ping,
 * and a call to the Reign API health check. Neither call carries a secret or a signature, and a
 * failed call is an answer the rules know how to read, so neither one throws.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Reign_Checkup_Runner {

	/** The admin-post.php action of the Run check-up again button, and the action its nonce is made for. */
	const ACTION = 'reign_checkout_run_checkup';

	/** The most products the product facts read. */
	const PRODUCT_SAMPLE = 200;

	/**
	 * Listen for the button. Only the signed-in hook is added, so a post from a visitor who is not
	 * signed in reaches nothing.
	 */
	public static function init() {
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'handle_run' ) );
	}

	/**
	 * Ask the site's own REST API for its ping.
	 *
	 * The call carries no signature on purpose. The route refuses an unsigned call with a 401 and one
	 * of the plugin's own error codes, and that refusal proves the route answered, which is all the
	 * check needs.
	 *
	 * @return array array( 'status' => int, 'code' => string ). The status is 0 when no answer came.
	 *               The code is the error code in a JSON answer, and an empty string for any other body.
	 */
	public static function loopback(): array {
		$url = rest_url( Reign_Keys::REST_NAMESPACE . '/ping' );

		$response = wp_remote_get(
			$url,
			array(
				'timeout'     => 10,
				// Reign calls the REST address directly and never follows a redirect, so a 3xx is the answer this check reads.
				'redirection' => 0,
				// A site often answers its own address with a certificate its own server cannot check.
				// The filter is the one WordPress uses for its own calls to the site, with the URL as its
				// second argument (wp-includes/class-wp-http-streams.php:109).
				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core or WooCommerce filter, applied the way core applies it.
				'sslverify'   => apply_filters( 'https_local_ssl_verify', false, $url ),
				'headers'     => array( 'Accept' => 'application/json' ),
			)
		);

		if ( is_wp_error( $response ) ) {
			return array(
				'status' => 0,
				'code'   => '',
			);
		}

		$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );

		return array(
			'status' => (int) wp_remote_retrieve_response_code( $response ),
			'code'   => is_array( $body ) && isset( $body['code'] ) && is_string( $body['code'] ) ? $body['code'] : '',
		);
	}

	/**
	 * Ask the Reign API for its health check.
	 *
	 * Any HTTP status counts as an answer, even an error page, because it proves the request left the
	 * site and a server replied. A redirect is not followed, since the reply is the proof. The plugin's
	 * own user agent goes in place of WordPress's default one, which carries the site's address.
	 *
	 * @return int The HTTP status, or 0 when no answer came.
	 */
	public static function reach(): int {
		$response = wp_remote_get(
			Reign_Client::api_base() . '/healthz',
			array(
				'timeout'     => 8,
				'redirection' => 0,
				'user-agent'  => Reign_Client::user_agent(),
			)
		);

		return is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
	}

	/**
	 * Every fact the checks read.
	 *
	 * A fact the checks read is never left out, so the rules raise no notice, and the answer holds
	 * nothing else. This makes the two network calls.
	 *
	 * @return array
	 */
	public static function facts(): array {
		$loopback = self::loopback();

		// The floors come from the plugin's own header, so the check and the plugin agree on them.
		$header = get_file_data(
			REIGN_CHECKOUT_FILE,
			array(
				'requires_wp'  => 'Requires at least',
				'requires_php' => 'Requires PHP',
				'wc_min'       => 'WC requires at least',
				'wc_tested'    => 'WC tested up to',
			)
		);

		$site = array(
			'is_ssl'          => is_ssl(),
			'home_url'        => (string) get_option( 'home' ),
			'wp_version'      => get_bloginfo( 'version' ),
			'wc_version'      => WC_VERSION,
			'php_version'     => PHP_VERSION,
			'requires_wp'     => $header['requires_wp'],
			'requires_php'    => $header['requires_php'],
			'wc_min'          => $header['wc_min'],
			'wc_tested'       => $header['wc_tested'],
			'loopback_status' => $loopback['status'],
			'loopback_code'   => $loopback['code'],
			'reach_status'    => self::reach(),
			'api_host'        => (string) wp_parse_url( Reign_Client::api_base(), PHP_URL_HOST ),
			'connected'       => Reign_Secrets::is_connected(),
			'connect_path'    => Reign_Connection::path(),
			'legacy'          => Reign_Settings::legacy_plugin_active(),
			'wc_currency'     => get_woocommerce_currency(),
			'wc_decimals'     => (int) wc_get_price_decimals(),
			'store_currency'  => self::store_currency(),
		);

		$rest = array(
			'secret_constant'    => '' !== self::constant_text( 'REIGN_CHECKOUT_SECRET' ),
			'zones'              => count( WC_Shipping_Zones::get_zones() ),
			'active_plugins'     => array_merge(
				(array) get_option( 'active_plugins', array() ),
				is_multisite() ? array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) : array()
			),
			'wp_cache'           => defined( 'WP_CACHE' ) && WP_CACHE,
			// The queue runner asks WP-Cron for this event with this argument, so its next time says
			// whether WP-Cron still fires. Zero means nothing is scheduled.
			'cron_next'          => (int) wp_next_scheduled( 'action_scheduler_run_queue', array( 'WP Cron' ) ),
			'now'                => time(),
			'hpos'               => self::hpos_on(),
			'site_url'           => home_url(),
			'rest_url'           => rest_url( Reign_Keys::REST_NAMESPACE . '/' ),
			'return_url'         => admin_url( 'admin.php?page=reign-checkout', 'https' ),
		);

		return array_merge( $site, self::product_facts(), $rest );
	}

	/**
	 * Run every check on this site and keep the answer.
	 *
	 * @return array The results of Reign_Checkup::evaluate().
	 */
	public static function run(): array {
		$results = Reign_Checkup::evaluate( self::facts() );
		Reign_Checkup::remember( $results );

		return $results;
	}

	/**
	 * Handle the Run check-up again button: run the checks, say the score and go back to the first stop.
	 *
	 * @return void
	 */
	public static function handle_run() {
		if ( ! current_user_can( Reign_Admin_Page::CAPABILITY ) ) {
			wp_die(
				esc_html__( 'You are not allowed to run the Reign.com Checkout check-up.', 'reign-com-checkout' ),
				'',
				array( 'response' => 403 )
			);
		}

		// A nonce that does not verify ends the request here with a 403, through wp_nonce_ays()
		// (wp-includes/pluggable.php:1395).
		check_admin_referer( self::ACTION );

		$results = self::run();

		Reign_Admin_Page::flash(
			'info',
			sprintf(
				/* translators: %d: the readiness score, a whole number from 0 to 100. */
				__( 'Check-up done: %d out of 100.', 'reign-com-checkout' ),
				Reign_Checkup::score( $results )
			)
		);

		wp_safe_redirect( Reign_Admin_Page::url( 1 ) );
		exit;
	}

	/**
	 * How many published products there are, and how many have a SKU, an image, or need shipping.
	 *
	 * Only the newest products are read. The cap keeps the page fast on a large catalog, and a share
	 * of the newest products is a fair signal of the whole catalog.
	 *
	 * @return array products_total, products_with_sku, products_with_image and products_physical.
	 */
	private static function product_facts(): array {
		$facts = array(
			'products_total'      => 0,
			'products_with_sku'   => 0,
			'products_with_image' => 0,
			'products_physical'   => 0,
		);

		$products = wc_get_products(
			array(
				'status' => 'publish',
				'limit'  => self::PRODUCT_SAMPLE,
				'return' => 'objects',
			)
		);

		if ( ! is_array( $products ) ) {
			return $facts;
		}

		foreach ( $products as $product ) {
			if ( ! $product instanceof WC_Product ) {
				continue;
			}

			++$facts['products_total'];

			if ( '' !== (string) $product->get_sku() ) {
				++$facts['products_with_sku'];
			}

			if ( ! empty( $product->get_image_id() ) ) {
				++$facts['products_with_image'];
			}

			if ( $product->needs_shipping() ) {
				++$facts['products_physical'];
			}
		}

		return $facts;
	}

	/**
	 * The currency Reign holds for the store, which it sent when the store connected.
	 *
	 * @return string The currency code, or an empty string before a connection.
	 */
	private static function store_currency(): string {
		$store = Reign_Settings::get( 'store' );

		return is_array( $store ) && isset( $store['currency'] ) && is_string( $store['currency'] ) ? $store['currency'] : '';
	}

	/**
	 * The text of a constant from wp-config.php.
	 *
	 * @param string $name The constant name.
	 * @return string The value, or an empty string when the constant is not defined or holds no text.
	 */
	private static function constant_text( $name ): string {
		if ( ! defined( $name ) ) {
			return '';
		}

		$value = constant( $name );

		return is_string( $value ) ? $value : '';
	}

	/**
	 * Whether WooCommerce keeps its orders in its own tables.
	 *
	 * The class is looked up first, so an older WooCommerce reads as off.
	 *
	 * @return bool
	 */
	private static function hpos_on(): bool {
		$util = \Automattic\WooCommerce\Utilities\OrderUtil::class;

		return class_exists( $util )
			&& is_callable( array( $util, 'custom_orders_table_usage_is_enabled' ) )
			&& true === call_user_func( array( $util, 'custom_orders_table_usage_is_enabled' ) );
	}
}
