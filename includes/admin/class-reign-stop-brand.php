<?php
/**
 * Stop 3, make it yours: the store beside a sketch of its Reign checkout, and the check that Reign
 * would take the store.
 *
 * Both sides carry the site's own logo, colors and name, read from the brand kit. The sketch is plain
 * markup and CSS. It has no card field and no frame, and nothing on the screen is loaded from another
 * host: a logo that is not on the site's own host is left out, and a color reaches a style attribute
 * only as the six hex digits Reign_Brand_Kit::hex() gives.
 *
 * The button creates a preview session through Reign_Preview::preflight(). A created session proves
 * Reign takes the store, so the Looks like you badge is earned and the merchant goes on to the next
 * stop. A refusal says what to fix and keeps the merchant here. A store with nothing to sell is told
 * to add a product, because no request was made and nothing was proven.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Reign_Stop_Brand {

	/** The admin-post.php action of the Check my store button, which is also the action of its nonce. */
	const ACTION_READY = 'reign_checkout_store_ready';

	/**
	 * Hook the handler.
	 *
	 * Only the logged-in hook is used, so a post without a login gets admin-post.php's own answer.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'admin_post_' . self::ACTION_READY, array( __CLASS__, 'handle_ready' ) );
	}

	/**
	 * Check the store with a preview session, then send the merchant on to the next stop or back here.
	 *
	 * The badge is awarded only after Reign has answered with a created session. The preflight lets a
	 * store with nothing to sell pass without a try, so that answer is read first: it proves nothing.
	 *
	 * @return void
	 */
	public static function handle_ready() {
		self::require_capability();
		check_admin_referer( self::ACTION_READY );

		$check = Reign_Preview::preflight();

		if ( $check['no_product'] ) {
			Reign_Admin_Page::flash( 'error', Reign_Preview::fix_for( 'no_product' ) );
			self::go( 3 );
		}

		if ( ! $check['ok'] ) {
			Reign_Admin_Page::flash( 'error', Reign_Preview::fix_for( $check['code'] ) );
			self::go( 3 );
		}

		Reign_Badges::award( 'looks_like_you' );
		Reign_Admin_Page::flash( 'success', __( 'Your store reads ready. Next, open your real checkout.', 'reign-com-checkout' ) );
		self::go( 4 );
	}

	/**
	 * The body of the stop.
	 *
	 * It reads the site and the store and makes no request.
	 *
	 * @return string HTML.
	 */
	public static function html(): string {
		if ( ! Reign_Secrets::is_connected() ) {
			return '<p>' . esc_html__( 'Connect to Reign first.', 'reign-com-checkout' )
				. ' <a href="' . esc_url( Reign_Admin_Page::url( 2 ) ) . '">' . esc_html__( 'Go to Connect', 'reign-com-checkout' ) . '</a></p>';
		}

		$kit    = Reign_Brand_Kit::read();
		$logo   = self::logo_html( $kit );
		$name   = '' !== $kit['storeName'] ? '<p class="reign-mock__name">' . esc_html( $kit['storeName'] ) . '</p>' : '';
		$colors = self::swatches( $kit );
		$style  = self::mock_style( $kit );

		$html = '<div class="reign-compare">'
			. '<div class="reign-compare__side">'
			. '<h3>' . esc_html__( 'Your store', 'reign-com-checkout' ) . '</h3>'
			. $logo
			. $name
			. ( '' !== $colors ? '<p>' . $colors . '</p>' : '' )
			. '</div>'
			. '<div class="reign-compare__side">'
			. '<h3>' . esc_html__( 'Your Reign checkout', 'reign-com-checkout' ) . '</h3>'
			. '<div class="reign-mock"' . ( '' !== $style ? ' style="' . esc_attr( $style ) . '"' : '' ) . '>'
			. $logo
			. $name
			. self::product_line()
			. '<span class="reign-mock__pay" aria-hidden="true">' . esc_html__( 'Pay', 'reign-com-checkout' ) . '</span>'
			. '</div>'
			. '<p class="description">' . esc_html__( 'This is a sketch. Test drive opens your real checkout.', 'reign-com-checkout' ) . '</p>'
			. '</div>'
			. '</div>';

		// An absent option reads as zero, which is what a connect that sent nothing leaves.
		$sent = (int) get_option( Reign_Connection::OPTION_BRAND_SENT, 0 );
		$note = 0 !== $sent
			? __( 'Your logo, colors and store name went to Reign when you connected.', 'reign-com-checkout' )
			: __( 'With a key, Reign did not receive your logo and colors. Press Reconnect on the Connect step to send them, or set them in Reign.', 'reign-com-checkout' );

		// The button form sits outside any paragraph, because the parser closes a paragraph at a form.
		$html .= '<p class="description">' . esc_html( $note ) . '</p>'
			. Reign_Admin_Ui::post_button( self::ACTION_READY, self::ACTION_READY, __( 'Check my store', 'reign-com-checkout' ) );

		if ( Reign_Badges::has( 'looks_like_you' ) ) {
			$html .= '<p>' . esc_html__( 'Your store reads ready.', 'reign-com-checkout' )
				. ' <a href="' . esc_url( Reign_Admin_Page::url( 4 ) ) . '">' . esc_html__( 'Continue to Test drive', 'reign-com-checkout' ) . '</a></p>';
		}

		return $html;
	}

	/**
	 * The store's logo as an image, when the logo sits on the site's own host.
	 *
	 * An admin screen that draws a logo from another host calls that host with the merchant's browser,
	 * so such a logo is left out and the store name stands for the brand.
	 *
	 * @param array $kit The brand kit, as Reign_Brand_Kit::read() gives it.
	 * @return string HTML, or an empty string when there is no logo to draw.
	 */
	public static function logo_html( array $kit ): string {
		if ( ! isset( $kit['logoUrl'] ) || ! is_string( $kit['logoUrl'] ) || '' === $kit['logoUrl'] || ! Reign_Brand_Kit::is_local_url( $kit['logoUrl'] ) ) {
			return '';
		}

		$alt = trim(
			sprintf(
				/* translators: %s: the store name. */
				__( '%s logo', 'reign-com-checkout' ),
				isset( $kit['storeName'] ) && is_string( $kit['storeName'] ) ? $kit['storeName'] : ''
			)
		);

		return '<img class="reign-mock__logo" src="' . esc_url( $kit['logoUrl'] ) . '" alt="' . esc_attr( $alt ) . '">';
	}

	/**
	 * One small square of color for each color of the kit, with its role and value as the label.
	 *
	 * @param array $kit The brand kit, as Reign_Brand_Kit::read() gives it.
	 * @return string HTML, or an empty string when the kit holds no color.
	 */
	public static function swatches( array $kit ): string {
		$roles = array(
			'primaryColor'    => __( 'Primary color', 'reign-com-checkout' ),
			'accentColor'     => __( 'Accent color', 'reign-com-checkout' ),
			'backgroundColor' => __( 'Background color', 'reign-com-checkout' ),
			'textColor'       => __( 'Text color', 'reign-com-checkout' ),
		);

		$squares = array();
		foreach ( $roles as $field => $label ) {
			$color = Reign_Brand_Kit::hex( isset( $kit[ $field ] ) ? $kit[ $field ] : '' );
			if ( '' === $color ) {
				continue;
			}

			$squares[] = '<span class="reign-swatch" style="background:' . esc_attr( $color ) . '" role="img" aria-label="' . esc_attr( $label . ' ' . $color ) . '"></span>';
		}

		return implode( ' ', $squares );
	}

	/**
	 * The custom properties that color the sketch.
	 *
	 * The sketch's rules read these and fall back to their own colors for any that is missing. The
	 * values go through Reign_Brand_Kit::hex() whatever the kit holds, because they end up in a style
	 * attribute and a theme can put any text in a setting.
	 *
	 * @param array $kit The brand kit, as Reign_Brand_Kit::read() gives it.
	 * @return string Declarations ready for a style attribute, or an empty string when no color reads as hex.
	 */
	public static function mock_style( array $kit ): string {
		$properties = array(
			'primaryColor'    => '--reign-mock-primary',
			'backgroundColor' => '--reign-mock-background',
			'textColor'       => '--reign-mock-text',
		);

		$style = '';
		foreach ( $properties as $field => $property ) {
			$color = Reign_Brand_Kit::hex( isset( $kit[ $field ] ) ? $kit[ $field ] : '' );
			if ( '' !== $color ) {
				$style .= $property . ':' . $color . ';';
			}
		}

		return $style;
	}

	/**
	 * The line of the sketch that shows a product and its price.
	 *
	 * It is the product a preview shows, so the sketch and the check are about the same thing. A store
	 * with nothing to sell gets no line.
	 *
	 * @return string HTML, or an empty string when there is no product.
	 */
	private static function product_line(): string {
		$product = Reign_Preview::product();
		if ( ! $product instanceof WC_Product ) {
			return '';
		}

		return '<p class="reign-mock__line"><span>' . esc_html( $product->get_name() ) . '</span>'
			. '<span>' . wp_kses_post( wc_price( $product->get_price() ) ) . '</span></p>';
	}

	/**
	 * End the request unless the current user may check the store.
	 *
	 * @return void
	 */
	private static function require_capability() {
		if ( ! current_user_can( Reign_Admin_Page::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to check this store.', 'reign-com-checkout' ), '', array( 'response' => 403 ) );
		}
	}

	/**
	 * Send the browser to a stop of the screen and end the request.
	 *
	 * @param int $stop The stop number.
	 * @return void
	 */
	private static function go( $stop ) {
		wp_safe_redirect( Reign_Admin_Page::url( $stop ) );
		exit;
	}
}
