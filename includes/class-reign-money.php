<?php
/**
 * Money in integer minor units.
 *
 * Every amount the plugin sends or compares is a whole number of cents. WooCommerce hands over
 * decimal strings, and a float cannot hold them exactly (0.1 + 0.2), so the conversion reads the
 * digits of the string and never multiplies a float. A money object (amount and currency) is
 * built and read only here, so no caller reads its array shape by hand.
 *
 * Pure PHP: no WordPress or WooCommerce call, so unit tests include this file directly.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Reign_Money {

	/**
	 * The only currency the plugin sends. amount_of() refuses money in any other currency.
	 */
	const CURRENCY = 'USD';

	/**
	 * Convert an amount to integer minor units.
	 *
	 * A decimal string is read digit by digit: the first two fraction digits are the cents and the
	 * third rounds half up, away from zero. A float is written with six decimals first, which drops
	 * its binary tail, and then read as a string. An int is a count of whole units.
	 *
	 * @param int|float|string $value A decimal amount such as '25.00' or '-1.235'.
	 * @return int Minor units.
	 * @throws InvalidArgumentException When the value is not a plain decimal amount.
	 */
	public static function to_minor( $value ): int {
		if ( is_int( $value ) ) {
			return $value * 100;
		}

		if ( is_float( $value ) ) {
			$value = number_format( $value, 6, '.', '' );
		}

		$text = trim( (string) $value );
		if ( 1 !== preg_match( '/\A(-?)(\d+)(?:\.(\d+))?\z/', $text, $parts ) ) {
			throw new InvalidArgumentException( 'Not a decimal amount.' );
		}

		// Pad on the right so a third fraction digit always exists to round on.
		$fraction = str_pad( isset( $parts[3] ) ? $parts[3] : '', 3, '0' );
		$minor    = (int) $parts[2] * 100 + (int) substr( $fraction, 0, 2 );
		if ( (int) $fraction[2] >= 5 ) {
			++$minor;
		}

		// The sign goes on last so a negative amount rounds away from zero as well.
		return '-' === $parts[1] ? -$minor : $minor;
	}

	/**
	 * Format minor units as a decimal string with two decimals, for example 1234 as '12.34'.
	 *
	 * Integer division only, so no float rounding can reach the text.
	 *
	 * @param int $minor Minor units.
	 * @return string
	 */
	public static function from_minor( $minor ): string {
		$minor    = (int) $minor;
		$absolute = abs( $minor );

		return ( $minor < 0 ? '-' : '' )
			. intdiv( $absolute, 100 )
			. '.'
			. str_pad( (string) ( $absolute % 100 ), 2, '0', STR_PAD_LEFT );
	}

	/**
	 * Build a money object.
	 *
	 * @param int|string $amount   Minor units.
	 * @param string     $currency Currency code.
	 * @return array{amount:int,currency:string}
	 */
	public static function money( $amount, $currency = self::CURRENCY ): array {
		return array(
			'amount'   => (int) $amount,
			'currency' => $currency,
		);
	}

	/**
	 * Read the minor units of a money object.
	 *
	 * Anything that is not an array with an int amount in the expected currency reads as null, so a
	 * missing field, a numeric string or a foreign currency is never mistaken for a price.
	 *
	 * @param array|scalar|null $money    The value to read.
	 * @param string            $currency The currency the amount must be in.
	 * @return int|null
	 */
	public static function amount_of( $money, $currency = self::CURRENCY ): ?int {
		if ( ! is_array( $money ) || ! isset( $money['amount'], $money['currency'] ) ) {
			return null;
		}

		if ( ! is_int( $money['amount'] ) || $money['currency'] !== $currency ) {
			return null;
		}

		return $money['amount'];
	}
}
