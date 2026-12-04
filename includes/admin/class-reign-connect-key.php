<?php
/**
 * Connect with a key, and disconnect, from stop 2 of the Reign.com Checkout screen.
 *
 * The key form serves the sites one-click connect cannot: a browser that blocks the Reign tab, a
 * staging site behind basic auth, an agency working for the merchant, and the sandbox. The merchant
 * pastes the connection key, the callback secret, the event secret and the checkout host from the
 * store's WooCommerce card in Reign. Reign_Connection::finish() proves the key exactly as it proves
 * the answer of one-click connect, and stores nothing until Reign accepts it.
 *
 * A posted key or secret is never flashed, logged, put in a redirect or printed back in a field.
 * Every message is a fixed sentence, and every redirect goes to a stop of the screen.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Reign_Connect_Key {

	/** The admin-post.php action of the key form, which is also the action of its nonce. */
	const ACTION_KEY = 'reign_checkout_connect_key';

	/** The admin-post.php action of the Disconnect button, which is also the action of its nonce. */
	const ACTION_DISCONNECT = 'reign_checkout_disconnect';

	/**
	 * Hook the two handlers.
	 *
	 * Only the logged-in hooks are used, so a post without a login gets admin-post.php's own answer.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'admin_post_' . self::ACTION_KEY, array( __CLASS__, 'handle_key' ) );
		add_action( 'admin_post_' . self::ACTION_DISCONNECT, array( __CLASS__, 'handle_disconnect' ) );
	}

	/**
	 * The checkout host in a pasted value.
	 *
	 * A merchant may paste the whole checkout address rather than its host, so a value with a scheme
	 * is cut down to its host. A value that names any port is refused rather than cut down, since the
	 * host is stored without a port and the checkout would open on the default one. Nothing else is
	 * checked here, because store_connection() refuses any value that is not a bare host name.
	 *
	 * @param mixed $input The pasted value.
	 * @return string The host in lower case; empty when the value is not a single value, holds no host
	 *                or names a port.
	 */
	public static function host_from( $input ): string {
		$host = is_scalar( $input ) ? trim( (string) $input ) : '';

		if ( false !== strpos( $host, '://' ) ) {
			// wp_parse_url() answers null for an address without a port (wp-includes/http.php:847), and
			// false for one it cannot read (:776), which names no host either.
			if ( null !== wp_parse_url( $host, PHP_URL_PORT ) ) {
				return '';
			}
			$host = (string) wp_parse_url( $host, PHP_URL_HOST );
		} elseif ( false !== strpos( $host, ':' ) ) {
			return '';
		}

		return strtolower( $host );
	}

	/**
	 * Connect with the key the merchant pasted, then send them to the next stop.
	 *
	 * Runs from admin-post.php for a logged-in user. A user without the capability or the nonce gets a
	 * 403. Any later refusal sends the merchant back to a stop with a fixed sentence, and leaves the
	 * connection the site holds as it is.
	 *
	 * @return void
	 */
	public static function handle_key() {
		self::require_capability();

		// A nonce that does not verify ends the request here with a 403, through wp_nonce_ays()
		// (wp-includes/pluggable.php:1395).
		check_admin_referer( self::ACTION_KEY );

		// Secrets posted over plain http have crossed the network in the clear, so they are not read
		// and the merchant turns on https first. The cached check-up cannot be the only guard, since
		// it is empty after every connect, every disconnect and ten minutes.
		if ( ! is_ssl() ) {
			Reign_Admin_Page::flash( 'error', __( 'Turn on HTTPS for your site and set its WordPress address to https, then press Run check-up again.', 'reign-com-checkout' ) );
			self::go( 1 );
		}

		// A key cannot get around a site without https, old software or a second Reign plugin, so
		// those stop it as they stop one-click connect. A failed REST or reach check does not, since
		// the key is for sites Reign cannot reach.
		$latest = Reign_Checkup::latest();
		if ( array() !== $latest && ! Reign_Checkup::key_fallback_ok( $latest ) ) {
			Reign_Admin_Page::flash( 'error', __( 'Fix what the check-up lists first, then connect.', 'reign-com-checkout' ) );
			self::go( 1 );
		}

		$answer = array(
			'secretKey'      => self::field( 'reign_checkout_secret_key' ),
			'callbackSecret' => self::field( 'reign_checkout_callback_secret' ),
			'eventSecret'    => self::field( 'reign_checkout_event_secret' ),
			'checkoutHost'   => self::host_from( self::field( 'reign_checkout_checkout_host' ) ),
			'store'          => array(
				// The key form does not ask for the store's code, so none is stored.
				'code'     => '',
				// WordPress keeps the site title escaped for HTML (sanitize_option() in
				// wp-includes/formatting.php:4998), and the stored name is plain text.
				'name'     => wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ),
				// Reign's stores take US dollars only, and the store's card in Reign shows no other.
				'currency' => 'USD',
			),
		);

		$done = Reign_Connection::finish( $answer, 'key' );
		if ( is_wp_error( $done ) ) {
			Reign_Admin_Page::flash( 'error', Reign_Connection::message_for( $done, 'key' ) );
			self::go( 2 );
		}

		// A key brings Reign no logo, colors or store name, so the record of a brand kit sent with an
		// earlier connect is cleared and stop 3 tells the merchant.
		update_option( Reign_Connection::OPTION_BRAND_SENT, 0, false );

		Reign_Admin_Page::flash( 'success', __( "Connected to Reign with your key. On your store's WooCommerce card in Reign, press Test connection to prove Reign can reach this site.", 'reign-com-checkout' ) );
		self::go( 3 );
	}

	/**
	 * Forget the connection on this site, then send the merchant back to stop 2.
	 *
	 * The plugin holds no credential that may revoke a key, since a checkout key reaches only the
	 * checkout session routes, so the merchant revokes it on the store's card in Reign. The badges
	 * the merchant earned stay.
	 *
	 * @return void
	 */
	public static function handle_disconnect() {
		self::require_capability();

		// A nonce that does not verify ends the request here with a 403, through wp_nonce_ays()
		// (wp-includes/pluggable.php:1395).
		check_admin_referer( self::ACTION_DISCONNECT );

		Reign_Secrets::disconnect();
		delete_option( Reign_Connection::OPTION_PATH );
		// A site with no connection holds no key that could have stopped working.
		delete_option( Reign_Connection::OPTION_RECONNECT );
		// The cached check-up describes the connected site, so it goes with the connection.
		delete_transient( Reign_Checkup::TRANSIENT_LATEST );

		Reign_Admin_Page::flash( 'success', __( "Disconnected here. Checkout is back on WooCommerce. To revoke the key at once, press Disconnect on your store's WooCommerce card in Reign.", 'reign-com-checkout' ) );
		self::go( 2 );
	}

	/**
	 * End the request with a 403 for a user who may not connect the site.
	 *
	 * @return void
	 */
	private static function require_capability() {
		if ( ! current_user_can( Reign_Admin_Page::CAPABILITY ) ) {
			wp_die(
				esc_html__( 'You are not allowed to connect this site.', 'reign-com-checkout' ),
				'',
				array( 'response' => 403 )
			);
		}
	}

	/**
	 * One field of the key form, as the merchant pasted it.
	 *
	 * sanitize_text_field() is left out on purpose: it removes anything shaped like a tag or a
	 * percent-encoded octet (wp-includes/formatting.php:5736), which could change a valid secret.
	 * store_connection() checks each value strictly instead, and the secrets are stored sealed and
	 * never printed.
	 *
	 * @param string $name The field name.
	 * @return string Empty when the field is missing or is not a single string.
	 */
	private static function field( $name ): string {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.NonceVerification.Missing
		return isset( $_POST[ $name ] ) && is_string( $_POST[ $name ] ) ? trim( wp_unslash( $_POST[ $name ] ) ) : '';
	}

	/**
	 * Send the merchant to a stop of the Reign.com Checkout screen and end the request.
	 *
	 * The address names the stop only, never a posted value.
	 *
	 * @param int $stop The stop number.
	 * @return void
	 */
	private static function go( $stop ) {
		wp_safe_redirect( Reign_Admin_Page::url( $stop ) );
		exit;
	}
}
