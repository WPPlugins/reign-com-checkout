<?php
/**
 * The pieces of the bound connect flow the plugin makes itself: the code verifier, its S256
 * challenge (RFC 7636) and the state, each in the shape the CRM accepts.
 *
 * The verifier and the state come from random_bytes(), so neither can be guessed. Only the
 * challenge leaves the site with the merchant, so whoever sees the redirect cannot trade the code
 * it brings back for the keys.
 *
 * Pure PHP, no WordPress, so unit tests include this file directly.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Reign_Pkce {

	/** A state the CRM accepts: 16 to 128 base64url characters. */
	const STATE_PATTERN = '/\A[A-Za-z0-9_-]{16,128}\z/';

	/** A code verifier the CRM accepts: 43 to 128 of the unreserved characters of RFC 7636. */
	const VERIFIER_PATTERN = '/\A[A-Za-z0-9_\-.~]{43,128}\z/';

	/** An S256 challenge: a SHA-256 hash in base64url, which is 43 characters without padding. */
	const CHALLENGE_PATTERN = '/\A[A-Za-z0-9_-]{43}\z/';

	/** The one-time code the CRM sends back: 64 lowercase hex characters. */
	const CODE_PATTERN = '/\A[0-9a-f]{64}\z/';

	/**
	 * Bytes in base64url without padding, the encoding RFC 7636 uses for the verifier and the
	 * challenge.
	 *
	 * @param string $raw The bytes.
	 * @return string
	 */
	public static function base64url( $raw ): string {
		return rtrim( strtr( base64_encode( $raw ), '+/', '-_' ), '=' );
	}

	/**
	 * A fresh code verifier: 32 random bytes, which encode to 43 characters, the shortest verifier
	 * RFC 7636 allows.
	 *
	 * @return string
	 */
	public static function verifier(): string {
		return self::base64url( random_bytes( 32 ) );
	}

	/**
	 * A fresh state: 24 random bytes, which encode to 32 characters.
	 *
	 * @return string
	 */
	public static function state(): string {
		return self::base64url( random_bytes( 24 ) );
	}

	/**
	 * The S256 challenge of a verifier: its SHA-256 hash, taken as raw bytes rather than hex, in
	 * base64url.
	 *
	 * @param string $verifier The code verifier.
	 * @return string 43 characters.
	 */
	public static function challenge( $verifier ): string {
		return self::base64url( hash( 'sha256', (string) $verifier, true ) );
	}
}
