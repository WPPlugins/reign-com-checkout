<?php
/**
 * The merchant settings, kept in one autoloaded option.
 *
 * A merchant changes them only through handle_save(), which admin-post.php runs for the settings
 * form. It asks for manage_woocommerce, the capability WooCommerce gives shop managers, and for a
 * nonce. The option is not registered for options.php: that screen asks for manage_options, which
 * shop managers do not have, and it would write the option without the checks below.
 *
 * is_live() decides on every call whether the takeover may run, so it stays off beside a legacy
 * checkout plugin, without a usable connection or off https, whatever the settings say.
 *
 * Nothing here translates text before the init action.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Reign_Settings {

	/** Every setting, with its value when nothing usable is stored. Reign.com Checkout starts off. */
	const DEFAULTS = array(
		'enabled'         => 'no',
		'environment'     => 'production',
		'checkout_host'   => '',
		'store'           => array(),
		'connected_at'    => 0,
		'expires_minutes' => 360,
	);

	/** The admin-post.php action of the settings form, which is also the action of its nonce. */
	const SAVE_ACTION = 'reign_checkout_save_settings';

	/** Capability that may change the settings; WooCommerce gives it to shop managers and administrators. */
	const CAPABILITY = 'manage_woocommerce';

	/** Slug of the settings page the handler sends the merchant back to. */
	const PAGE_SLUG = 'reign-checkout';

	/** Query argument that tells the settings page which notice to show. */
	const QUERY_NOTICE = 'reign_checkout_notice';

	/** Form field of the switch. A box left unticked sends nothing, which reads as off. */
	const FIELD_ENABLED = 'reign_checkout_enabled';

	/** Form field of the environment. When it is not sent, the saved environment stays. */
	const FIELD_ENVIRONMENT = 'reign_checkout_environment';

	/** Filter that answers whether a legacy checkout plugin is active beside this one. */
	const FILTER_LEGACY_ACTIVE = 'reign_checkout_legacy_plugin_active';

	/** The environments a merchant can choose. */
	const ENVIRONMENTS = array( 'production', 'sandbox' );

	/** A bare lowercase host name of two or more labels: no scheme, port, path or trailing dot. */
	const HOST_PATTERN = '/\A[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)+\z/';

	/** Shortest session lifetime, in minutes. */
	const EXPIRES_MIN = 30;

	/** Longest session lifetime, in minutes. */
	const EXPIRES_MAX = 1380;

	/** The store fields kept from a connection; each must be a string. */
	const STORE_FIELDS = array( 'id', 'name', 'currency' );

	/**
	 * Hook the settings form handler.
	 *
	 * Only the logged-in hook is used, so a post without a login gets admin-post.php's own 400.
	 * register_setting() is never called, so options.php cannot write the option.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'admin_post_' . self::SAVE_ACTION, array( __CLASS__, 'handle_save' ) );
	}

	/**
	 * Every setting, normalized, with the default for anything missing.
	 *
	 * A stored value that is not an array reads as empty, and keys the plugin does not know are
	 * left out.
	 *
	 * @return array
	 */
	public static function all(): array {
		$stored = get_option( Reign_Keys::OPTION_SETTINGS, array() );
		if ( ! is_array( $stored ) ) {
			$stored = array();
		}

		$settings = array();
		foreach ( self::DEFAULTS as $key => $default ) {
			$settings[ $key ] = array_key_exists( $key, $stored ) ? self::normalize( $key, $stored[ $key ] ) : $default;
		}

		return $settings;
	}

	/**
	 * One setting.
	 *
	 * @param string $key A key of DEFAULTS.
	 * @return mixed The normalized value, or null for a key the plugin does not know.
	 */
	public static function get( $key ) {
		$settings = self::all();

		return is_string( $key ) && array_key_exists( $key, $settings ) ? $settings[ $key ] : null;
	}

	/**
	 * Change some settings and save them all.
	 *
	 * This skips the checks of handle_save(), so it is for the plugin's own code and never for form
	 * input. Keys the plugin does not know are ignored.
	 *
	 * @param array $changes New values by key; each is normalized before it is saved.
	 * @return void
	 */
	public static function update( array $changes ) {
		$merged = self::all();

		foreach ( $changes as $key => $value ) {
			if ( is_string( $key ) && array_key_exists( $key, self::DEFAULTS ) ) {
				$merged[ $key ] = self::normalize( $key, $value );
			}
		}

		update_option( Reign_Keys::OPTION_SETTINGS, $merged, true );
	}

	/**
	 * A checkout host in the form the plugin stores: trimmed and lowercase.
	 *
	 * @param mixed $host The host to check.
	 * @return string The host, or empty when it is not a bare host name of two or more labels.
	 */
	public static function normalize_host( $host ): string {
		if ( ! is_scalar( $host ) ) {
			return '';
		}

		$host = strtolower( trim( (string) $host ) );

		return 1 === preg_match( self::HOST_PATTERN, $host ) ? $host : '';
	}

	/**
	 * Whether a legacy checkout plugin is active beside this one: the Shopify bridge, or the proof
	 * of concept plugin. Both act on the same checkout, so the takeover must not run beside either.
	 *
	 * The class is looked up without autoloading, so asking never loads another plugin's code.
	 *
	 * @return bool
	 */
	public static function legacy_plugin_active(): bool {
		$detected = class_exists( 'Shopify_WooCommerce_Integration', false ) || function_exists( 'phoenix_is_enabled' );

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- The hook name is a class constant that starts with reign_checkout_.
		return (bool) apply_filters( self::FILTER_LEGACY_ACTIVE, $detected );
	}

	/**
	 * Whether the takeover may run on this request.
	 *
	 * Worked out on every call and never saved: Reign.com Checkout is switched on, the site is served
	 * over https, WooCommerce is new enough, no legacy checkout plugin is active, and the connection
	 * opens under the current key. The connection is checked last because it decrypts.
	 *
	 * @return bool
	 */
	public static function is_live(): bool {
		return 'yes' === self::get( 'enabled' )
			&& 'https' === wp_parse_url( home_url(), PHP_URL_SCHEME )
			&& Reign_Plugin::wc_ready()
			&& ! self::legacy_plugin_active()
			&& Reign_Secrets::is_connected();
	}

	/**
	 * Save the settings form, then send the merchant back to the settings page with a notice.
	 *
	 * Runs from admin-post.php for a logged-in user. When a check refuses, nothing is saved and the
	 * notice names the check that refused.
	 *
	 * @return void
	 */
	public static function handle_save() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die(
				esc_html__( 'You are not allowed to change Reign.com Checkout settings.', 'reign-com-checkout' ),
				'',
				array( 'response' => 403 )
			);
		}

		// A nonce that does not verify ends the request here with a 403, through wp_nonce_ays()
		// (wp-includes/pluggable.php:1395).
		check_admin_referer( self::SAVE_ACTION );

		$notice = self::save_posted_form();

		wp_safe_redirect( add_query_arg( self::QUERY_NOTICE, $notice, admin_url( 'admin.php?page=' . self::PAGE_SLUG ) ) );
		exit;
	}

	/**
	 * Apply the posted form, or refuse it whole.
	 *
	 * Only handle_save() calls this, after the capability and the nonce were checked.
	 *
	 * @return string The notice for the settings page: saved, invalid, disconnect_first,
	 *                legacy_active or not_connected.
	 */
	private static function save_posted_form(): string {
		$enabled     = 'yes' === self::posted( self::FIELD_ENABLED ) ? 'yes' : 'no';
		$current     = self::get( 'environment' );
		$environment = self::posted( self::FIELD_ENVIRONMENT );

		if ( null === $environment ) {
			$environment = $current;
		} elseif ( ! in_array( $environment, self::ENVIRONMENTS, true ) ) {
			return 'invalid';
		}

		// A Reign key belongs to one environment. A stored connection, even one that waits for a
		// reconnect, would open again under the other environment if the old key came back.
		if ( $environment !== $current && ( Reign_Secrets::is_connected() || Reign_Secrets::needs_reconnect() ) ) {
			return 'disconnect_first';
		}

		if ( 'yes' === $enabled && self::legacy_plugin_active() ) {
			return 'legacy_active';
		}

		if ( 'yes' === $enabled && ! Reign_Secrets::is_connected() ) {
			return 'not_connected';
		}

		self::update(
			array(
				'enabled'     => $enabled,
				'environment' => $environment,
			)
		);

		return 'saved';
	}

	/**
	 * One posted form field, sanitized as a key.
	 *
	 * @param string $name The field name.
	 * @return string|null Null when the post lacks the field, and empty when it is not a string.
	 */
	private static function posted( $name ) {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- handle_save() verified the nonce with check_admin_referer() before calling this.
		if ( ! isset( $_POST[ $name ] ) ) {
			return null;
		}

		return is_string( $_POST[ $name ] ) ? sanitize_key( wp_unslash( $_POST[ $name ] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing
	}

	/**
	 * One setting in the form it is stored and returned in.
	 *
	 * @param string $key   A key of DEFAULTS.
	 * @param mixed  $value The value to normalize.
	 * @return mixed
	 */
	private static function normalize( $key, $value ) {
		switch ( $key ) {
			case 'enabled':
				return 'yes' === $value ? 'yes' : 'no';

			case 'environment':
				return 'sandbox' === $value ? 'sandbox' : 'production';

			case 'checkout_host':
				return self::normalize_host( $value );

			case 'store':
				return self::normalize_store( $value );

			case 'connected_at':
				return is_numeric( $value ) ? max( 0, (int) $value ) : 0;

			case 'expires_minutes':
				return is_numeric( $value )
					? min( self::EXPIRES_MAX, max( self::EXPIRES_MIN, (int) $value ) )
					: self::DEFAULTS['expires_minutes'];
		}

		return null;
	}

	/**
	 * The store fields of a connection, each one only when it is a string.
	 *
	 * @param mixed $store The store as given.
	 * @return array
	 */
	private static function normalize_store( $store ): array {
		$kept = array();
		if ( ! is_array( $store ) ) {
			return $kept;
		}

		foreach ( self::STORE_FIELDS as $field ) {
			if ( isset( $store[ $field ] ) && is_string( $store[ $field ] ) ) {
				$kept[ $field ] = $store[ $field ];
			}
		}

		return $kept;
	}
}
