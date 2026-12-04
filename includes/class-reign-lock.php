<?php
/**
 * A lock that one request at a time can hold, kept as one row of the options table.
 *
 * INSERT IGNORE either creates the row or leaves the row another request holds, in one statement,
 * so two requests can never both take the lock. add_option() cannot serve as a lock: it checks for
 * the row first and then inserts with ON DUPLICATE KEY UPDATE (add_option(),
 * wp-includes/option.php:1142), so two requests that check at the same moment both succeed and the
 * second overwrites the first.
 *
 * The row holds the time the holder took the lock, a bar, and the holder's token. Only that token
 * releases the lock. A holder older than the time to live counts as dead, and its row is deleted
 * only while it still holds that exact value, so two requests that both find it dead cannot both
 * take it over. Every query goes straight to the table, never through the options cache, and the
 * row is never autoloaded.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Reign_Lock {

	/** Seconds after which a holder counts as dead and its lock may be taken over. */
	const TTL = 120;

	/**
	 * Take the lock of a name.
	 *
	 * @param string   $name The lock name. Lowercase letters, digits and underscores are kept; any
	 *                       other character becomes an underscore.
	 * @param int      $ttl  Seconds after which a holder counts as dead.
	 * @param int|null $now  The current time as a Unix timestamp; null reads the clock.
	 * @return string|false The token that releases the lock, or false while another holder has it.
	 */
	public static function acquire( $name, $ttl = self::TTL, $now = null ) {
		global $wpdb;

		$now    = null === $now ? time() : (int) $now;
		$option = self::option_name( $name );
		$token  = wp_generate_password( 20, false );
		$value  = $now . '|' . $token;

		if ( self::insert( $option, $value ) ) {
			return $token;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Lock row: INSERT IGNORE and value-guarded deletes are atomic where add_option() is not, and a cached read would hide another request's lock.
		$current = $wpdb->get_var(
			$wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $option )
		);

		// The holder released the row between the insert and the read, so the lock is free.
		if ( null === $current ) {
			return self::insert( $option, $value ) ? $token : false;
		}

		// A value without a bar has no time in it, so it reads as time 0 and counts as dead.
		$current = (string) $current;
		$stamp   = (int) strstr( $current, '|', true );
		if ( $now - $stamp <= (int) $ttl ) {
			return false;
		}

		// Delete the dead holder's row only while it still holds the value read above. When another
		// request took it over first, nothing is deleted and that request keeps the lock.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Lock row: INSERT IGNORE and value-guarded deletes are atomic where add_option() is not, and a cached read would hide another request's lock.
		$deleted = $wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s",
				$option,
				$current
			)
		);
		if ( 1 !== $deleted ) {
			return false;
		}

		return self::insert( $option, $value ) ? $token : false;
	}

	/**
	 * Give the lock of a name back.
	 *
	 * @param string $name  The lock name, as given to acquire().
	 * @param string $token The token acquire() returned.
	 * @return bool True when the token held the lock and the row is gone; false when another holder
	 *              has the lock or nobody does.
	 */
	public static function release( $name, $token ): bool {
		global $wpdb;

		if ( ! is_string( $token ) || '' === $token ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Lock row: INSERT IGNORE and value-guarded deletes are atomic where add_option() is not, and a cached read would hide another request's lock.
		$deleted = $wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value LIKE %s",
				self::option_name( $name ),
				'%' . $wpdb->esc_like( '|' . $token )
			)
		);

		return 1 === $deleted;
	}

	/**
	 * The option row that holds the lock of a name.
	 *
	 * The name is cut to 150 characters, so the whole option name fits the 191 characters of the
	 * option_name column.
	 *
	 * @param string $name The lock name.
	 * @return string
	 */
	private static function option_name( $name ) {
		return Reign_Keys::LOCK_PREFIX . substr( preg_replace( '/[^a-z0-9_]/', '_', strtolower( (string) $name ) ), 0, 150 );
	}

	/**
	 * Create the row of a lock unless one exists.
	 *
	 * @param string $option The option name.
	 * @param string $value  The time and the token, joined by a bar.
	 * @return bool True when this call created the row.
	 */
	private static function insert( $option, $value ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Lock row: INSERT IGNORE and value-guarded deletes are atomic where add_option() is not, and a cached read would hide another request's lock.
		$inserted = $wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
				$option,
				$value
			)
		);

		return 1 === $inserted;
	}
}
