<?php
/**
 * The scoreboard as a box on the WordPress dashboard.
 *
 * A merchant sees today's Reign orders and revenue the moment they log in, without opening the
 * Reign screen. The box shows only once the store is connected. Nothing in
 * it loads from outside the site: it is the same panel and table the Scoreboard stop draws, with
 * links that stay inside wp-admin.
 *
 * Starting the box translates nothing: the text domain loads on init, after this runs.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Reign_Dashboard_Widget {

	/** Id of the dashboard box. */
	const WIDGET_ID = 'reign_checkout_scoreboard';

	/**
	 * Hook the box into the dashboard.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'wp_dashboard_setup', array( __CLASS__, 'register' ) );
	}

	/**
	 * Add the box for someone who may use the Reign screen, once the store is connected. Before that
	 * the box would only ask the merchant to finish setup, and wordpress.org guideline 11 keeps such
	 * prompts on the plugin's own screen.
	 *
	 * @return void
	 */
	public static function register() {
		if ( ! current_user_can( Reign_Admin_Page::CAPABILITY ) || ! Reign_Secrets::is_connected() ) {
			return;
		}

		wp_add_dashboard_widget(
			self::WIDGET_ID,
			__( 'Reign.com Checkout', 'reign-com-checkout' ),
			array( __CLASS__, 'render' )
		);
	}

	/**
	 * Print the box. WordPress calls this with the screen object and the box, and neither is read.
	 *
	 * @return void
	 */
	public static function render() {
		// html() escapes every piece it builds, and the scoreboard pieces escape their own.
		echo self::html(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	/**
	 * What the box holds.
	 *
	 * @return string HTML.
	 */
	public static function html(): string {
		if ( ! Reign_Secrets::is_connected() ) {
			return '<p>' . esc_html__( 'Finish setting up Reign.com Checkout to see your scoreboard here.', 'reign-com-checkout' )
				. ' <a href="' . esc_url( Reign_Admin_Page::url() ) . '">' . esc_html__( 'Open setup', 'reign-com-checkout' ) . '</a></p>';
		}

		// The wrapper carries the colors and spacing the stylesheet defines for the Reign screens.
		return '<div class="reign-admin">'
			. Reign_Scoreboard::panel_html()
			. Reign_Scoreboard::arms_html()
			. '<p><a href="' . esc_url( Reign_Admin_Page::url( 6 ) ) . '">' . esc_html__( 'Open the full scoreboard', 'reign-com-checkout' ) . '</a></p>'
			. '</div>';
	}
}
