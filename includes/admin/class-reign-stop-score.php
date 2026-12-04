<?php
/**
 * Stop 6, the scoreboard: the figures, the Proof mode table, the nine badges and the orders that
 * need a look.
 *
 * Looking at the stop gives the clean streak its chance. The streak needs a look at the clock even
 * on a quiet week with no sale, and nothing else runs on such a day.
 *
 * Nothing about a buyer is shown. The notices count the flagged orders that still need a look and
 * name none of them, because the merchant finds the order in WooCommerce.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Reign_Stop_Score {

	/**
	 * The body of the stop.
	 *
	 * @return string HTML.
	 */
	public static function html(): string {
		if ( ! Reign_Secrets::is_connected() ) {
			return '<p>' . esc_html__( 'Connect to Reign first.', 'reign-com-checkout' )
				. ' <a href="' . esc_url( Reign_Admin_Page::url( 2 ) ) . '">' . esc_html__( 'Go to Connect', 'reign-com-checkout' ) . '</a></p>';
		}

		Reign_Badges::refresh_streak();

		$html   = '';
		$finish = Reign_Badges::finish_line();
		if ( '' !== $finish ) {
			$html .= '<p class="reign-finish">' . esc_html( $finish ) . '</p>';
		}

		$html .= Reign_Scoreboard::panel_html();
		$html .= Reign_Scoreboard::arms_html();
		$html .= '<h3>' . esc_html__( 'Badges', 'reign-com-checkout' ) . '</h3>'
			. Reign_Admin_Ui::badge_list( Reign_Badges::list_items() );

		return $html . self::stuck_notice() . self::mismatch_notice();
	}

	/**
	 * The notice for the stuck orders that still need a look, as Reign_Badges::open_flags() counts them.
	 *
	 * A stuck flag stays on an order the merchant finished or deleted. Such an order is left out, but a
	 * renewal order whose payment no delivery recorded counts in any status except cancelled and the
	 * trash, a completed one included. Each order counted carries a note that says what to do, except one
	 * the reconciler flagged when a write failed or Reign answered a session the writer cannot record:
	 * that order has no such note, and the reconciler's next check tries it again while it is a checkout
	 * draft or pending.
	 *
	 * @return string HTML, or an empty string when no order is stuck.
	 */
	private static function stuck_notice(): string {
		$count = count( Reign_Badges::open_flags( 'stuck' ) );
		if ( 0 === $count ) {
			return '';
		}

		return Reign_Admin_Page::notice_html(
			'error',
			sprintf(
				/* translators: %d: the number of orders that are stuck. */
				_n(
					'%d order is stuck. Open it in WooCommerce: a note on it says what to do, or, if none does, the next automatic check tries it again while it is a draft or pending payment.',
					'%d orders are stuck. Open them in WooCommerce: a note on each says what to do, or, if none does, the next automatic check tries that order again while it is a draft or pending payment.',
					$count,
					'reign-com-checkout'
				),
				$count
			)
		);
	}

	/**
	 * The notice for orders held because Reign charged something other than the order total.
	 *
	 * It counts only the held orders that still need a look: an order the merchant settled or deleted
	 * keeps its flag, and is left out.
	 *
	 * @return string HTML, or an empty string when no order is held.
	 */
	private static function mismatch_notice(): string {
		$count = count( Reign_Badges::open_flags( 'mismatch' ) );
		if ( 0 === $count ) {
			return '';
		}

		return Reign_Admin_Page::notice_html(
			'error',
			sprintf(
				/* translators: %d: the number of orders held because the totals differ. */
				_n(
					"%d order was held because Reign's total differs from WooCommerce's. Check it before you ship.",
					"%d orders were held because Reign's total differs from WooCommerce's. Check them before you ship.",
					$count,
					'reign-com-checkout'
				),
				$count
			)
		);
	}
}
