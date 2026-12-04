<?php
/**
 * Keeps card-shaped text out of what the plugin sends to the gateway.
 *
 * The gateway refuses a whole request that carries something shaped like a card number. An
 * ordinary cart trips that on a barcode SKU, a phone number or an image file named after a
 * timestamp, so these helpers clean those fields before they leave, and a miss costs the whole
 * checkout.
 *
 * SKUs, phones, emails and values go through might_hold_card(), a superset of the gateway's rule
 * but for the one gap below: a false positive there only swaps a SKU for an id or drops an
 * optional field. Image URLs, product names and shipping rate labels and ids go through
 * holds_luhn_run(), the gateway's own rule ported, because the superset would drop ordinary URLs
 * and names. A flagged URL is dropped, a flagged name is replaced by the SKU or "Item", a flagged
 * rate label becomes "Shipping" and a flagged rate id refuses the quote. Both flag text that is
 * not valid UTF-8, and non-ASCII text holding 13 or more numeric characters, because without intl
 * the port cannot fold every script the way NFKC does. One gap remains without intl: a circled,
 * bracketed or dotted number from 10 to 50 folds to two digits under NFKC but counts once here,
 * so text can hold 13 digits for the gateway and fewer than 13 numeric characters here.
 *
 * Pure PHP: no WordPress or WooCommerce call, so unit tests include this file directly.
 * Nothing here logs or echoes the text it scans.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Reign_Card_Scan {

	/**
	 * What the gateway removes before it reads digits: every Cf, every combining mark and every
	 * default ignorable code point, the four Hangul fillers among them. PCRE 10.35, which PHP 7.4
	 * ships, cannot name Default_Ignorable_Code_Point, so the class spells out the code points of
	 * that property that are not a Cf or a mark, and U+180F, which those older tables do not know
	 * as a mark.
	 */
	private const HIDDEN = '/[\p{Cf}\p{M}\x{115F}\x{1160}\x{180F}\x{3164}\x{FFA0}\x{2060}-\x{206F}\x{FFF0}-\x{FFF8}\x{E0000}-\x{E0FFF}]/u';

	/**
	 * A gap that joins two groups under rule (b): 1 to 4 characters in any mix, none a letter, a
	 * digit, ':' or one of the punctuation characters of rule (d). ':' keeps every IP address apart.
	 */
	private const JOIN_GAP = '/\A[^\p{L}\p{Nd}:.,;=*#]{1,4}\z/u';

	/** A gap that joins two groups under rule (d) only. */
	private const PUNCT_GAP = '/\A(?:\.{1,3}|,|\. |;|=|\*|#)\z/';

	/** A canonical UUID, in any case. */
	private const UUID = '/[0-9A-Fa-f]{8}-[0-9A-Fa-f]{4}-[0-9A-Fa-f]{4}-[0-9A-Fa-f]{4}-[0-9A-Fa-f]{12}/';

	/** Card numbers as written in groups: 4-4-4-4 and 1 to 3 more, 4-6-5, 4-6-4, 4-4-4-3 and 4-4-5. */
	private const CARD_LAYOUTS = array(
		array( 4, 4, 4, 4 ),
		array( 4, 4, 4, 4, 1 ),
		array( 4, 4, 4, 4, 2 ),
		array( 4, 4, 4, 4, 3 ),
		array( 4, 6, 5 ),
		array( 4, 6, 4 ),
		array( 4, 4, 4, 3 ),
		array( 4, 4, 5 ),
	);

	/** The groupings rule (d) takes between punctuation gaps: the card layouts, halves and pairs. */
	private const PUNCT_GROUPINGS = array(
		array( 4, 4, 4, 4 ),
		array( 4, 4, 4, 4, 1 ),
		array( 4, 4, 4, 4, 2 ),
		array( 4, 4, 4, 4, 3 ),
		array( 4, 6, 5 ),
		array( 4, 6, 4 ),
		array( 4, 4, 4, 3 ),
		array( 4, 4, 5 ),
		array( 8, 8 ),
		array( 8, 7 ),
		array( 2, 2, 2, 2, 2, 2, 2, 2 ),
		array( 2, 2, 2, 2, 2, 2, 2, 1 ),
	);

	/**
	 * Luhn check of a string of ASCII digits.
	 *
	 * @param string $digits The digits to check.
	 * @return bool False for an empty string and for anything that is not an ASCII digit.
	 */
	public static function luhn( $digits ): bool {
		if ( ! is_string( $digits ) || 1 !== preg_match( '/\A[0-9]+\z/', $digits ) ) {
			return false;
		}

		$length = strlen( $digits );
		$sum    = 0;
		for ( $i = 0; $i < $length; $i++ ) {
			// Read from the right; every second digit is doubled.
			$digit = (int) $digits[ $length - 1 - $i ];
			if ( 1 === $i % 2 ) {
				$digit *= 2;
				if ( $digit > 9 ) {
					$digit -= 9;
				}
			}
			$sum += $digit;
		}

		return 0 === $sum % 10;
	}

	/**
	 * The texts the gateway reads: the text as given, and its percent-decoded form when it holds an
	 * escape. One level only, as the gateway reads it.
	 *
	 * @param string $text The text to scan.
	 * @return string[]
	 */
	private static function readings( $text ): array {
		$text     = (string) $text;
		$readings = array( $text );
		if ( false !== strpos( $text, '%' ) ) {
			$readings[] = rawurldecode( $text );
		}

		return $readings;
	}

	/**
	 * Whether a string of ASCII digits holds a window of 13 to 19 digits that passes Luhn.
	 * A window that starts with 0 does not count, because no card number does.
	 *
	 * @param string $digits ASCII digits only.
	 * @return bool
	 */
	private static function has_window( $digits ): bool {
		$total = strlen( $digits );
		for ( $length = 13; $length <= 19; $length++ ) {
			for ( $start = 0; $start + $length <= $total; $start++ ) {
				if ( '0' !== $digits[ $start ] && self::luhn( substr( $digits, $start, $length ) ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Whether a text with non-ASCII bytes cannot be ruled out as digits written another way.
	 *
	 * The gateway folds circled, superscript and fullwidth digits to ASCII with NFKC, then the
	 * decimal digits of every script, and drops invisible characters before it looks for a run, so
	 * 13 or more numeric characters of any kind could join into one. Without intl there is no NFKC
	 * here, so every numeric character counts, not only the decimal ones. Text that is not valid
	 * UTF-8 cannot be read reliably, so it counts as flagged too.
	 *
	 * @param string $text The text to scan.
	 * @return bool
	 */
	private static function too_many_unicode_digits( $text ): bool {
		$wide = preg_match( '/[\x80-\xFF]/', $text );
		if ( 0 === $wide ) {
			return false;
		}

		$count = preg_match_all( '/\p{N}/u', $text );

		return false === $wide || false === $count || $count >= 13;
	}

	/**
	 * The ASCII digit of a decimal digit of another script. Unicode assigns decimal digits in runs
	 * of ten, zero to nine, so a digit's place in its run is its value; walking back to the run's
	 * start reads it from the regex engine's own tables, with no digit table here.
	 *
	 * @param string $digit One \p{Nd} character that is not ASCII.
	 * @return string|null Null when a step of the walk cannot be read.
	 */
	private static function ascii_digit_of( $digit ): ?string {
		// mbstring is optional, and WordPress defines mb_ord() and mb_chr() only from 7.1 while the
		// plugin allows 6.5. Without them no digit can be read, so only this text is flagged.
		if ( ! function_exists( 'mb_ord' ) || ! function_exists( 'mb_chr' ) ) {
			return null;
		}

		$code  = (int) mb_ord( $digit, 'UTF-8' );
		$place = 0;
		while ( $code > 0 ) {
			$previous = mb_chr( $code - 1, 'UTF-8' );
			if ( false === $previous ) {
				break;
			}

			$decimal = preg_match( '/\A\p{Nd}\z/u', $previous );
			if ( false === $decimal ) {
				return null;
			}
			if ( 1 !== $decimal ) {
				break;
			}

			$code--;
			$place++;
		}

		return (string) ( $place % 10 );
	}

	/**
	 * What the gateway scans: NFKC, the decimal digits of every script as ASCII digits, then no
	 * invisible characters and no combining marks. Visible punctuation and whitespace stay where
	 * they are. Without intl the NFKC step is skipped; too_many_unicode_digits() stands in for it.
	 *
	 * @param string $text The text.
	 * @return string|null Null when the text cannot be read, which counts as flagged.
	 */
	private static function normalize( $text ): ?string {
		if ( class_exists( 'Normalizer' ) ) {
			$text = Normalizer::normalize( $text, Normalizer::FORM_KC );
			if ( ! is_string( $text ) ) {
				return null;
			}
		}

		$failed = false;
		$text   = preg_replace_callback(
			'/(?![0-9])\p{Nd}/u',
			function ( $digit ) use ( &$failed ) {
				$ascii = self::ascii_digit_of( $digit[0] );
				if ( null === $ascii ) {
					$failed = true;

					return $digit[0];
				}

				return $ascii;
			},
			$text
		);
		if ( ! is_string( $text ) || $failed ) {
			return null;
		}

		$text = preg_replace( self::HIDDEN, '', $text );

		return is_string( $text ) ? $text : null;
	}

	/**
	 * Each run of percent escapes decoded as UTF-8, or, for a run that is not UTF-8, only its
	 * escapes %00 to %7F decoded, byte by byte, and its other escapes left as written.
	 *
	 * @param string $text The text.
	 * @return string|null Null when the text cannot be read.
	 */
	private static function percent_decoded( $text ): ?string {
		$failed  = false;
		$decoded = preg_replace_callback(
			'/(?:%[0-9A-Fa-f]{2})+/',
			function ( $run ) use ( &$failed ) {
				$whole = rawurldecode( $run[0] );
				if ( 1 === preg_match( '//u', $whole ) ) {
					return $whole;
				}

				$ascii = preg_replace_callback(
					'/%([0-7][0-9A-Fa-f])/',
					function ( $escape ) {
						return chr( hexdec( $escape[1] ) );
					},
					$run[0]
				);
				if ( ! is_string( $ascii ) ) {
					$failed = true;

					return $run[0];
				}

				return $ascii;
			},
			$text
		);

		return is_string( $decoded ) && ! $failed ? $decoded : null;
	}

	/**
	 * The texts the gateway reads: the text with each escape's '%' read as ':', which joins
	 * nothing, so an escape's hex digits never join the digits before them; and its percent-decoded
	 * form. Text without an escape is read as given. One level only: '%2520' reads '%20'.
	 *
	 * @param string $text The text.
	 * @return string[]|null Null when the text cannot be read.
	 */
	private static function spellings( $text ): ?array {
		$escaped = preg_match( '/%[0-9A-Fa-f]{2}/', $text );
		if ( false === $escaped ) {
			return null;
		}
		if ( 0 === $escaped ) {
			return array( $text );
		}

		$marked  = preg_replace( '/%([0-9A-Fa-f]{2})/', ':$1', $text );
		$decoded = self::percent_decoded( $text );
		if ( ! is_string( $marked ) || null === $decoded ) {
			return null;
		}

		return array( $marked, $decoded );
	}

	/**
	 * The gateway's own card rule, ported from its scan, for the fields where its superset would
	 * drop ordinary text: in either spelling, after the gateway's normalization, (a) a group of 13 or
	 * more digits, (b) a chain of groups joined by separators, or (d) groups in a card layout
	 * between the same punctuation, that passes Luhn.
	 *
	 * @param string $text The text to scan.
	 * @return bool True when the gateway would refuse the text, or when it cannot be read.
	 */
	public static function holds_luhn_run( $text ): bool {
		$spellings = self::spellings( (string) $text );
		if ( null === $spellings ) {
			return true;
		}

		foreach ( $spellings as $spelling ) {
			if ( self::too_many_unicode_digits( $spelling ) ) {
				return true;
			}

			$normal = self::normalize( $spelling );
			if ( null === $normal || self::holds_card( $normal ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Rules (a), (b) and (d) on one normalized spelling. A group is a maximal run of ASCII digits
	 * and a gap is the text between two groups.
	 *
	 * @param string $read A normalized spelling.
	 * @return bool
	 */
	private static function holds_card( $read ): bool {
		// A UUID holding a hex letter is an id whose dashes become ':', which joins nothing (a control
		// character would join); one of decimal digits only is one group of 32.
		$text = preg_replace_callback(
			self::UUID,
			function ( $uuid ) {
				return str_replace( '-', false === strpbrk( $uuid[0], 'abcdefABCDEF' ) ? '' : ':', $uuid[0] );
			},
			$read
		);
		if ( ! is_string( $text ) || false === preg_match_all( '/[0-9]+/', $text, $found, PREG_OFFSET_CAPTURE ) ) {
			return true;
		}

		// Groups are ASCII, so byte offsets cut the text at whole characters.
		$digits = array();
		$starts = array();
		foreach ( $found[0] as $match ) {
			$digits[] = $match[0];
			$starts[] = $match[1];
		}
		$count = count( $digits );

		foreach ( $digits as $group ) {
			if ( strlen( $group ) >= 13 && self::has_window( $group ) ) {
				return true;
			}
		}

		// Glued: the letters touching a group are hex letters only, as inside a hex id (never
		// 'VISA4111' or '1111cvc').
		$gaps  = array( '' );
		$left  = array();
		$right = array();
		for ( $k = 0; $k < $count; $k++ ) {
			$end = $starts[ $k ] + strlen( $digits[ $k ] );
			if ( $k + 1 < $count ) {
				$gaps[] = substr( $text, $end, $starts[ $k + 1 ] - $end );
			}
			$left[]  = self::hex_letters_at( $text, $starts[ $k ], -1 );
			$right[] = self::hex_letters_at( $text, $end, 1 );
			if ( null === $left[ $k ] || null === $right[ $k ] ) {
				return true;
			}
		}

		// (b) Each chain of groups joined by join gaps; a chain glued to hex letters at both ends
		// loses both end groups.
		for ( $first = 0; $first < $count; ) {
			$last = $first;
			while ( $last + 1 < $count ) {
				$joins = preg_match( self::JOIN_GAP, $gaps[ $last + 1 ] );
				if ( false === $joins ) {
					return true;
				}
				if ( 1 !== $joins ) {
					break;
				}
				$last++;
			}

			$glued = $left[ $first ] && $right[ $last ];
			$from  = $glued ? $first + 1 : $first;
			$to    = $glued ? $last - 1 : $last;
			if ( $to > $from && self::holds_joined_card( array_slice( $digits, $from, $to - $from + 1 ) ) ) {
				return true;
			}
			$first = $last + 1;
		}

		// (d) Groups in a grouping of PUNCT_GROUPINGS, the same punctuation gap between every two,
		// and not glued at both ends.
		for ( $first = 0; $first < $count; $first++ ) {
			foreach ( self::PUNCT_GROUPINGS as $grouping ) {
				$size = count( $grouping );
				$last = $first + $size - 1;
				if ( $last >= $count || ( $left[ $first ] && $right[ $last ] ) ) {
					continue;
				}

				$fits = true;
				for ( $k = $first; $k <= $last && $fits; $k++ ) {
					$fits = strlen( $digits[ $k ] ) === $grouping[ $k - $first ];
					if ( $fits && $k > $first ) {
						$punct = preg_match( self::PUNCT_GAP, $gaps[ $k ] );
						if ( false === $punct ) {
							return true;
						}
						$fits = 1 === $punct && $gaps[ $k ] === $gaps[ $first + 1 ];
					}
				}
				if ( ! $fits ) {
					continue;
				}

				$joined = implode( '', array_slice( $digits, $first, $size ) );
				if ( '0' !== $joined[0] && self::luhn( $joined ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Whether the run of letters touching an edge, read leftward from it when $step is -1 and
	 * rightward when 1, is not empty and every letter of it is a to f or A to F.
	 *
	 * @param string $text The normalized text.
	 * @param int    $edge A byte offset where a group starts or ends.
	 * @param int    $step -1 or 1.
	 * @return bool|null Null when the text cannot be read.
	 */
	private static function hex_letters_at( $text, $edge, $step ): ?bool {
		// The lookbehind starts a leftward read only where a run of letters starts, so a long run
		// is read once, not once per letter.
		$found = $step < 0
			? preg_match( '/(?<!\p{L})\p{L}+\z/u', substr( $text, 0, $edge ), $letters )
			: preg_match( '/\A\p{L}+/u', substr( $text, $edge ), $letters );
		if ( false === $found ) {
			return null;
		}

		return 1 === $found && strspn( $letters[0], 'abcdefABCDEF' ) === strlen( $letters[0] );
	}

	/**
	 * Rule (b) in one chain: runs of groups of 2 to 8 digits are read, a 1-digit group may end a run
	 * but never starts one, and a group of 9 or more digits ends the run before it and belongs to
	 * none.
	 *
	 * @param string[] $chain The groups of the chain.
	 * @return bool
	 */
	private static function holds_joined_card( array $chain ): bool {
		$run = array();
		foreach ( $chain as $digits ) {
			if ( strlen( $digits ) > 8 ) {
				if ( self::holds_run_card( $run ) ) {
					return true;
				}
				$run = array();
				continue;
			}

			if ( array() !== $run && strlen( $run[ count( $run ) - 1 ] ) < 2 ) {
				if ( self::holds_run_card( $run ) ) {
					return true;
				}
				$run = array();
			}

			if ( array() !== $run || strlen( $digits ) >= 2 ) {
				$run[] = $digits;
			}
		}

		return self::holds_run_card( $run );
	}

	/**
	 * Rule (b) in one run of groups: an exact card layout anywhere in it, or a 13 to 19 digit window
	 * that starts where a group starts, starts at the run's first group or ends with its last digit,
	 * and is 4-first, pairs or halves.
	 *
	 * @param string[] $run The groups of the run.
	 * @return bool
	 */
	private static function holds_run_card( array $run ): bool {
		$count = count( $run );
		if ( $count < 2 ) {
			return false;
		}

		$joined  = implode( '', $run );
		$offsets = array();
		$at      = 0;
		foreach ( $run as $group ) {
			$offsets[] = $at;
			$at       += strlen( $group );
		}
		$tried = function ( $first, $length ) use ( $joined, $offsets ) {
			if ( $length < 13 || $length > 19 ) {
				return false;
			}
			// A window starts at the run's first group or ends with its last digit.
			if ( 0 !== $first && $offsets[ $first ] + $length !== strlen( $joined ) ) {
				return false;
			}

			return self::luhn( substr( $joined, $offsets[ $first ], $length ) );
		};

		for ( $first = 0; $first < $count - 1; $first++ ) {
			if ( '0' === $joined[ $offsets[ $first ] ] ) {
				continue;
			}

			$head = strlen( $run[ $first ] );
			if ( 4 === $head ) {
				// An exact card layout counts wherever it starts in the run (a card between an expiry
				// and a CVC, say).
				foreach ( self::CARD_LAYOUTS as $layout ) {
					$size = count( $layout );
					if ( $first + $size > $count || array_map( 'strlen', array_slice( $run, $first, $size ) ) !== $layout ) {
						continue;
					}
					if ( self::luhn( implode( '', array_slice( $run, $first, $size ) ) ) ) {
						return true;
					}
				}

				// Middle groups of 4 or 6 digits (4-4-4-4, 4-6-5, 4-6-4), the last of 1 to 8.
				for ( $last = $first + 1; $last < $count; $last++ ) {
					$size = strlen( $run[ $last ] );
					// A run's last group of 5 to 8 digits may be a card's last 4 with the CVC glued on,
					// so the window may end inside it.
					$inside = $last === $count - 1 && $size >= 5;
					for ( $take = $inside ? 1 : $size; $take <= $size; $take++ ) {
						if ( $tried( $first, $offsets[ $last ] + $take - $offsets[ $first ] ) ) {
							return true;
						}
					}
					if ( ( 4 !== $size && 6 !== $size ) || $offsets[ $last ] + $size - $offsets[ $first ] >= 19 ) {
						break;
					}
				}
			} elseif ( 2 === $head ) {
				// Pairs: every group 2 digits, the last 1 or 2.
				for ( $last = $first + 1; $last < $count; $last++ ) {
					$size = strlen( $run[ $last ] );
					if ( $size > 2 ) {
						break;
					}

					$length = $offsets[ $last ] + $size - $offsets[ $first ];
					if ( $tried( $first, $length ) ) {
						return true;
					}
					if ( 1 === $size || $length >= 19 ) {
						break;
					}
				}
			} elseif ( 8 === $head ) {
				// Halves: 8 digits, then 7 or 8.
				$size = strlen( $run[ $first + 1 ] );
				if ( ( 7 === $size || 8 === $size ) && $tried( $first, 8 + $size ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Whether the digits of a text, wherever they sit and whatever separates them, hold a window
	 * of 13 to 19 digits that passes Luhn, read after the gateway's normalization.
	 *
	 * A superset of holds_luhn_run(): every window the port accepts is a run of the text's digits in
	 * order, starting at a group, not starting with 0, and passing Luhn, and this reads every such
	 * run of the same normalized digits. Its decoded reading decodes every escape, so a run of
	 * escapes that is not UTF-8 leaves text that is not UTF-8, which is flagged.
	 *
	 * @param string $text The text to scan.
	 * @return bool
	 */
	public static function might_hold_card( $text ): bool {
		foreach ( self::readings( $text ) as $reading ) {
			if ( self::too_many_unicode_digits( $reading ) ) {
				return true;
			}

			$normal = self::normalize( $reading );
			$digits = null === $normal ? null : preg_replace( '/[^0-9]/', '', $normal );
			if ( ! is_string( $digits ) || self::has_window( $digits ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The length checkout gives a text: the length of a JavaScript string, in which a character
	 * above U+FFFF counts twice. Checkout's cart parser refuses the whole cart over one field past
	 * its limit by this count, and it is never less than the gateway's count of characters.
	 *
	 * @param string $text The text.
	 * @return int|null Null when the text is not valid UTF-8.
	 */
	public static function checkout_length( $text ): ?int {
		$text       = (string) $text;
		$characters = preg_match_all( '/./us', $text );
		$doubled    = preg_match_all( '/[\x{10000}-\x{10FFFF}]/u', $text );
		if ( false === $characters || false === $doubled ) {
			return null;
		}

		return $characters + $doubled;
	}

	/**
	 * The text cut to 255 of checkout_length(), or null when it is not valid UTF-8. Checkout holds a
	 * line's name and SKU to 255 of that count, and the gateway counts characters, of which the cut
	 * holds no more.
	 *
	 * @param string $text The text to cut.
	 * @return string|null
	 */
	private static function cut( $text ): ?string {
		if ( 1 !== preg_match( '/\A.{0,255}/us', $text, $cut ) ) {
			return null;
		}

		$characters = preg_split( '//u', $cut[0], -1, PREG_SPLIT_NO_EMPTY );
		if ( false === $characters ) {
			return null;
		}

		$kept   = '';
		$length = 0;
		foreach ( $characters as $character ) {
			// Four bytes of UTF-8 make a character above U+FFFF, which counts twice.
			$length += 4 === strlen( $character ) ? 2 : 1;
			if ( $length > 255 ) {
				break;
			}

			$kept .= $character;
		}

		return $kept;
	}

	/**
	 * A SKU that can be sent as it is, trimmed and cut by cut(), or null.
	 *
	 * An empty SKU has nothing to send. A SKU of 13 or more digits is a barcode, and barcodes are
	 * long enough to pass for a card number. Anything else that could hold a card number, or that
	 * is not valid UTF-8, is not sent either.
	 *
	 * @param string $sku The product's SKU.
	 * @return string|null
	 */
	private static function usable_sku( $sku ): ?string {
		$sku = trim( (string) $sku );

		if ( '' === $sku || 1 === preg_match( '/\A\d{13,}\z/', $sku ) || self::might_hold_card( $sku ) ) {
			return null;
		}

		return self::cut( $sku );
	}

	/**
	 * The SKU to send for a product: its own when it is usable, otherwise the product id stands in.
	 *
	 * @param string $sku        The product's SKU.
	 * @param int    $product_id The product id.
	 * @return string The SKU, or 'wc-' and the product id.
	 */
	public static function sku_for( $sku, $product_id ): string {
		$usable = self::usable_sku( $sku );

		return null === $usable ? 'wc-' . (int) $product_id : $usable;
	}

	/**
	 * A phone number the gateway will accept: empty when it could be a card number.
	 *
	 * @param string $phone The phone number.
	 * @return string
	 */
	public static function clean_phone( $phone ): string {
		$phone = (string) $phone;
		if ( self::might_hold_card( $phone ) ) {
			return '';
		}

		return trim( $phone );
	}

	/**
	 * An image URL the gateway will accept: https only, and empty when the gateway's own rule flags
	 * it. The image is optional, so dropping it is cheaper than losing the checkout.
	 *
	 * @param string $url The image URL.
	 * @return string
	 */
	public static function clean_image_url( $url ): string {
		$url = (string) $url;
		if ( 0 !== strpos( $url, 'https://' ) || self::holds_luhn_run( $url ) ) {
			return '';
		}

		return $url;
	}

	/**
	 * A name the gateway will accept, cut by cut(). A name the gateway's own rule flags is
	 * replaced whole by the usable SKU, or by 'Item' when there is none, so no part of a card-shaped
	 * run is sent. A name that is not valid UTF-8 comes back empty.
	 *
	 * The full name and its cut are both checked: the full name is what the store shows, and the cut
	 * is what the gateway receives, where a group cut short can leave a card shape the full name
	 * does not hold.
	 *
	 * @param string $name The name.
	 * @param string $sku  The product's SKU, which stands in for a flagged name when it is usable.
	 * @return string
	 */
	public static function clean_name( $name, $sku = '' ): string {
		$name = (string) $name;
		$cut  = self::cut( $name );
		if ( null === $cut ) {
			return '';
		}

		if ( self::holds_luhn_run( $name ) || ( $cut !== $name && self::holds_luhn_run( $cut ) ) ) {
			$usable = self::usable_sku( $sku );

			return null === $usable ? 'Item' : $usable;
		}

		return $cut;
	}
}
