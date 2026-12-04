<?php
/**
 * The connection secrets: the Reign secret key and the two signing secrets.
 *
 * Each one is sealed with sodium_crypto_secretbox and kept in its own option, which is not
 * autoloaded, so a page that does not need the secrets never loads them. The sealing key comes from
 * REIGN_CHECKOUT_SECRET when the site defines it, and from a random key the plugin creates for the
 * site otherwise. WordPress's own keys and salts are never read. A fingerprint of
 * that key is stored beside the sealed values. When the key changes, the secrets no longer open: the
 * plugin asks the merchant to reconnect, and the takeover stays off until they do.
 *
 * Only the last four characters of a long secret stay readable, so the settings page can say which
 * key is connected. No error message carries a secret, and nothing here logs or prints one.
 *
 * WordPress loads its sodium polyfill on a PHP without the sodium extension
 * (wp-includes/compat.php:451), so the sodium functions below are always there.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Reign_Secrets {

	/** The secrets a connection holds, in the order they are stored. */
	const NAMES = array( 'secret_key', 'callback_secret', 'event_secret' );

	/** The secrets a connection cannot work without. The event secret is optional. */
	const REQUIRED = array( 'secret_key', 'callback_secret' );

	/** Layout version of the stored record. */
	const VERSION = 1;

	/** A Reign secret key: its mode, then 52 base32 characters. */
	const KEY_PATTERN = '/\Areign_(live|test)_[a-z2-7]{52}\z/';

	/** Longest signing secret accepted, in bytes. */
	const SECRET_MAX_BYTES = 512;

	/** Shortest secret whose last four characters may stay readable; a shorter one keeps none in clear. */
	const LAST4_MIN_BYTES = 16;

	/** Bytes of randomness in the site key. */
	const SITE_KEY_BYTES = 32;

	/** Label of the key that seals the stored secrets. */
	const SECRETBOX_LABEL = 'secretbox';

	/**
	 * The key material from its two sources: the constant when it is a non-empty string, the site
	 * key otherwise.
	 *
	 * The choice lives apart from key_material() so it can be tested without defining the constant,
	 * which nothing could undefine afterwards.
	 *
	 * @param mixed $constant The value of REIGN_CHECKOUT_SECRET, or null when the site does not define it.
	 * @param mixed $site_key The site key.
	 * @return string
	 */
	public static function material_from( $constant, $site_key ): string {
		if ( is_string( $constant ) && '' !== $constant ) {
			return $constant;
		}

		return is_string( $site_key ) ? $site_key : '';
	}

	/**
	 * The material every key of the plugin is derived from.
	 *
	 * REIGN_CHECKOUT_SECRET wins when the site defines it, which keeps the key out of the database.
	 * Otherwise it is the site key, which is read only when the constant is missing.
	 *
	 * @return string
	 */
	public static function key_material(): string {
		if ( defined( 'REIGN_CHECKOUT_SECRET' ) ) {
			$constant = constant( 'REIGN_CHECKOUT_SECRET' );
			if ( is_string( $constant ) && '' !== $constant ) {
				return $constant;
			}
		}

		return self::material_from( null, self::site_key() );
	}

	/**
	 * The site key: random bytes the plugin creates the first time a key is needed and keeps in an
	 * option that is never autoloaded, so a page that does not need it never loads it.
	 *
	 * Once the row exists it is read through get_option(), so a request reads it from the table at
	 * most once and every page that checks the connection after that reads it from the options cache.
	 *
	 * When the row is missing, INSERT IGNORE creates it in one statement, so two first requests that
	 * race keep the one key that reached the table first, and both read that key back. add_option()
	 * could not do this: it inserts with ON DUPLICATE KEY UPDATE, so the second request would
	 * overwrite the first one's key (see Reign_Lock). A row that holds anything but a valid key, which
	 * nothing it seals could open anyway, is replaced the same way: an UPDATE that matches only the
	 * broken value, so two requests that race keep one new key, and the merchant can reconnect. The
	 * read back goes straight to the table, past an options cache that does not hold the new key yet,
	 * and then the cache holds it.
	 *
	 * @return string 64 hex characters, or an empty string when no valid key could be stored, which
	 *                derive_key() turns into a key that fails closed.
	 */
	public static function site_key(): string {
		$stored = get_option( Reign_Keys::OPTION_SITE_KEY, false );
		$key    = false !== $stored ? self::valid_site_key( $stored ) : '';
		if ( '' !== $key ) {
			return $key;
		}

		self::make_site_key();

		// Whichever request wrote the row, this reads the key that won.
		$key = self::read_site_key();
		self::remember_site_key( $key );

		return $key;
	}

	/**
	 * Writes a new site key when the table holds none, or holds one that is not valid, and leaves a
	 * valid key another request wrote first.
	 *
	 * @return void
	 */
	private static function make_site_key() {
		global $wpdb;

		// The raw row, past an options cache that may be stale. get_row() and not get_var(), which
		// answers null for an empty value as well, so an empty key would look like no row at all.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- See above.
		$row = $wpdb->get_row(
			$wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", Reign_Keys::OPTION_SITE_KEY )
		);
		$raw = is_object( $row ) ? (string) $row->option_value : null;
		$new = bin2hex( random_bytes( self::SITE_KEY_BYTES ) );

		if ( null === $raw ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- INSERT IGNORE keeps the first key when two requests race, where add_option() would overwrite it.
			$wpdb->query(
				$wpdb->prepare(
					"INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
					Reign_Keys::OPTION_SITE_KEY,
					$new
				)
			);
		} elseif ( '' === self::valid_site_key( $raw ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Matches only the broken value, so a key another request already wrote is kept.
			$wpdb->query(
				$wpdb->prepare(
					"UPDATE {$wpdb->options} SET option_value = %s, autoload = 'no' WHERE option_name = %s AND option_value = %s",
					$new,
					Reign_Keys::OPTION_SITE_KEY,
					$raw
				)
			);
		}
	}

	/**
	 * Makes the options cache agree with the key just read from the table, as add_option() and
	 * update_option() do: the row is no longer missing, no longer autoloaded, and holds this key.
	 *
	 * @param string $key The key read back, or an empty string.
	 * @return void
	 */
	private static function remember_site_key( string $key ) {
		$name = Reign_Keys::OPTION_SITE_KEY;

		$notoptions = wp_cache_get( 'notoptions', 'options' );
		if ( is_array( $notoptions ) && isset( $notoptions[ $name ] ) ) {
			unset( $notoptions[ $name ] );
			wp_cache_set( 'notoptions', $notoptions, 'options' );
		}

		$alloptions = wp_cache_get( 'alloptions', 'options' );
		if ( is_array( $alloptions ) && isset( $alloptions[ $name ] ) ) {
			unset( $alloptions[ $name ] );
			wp_cache_set( 'alloptions', $alloptions, 'options' );
		}

		if ( '' !== $key ) {
			wp_cache_set( $name, $key, 'options' );
		} else {
			wp_cache_delete( $name, 'options' );
		}
	}

	/**
	 * The stored site key, read straight from the table.
	 *
	 * @return string 64 hex characters, or an empty string when there is no valid key.
	 */
	private static function read_site_key(): string {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A cached read could miss the row another request just created.
		$key = $wpdb->get_var(
			$wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", Reign_Keys::OPTION_SITE_KEY )
		);

		return self::valid_site_key( $key );
	}

	/**
	 * The value when it is a valid site key.
	 *
	 * @param mixed $key The stored value.
	 * @return string 64 hex characters, or an empty string.
	 */
	private static function valid_site_key( $key ): string {
		return is_string( $key ) && 1 === preg_match( '/\A[0-9a-f]{64}\z/', $key ) ? $key : '';
	}

	/**
	 * A key for one purpose, derived from the key material.
	 *
	 * Each purpose has its own label, so no two purposes share a key. The labels in use are
	 * secretbox, which seals the stored secrets, and return-token, which signs the token that brings
	 * the shopper back to the store.
	 *
	 * @param string $label The purpose.
	 * @return string SODIUM_CRYPTO_SECRETBOX_KEYBYTES raw bytes.
	 */
	public static function derive_key( $label ): string {
		$material = self::key_material();

		// A key derived from no material would be known to anyone. A random one instead fails closed:
		// nothing it signs verifies later, and its fingerprint never matches the stored one.
		if ( '' === $material ) {
			return random_bytes( SODIUM_CRYPTO_SECRETBOX_KEYBYTES );
		}

		return sodium_crypto_generichash( 'reign-checkout|' . $label . '|' . $material, '', SODIUM_CRYPTO_SECRETBOX_KEYBYTES );
	}

	/**
	 * A short fingerprint of the sealing key, stored beside the sealed secrets so a changed key is
	 * noticed before anything is opened. It is a hash of the key, so it says nothing usable about
	 * the key itself.
	 *
	 * @return string 16 hex characters.
	 */
	public static function fingerprint(): string {
		return substr( hash( 'sha256', self::derive_key( self::SECRETBOX_LABEL ) ), 0, 16 );
	}

	/**
	 * Check a connection and store it: the secrets sealed in their option, the checkout host and
	 * the store in the settings.
	 *
	 * Nothing is stored unless every check passes. An error names the refused field and never
	 * repeats a secret. The messages are not translated, so this can run at any time.
	 *
	 * An answer without an event secret keeps the one already stored, when it still opens; an answer
	 * with one replaces it.
	 *
	 * @param array $connection secret_key, callback_secret and checkout_host, and optionally
	 *                          event_secret and store (id, name and currency).
	 * @return true|WP_Error
	 */
	public static function store_connection( array $connection ) {
		$key = isset( $connection['secret_key'] ) ? $connection['secret_key'] : null;
		if ( ! is_string( $key ) || 1 !== preg_match( self::KEY_PATTERN, $key, $mode ) ) {
			return new WP_Error( 'reign_key_invalid', 'The Reign secret key is not valid.' );
		}

		$key_environment = 'live' === $mode[1] ? 'production' : 'sandbox';
		if ( Reign_Settings::get( 'environment' ) !== $key_environment ) {
			return new WP_Error( 'reign_key_mode_mismatch', 'A live Reign key works only in production, and a test key only in sandbox.' );
		}

		$secrets = array( 'secret_key' => $key );

		$callback_secret = isset( $connection['callback_secret'] ) ? $connection['callback_secret'] : null;
		if ( ! self::is_valid_secret( $callback_secret ) ) {
			return new WP_Error( 'reign_callback_secret_invalid', 'The callback signing secret must be a non-empty string of at most 512 bytes.' );
		}
		$secrets['callback_secret'] = $callback_secret;

		if ( isset( $connection['event_secret'] ) ) {
			if ( ! self::is_valid_secret( $connection['event_secret'] ) ) {
				return new WP_Error( 'reign_event_secret_invalid', 'The event signing secret must be a non-empty string of at most 512 bytes.' );
			}
			$secrets['event_secret'] = $connection['event_secret'];
		} else {
			// Reign can answer a reconnect with no event secret while it still delivers events to the
			// endpoint an earlier connect linked, so the stored secret stays until a new one comes.
			// A record that no longer opens under the current key has nothing to carry.
			$kept = self::get( 'event_secret' );
			if ( self::is_valid_secret( $kept ) ) {
				$secrets['event_secret'] = $kept;
			}
		}

		$host =Reign_Settings::normalize_host( isset( $connection['checkout_host'] ) ? $connection['checkout_host'] : '' );
		if ( '' === $host ) {
			return new WP_Error( 'reign_checkout_host_invalid', 'The checkout host must be a bare host name, such as checkout.example.com.' );
		}

		$entries = array();
		$last4   = array();
		foreach ( $secrets as $name => $value ) {
			$sealed = self::encrypt( $value );
			if ( null === $sealed ) {
				return new WP_Error( 'reign_secrets_not_stored', 'The connection secrets could not be stored.' );
			}

			$entries[ $name ] = $sealed;
			$last4[ $name ]   = strlen( $value ) >= self::LAST4_MIN_BYTES ? substr( $value, -4 ) : '';
		}

		$record = array(
			'v'       => self::VERSION,
			'fp'      => self::fingerprint(),
			'entries' => $entries,
			'last4'   => $last4,
		);

		// Every seal draws a fresh nonce, so the record always differs from the stored one and false
		// can only mean the write failed.
		if ( ! update_option( Reign_Keys::OPTION_SECRETS, $record, false ) ) {
			return new WP_Error( 'reign_secrets_not_stored', 'The connection secrets could not be stored.' );
		}

		Reign_Settings::update(
			array(
				'checkout_host' => $host,
				'store'         => isset( $connection['store'] ) ? $connection['store'] : array(),
				'connected_at'  => time(),
			)
		);

		return true;
	}

	/**
	 * One secret, opened.
	 *
	 * @param string $name One of NAMES.
	 * @return string|null Null when it is not stored, or when it is sealed under another key.
	 */
	public static function get( $name ) {
		$stored = self::stored();
		if ( null === $stored || ! in_array( $name, self::NAMES, true ) || ! isset( $stored['entries'][ $name ] ) ) {
			return null;
		}

		if ( ! hash_equals( $stored['fp'], self::fingerprint() ) ) {
			return null;
		}

		return self::decrypt( $stored['entries'][ $name ] );
	}

	/**
	 * Whether a connection is stored that does not open under the current key, or is damaged.
	 * The merchant has to connect again, and until then the takeover stays off.
	 *
	 * @return bool
	 */
	public static function needs_reconnect(): bool {
		return 'reconnect' === self::status();
	}

	/**
	 * Whether a connection is stored, its required secrets open under the current key, and a
	 * checkout host is set to send the shopper to.
	 *
	 * @return bool
	 */
	public static function is_connected(): bool {
		return 'connected' === self::status() && '' !== Reign_Settings::get( 'checkout_host' );
	}

	/**
	 * The last four characters of a stored secret, for the settings page.
	 *
	 * They stay readable after the key changed, so the page can say which key to reconnect.
	 *
	 * @param string $name One of NAMES.
	 * @return string Empty when the secret is not stored, or too short to show any of it.
	 */
	public static function last4( $name ): string {
		$stored = self::stored();
		if ( null === $stored || ! in_array( $name, self::NAMES, true ) || ! isset( $stored['last4'][ $name ] ) ) {
			return '';
		}

		$last4 = $stored['last4'][ $name ];

		// Never more than four characters, whatever the record holds.
		return is_string( $last4 ) && strlen( $last4 ) <= 4 ? $last4 : '';
	}

	/**
	 * Forget the connection: the sealed secrets, the checkout host and the store. The takeover is
	 * switched off, since it cannot run without a connection.
	 *
	 * The environment stays, because the merchant chose it and it is not part of the connection.
	 *
	 * @return void
	 */
	public static function disconnect() {
		delete_option( Reign_Keys::OPTION_SECRETS );

		Reign_Settings::update(
			array(
				'enabled'       => 'no',
				'checkout_host' => '',
				'store'         => array(),
				'connected_at'  => 0,
			)
		);
	}

	/**
	 * The stored record, when it has the layout this version writes.
	 *
	 * @return array|null
	 */
	private static function stored() {
		$stored = get_option( Reign_Keys::OPTION_SECRETS, false );

		if ( ! is_array( $stored )
			|| ! isset( $stored['v'], $stored['fp'], $stored['entries'], $stored['last4'] )
			|| self::VERSION !== $stored['v']
			|| ! is_string( $stored['fp'] )
			|| ! is_array( $stored['entries'] )
			|| ! is_array( $stored['last4'] )
		) {
			return null;
		}

		return $stored;
	}

	/**
	 * The state of the stored connection.
	 *
	 * @return string none when nothing is stored; reconnect when what is stored is damaged or does
	 *                not open under the current key; connected otherwise.
	 */
	private static function status(): string {
		if ( false === get_option( Reign_Keys::OPTION_SECRETS, false ) ) {
			return 'none';
		}

		foreach ( self::REQUIRED as $name ) {
			if ( null === self::get( $name ) ) {
				return 'reconnect';
			}
		}

		return 'connected';
	}

	/**
	 * Seal a value under the same secretbox key as the stored connection, for a short-lived hold.
	 *
	 * @param string $plain The value.
	 * @return string|null The sealed value, or null when it could not be sealed.
	 */
	public static function seal( $plain ) {
		return is_string( $plain ) ? self::encrypt( $plain ) : null;
	}

	/**
	 * Open a value seal() made.
	 *
	 * @param mixed $sealed What seal() returned.
	 * @return string|null The value, or null when it is damaged or sealed under another key.
	 */
	public static function open( $sealed ) {
		return self::decrypt( $sealed );
	}

	/**
	 * Seal one secret under the secretbox key, behind a fresh random nonce.
	 *
	 * @param string $plain The secret.
	 * @return string|null Base64 of the nonce followed by the box, or null when it could not be sealed.
	 */
	private static function encrypt( $plain ) {
		// A key derived from no material at all would be known to anyone, so nothing is sealed under it.
		if ( '' === self::key_material() ) {
			return null;
		}

		try {
			$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
			$box   = sodium_crypto_secretbox( $plain, $nonce, self::derive_key( self::SECRETBOX_LABEL ) );
		} catch ( Throwable $e ) {
			return null;
		}

		return base64_encode( $nonce . $box );
	}

	/**
	 * Open one sealed secret.
	 *
	 * @param mixed $sealed What encrypt() returned.
	 * @return string|null The secret, or null when the value is damaged or sealed under another key.
	 */
	private static function decrypt( $sealed ) {
		if ( ! is_string( $sealed ) ) {
			return null;
		}

		$raw = base64_decode( $sealed, true );
		if ( false === $raw || strlen( $raw ) < SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES ) {
			return null;
		}

		try {
			$plain = sodium_crypto_secretbox_open(
				substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ),
				substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ),
				self::derive_key( self::SECRETBOX_LABEL )
			);
		} catch ( Throwable $e ) {
			return null;
		}

		return is_string( $plain ) ? $plain : null;
	}

	/**
	 * Whether a signing secret can be stored: a non-empty string of at most SECRET_MAX_BYTES bytes.
	 *
	 * @param mixed $value The secret as given.
	 * @return bool
	 */
	private static function is_valid_secret( $value ): bool {
		return is_string( $value ) && '' !== $value && strlen( $value ) <= self::SECRET_MAX_BYTES;
	}
}
