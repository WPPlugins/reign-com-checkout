<?php
/**
 * The journey: the six stops of the Reign.com Checkout screen as one path.
 *
 * Each stop lights from something the plugin can prove on its own: a check-up with no blocking
 * failure, a connection that opens, or a badge earned from machine proof. A click never lights a
 * stop. The screen opens on the first stop that is open and not lit, and a merchant can walk back to
 * any stop that is open.
 *
 * Stops 3 and 4, making the checkout look like the store and the test drive, are recommended and
 * not required. They do not hold back stop 5, so going live never waits for them.
 *
 * When the stored secrets stop opening under the current key, for example because REIGN_CHECKOUT_SECRET
 * changed, the connection is unusable whatever badges stay earned. Nothing past Connect is open
 * then, and the path falls back to the Connect stop, which tells the merchant to connect again.
 *
 * Nothing here prints, redirects or writes. The titles and addresses of the stops come from
 * Reign_Admin_Page and are translated when stops() runs, so call it from the init action on.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Reign_Journey {

	/** The last stop, the scoreboard. The screen rests on it when every stop is done. */
	private const LAST_STOP = 6;

	/** The badge that proves each stop from 3 on. */
	private const PROOF = array(
		3 => 'looks_like_you',
		4 => 'test_pilot',
		5 => 'live',
		6 => 'first_sale',
	);

	/**
	 * Whether a stop is done.
	 *
	 * Stop 2 needs the secrets to open as well as the plugged in badge. The badge is a stored fact
	 * that stays after the key changes, and only the open secrets prove the connection still works.
	 *
	 * @param mixed $stop A stop number from 1 to 6, as a whole number or as digits in text.
	 * @return bool False for anything that is not one of the six stops.
	 */
	public static function lit( $stop ): bool {
		$number = self::number( $stop );

		if ( 1 === $number ) {
			return self::checkup_done();
		}

		if ( 2 === $number ) {
			return Reign_Secrets::is_connected() && Reign_Badges::has( 'plugged_in' );
		}

		return isset( self::PROOF[ $number ] ) && Reign_Badges::has( self::PROOF[ $number ] );
	}

	/**
	 * Whether a merchant may go to a stop.
	 *
	 * The check-up is always open, and Connect opens once the check-up is done. Stops 3 to 6 need
	 * secrets that open, so a connection that stops opening closes them. They do not wait for each
	 * other: stop 5 is open while the recommended stops 3 and 4 are still undone.
	 *
	 * @param mixed $stop A stop number from 1 to 6, as a whole number or as digits in text.
	 * @return bool False for anything that is not one of the six stops.
	 */
	public static function open( $stop ): bool {
		$number = self::number( $stop );

		if ( 1 === $number ) {
			return true;
		}

		if ( 2 === $number ) {
			return self::lit( 1 );
		}

		return $number >= 3 && Reign_Secrets::is_connected();
	}

	/**
	 * The stop the screen opens on: the first one that is open and not done.
	 *
	 * A store whose secrets do not open lands on stop 2, because stop 1 counts as done for it and
	 * stop 2 is open but cannot be done without a connection. When every stop is done the merchant
	 * rests on the scoreboard, the last stop.
	 *
	 * @return int A stop number from 1 to 6.
	 */
	public static function current(): int {
		for ( $number = 1; $number <= self::LAST_STOP; ++$number ) {
			if ( self::open( $number ) && ! self::lit( $number ) ) {
				return $number;
			}
		}

		return self::LAST_STOP;
	}

	/**
	 * The six stops in the shape Reign_Admin_Ui::stops_nav() takes.
	 *
	 * @return array One array( 'number' => int, 'title' => string, 'lit' => bool, 'open' => bool,
	 *               'url' => string ) per stop, in order.
	 */
	public static function stops(): array {
		$titles = Reign_Admin_Page::stop_titles();
		$stops  = array();

		for ( $number = 1; $number <= self::LAST_STOP; ++$number ) {
			$stops[] = array(
				'number' => $number,
				'title'  => $titles[ $number ],
				'lit'    => self::lit( $number ),
				'open'   => self::open( $number ),
				'url'    => Reign_Admin_Page::url( $number ),
			);
		}

		return $stops;
	}

	/**
	 * Whether the check-up stop is done.
	 *
	 * A connected store has gone past the check-up, and so has a store whose secrets do not open,
	 * because it connected once. Neither can lean on the latest check-up: it lives ten minutes, and
	 * connecting and disconnecting both delete it. Without a connection the stop is done when the
	 * latest check-up has no blocking failure.
	 *
	 * @return bool
	 */
	private static function checkup_done(): bool {
		if ( Reign_Secrets::is_connected() || Reign_Secrets::needs_reconnect() ) {
			return true;
		}

		$latest = Reign_Checkup::latest();

		// An empty list means no check-up has run, which never lights the stop, whatever blocking_ok()
		// answers for it.
		return array() !== $latest && Reign_Checkup::blocking_ok( $latest );
	}

	/**
	 * A stop number as a whole number.
	 *
	 * @param mixed $stop The stop as given.
	 * @return int The stop from 1 to 6, or 0 for anything else, so no caller reads a stop that does not exist.
	 */
	private static function number( $stop ): int {
		$number = is_int( $stop ) || ( is_string( $stop ) && is_numeric( $stop ) ) ? (int) $stop : 0;

		return $number >= 1 && $number <= self::LAST_STOP ? $number : 0;
	}
}
