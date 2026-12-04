<?php
/**
 * Stop 1 of the Reign.com Checkout screen: the check-up that runs on this site and fills the ring.
 *
 * The stop shows the readiness score in the ring, one line that says whether the merchant can
 * connect, a button to run the check-up again, and one card per check. The checks that need a fix
 * come first, so the merchant starts with what blocks them. Connect is offered only when no blocking
 * check needs a fix.
 *
 * The stop only reads the kept check-up. When none is kept, it explains the check-up and offers the
 * button, so the site calls Reign's API only after the merchant asks: wordpress.org guideline 7 bars
 * a call to an outside server without the user's consent.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Reign_Stop_Checkup {

	/**
	 * The panel of the stop.
	 *
	 * @return string HTML, escaped where each part is built.
	 */
	public static function html(): string {
		$results = Reign_Checkup::latest();
		if ( array() === $results ) {
			return '<p class="reign-summary">'
				. esc_html__( 'The check-up scores how ready this store is for Reign.com Checkout and lists anything to fix. It tests this site and asks Reign whether your server can reach it, and nothing is sent until you run it.', 'reign-com-checkout' )
				. '</p>'
				. Reign_Admin_Ui::post_button(
					Reign_Checkup_Runner::ACTION,
					Reign_Checkup_Runner::ACTION,
					__( 'Run check-up', 'reign-com-checkout' )
				);
		}

		$ready = Reign_Checkup::blocking_ok( $results );

		$html  = Reign_Admin_Ui::ring( Reign_Checkup::score( $results ) );
		$html .= '<p class="reign-summary">' . esc_html( self::summary( $results, $ready ) ) . '</p>';
		$html .= Reign_Admin_Ui::post_button(
			Reign_Checkup_Runner::ACTION,
			Reign_Checkup_Runner::ACTION,
			__( 'Run check-up again', 'reign-com-checkout' ),
			array( 'primary' => false )
		);

		if ( $ready ) {
			$html .= '<a class="button button-primary" href="' . esc_url( Reign_Admin_Page::url( 2 ) ) . '">'
				. esc_html__( 'Continue to Connect', 'reign-com-checkout' )
				. '</a>';
		}

		return $html . Reign_Admin_Ui::check_list( self::sorted( $results ) );
	}

	/**
	 * The results with the ones that need the merchant first.
	 *
	 * The order is fix, heads-up, waiting, pass, then info, and the checks of one status keep the order
	 * they came in. A result whose status is none of these goes last instead of dropping out, and
	 * anything that is not a result is left out.
	 *
	 * @param array $results The results of Reign_Checkup::evaluate().
	 * @return array The results as a list.
	 */
	public static function sorted( array $results ): array {
		$order  = array( Reign_Checkup::FIX, Reign_Checkup::HEADS_UP, Reign_Checkup::WAITING, Reign_Checkup::PASS, Reign_Checkup::INFO );
		$sorted = array();

		foreach ( $order as $status ) {
			foreach ( $results as $result ) {
				if ( is_array( $result ) && isset( $result['status'] ) && $status === $result['status'] ) {
					$sorted[] = $result;
				}
			}
		}

		foreach ( $results as $result ) {
			if ( is_array( $result ) && ! ( isset( $result['status'] ) && in_array( $result['status'], $order, true ) ) ) {
				$sorted[] = $result;
			}
		}

		return $sorted;
	}

	/**
	 * The one line under the ring.
	 *
	 * @param array $results The results of Reign_Checkup::evaluate().
	 * @param bool  $ready   Whether Connect may be offered.
	 * @return string Plain text.
	 */
	private static function summary( array $results, $ready ): string {
		if ( $ready ) {
			return __( 'Every blocking check passes. You can connect.', 'reign-com-checkout' );
		}

		$needing = 0;
		foreach ( $results as $result ) {
			if ( is_array( $result ) && ! empty( $result['blocking'] ) && isset( $result['status'] ) && Reign_Checkup::FIX === $result['status'] ) {
				++$needing;
			}
		}

		return sprintf(
			/* translators: %d: the number of checks that block Connect until they are fixed. */
			_n( '%d check needs a fix before you can connect.', '%d checks need a fix before you can connect.', $needing, 'reign-com-checkout' ),
			$needing
		);
	}
}
