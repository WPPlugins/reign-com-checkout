<?php
/**
 * Signed token for the links that bring a shopper back from Reign's hosted checkout.
 *
 * A guest who comes back from Reign has no WordPress login, so the proof of which order a link is
 * for travels in the link. The token holds its own expiry and a signature over the purpose, the
 * order id, the order key and the expiry. It needs no stored state, and the caller picks how long
 * a link lives. The purpose is signed, so a token made for one purpose does not verify for
 * another.
 *
 * Token text: <expiry in Unix seconds>.<base64url of the raw HMAC-SHA256>
 *
 * Pure PHP with no WordPress call. Never put the key, a token or a signature in a log or an
 * error message.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Reign_Return_Token {

	const PURPOSE_SUCCESS = 'success';
	const PURPOSE_BACK    = 'back';

	/**
	 * @var string
	 */
	private $key;

	/**
	 * @param string $key Signing key, a string of at least 16 bytes.
	 * @throws InvalidArgumentException When the key is not a string of at least 16 bytes.
	 */
	public function __construct( $key ) {
		// A shorter key is too weak to sign with. The message does not repeat the key.
		if ( ! is_string( $key ) || strlen( $key ) < 16 ) {
			throw new InvalidArgumentException( 'The return token key must be a string of at least 16 bytes.' );
		}

		$this->key = $key;
	}

	/**
	 * Make the token for an order.
	 *
	 * @param string $purpose    PURPOSE_SUCCESS or PURPOSE_BACK.
	 * @param int    $order_id   Order id.
	 * @param string $order_key  Order key.
	 * @param int    $expires_at Unix seconds after which the token is refused. It must have ten digits, or verify refuses the token.
	 * @return string
	 */
	public function make( $purpose, $order_id, $order_key, $expires_at ): string {
		return (int) $expires_at . '.' . $this->signature( $purpose, $order_id, $order_key, $expires_at );
	}

	/**
	 * Whether this key made the token for exactly this purpose, order id and order key, and the
	 * token has not expired. A token is good through its expiry second.
	 *
	 * Takes the token text from the link (a value of any other type is refused), the purpose, order
	 * id and order key the caller expects, and last the Unix time to check at.
	 *
	 * @return bool
	 */
	public function verify( $token, $purpose, $order_id, $order_key, $now ): bool {
		// \z, not $, so a trailing newline does not pass.
		if ( ! is_string( $token ) || 1 !== preg_match( '/\A(\d{10})\.([A-Za-z0-9_-]{43})\z/', $token, $parts ) ) {
			return false;
		}

		if ( (int) $parts[1] < (int) $now ) {
			return false;
		}

		// The expiry is part of the signed text, so an edited expiry gives a different signature and
		// the compare fails. The signatures are compared as text, in constant time.
		return hash_equals( $this->signature( $purpose, $order_id, $order_key, $parts[1] ), $parts[2] );
	}

	/**
	 * The signature text for one purpose, order and expiry. make and verify both come through here,
	 * so they always sign the same text.
	 *
	 * @param string $purpose    Purpose.
	 * @param int    $order_id   Order id.
	 * @param string $order_key  Order key.
	 * @param int    $expires_at Unix seconds.
	 * @return string
	 */
	private function signature( $purpose, $order_id, $order_key, $expires_at ): string {
		return self::b64url( hash_hmac( 'sha256', $purpose . '|' . (int) $order_id . '|' . $order_key . '|' . (int) $expires_at, $this->key, true ) );
	}

	/**
	 * Base64url without padding. Never hex: the card-data guard scans URLs, and a 64 character hex
	 * string holds a run of 13 digits often enough to be refused.
	 *
	 * @param string $raw Raw bytes.
	 * @return string
	 */
	private static function b64url( $raw ): string {
		return rtrim( strtr( base64_encode( $raw ), '+/', '-_' ), '=' );
	}
}
