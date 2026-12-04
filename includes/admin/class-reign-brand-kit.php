<?php
/**
 * The store's brand kit: its name, logo, icon and four colors, read from the site as display data
 * and cleaned for the connect exchange.
 *
 * Reign checks the kit strictly, and only after it has spent the one-time code of the bound flow, so
 * one field that does not match would cost the merchant their code. Each field therefore goes through
 * the rule Reign holds it to, and a field that is empty or fails its rule is left out, never sent
 * empty, because Reign refuses an empty string.
 *
 * A color comes from the theme.json palette first, where a block theme keeps its colors, and from the
 * Customizer when the palette holds none for it. The kit is data and not text for the merchant, so
 * nothing in it is translated.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Reign_Brand_Kit {

	/** The fields Reign takes, in the order they are sent. Anything else in a kit is dropped. */
	const FIELDS = array( 'storeName', 'logoUrl', 'iconUrl', 'primaryColor', 'accentColor', 'backgroundColor', 'textColor' );

	/** Palette slugs that name the brand color, the best match first. */
	const PRIMARY_SLUGS = array( 'primary', 'brand', 'accent', 'accent-1', 'contrast' );

	/** Palette slugs that name the second brand color, the best match first. */
	const ACCENT_SLUGS = array( 'secondary', 'accent-2' );

	/** Palette slugs that name the page background, the best match first. */
	const BACKGROUND_SLUGS = array( 'background', 'base' );

	/** Palette slugs that name the text color, the best match first. */
	const TEXT_SLUGS = array( 'foreground', 'contrast', 'text' );

	/** The longest store name Reign takes, in characters. */
	const NAME_MAX = 255;

	/** The longest address Reign takes, counted on the address as it is sent. */
	const URL_MAX = 2048;

	/**
	 * A color in the form Reign takes: a hash and six hex digits.
	 *
	 * Three digits are doubled, the way a browser reads them, because Reign takes six. Anything else,
	 * such as a CSS variable, an rgb() call or a color name, cannot be turned into hex digits here, so
	 * it reads as no color. Only text is read: a number has no leading zeros, so the digits it would
	 * spell are not the ones the color holds.
	 *
	 * @param mixed $value What a theme or the Customizer holds.
	 * @return string The color with its hash, or an empty string.
	 */
	public static function hex( $value ): string {
		if ( ! is_string( $value ) ) {
			return '';
		}

		if ( 1 === preg_match( '/\A#?([0-9a-fA-F]{6})\z/', $value, $six ) ) {
			return '#' . $six[1];
		}

		if ( 1 === preg_match( '/\A#?([0-9a-fA-F]{3})\z/', $value, $three ) ) {
			$digits = $three[1];

			return '#' . $digits[0] . $digits[0] . $digits[1] . $digits[1] . $digits[2] . $digits[2];
		}

		return '';
	}

	/**
	 * An address in the form Reign takes: https, no whitespace, at most 2048 characters.
	 *
	 * Reign takes only https, so an http address is sent as https rather than dropped. The limit is
	 * checked on the address that is sent, which the upgrade makes one character longer. An address
	 * that is too long as given is refused first, which also keeps the pattern off a very long value.
	 *
	 * The u modifier lets \S see the Unicode spaces, such as the no-break space, and makes text that
	 * is not valid UTF-8 fail the match, so a body holding the address can always be encoded.
	 *
	 * @param mixed $value What the site holds.
	 * @return string The address, or an empty string.
	 */
	public static function https_url( $value ): string {
		if ( ! is_string( $value ) || strlen( $value ) > self::URL_MAX || 1 !== preg_match( '/\A\S+\z/u', $value ) ) {
			return '';
		}

		if ( 0 === strpos( $value, 'https://' ) ) {
			return $value;
		}

		if ( 0 === strpos( $value, 'http://' ) ) {
			$url = 'https://' . substr( $value, 7 );

			return strlen( $url ) <= self::URL_MAX ? $url : '';
		}

		return '';
	}

	/**
	 * A store name in the form Reign takes: trimmed, and at most 255 characters.
	 *
	 * The cut counts characters, so a name in a multi-byte script is not cut in the middle of a
	 * letter. A value that is not a single value reads as no name, so a list is never turned into the
	 * word Array.
	 *
	 * @param mixed $value The name.
	 * @return string
	 */
	public static function clean_name( $value ): string {
		if ( ! is_scalar( $value ) ) {
			return '';
		}

		return mb_substr( trim( (string) $value ), 0, self::NAME_MAX, 'UTF-8' );
	}

	/**
	 * The color a palette holds for a role.
	 *
	 * The slug list is the order of preference, not the order of the palette: a theme that lists
	 * contrast ahead of accent gives accent as its brand color. Within one slug the first entry whose
	 * color reads as hex wins, and one that holds a CSS variable or another form is passed over.
	 *
	 * @param array $palette The palette entries, each with a slug and a color.
	 * @param array $slugs   The slugs that name the role, the best match first.
	 * @return string The color, or an empty string when the palette has none for the role.
	 */
	public static function palette_color( array $palette, array $slugs ): string {
		foreach ( $slugs as $slug ) {
			foreach ( $palette as $entry ) {
				if ( ! is_array( $entry ) || ! isset( $entry['slug'], $entry['color'] ) || $slug !== $entry['slug'] ) {
					continue;
				}

				$color = self::hex( $entry['color'] );
				if ( '' !== $color ) {
					return $color;
				}
			}
		}

		return '';
	}

	/**
	 * The palette entries of the merchant's own styles and of the active theme, the merchant's first.
	 *
	 * The global settings hold a palette per origin: default, theme and custom. The default one is
	 * core's own and says nothing about the brand, so it is left out. When the settings hold no
	 * palette at all, the call hands back the whole settings array
	 * (wp-includes/global-styles-and-settings.php:83), whose custom key is a set of CSS variables.
	 * Each origin is therefore checked to be a list here, and each entry where it is read.
	 *
	 * @return array The entries, each with a slug and a color.
	 */
	public static function theme_palette(): array {
		$palette = wp_get_global_settings( array( 'color', 'palette' ) );
		if ( ! is_array( $palette ) ) {
			return array();
		}

		$custom = isset( $palette['custom'] ) && is_array( $palette['custom'] ) ? array_values( $palette['custom'] ) : array();
		$theme  = isset( $palette['theme'] ) && is_array( $palette['theme'] ) ? array_values( $palette['theme'] ) : array();

		return array_merge( $custom, $theme );
	}

	/**
	 * The kit as the site holds it.
	 *
	 * Every field is a string, empty where the site has nothing. The colors come out in the form
	 * Reign takes, and the rest is cleaned by clean().
	 *
	 * @return array The seven fields.
	 */
	public static function read(): array {
		// A logo that is not set reads as 0, which is not looked up: get_post() answers an empty id
		// with the current post (wp-includes/post.php:1139).
		$logo_id = (int) get_theme_mod( 'custom_logo' );
		$logo    = $logo_id > 0 ? wp_get_attachment_image_url( $logo_id, 'full' ) : false;

		// wp_get_attachment_image_url() gives false for an image that does not exist. The site icon
		// call then keeps its empty default (wp-includes/general-template.php:1211), but a filter on
		// it may return anything, so both answers are checked for a string below.
		$icon = get_site_icon_url( 512 );

		$colors = self::pick_colors(
			self::theme_palette(),
			array(
				'primary'    => get_theme_mod( 'primary_color', '' ),
				'accent'     => get_theme_mod( 'accent_color', '' ),
				'background' => get_theme_mod( 'background_color', '' ),
				'text'       => get_theme_mod( 'header_textcolor', '' ),
			)
		);

		// WordPress stores the name escaped for HTML, quotes included (sanitize_option() in
		// wp-includes/formatting.php:4998), and get_bloginfo() hands it back as stored, while Reign
		// keeps plain text.
		return array_merge(
			array(
				'storeName' => wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ),
				'logoUrl'   => is_string( $logo ) ? $logo : '',
				'iconUrl'   => is_string( $icon ) ? $icon : '',
			),
			$colors
		);
	}

	/**
	 * The four colors of the kit: the palette's first, the Customizer's when the palette has none.
	 *
	 * The palette comes first: a block theme takes its colors from it, while the Customizer values
	 * exist only for classic themes that register them.
	 *
	 * @param array $palette The palette entries, each with a slug and a color.
	 * @param array $mods    The Customizer values, under primary, accent, background and text.
	 * @return array The four color fields, each a hex color or an empty string.
	 */
	public static function pick_colors( array $palette, array $mods ): array {
		return array(
			'primaryColor'    => self::color_for( $palette, self::PRIMARY_SLUGS, $mods, 'primary' ),
			'accentColor'     => self::color_for( $palette, self::ACCENT_SLUGS, $mods, 'accent' ),
			'backgroundColor' => self::color_for( $palette, self::BACKGROUND_SLUGS, $mods, 'background' ),
			'textColor'       => self::color_for( $palette, self::TEXT_SLUGS, $mods, 'text' ),
		);
	}

	/**
	 * The kit with only what Reign accepts.
	 *
	 * Each field of FIELDS goes through its own rule, in the order of FIELDS whatever order the input
	 * has. A field that is missing, empty or refused by its rule is left out, and so is anything the
	 * input holds that is not in FIELDS.
	 *
	 * @param array $raw A kit as read() gives it, or any array.
	 * @return array The fields that passed, none of them empty.
	 */
	public static function clean( array $raw ): array {
		$clean = array();

		foreach ( self::FIELDS as $field ) {
			if ( ! isset( $raw[ $field ] ) ) {
				continue;
			}

			$value = self::clean_field( $field, $raw[ $field ] );
			if ( '' !== $value ) {
				$clean[ $field ] = $value;
			}
		}

		return $clean;
	}

	/**
	 * The kit to send in the connect exchange.
	 *
	 * @return array Only the fields that pass their rule, so it can be empty.
	 */
	public static function for_exchange(): array {
		return self::clean( self::read() );
	}

	/**
	 * Whether an address is on the site's own host, so that drawing it on the admin screen calls no
	 * other host.
	 *
	 * The hosts are compared without regard to case. A user name in front of the host does not make
	 * another host look local, since https://example.org@evil.example has the host evil.example. With
	 * no host on either side there is nothing to match, so nothing is local.
	 *
	 * @param mixed       $url  The address.
	 * @param string|null $home The address whose host to compare with; the site's home URL when null.
	 * @return bool
	 */
	public static function is_local_url( $url, $home = null ): bool {
		$host = self::host_of( $url );

		return '' !== $host && self::host_of( null === $home ? home_url() : $home ) === $host;
	}

	/**
	 * The color of one role: the palette's, else the Customizer's.
	 *
	 * @param array  $palette The palette entries.
	 * @param array  $slugs   The slugs that name the role.
	 * @param array  $mods    The Customizer values.
	 * @param string $key     The role's key in the Customizer values.
	 * @return string A hex color or an empty string.
	 */
	private static function color_for( array $palette, array $slugs, array $mods, $key ): string {
		$color = self::palette_color( $palette, $slugs );
		if ( '' !== $color ) {
			return $color;
		}

		return isset( $mods[ $key ] ) ? self::hex( $mods[ $key ] ) : '';
	}

	/**
	 * One field of a kit through the rule that belongs to it.
	 *
	 * @param string $field A name from FIELDS.
	 * @param mixed  $value What the kit holds for it.
	 * @return string The value in the form Reign takes, or an empty string.
	 */
	private static function clean_field( $field, $value ): string {
		if ( 'storeName' === $field ) {
			return self::clean_name( $value );
		}

		if ( 'logoUrl' === $field || 'iconUrl' === $field ) {
			return self::https_url( $value );
		}

		return self::hex( $value );
	}

	/**
	 * The host of an address in lower case.
	 *
	 * @param mixed $url The address.
	 * @return string The host, or an empty string when the address has none.
	 */
	private static function host_of( $url ): string {
		if ( ! is_string( $url ) ) {
			return '';
		}

		$host = wp_parse_url( $url, PHP_URL_HOST );

		return is_string( $host ) ? strtolower( $host ) : '';
	}
}
