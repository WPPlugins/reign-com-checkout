<?php
/**
 * Starts the plugin: the WooCommerce floor, the compatibility declaration and the components.
 *
 * The main plugin file only registers the hooks below. Everything else happens here, after
 * WooCommerce has loaded. The plugin folder sorts before woocommerce, so WC_VERSION does not exist
 * while this plugin's file loads; the version is read from plugins_loaded on.
 *
 * Nothing in this class translates text before the init action, because WordPress reports a
 * translation loaded too early.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Reign_Plugin {

	/**
	 * The components, in the order they start. Each one hooks itself from a static init() method;
	 * a name without a class, or a class without init(), is skipped. The updater is not among them,
	 * because start() hooks it before the floor check, so it is hooked once.
	 */
	const COMPONENTS = array(
		'Reign_Settings',
		'Reign_Gateway',
		'Reign_Takeover',
		'Reign_Rest',
		'Reign_Return',
		'Reign_Back',
		'Reign_Reconciler',
		'Reign_Admin',
	);

	/**
	 * Whether boot() already started the components, so a second call cannot hook them twice.
	 *
	 * @var bool
	 */
	private static $booted = false;

	/**
	 * Whether a WooCommerce version is at or above the plugin's floor.
	 *
	 * A release candidate of the floor version, such as 9.2-rc.1, sorts below it and is refused.
	 *
	 * @param string|null $version The version to test; null reads the running WooCommerce.
	 * @return bool False for an empty or missing version.
	 */
	public static function wc_ready( $version = null ): bool {
		if ( null === $version ) {
			$version = self::running_wc_version();
		}

		return is_string( $version )
			&& '' !== $version
			&& version_compare( $version, Reign_Keys::WC_MIN_VERSION, '>=' );
	}

	/**
	 * Why the plugin cannot run on this site, as text for an administrator.
	 *
	 * This translates, so call it from the init action on, never earlier.
	 *
	 * @param string|null $version The WooCommerce version to judge; null reads the running one.
	 * @return string Empty when WooCommerce is new enough.
	 */
	public static function activation_error( $version = null ): string {
		if ( null === $version ) {
			$version = self::running_wc_version();
		}

		if ( self::wc_ready( $version ) ) {
			return '';
		}

		if ( ! is_string( $version ) || '' === $version ) {
			return sprintf(
				/* translators: %s: the oldest WooCommerce version the plugin supports, for example 9.2. */
				__( 'Reign.com Checkout needs WooCommerce %s or newer, and WooCommerce is not active.', 'reign-com-checkout' ),
				Reign_Keys::WC_MIN_VERSION
			);
		}

		return sprintf(
			/* translators: 1: the oldest WooCommerce version the plugin supports, for example 9.2. 2: the WooCommerce version this site runs. */
			__( 'Reign.com Checkout needs WooCommerce %1$s or newer. This site runs WooCommerce %2$s.', 'reign-com-checkout' ),
			Reign_Keys::WC_MIN_VERSION,
			$version
		);
	}

	/**
	 * Activation hook: refuse to activate on a WooCommerce below the floor.
	 *
	 * WordPress runs this before it saves the plugin as active, so stopping here leaves the plugin
	 * inactive. WordPress passes a network flag; it is not needed, so none is declared.
	 *
	 * @return void
	 */
	public static function activate() {
		$error = self::activation_error();
		if ( '' === $error ) {
			return;
		}

		wp_die(
			esc_html( $error ),
			esc_html__( 'Plugin could not be activated', 'reign-com-checkout' ),
			array( 'back_link' => true )
		);
	}

	/**
	 * Stop the reconciler while the plugin is inactive.
	 *
	 * The WooCommerce Marketplace asks an extension to unschedule its actions when it is deactivated.
	 * The watchdog's transient goes too, so the first Action Scheduler load after reactivation
	 * schedules the run again (Reign_Reconciler::watchdog()).
	 *
	 * @return void
	 */
	public static function deactivate() {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( Reign_Keys::ACTION_RECONCILE );
		}

		delete_transient( Reign_Keys::TRANSIENT_WATCHDOG );
	}

	/**
	 * Declare compatibility with high-performance order storage and with the block checkout.
	 *
	 * Runs on before_woocommerce_init, the only moment WooCommerce accepts a declaration without
	 * reporting a doing-it-wrong notice. The plugin keeps its order data in order meta written
	 * through the WooCommerce order objects, which is what that storage requires, and it takes
	 * over the block checkout as well as the classic one.
	 *
	 * @return void
	 */
	public static function declare_compatibility() {
		if ( ! class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			return;
		}

		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', REIGN_CHECKOUT_FILE, true );
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', REIGN_CHECKOUT_FILE, true );
	}

	/**
	 * Start the plugin once WooCommerce has loaded.
	 *
	 * Below the floor the components stay off and an administrator is told why. This takes no
	 * argument, because plugins_loaded passes an empty string to a callback that accepts one.
	 *
	 * @return void
	 */
	public static function boot() {
		self::start();
	}

	/**
	 * Start the components when WooCommerce is at or above the floor.
	 *
	 * Updates come from wordpress.org, and WordPress loads the plugin's translations from there on its
	 * own, so neither is hooked here.
	 *
	 * @param string|null $version The WooCommerce version to judge; null reads the running one.
	 * @return void
	 */
	private static function start( $version = null ) {
		if ( self::$booted ) {
			return;
		}

		if ( ! self::wc_ready( $version ) ) {
			add_action( 'admin_notices', array( __CLASS__, 'render_floor_notice' ) );
			return;
		}

		self::$booted = true;

		foreach ( self::COMPONENTS as $component ) {
			if ( is_callable( array( $component, 'init' ) ) ) {
				call_user_func( array( $component, 'init' ) );
			}
		}
	}

	/**
	 * Show administrators why the plugin is switched off.
	 *
	 * @return void
	 */
	public static function render_floor_notice() {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}

		$error = self::activation_error();
		if ( '' === $error ) {
			return;
		}

		printf( '<div class="notice notice-error"><p>%s</p></div>', esc_html( $error ) );
	}

	/**
	 * Reads a gateway session. Every reader goes through here, so tests can answer it.
	 *
	 * A pre-read filter answer counts only when it is a read (an array) or a WP_Error; anything
	 * else is ignored and the gateway is asked.
	 *
	 * @param string $session_id The gateway session id.
	 * @return array|WP_Error The session read, or why there is none.
	 */
	public static function read_session( $session_id ) {
		$pre = apply_filters( Reign_Keys::FILTER_PRE_READ_SESSION, null, $session_id );
		if ( is_array( $pre ) || is_wp_error( $pre ) ) {
			return $pre;
		}

		if ( ! class_exists( 'Reign_Client' ) ) {
			return new WP_Error( 'reign_not_ready', 'The Reign client is not loaded.' );
		}

		$client = Reign_Client::from_settings();
		if ( is_wp_error( $client ) ) {
			return $client;
		}

		$result = $client->get_session( $session_id );
		if ( $result->ok && is_array( $result->data ) ) {
			return $result->data;
		}

		return new WP_Error(
			'reign_session_read_failed',
			'Reign did not return the session.',
			array(
				'status' => $result->status,
				'code'   => $result->code,
			)
		);
	}

	/**
	 * The running WooCommerce version.
	 *
	 * @return string Empty when WooCommerce has not loaded.
	 */
	private static function running_wc_version(): string {
		return defined( 'WC_VERSION' ) ? (string) WC_VERSION : '';
	}
}
