<?php
/**
 * The plugin's log, with card data and secrets kept out of it.
 *
 * Every line goes through log(), and log() redacts its context before WooCommerce sees it. Callers
 * must not pass card data or secrets in the first place; the logger is the backstop for the day one
 * does. A key that names a secret or a piece of personal data loses its value, and a string that
 * looks like a gateway key, a signing secret, a URL query or a card number is scrubbed wherever it
 * sits. When a rule cannot be applied the value is dropped, never passed through.
 *
 * redact() and scrub() call nothing outside PHP, so unit tests include this file directly. Only
 * log() reaches WooCommerce.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Reign_Logger {

	/** Stands in for a value that must not be logged. */
	const MASK = '[redacted]';

	/** Stands in for a run of digits that could be a card number. */
	const MASK_DIGITS = '[digits]';

	/** Stands in for an object or a resource; neither is ever logged. */
	const MASK_OBJECT = '[object]';

	/** Stands in for everything nested deeper than MAX_DEPTH. */
	const MASK_DEPTH = '[depth]';

	/** Deepest array level whose values are still logged; the top level of the context is 0. */
	const MAX_DEPTH = 5;

	/** The levels the logger writes; any other level is written as info. */
	const LEVELS = array( 'debug', 'info', 'warning', 'error' );

	/**
	 * Key names that are sensitive only as a whole, in compact form (lowercase letters and digits).
	 * Short words live here because a fragment match would also catch idem_key, panel or line10.
	 */
	const EXACT_KEYS = array(
		'key',
		'number',
		'pan',
		'card',
		'cc',
		'cvv',
		'cvc',
		'cvn',
		'cid',
		'pin',
		'otp',
		'ssn',
		'dob',
		'sig',
		'hmac',
		'auth',
		'ip',
		'name',
		'city',
		'zip',
		'line1',
		'line2',
		'line3',
	);

	/**
	 * Words that make a key sensitive wherever they sit in its compact form, so billing_email,
	 * X-Reign-Signature and shippingAddress are all caught.
	 */
	const FRAGMENT_KEYS = array(
		'secret',
		'password',
		'passwd',
		'passphrase',
		'token',
		'apikey',
		'privatekey',
		'signingkey',
		'accesskey',
		'authorization',
		'credential',
		'signature',
		'cookie',
		'bearer',
		'email',
		'phone',
		'address',
		'postal',
		'postcode',
		'zipcode',
		'street',
		'company',
		'firstname',
		'lastname',
		'fullname',
		'surname',
		'givenname',
		'familyname',
		'billingname',
		'shippingname',
		'customername',
		'customernote',
		'birthdate',
		'dateofbirth',
		'cardnum',
		'cardno',
		'cardholder',
		'cardexp',
		'creditcard',
		'debitcard',
		'ccnum',
		'securitycode',
		'cvv',
		'cvc',
		'cvn',
		'verifier',
		'challenge',
	);

	/**
	 * Patterns for text, applied in this order. Each one leaves the same text unchanged when it
	 * runs a second time, so scrubbing something already scrubbed is harmless.
	 *
	 * - Credentials inside a URL are dropped.
	 * - A bearer credential keeps the word and loses the credential.
	 * - A gateway key keeps its live or test prefix.
	 * - A webhook signing secret keeps its prefix.
	 * - A URL query is dropped whole, because it carries the return token and the cart id.
	 * - Thirteen or more digits, with a single space or hyphen allowed between any two of them,
	 *   could be a card number. Digits of any script count, because the gateway folds them to
	 *   ASCII before it looks. No checksum is applied: over-masking a long id costs a log line
	 *   some detail, while a missed card number costs far more. This is the only pattern that
	 *   reads the text as UTF-8, so text that is not valid UTF-8 is masked whole.
	 * - The last, wider pattern (a digit, ten or more digits, spaces or hyphens, then a digit)
	 *   catches card digits split by wider gaps, such as double spaces or a spaced hyphen.
	 */
	const SCRUBS = array(
		'#(://)[^/\s:@]+:[^/\s@]*@#'                   => '$1[redacted]@',
		'#\b(Bearer)\s+[A-Za-z0-9._~+/=-]+#i'          => '$1 [redacted]',
		'#reign_(live|test)_[A-Za-z0-9_-]+#'           => 'reign_$1_[redacted]',
		'#whsec_[A-Za-z0-9+/=_-]+#'                    => 'whsec_[redacted]',
		'#\?\S+#'                                      => '?[redacted]',
		'#(?<!\p{Nd})\p{Nd}(?:[ -]?\p{Nd}){12,}+#u'    => '[digits]',
		'#\d[\d \-]{10,}\d#'                           => '[digits]',
	);

	/**
	 * Write a debug line.
	 *
	 * @param string $message Short text saying what happened.
	 * @param mixed  $context Details; redacted before they are written.
	 * @return void
	 */
	public static function debug( $message, $context = array() ) {
		self::log( 'debug', $message, $context );
	}

	/**
	 * Write an info line.
	 *
	 * @param string $message Short text saying what happened.
	 * @param mixed  $context Details; redacted before they are written.
	 * @return void
	 */
	public static function info( $message, $context = array() ) {
		self::log( 'info', $message, $context );
	}

	/**
	 * Write a warning line.
	 *
	 * @param string $message Short text saying what happened.
	 * @param mixed  $context Details; redacted before they are written.
	 * @return void
	 */
	public static function warning( $message, $context = array() ) {
		self::log( 'warning', $message, $context );
	}

	/**
	 * Write an error line.
	 *
	 * @param string $message Short text saying what happened.
	 * @param mixed  $context Details; redacted before they are written.
	 * @return void
	 */
	public static function error( $message, $context = array() ) {
		self::log( 'error', $message, $context );
	}

	/**
	 * Write a line to the WooCommerce log under the plugin's source.
	 *
	 * The file log handler writes the time, the level and the message and drops the rest of the
	 * context, so the redacted context is appended to the message as JSON. A failure to log never
	 * reaches the caller, because a checkout must not break over a log line.
	 *
	 * @param string $level   One of the values in LEVELS.
	 * @param string $message Short text saying what happened.
	 * @param mixed  $context Details; redacted before they are written.
	 * @return void
	 */
	public static function log( $level, $message, $context = array() ) {
		if ( ! function_exists( 'wc_get_logger' ) ) {
			return;
		}

		try {
			$level = in_array( $level, self::LEVELS, true ) ? $level : 'info';
			$line  = self::scrub( $message );
			$safe  = self::redact( $context );

			if ( array() !== $safe ) {
				$encoded = function_exists( 'wp_json_encode' )
					? wp_json_encode( $safe, JSON_UNESCAPED_SLASHES )
					: json_encode( $safe, JSON_UNESCAPED_SLASHES );
				if ( is_string( $encoded ) ) {
					$line .= ' ' . $encoded;
				}
			}

			wc_get_logger()->log( $level, $line, array( 'source' => Reign_Keys::LOG_SOURCE ) );
		} catch ( Throwable $e ) {
			// Nothing to do: logging is best effort and must not break the request.
			return;
		}
	}

	/**
	 * A copy of the context that is safe to write.
	 *
	 * A value under a sensitive key is replaced, and so is anything nested deeper than MAX_DEPTH.
	 * Strings are scrubbed at every level. Numbers, booleans and null stay, except an integer with
	 * 13 or more digits, which could be a card number. Objects and resources are never written,
	 * because what they would print is out of this class's hands.
	 *
	 * @param mixed $context The details to log; anything but an array is logged under the key context.
	 * @return array
	 */
	public static function redact( $context ): array {
		if ( ! is_array( $context ) ) {
			return array( 'context' => self::clean( $context, 0 ) );
		}

		return self::walk( $context, 0 );
	}

	/**
	 * Text with the secrets and card-shaped digits in it replaced.
	 *
	 * @param mixed $text The text to clean; a non-scalar reads as empty.
	 * @return string The cleaned text, or the redaction mask when a pattern could not run.
	 */
	public static function scrub( $text ): string {
		if ( ! is_string( $text ) ) {
			$text = is_scalar( $text ) ? (string) $text : '';
		}

		foreach ( self::SCRUBS as $pattern => $replacement ) {
			$text = preg_replace( $pattern, $replacement, $text );
			if ( ! is_string( $text ) ) {
				// A failed pattern means the text was not checked, so none of it can be trusted.
				return self::MASK;
			}
		}

		return $text;
	}

	/**
	 * Clean one level of an array.
	 *
	 * @param array $values The level to clean.
	 * @param int   $depth  How deep this level sits; the top level is 0.
	 * @return array
	 */
	private static function walk( array $values, int $depth ): array {
		$out = array();

		foreach ( $values as $key => $value ) {
			// A key can carry a secret too, for example when an id is used as the array key.
			$name = is_string( $key ) ? self::scrub( $key ) : $key;

			if ( is_string( $key ) && self::is_sensitive_key( $key ) ) {
				$out[ $name ] = self::MASK;
			} elseif ( $depth > self::MAX_DEPTH ) {
				$out[ $name ] = self::MASK_DEPTH;
			} else {
				$out[ $name ] = self::clean( $value, $depth );
			}
		}

		return $out;
	}

	/**
	 * Clean one value.
	 *
	 * @param mixed $value The value to clean.
	 * @param int   $depth The level of the array the value sits in.
	 * @return mixed
	 */
	private static function clean( $value, int $depth ) {
		if ( is_array( $value ) ) {
			return self::walk( $value, $depth + 1 );
		}

		if ( is_string( $value ) ) {
			return self::scrub( $value );
		}

		if ( is_int( $value ) ) {
			return strlen( ltrim( (string) $value, '-' ) ) >= 13 ? self::MASK_DIGITS : $value;
		}

		if ( is_float( $value ) || is_bool( $value ) || null === $value ) {
			return $value;
		}

		return self::MASK_OBJECT;
	}

	/**
	 * Whether a key names a secret or a piece of personal data.
	 *
	 * The key is reduced to lowercase letters and digits first, so Api-Key, api_key and apiKey are
	 * the same key.
	 *
	 * @param string $key The array key.
	 * @return bool
	 */
	private static function is_sensitive_key( $key ): bool {
		$compact = preg_replace( '/[^a-z0-9]/', '', strtolower( $key ) );
		if ( ! is_string( $compact ) ) {
			return true;
		}

		if ( in_array( $compact, self::EXACT_KEYS, true ) ) {
			return true;
		}

		foreach ( self::FRAGMENT_KEYS as $fragment ) {
			if ( false !== strpos( $compact, $fragment ) ) {
				return true;
			}
		}

		return false;
	}
}
