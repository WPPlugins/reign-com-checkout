<?php
/**
 * Starts the admin side of the plugin.
 *
 * Reign_Plugin::boot() calls init() on every request. The components that react to events from the
 * storefront, REST and cron start for everyone. The ones that only draw admin screens or answer
 * admin-post.php start when the request is inside wp-admin, so a shopper's page load never pays for
 * them.
 *
 * Every class named below is optional: a name without a class, or a class without init(), is
 * skipped. That lets the admin grow one part at a time without any part breaking the rest.
 *
 * Nothing here translates text. The text domain loads on init, after this runs.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Reign_Admin {

	/** Option that holds when the first admin request after activation happened, as a Unix timestamp. */
	const OPTION_ACTIVATED_AT = 'reign_checkout_activated_at';

	/** Components that listen on storefront, REST and cron requests too, because their events happen there. */
	const EVERYWHERE = array( 'Reign_Proof', 'Reign_Badges', 'Reign_Scoreboard' );

	/** Components that only draw admin screens or answer admin-post.php. */
	const ADMIN_ONLY = array(
		'Reign_Admin_Page',
		'Reign_Checkup_Runner',
		'Reign_Connect',
		'Reign_Connect_Key',
		'Reign_Stop_Brand',
		'Reign_Stop_Preview',
		'Reign_Stop_Live',
		'Reign_Dashboard_Widget',
		'Reign_Privacy',
	);

	/**
	 * Start the components for this request.
	 *
	 * @return void
	 */
	public static function init() {
		self::start( self::EVERYWHERE );

		if ( is_admin() ) {
			self::init_admin();
		}
	}

	/**
	 * Start the components that only matter inside wp-admin, and stamp the activation clock.
	 *
	 * @return void
	 */
	public static function init_admin() {
		self::start( self::ADMIN_ONLY );

		// The activation hook's request never runs boot(), so the first admin request after
		// activation is the one that stamps the clock.
		if ( false === get_option( self::OPTION_ACTIVATED_AT ) ) {
			add_option( self::OPTION_ACTIVATED_AT, time(), '', true );
		}
	}

	/**
	 * When the first admin request after activation happened.
	 *
	 * @return int A Unix timestamp, or 0 before the first admin request.
	 */
	public static function activated_at(): int {
		return (int) get_option( self::OPTION_ACTIVATED_AT, 0 );
	}

	/**
	 * Call init() on each class that exists and has one.
	 *
	 * @param array $classes The class names, in the order they start.
	 * @return void
	 */
	private static function start( array $classes ) {
		foreach ( $classes as $class ) {
			if ( class_exists( $class ) && is_callable( array( $class, 'init' ) ) ) {
				call_user_func( array( $class, 'init' ) );
			}
		}
	}
}
