<?php
/**
 * Checks the Reign-Signature header on a webhook request.
 *
 * It follows the PHP snippet Reign publishes in its webhook signature guide, rule for rule, so a
 * request Reign signed is accepted and nothing else is. Pure PHP with no WordPress call, so it
 * runs the same in a unit test.
 *
 * The header reads t=<Unix seconds>,v1=<hex>. Each v1 is the hex HMAC-SHA256 of the timestamp, a
 * dot and the raw request body, keyed by the endpoint secret. While a rotation keeps the previous
 * secret, Reign signs with both and puts one v1 per secret in the header, so one v1 that matches
 * is enough.
 *
 * A match proves who signed the request and when, nothing more. A valid request can be sent
 * again inside the time window, so the caller must also skip event ids it has already handled.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Reign_Signature {

	/**
	 * How far the signed time may be from the clock, in either direction, in seconds.
	 */
	const TOLERANCE_SECONDS = 300;

	/**
	 * Whether the header holds a valid signature of the raw body, made with the secret.
	 *
	 * Takes the raw request body, the Reign-Signature header value (null when the header is
	 * absent), the endpoint secret and, last, the Unix time to compare against (null reads the
	 * clock). Answers true or false and never throws, whatever the header holds. The body must be
	 * the raw bytes of the request: a body parsed and written out again does not match.
	 *
	 * @return bool
	 */
	public static function verify( $raw_body, $header, $secret, $now = null ): bool {
		return array() !== self::match( $raw_body, $header, $secret, $now );
	}

	/**
	 * The signed time and the signature that made the header valid.
	 *
	 * Takes what verify() takes and holds to the same rules: the raw bytes of the body, the last
	 * valid t in the header, a constant-time compare, and no throw whatever the header holds. A
	 * caller can tell one signed request from another by these two values, which no unsigned header
	 * can change.
	 *
	 * @return array Keys t (int) and v1 (the string that matched), or empty when verify() answers false.
	 */
	public static function match( $raw_body, $header, $secret, $now = null ): array {
		// An empty secret would accept a signature anyone can make, so refuse it before reading
		// the header. Input that is not a string is refused too, so the answer is empty, not an error.
		if ( ! is_string( $raw_body ) || ! is_string( $header ) || '' === $header || ! is_string( $secret ) || '' === $secret ) {
			return array();
		}

		$timestamp  = null;
		$signatures = array();
		foreach ( explode( ',', $header ) as $part ) {
			// Split on the first = only, so a value keeps any later = and fails the compare.
			$pieces = explode( '=', trim( $part ), 2 );
			$key    = $pieces[0];
			$value  = isset( $pieces[1] ) ? $pieces[1] : '';

			// Twelve digits at most, so a value padded with zeros out to a longer run is refused.
			if ( 't' === $key && 1 === preg_match( '/\A\d{1,12}\z/', $value ) ) {
				$timestamp = (int) $value;
			} elseif ( 'v1' === $key && '' !== $value ) {
				$signatures[] = $value;
			}
		}

		if ( null === $timestamp || array() === $signatures ) {
			return array();
		}

		$clock = null === $now ? time() : (int) $now;
		if ( abs( $clock - $timestamp ) > self::TOLERANCE_SECONDS ) {
			return array();
		}

		// hash_hmac answers in lowercase hex, and hash_equals compares the text exactly and in
		// constant time, so a v1 in uppercase does not match.
		$expected = hash_hmac( 'sha256', $timestamp . '.' . $raw_body, $secret );
		foreach ( $signatures as $signature ) {
			if ( hash_equals( $expected, $signature ) ) {
				return array(
					't'  => $timestamp,
					'v1' => $signature,
				);
			}
		}

		return array();
	}

	/**
	 * The Reign-Signature header value for a body, made the way Reign's signer makes it.
	 *
	 * Tests use it to sign the requests they send to the webhook endpoint.
	 *
	 * @param string $raw_body  Raw request body.
	 * @param string $secret    Endpoint secret.
	 * @param int    $timestamp Unix seconds to sign at.
	 * @return string
	 */
	public static function sign( $raw_body, $secret, $timestamp ): string {
		$signed_at = (int) $timestamp;

		return 't=' . $signed_at . ',v1=' . hash_hmac( 'sha256', $signed_at . '.' . $raw_body, $secret );
	}
}
