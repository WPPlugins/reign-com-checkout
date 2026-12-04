<?php
/**
 * The parts every Reign admin screen draws, as pure HTML builders.
 *
 * Each method takes plain data and returns a string; none of them echoes. Keeping the markup in one
 * place means escaping, accessible labels and the word for each state are written once, so a
 * screen cannot leave one out. The rules that style these parts are in assets/css/reign-admin.css.
 *
 * Color is never the only signal. Every state also has a word, shown on the page or read aloud.
 *
 * The words are translated when a builder runs, never when the class loads, so call the builders
 * from the init action on.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Reign_Admin_Ui {

	/** The statuses a check can have. Any other status is drawn as the last one. */
	const STATUSES = array( 'pass', 'heads_up', 'fix', 'waiting', 'info' );

	/** Form fields the button writes itself, so a caller's field can never replace them. */
	const RESERVED_FIELDS = array( 'action', '_wpnonce' );

	/**
	 * The readiness ring: a circle that fills clockwise from the top, with the score in the middle.
	 *
	 * The drawing and the number repeat what the label says, so both are hidden from screen readers
	 * and the label alone speaks. At zero the arc is left out, because a round end on an empty arc
	 * would draw a dot.
	 *
	 * @param mixed $score The score; clamped to the whole numbers from 0 to 100.
	 * @return string
	 */
	public static function ring( $score ): string {
		$shown = max( 0, min( 100, self::whole( $score ) ) );

		$label = sprintf(
			/* translators: %d: the readiness score, a whole number from 0 to 100. */
			__( 'Readiness score: %d out of 100', 'reign-com-checkout' ),
			$shown
		);

		$arc = '';
		if ( $shown > 0 ) {
			$arc = '<circle class="reign-ring__arc" cx="50" cy="50" r="42" stroke-width="9" pathLength="100"'
				. ' stroke-dasharray="' . $shown . ' 100" transform="rotate(-90 50 50)"></circle>';
		}

		return '<div class="reign-ring" role="img" aria-label="' . esc_attr( $label ) . '">'
			. '<svg aria-hidden="true" focusable="false" viewBox="0 0 100 100">'
			. '<circle class="reign-ring__track" cx="50" cy="50" r="42" stroke-width="9"></circle>'
			. $arc
			. '</svg>'
			. '<span class="reign-ring__center" aria-hidden="true">'
			. '<span class="reign-ring__value">' . $shown . '</span><span class="reign-ring__max">/100</span>'
			. '</span>'
			. '</div>';
	}

	/**
	 * A small label that says a status in a word.
	 *
	 * @param mixed $status One of STATUSES; anything else reads as info.
	 * @return string
	 */
	public static function pill( $status ): string {
		$key   = self::status_key( $status );
		$words = self::status_words();

		return '<span class="reign-pill reign-pill--' . esc_attr( $key ) . '">' . esc_html( $words[ $key ] ) . '</span>';
	}

	/**
	 * One check of the check-up, as a list item.
	 *
	 * The fix line is printed only when the check has one, so a passing check stays short.
	 *
	 * @param array $check The check: id, label, status and fix. A missing key reads as empty.
	 * @return string An li element; put it inside a ul, or use check_list().
	 */
	public static function check_card( array $check ): string {
		$status = self::status_key( isset( $check['status'] ) ? $check['status'] : '' );
		$label  = isset( $check['label'] ) ? self::text( $check['label'] ) : '';
		$fix    = isset( $check['fix'] ) && is_string( $check['fix'] ) ? $check['fix'] : '';

		$html = '<li class="reign-check reign-check--' . esc_attr( $status ) . '">'
			. '<span class="reign-check__mark" aria-hidden="true"></span>'
			. '<span class="reign-check__label">' . esc_html( $label ) . '</span> '
			. self::pill( $status );

		if ( '' !== $fix ) {
			$html .= '<p class="reign-check__fix">' . esc_html( $fix ) . '</p>';
		}

		return $html . '</li>';
	}

	/**
	 * Every check of the check-up in one list.
	 *
	 * @param array $checks The checks, each as check_card() takes it; an entry that is not an array is skipped.
	 * @return string
	 */
	public static function check_list( array $checks ): string {
		$html = '<ul class="reign-checks">';

		foreach ( $checks as $check ) {
			if ( is_array( $check ) ) {
				$html .= self::check_card( $check );
			}
		}

		return $html . '</ul>';
	}

	/**
	 * One badge, as a list item that says whether it is earned.
	 *
	 * @param mixed $label     The badge name.
	 * @param mixed $earned_at The Unix time of the award; 0 or less means not earned yet.
	 * @return string An li element; put it inside a ul, or use badge_list().
	 */
	public static function badge( $label, $earned_at ): string {
		$earned = self::whole( $earned_at ) > 0;
		$word   = $earned
			? __( 'Earned', 'reign-com-checkout' )
			: __( 'Not earned yet', 'reign-com-checkout' );

		return '<li class="reign-badge reign-badge--' . ( $earned ? 'earned' : 'locked' ) . '">'
			. '<span class="reign-badge__mark" aria-hidden="true"></span>'
			. '<span class="reign-badge__label">' . esc_html( self::text( $label ) ) . '</span> '
			. '<span class="screen-reader-text">' . esc_html( $word ) . '</span>'
			. '</li>';
	}

	/**
	 * Every badge in one list.
	 *
	 * @param array $items Each item is array( 'label' => string, 'earned_at' => int ); an entry that is not an array is skipped.
	 * @return string
	 */
	public static function badge_list( array $items ): string {
		$html = '<ul class="reign-badges" aria-label="' . esc_attr__( 'Badges', 'reign-com-checkout' ) . '">';

		foreach ( $items as $item ) {
			if ( is_array( $item ) ) {
				$html .= self::badge(
					isset( $item['label'] ) ? $item['label'] : '',
					isset( $item['earned_at'] ) ? $item['earned_at'] : 0
				);
			}
		}

		return $html . '</ul>';
	}

	/**
	 * The track of setup stops.
	 *
	 * Each stop says its state in a word for screen readers: done, not done yet, or not open yet.
	 * The stop being viewed is marked as the current step. A stop that is not open has no link,
	 * except the current one, which keeps its link so the reader can leave and come back. A stop
	 * with no usable address cannot link either, and is drawn as plain text.
	 *
	 * @param array $stops   Each stop is array( 'number' => int, 'title' => string, 'lit' => bool,
	 *                       'open' => bool, 'url' => string ); an entry that is not an array is skipped.
	 * @param mixed $current The number of the stop being viewed.
	 * @return string
	 */
	public static function stops_nav( array $stops, $current ): string {
		$items = '';

		foreach ( $stops as $stop ) {
			if ( is_array( $stop ) ) {
				$items .= self::stop_item( $stop, $current );
			}
		}

		return '<nav class="reign-stops" aria-label="' . esc_attr__( 'Setup steps', 'reign-com-checkout' ) . '"><ol>'
			. $items
			. '</ol></nav>';
	}

	/**
	 * A form with one button that posts to admin-post.php.
	 *
	 * The nonce input is written by hand. wp_nonce_field() always prints id="_wpnonce"
	 * (wp-includes/functions.php:1908), which would repeat an id on a screen with several forms,
	 * and check_admin_referer() needs only the value (wp-includes/pluggable.php:1381).
	 *
	 * @param mixed  $action       The admin-post.php action the form posts to.
	 * @param mixed  $nonce_action The action the nonce is made for.
	 * @param mixed  $label        The button text.
	 * @param array  $args {
	 *     Optional.
	 *
	 *     @type array  $fields        Hidden inputs, as name => value. The action and the nonce are not accepted here.
	 *     @type bool   $primary       Whether the button is the primary one. Default true.
	 *     @type bool   $new_tab       Whether the answer opens in a new tab. The form then carries the marker the
	 *                                 script looks for, and the button tells screen readers. Default false.
	 *     @type string $controls_html Trusted, already escaped HTML printed before the button. Default ''.
	 * }
	 * @return string
	 */
	public static function post_button( $action, $nonce_action, $label, array $args = array() ): string {
		$fields   = isset( $args['fields'] ) && is_array( $args['fields'] ) ? $args['fields'] : array();
		$primary  = isset( $args['primary'] ) ? (bool) $args['primary'] : true;
		$new_tab  = ! empty( $args['new_tab'] );
		$controls = isset( $args['controls_html'] ) && is_string( $args['controls_html'] ) ? $args['controls_html'] : '';

		$html = '<form class="reign-inline-form" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"'
			. ( $new_tab ? ' target="_blank" rel="noopener" data-reign-new-tab="1"' : '' )
			. '>'
			. '<input type="hidden" name="action" value="' . esc_attr( self::text( $action ) ) . '">'
			. '<input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( self::text( $nonce_action ) ) ) . '">';

		foreach ( $fields as $name => $value ) {
			$name = (string) $name;
			if ( '' === $name || in_array( $name, self::RESERVED_FIELDS, true ) || ! is_scalar( $value ) ) {
				continue;
			}

			$html .= '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( (string) $value ) . '">';
		}

		// The space sits outside the translated words, as WordPress writes this hint, so a translation
		// cannot lose it.
		$hint = '';
		if ( $new_tab ) {
			$hint = '<span class="screen-reader-text"> '
				/* translators: Hidden accessibility text. */
				. esc_html__( '(opens in a new tab)', 'reign-com-checkout' )
				. '</span>';
		}

		return $html
			. $controls
			. '<button type="submit" class="' . ( $primary ? 'button button-primary' : 'button' ) . '">'
			. esc_html( self::text( $label ) )
			. $hint
			. '</button>'
			. '</form>';
	}

	/**
	 * A row of figures, each with a name.
	 *
	 * A value may hold markup, such as a formatted price, so it passes through wp_kses_post() and
	 * keeps only the tags a post may hold.
	 *
	 * @param array $rows Each row is array( label, value_html ); an entry that is not an array is skipped.
	 * @return string
	 */
	public static function stats( array $rows ): string {
		$html = '<dl class="reign-stats">';

		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			$label = isset( $row[0] ) ? self::text( $row[0] ) : '';
			$value = isset( $row[1] ) ? self::text( $row[1] ) : '';

			$html .= '<div class="reign-stat"><dt>' . esc_html( $label ) . '</dt><dd>' . wp_kses_post( $value ) . '</dd></div>';
		}

		return $html . '</dl>';
	}

	/**
	 * The notice that tells a merchant about a badge they have just earned.
	 *
	 * The burst is decoration and is hidden from screen readers; the status role makes them read the
	 * sentence once, without moving focus.
	 *
	 * @param array $labels The names of the badges just earned.
	 * @return string Empty when there is no name to show.
	 */
	public static function celebrate( array $labels ): string {
		$names = array();
		foreach ( $labels as $label ) {
			$name = self::text( $label );
			if ( '' !== $name ) {
				$names[] = $name;
			}
		}

		if ( array() === $names ) {
			return '';
		}

		$sentence = sprintf(
			/* translators: %s: the names of the badges just earned, separated by commas. */
			__( 'New badge: %s', 'reign-com-checkout' ),
			implode( ', ', $names )
		);

		return '<div class="reign-celebrate" role="status">'
			. '<span class="reign-celebrate__burst" aria-hidden="true"></span>'
			. '<p>' . esc_html( $sentence ) . '</p>'
			. '</div>';
	}

	/**
	 * One stop of the track.
	 *
	 * @param array $stop    The stop, as stops_nav() takes it.
	 * @param mixed $current The number of the stop being viewed.
	 * @return string An li element.
	 */
	private static function stop_item( array $stop, $current ): string {
		$number  = isset( $stop['number'] ) ? self::whole( $stop['number'] ) : 0;
		$title   = isset( $stop['title'] ) ? self::text( $stop['title'] ) : '';
		$lit     = ! empty( $stop['lit'] );
		$open    = ! empty( $stop['open'] );
		$href    = isset( $stop['url'] ) && is_string( $stop['url'] ) ? esc_url( $stop['url'] ) : '';
		$is_here = is_numeric( $current ) && self::whole( $current ) === $number;

		if ( $lit ) {
			$word = __( 'Done', 'reign-com-checkout' );
		} elseif ( $open ) {
			$word = __( 'Not done yet', 'reign-com-checkout' );
		} else {
			$word = __( 'Not open yet', 'reign-com-checkout' );
		}

		$classes = 'reign-stop'
			. ( $lit ? ' reign-stop--lit' : '' )
			. ( $is_here ? ' reign-stop--current' : '' )
			. ( $open ? '' : ' reign-stop--locked' );

		// The digit is for the eye; the title and the word are what a screen reader reads. The space
		// keeps the two apart when a reader joins the text of the link.
		$inside = '<span class="reign-stop__number" aria-hidden="true">' . $number . '</span>'
			. '<span class="reign-stop__title">' . esc_html( $title ) . '</span> '
			. '<span class="screen-reader-text">' . esc_html( $word ) . '</span>';

		$current_attr = $is_here ? ' aria-current="step"' : '';

		if ( '' !== $href && ( $open || $is_here ) ) {
			$body = '<a href="' . $href . '"' . $current_attr . '>' . $inside . '</a>';
		} else {
			$body = '<span class="reign-stop__body"' . $current_attr . '>' . $inside . '</span>';
		}

		return '<li class="' . $classes . '">' . $body . '</li>';
	}

	/**
	 * The status a pill or a card is drawn as.
	 *
	 * @param mixed $status The status given.
	 * @return string One of STATUSES; info when the status is not one of them.
	 */
	private static function status_key( $status ): string {
		return is_string( $status ) && in_array( $status, self::STATUSES, true ) ? $status : 'info';
	}

	/**
	 * The word for each status, in the language of the current user.
	 *
	 * @return array Words by status.
	 */
	private static function status_words(): array {
		return array(
			'pass'     => __( 'Pass', 'reign-com-checkout' ),
			'heads_up' => __( 'Heads-up', 'reign-com-checkout' ),
			'fix'      => __( 'Fix', 'reign-com-checkout' ),
			'waiting'  => __( 'Waiting', 'reign-com-checkout' ),
			'info'     => __( 'Info', 'reign-com-checkout' ),
		);
	}

	/**
	 * A value as text.
	 *
	 * Labels come from the checks and from the Reign API, so a value that is not a scalar reads as
	 * empty instead of raising a notice.
	 *
	 * @param mixed $value The value.
	 * @return string
	 */
	private static function text( $value ): string {
		return is_scalar( $value ) ? (string) $value : '';
	}

	/**
	 * A value as a whole number.
	 *
	 * @param mixed $value The value.
	 * @return int Zero when the value is not a scalar.
	 */
	private static function whole( $value ): int {
		return is_scalar( $value ) ? (int) $value : 0;
	}
}
