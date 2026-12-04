<?php
/**
 * Runs when a merchant deletes the plugin, and removes what the plugin stored.
 *
 * Every option and transient the plugin family writes starts with Reign_Keys::OPTION_PREFIX, so
 * one sweep by that prefix also takes the rows of any part of the family that writes under it. The
 * reconciler's scheduled action goes with them. Orders, their meta and refunds belong to the
 * merchant and stay.
 *
 * WordPress runs this file without loading the plugin, so it loads the one class it needs.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

require_once __DIR__ . '/includes/class-reign-keys.php';

if ( ! function_exists( 'reign_checkout_uninstall_site' ) ) {
	/**
	 * Remove the plugin's options, transients and scheduled action from the current site.
	 *
	 * The function is declared only if it is not there yet, so a test can include this file again.
	 *
	 * @return void
	 */
	function reign_checkout_uninstall_site() {
		global $wpdb;

		// A transient is two option rows, one for the value and one for the timeout. Each prefix is
		// swept on its own, so a row whose partner is already gone is found too.
		$prefixes = array(
			Reign_Keys::OPTION_PREFIX,
			'_transient_' . Reign_Keys::OPTION_PREFIX,
			'_transient_timeout_' . Reign_Keys::OPTION_PREFIX,
		);

		foreach ( $prefixes as $prefix ) {
			// An underscore in a LIKE pattern matches any one character, so the prefix is escaped.
			// A direct query on purpose: a one-time sweep of the plugin's prefixed options at uninstall.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$names = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s",
					$wpdb->esc_like( $prefix ) . '%'
				)
			);

			// delete_option() rather than a DELETE query, so the object cache drops the rows too.
			foreach ( $names as $name ) {
				delete_option( $name );
			}
		}

		// A persistent object cache keeps transients out of the table, so the sweep cannot see them.
		delete_transient( Reign_Keys::TRANSIENT_MANIFEST );
		delete_transient( Reign_Keys::TRANSIENT_WATCHDOG );

		// WooCommerce keeps a payment gateway's settings in woocommerce_<gateway id>_settings.
		delete_option( 'woocommerce_' . Reign_Keys::GATEWAY_ID . '_settings' );

		// Action Scheduler comes with WooCommerce, which the merchant may have deactivated or deleted first.
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( Reign_Keys::ACTION_RECONCILE );
		}
	}
}

if ( is_multisite() ) {
	// Options, transients and Action Scheduler's tables are kept per site, so every site is visited.
	// get_sites() stops at 100 sites unless number is 0 (wp-includes/class-wp-site-query.php:486).
	$reign_site_ids = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);

	foreach ( $reign_site_ids as $reign_site_id ) {
		switch_to_blog( $reign_site_id );
		reign_checkout_uninstall_site();
		restore_current_blog();
	}
} else {
	reign_checkout_uninstall_site();
}

// Users belong to the whole network, so each user's dismissed setup notice is removed once.
delete_metadata( 'user', 0, Reign_Keys::USER_META_NOTICE_DISMISSED, '', true );
