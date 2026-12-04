<?php
/**
 * The end of every connect: the keys Reign hands over, proved before anything is stored.
 *
 * Both ways of connecting end in finish(): the bound flow, where the merchant approves the store in
 * Reign and the plugin trades the one-time code for the keys, and the key the merchant pastes. The
 * key is checked for its shape and its mode, then GET /v1/me must accept it as a key whose only
 * scope is checkout. Until then nothing is written, so a key that does not prove leaves the
 * connection the site holds, and the switch, exactly as they stand.
 *
 * No log line, error or message here carries a key, a secret, a verifier or a code. The log lines
 * hold codes, statuses and the path only.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Reign_Connection {

	/** Action that fires once a new connection is stored, with the path it came by: pkce or key. */
	const ACTION_CONNECTED = 'reign_checkout_admin_connected';

	/** Option that records the path the stored connection came by. */
	const OPTION_PATH = 'reign_checkout_connect_path';

	/** Option that records that the store's brand went to Reign. */
	const OPTION_BRAND_SENT = 'reign_checkout_brand_sent';

	/**
	 * Option that holds the time a one-click connect last failed after Reign may have retired this
	 * site's key. Uninstall sweeps it with the plugin's prefix.
	 */
	const OPTION_RECONNECT = 'reign_checkout_reconnect_needed';

	/** Transient that caches the latest check-up, which a new connection makes stale. */
	const TRANSIENT_CHECKUP = 'reign_checkout_checkup';

	/**
	 * The path the stored connection came by.
	 *
	 * @return string pkce or key; empty while the store is not connected.
	 */
	public static function path(): string {
		if ( ! Reign_Secrets::is_connected() ) {
			return '';
		}

		$path = get_option( self::OPTION_PATH, '' );

		return is_string( $path ) ? $path : '';
	}

	/**
	 * Whether stop 2 warns that the last one-click connect did not finish.
	 *
	 * @return bool
	 */
	public static function reconnect_needed(): bool {
		return 0 < (int) get_option( self::OPTION_RECONNECT, 0 );
	}

	/**
	 * Keep the warning on stop 2 until a connect finishes or the merchant disconnects.
	 *
	 * The option is not autoloaded, since only stop 2 reads it.
	 *
	 * @return void
	 */
	public static function mark_reconnect_needed() {
		update_option( self::OPTION_RECONNECT, time(), false );
	}

	/**
	 * Whether the bound flow may be offered.
	 *
	 * Production always offers it. Reign has not confirmed that its sandbox portal is open to
	 * merchants, so a sandbox store connects with a pasted key, unless a developer points the plugin
	 * at an app of their own, as the test harness does.
	 *
	 * @param string $environment  production or sandbox.
	 * @param bool   $has_dev_base Whether REIGN_CHECKOUT_APP_BASE names an app.
	 * @return bool
	 */
	public static function pkce_allowed( $environment, $has_dev_base ): bool {
		return 'production' === $environment || true === $has_dev_base;
	}

	/**
	 * Whether the bound flow may be offered on this site, in the environment the merchant chose.
	 *
	 * Only a non-empty string counts as an app base, since Reign_Client::app_base() ignores anything
	 * else and would send the merchant to the sandbox app regardless.
	 *
	 * @return bool
	 */
	public static function pkce_available(): bool {
		$dev_base = defined( 'REIGN_CHECKOUT_APP_BASE' ) ? constant( 'REIGN_CHECKOUT_APP_BASE' ) : '';

		return self::pkce_allowed( Reign_Settings::get( 'environment' ), is_string( $dev_base ) && '' !== $dev_base );
	}

	/**
	 * Prove the keys of a connect answer, then store them.
	 *
	 * The key's shape and mode are checked first, so a key of the other environment never reaches
	 * Reign. Then the new key itself asks GET /v1/me, so a stored key never vouches for it, and a
	 * proof that got no answer or met a fault on Reign's side is asked once more. The other fields are
	 * checked where the connection is stored, and a refusal there writes nothing either. Only a stored
	 * connection ends the reconnect warning, records its path, schedules the reconciler, clears the
	 * cached check-up and tells the listeners.
	 *
	 * The switch is never touched: connecting does not turn Reign.com Checkout on, and a connect that
	 * fails does not turn it off.
	 *
	 * @param array  $answer The answer: secretKey, callbackSecret, eventSecret, checkoutHost and
	 *                       store, with the store's code, name and currency.
	 * @param string $path   The path the merchant came by: pkce or key.
	 * @return true|WP_Error
	 */
	public static function finish( array $answer, $path ) {
		$store      = isset( $answer['store'] ) && is_array( $answer['store'] ) ? $answer['store'] : array();
		$connection = array(
			'secret_key'      => self::text( $answer, 'secretKey' ),
			'callback_secret' => self::text( $answer, 'callbackSecret' ),
			'checkout_host'   => self::text( $answer, 'checkoutHost' ),
			'store'           => array(
				'id'       => self::text( $store, 'code' ),
				'name'     => self::text( $store, 'name' ),
				'currency' => self::text( $store, 'currency' ),
			),
		);

		// An answer without an event secret keeps the one already stored, so an empty one is left
		// out rather than refused.
		if ( isset( $answer['eventSecret'] ) && is_string( $answer['eventSecret'] ) && '' !== $answer['eventSecret'] ) {
			$connection['event_secret'] = $answer['eventSecret'];
		}

		$key = $connection['secret_key'];
		if ( 1 !== preg_match( Reign_Secrets::KEY_PATTERN, $key, $mode ) ) {
			return new WP_Error( 'reign_key_invalid', 'The Reign secret key is not valid.' );
		}

		$environment = 'sandbox' === Reign_Settings::get( 'environment' ) ? 'sandbox' : 'production';
		if ( ( 'live' === $mode[1] ? 'production' : 'sandbox' ) !== $environment ) {
			return new WP_Error( 'reign_key_mode_mismatch', 'A live Reign key works only in production, and a test key only in sandbox.' );
		}

		$client = new Reign_Client( Reign_Client::api_base( $environment ), $key );
		$me     = $client->get_me();
		// A proof that got no answer, or met a fault on Reign's side, is asked for once more before the
		// connect fails, since after a one-click exchange Reign has already retired the key this site
		// held. A refusal or too many tries would answer the same again, so the status alone decides,
		// and only the second answer is judged and logged.
		if ( ! $me->ok && ( 0 === $me->status || $me->status >= 500 ) ) {
			$me = $client->get_me();
		}
		if ( ! $me->ok ) {
			Reign_Logger::warning(
				'reign_connect_unproven',
				array(
					'code'   => $me->code,
					'status' => $me->status,
				)
			);

			return new WP_Error( 'reign_connect_unproven', 'The key was not accepted.', array( 'status' => $me->status ) );
		}

		// Checkout must be the only scope: a key that can do more than the plugin needs stays out of
		// the site.
		if ( array( 'checkout' ) !== ( $me->data['scopes'] ?? null ) ) {
			Reign_Logger::warning( 'reign_connect_wrong_scope' );

			return new WP_Error( 'reign_connect_wrong_scope', 'The key is not a checkout key.' );
		}

		$stored = Reign_Secrets::store_connection( $connection );
		if ( is_wp_error( $stored ) ) {
			return $stored;
		}

		// The key that may have stopped working is replaced, so stop 2 stops warning.
		delete_option( self::OPTION_RECONNECT );
		update_option( self::OPTION_PATH, $path, false );

		if ( is_callable( array( 'Reign_Reconciler', 'ensure_scheduled' ) ) ) {
			Reign_Reconciler::ensure_scheduled();
		}

		delete_transient( self::TRANSIENT_CHECKUP );

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- The hook name is a class constant that starts with reign_checkout_.
		do_action( self::ACTION_CONNECTED, $path );
		Reign_Logger::info( 'reign_connect_done', array( 'path' => $path ) );

		return true;
	}

	/**
	 * The merchant's sentence for a connect error, naming the fix on the path the merchant took.
	 *
	 * One-click connect asks the merchant to fill in nothing, so its sentences send them back to
	 * Connect, and a field of Reign's answer that this site refuses reads as Reign's to fix. The key
	 * form's sentences name the field to copy again and the form's own button. Any path other than
	 * pkce reads as the key form.
	 *
	 * The error's own message is plain English for developers. This one is translated, and like
	 * that one it never repeats a field of the answer.
	 *
	 * @param WP_Error $error What a connect returned.
	 * @param string   $path  The path the merchant took: pkce or key.
	 * @return string
	 */
	public static function message_for( WP_Error $error, string $path ): string {
		$code = (string) $error->get_error_code();

		if ( 'pkce' === $path ) {
			switch ( $code ) {
				case 'reign_key_invalid':
				case 'reign_key_mode_mismatch':
				case 'reign_callback_secret_invalid':
				case 'reign_event_secret_invalid':
				case 'reign_checkout_host_invalid':
				case 'reign_connect_wrong_scope':
					return __( 'Reign sent a connection this site cannot use. Press Connect again, and if this keeps happening, contact Reign support.', 'reign-com-checkout' );

				case 'reign_connect_unproven':
					return __( 'Reign did not accept the new key. Press Connect again.', 'reign-com-checkout' );

				case 'reign_secrets_not_stored':
					return __( 'This site could not save the connection. Press Connect again.', 'reign-com-checkout' );
			}

			return __( 'Reign could not finish connecting. Press Connect again.', 'reign-com-checkout' );
		}

		switch ( $code ) {
			case 'reign_key_invalid':
				return __( "That connection key does not look right. Copy it again from your store's WooCommerce card in Reign.", 'reign-com-checkout' );

			case 'reign_key_mode_mismatch':
				return __( "That key is for the other environment. Paste a key made for the environment this step shows, from your store's WooCommerce card in Reign.", 'reign-com-checkout' );

			case 'reign_callback_secret_invalid':
				return __( "That callback secret does not look right. Copy it again from your store's WooCommerce card in Reign.", 'reign-com-checkout' );

			case 'reign_event_secret_invalid':
				return __( "That order updates secret does not look right. Copy it again from your store's WooCommerce card in Reign, or leave it empty.", 'reign-com-checkout' );

			case 'reign_checkout_host_invalid':
				return __( "That checkout host does not look right. Copy it again from your store's WooCommerce card in Reign.", 'reign-com-checkout' );

			case 'reign_connect_unproven':
				return __( 'Reign did not accept this key. Copy the whole connection key again, then press Connect with this key.', 'reign-com-checkout' );

			case 'reign_connect_wrong_scope':
				return __( "That key is not a checkout key. Create a connection key on your store's WooCommerce card in Reign.", 'reign-com-checkout' );

			case 'reign_secrets_not_stored':
				return __( 'This site could not save the connection. Press Connect with this key again.', 'reign-com-checkout' );
		}

		return __( 'Reign could not finish connecting. Press Connect with this key again.', 'reign-com-checkout' );
	}

	/**
	 * One field of an answer as text.
	 *
	 * A field that is missing, or that is not a single value, reads as empty, so a list in the
	 * answer is refused as a missing field rather than stored as the word Array.
	 *
	 * @param array  $fields The answer, or its store.
	 * @param string $name   The field.
	 * @return string
	 */
	private static function text( array $fields, $name ): string {
		return isset( $fields[ $name ] ) && is_scalar( $fields[ $name ] ) ? (string) $fields[ $name ] : '';
	}
}
