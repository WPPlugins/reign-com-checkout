<?php
/**
 * Stop 4 of the Reign.com Checkout screen: the test drive.
 *
 * The button opens the hosted checkout in a new tab with one of the store's real products, in a
 * preview session that Reign shows and never charges. The pay step reads "Preview: payments are off"
 * and mounts no card frame, so this stop has no way to take a card.
 *
 * The badge lights only from the session's own word: Reign_Preview reads firstViewedAt on the
 * merchant's next look at this screen, so pressing the button and never looking at the tab earns
 * nothing. The hosted URL holds the cart's possession token, so it goes to the browser once and is
 * never stored, logged or flashed.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Reign_Stop_Preview {

	/** The admin-post.php action of the button, which is also the action of its nonce. */
	const ACTION_OPEN = 'reign_checkout_preview';

	/**
	 * Hook the button's handler and the check that runs on each look at the screen.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'admin_post_' . self::ACTION_OPEN, array( __CLASS__, 'handle_open' ) );
		add_action( Reign_Admin_Page::LOAD_ACTION, array( __CLASS__, 'check_view' ) );
	}

	/**
	 * Answer the button: create a preview of the chosen product and send the merchant to it.
	 *
	 * @return void
	 */
	public static function handle_open() {
		if ( ! current_user_can( Reign_Admin_Page::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to preview this checkout.', 'reign-com-checkout' ), '', array( 'response' => 403 ) );
		}

		check_admin_referer( self::ACTION_OPEN );

		$product_id = isset( $_POST['reign_checkout_product'] ) ? absint( $_POST['reign_checkout_product'] ) : 0;

		$preview = Reign_Preview::create( $product_id );

		if ( ! $preview['ok'] ) {
			Reign_Admin_Page::flash( 'error', Reign_Preview::fix_for( $preview['code'] ) );
			wp_safe_redirect( Reign_Admin_Page::url( 4 ) );
			exit;
		}

		Reign_Preview::remember( $preview['session_id'], $preview['expires_at'] );

		// The checkout host is another site, which wp_safe_redirect() accepts only through
		// allowed_redirect_hosts. The filter is added for this redirect alone and allows only the
		// store's checkout host, the one Reign_Preview::create() held the address to with
		// Reign_Takeover::checked_url().
		add_filter( 'allowed_redirect_hosts', array( __CLASS__, 'allow_checkout_host' ), 10, 2 );
		wp_safe_redirect( $preview['url'], 302, 'Reign.com Checkout' );
		exit;
	}

	/**
	 * Add the store's checkout host to the hosts wp_safe_redirect() accepts.
	 *
	 * WordPress compares the destination's host as written (wp_validate_redirect(), in_array() with
	 * strict matching), and checked_url() accepts a preview address whose host differs from the
	 * checkout host only in case, so that host is added as written too.
	 *
	 * @param mixed $hosts The hosts WordPress accepts.
	 * @param mixed $host  The host of the destination, as WordPress parsed it.
	 * @return array
	 */
	public static function allow_checkout_host( $hosts, $host = '' ): array {
		return Reign_Connect::allow_host( $hosts, (string) Reign_Settings::get( 'checkout_host' ), $host );
	}

	/**
	 * Ask whether the merchant has viewed the preview, as the screen starts loading, and say so when
	 * they have. Reign_Badges hears the action Reign_Preview fires and lights the badge.
	 *
	 * @return void
	 */
	public static function check_view() {
		if ( ! current_user_can( Reign_Admin_Page::CAPABILITY ) ) {
			return;
		}

		if ( Reign_Preview::check_first_view() ) {
			Reign_Admin_Page::flash( 'success', __( 'You opened your checkout. Your Test pilot badge is lit.', 'reign-com-checkout' ) );
		}
	}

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

		$candidates = Reign_Preview::candidates();

		// The notes below stay when the store runs out of products: a preview already open still waits
		// for its view, and a merchant who has seen the checkout still needs the way on.
		if ( array() === $candidates ) {
			$html = '<p>' . esc_html( Reign_Preview::fix_for( 'no_product' ) ) . '</p>';
		} else {
			$html = '<p>' . esc_html__( 'Open your real checkout with one of your products. The pay step reads "Preview: payments are off", and no card can be entered.', 'reign-com-checkout' ) . '</p>'
				. Reign_Admin_Ui::post_button(
					self::ACTION_OPEN,
					self::ACTION_OPEN,
					__( 'Open my checkout', 'reign-com-checkout' ),
					array(
						'new_tab'       => true,
						'controls_html' => self::product_select( $candidates ),
					)
				);
		}

		if ( null !== Reign_Preview::pending() ) {
			$html .= '<p class="description">' . esc_html__( 'Waiting for your checkout to open. This page updates when you come back.', 'reign-com-checkout' )
				. ' <a href="' . esc_url( Reign_Admin_Page::url( 4 ) ) . '">' . esc_html__( 'Refresh this page', 'reign-com-checkout' ) . '</a></p>';
		}

		if ( Reign_Badges::has( 'test_pilot' ) ) {
			$html .= '<p>' . esc_html__( 'You have seen your checkout.', 'reign-com-checkout' )
				. ' <a href="' . esc_url( Reign_Admin_Page::url( 5 ) ) . '">' . esc_html__( 'Continue to Go live', 'reign-com-checkout' ) . '</a></p>';
		}

		return $html;
	}

	/**
	 * The list of products a preview can show, with its label.
	 *
	 * @param array $candidates What Reign_Preview::candidates() answered.
	 * @return string HTML.
	 */
	private static function product_select( array $candidates ): string {
		$html = '<label for="reign-preview-product">' . esc_html__( 'Product', 'reign-com-checkout' ) . '</label> '
			. '<select id="reign-preview-product" name="reign_checkout_product">';

		foreach ( $candidates as $candidate ) {
			$html .= '<option value="' . esc_attr( (string) $candidate['id'] ) . '">' . esc_html( $candidate['name'] ) . '</option>';
		}

		return $html . '</select> ';
	}
}
