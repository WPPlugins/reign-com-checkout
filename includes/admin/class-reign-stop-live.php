<?php
/**
 * Stop 5, Go live: one switch that turns the takeover on, for everyone or for a share of shoppers.
 *
 * The switch reads the store's readiness before it turns anything on. A preview session asks Reign
 * what a shopper's checkout would ask and can never be charged, so a store Reign cannot charge is
 * refused here with its fix, and the merchant does not have to find out from shoppers who silently
 * fell back to the WooCommerce checkout.
 *
 * Reign_Settings::handle_save() stays the one writer of the enabled setting and keeps its own
 * refusals, so this class only decides whether to hand a press on to it.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Reign_Stop_Live {

	/** The admin-post.php action of the form that goes live or moves the share. */
	const ACTION = 'reign_checkout_go_live';

	/**
	 * The action of the settings handler and of its nonce. Every form here carries this nonce and no
	 * other, because the settings handler checks it again when it saves.
	 */
	const SETTINGS_ACTION = 'reign_checkout_save_settings';

	/** Form field of the audience. */
	const FIELD_AUDIENCE = 'reign_checkout_audience';

	/** The audiences a merchant can pick, each with its share of shoppers in percent. */
	const AUDIENCES = array(
		'everyone' => 100,
		'half'     => 50,
		'ten'      => 10,
	);

	/**
	 * Hook the form handler.
	 *
	 * Only the logged-in hook is used, so a post without a login gets admin-post.php's own 400.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'handle' ) );
	}

	/**
	 * What stops the shop's prices from reaching Reign as they are.
	 *
	 * A connection that named no currency gives nothing to compare with, so it passes here and the
	 * preview answers for it.
	 *
	 * @return string The fix for the merchant, or an empty string when nothing is wrong.
	 */
	public static function currency_problem(): string {
		$store    = Reign_Settings::get( 'store' );
		$currency = is_array( $store ) && isset( $store['currency'] ) ? (string) $store['currency'] : '';

		if ( '' === $currency ) {
			return '';
		}

		if ( get_woocommerce_currency() === $currency && 2 === wc_get_price_decimals() ) {
			return '';
		}

		return sprintf(
			/* translators: 1: the currency the shop sells in, 2: the currency Reign takes for this store. */
			__( 'Your shop sells in %1$s. Reign.com Checkout takes %2$s with 2 decimals. Change the currency in WooCommerce settings, then press Go live again.', 'reign-com-checkout' ),
			get_woocommerce_currency(),
			$currency
		);
	}

	/**
	 * Go live or move the share, then hand the press on to the settings handler.
	 *
	 * Runs from admin-post.php for a logged-in user. A refusal here changes nothing and brings the
	 * merchant back to the stop with the fix.
	 *
	 * @return void
	 */
	public static function handle() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die(
				esc_html__( 'You are not allowed to change Reign.com Checkout settings.', 'reign-com-checkout' ),
				'',
				array( 'response' => 403 )
			);
		}

		// A nonce that does not verify ends the request here with a 403, through wp_nonce_ays()
		// (wp-includes/pluggable.php:1395).
		check_admin_referer( self::SETTINGS_ACTION );

		// A field posted as an array sanitizes to an empty key (sanitize_key(),
		// wp-includes/formatting.php:2191), and an empty key is no audience.
		$key = isset( $_POST[ self::FIELD_AUDIENCE ] ) ? sanitize_key( wp_unslash( $_POST[ self::FIELD_AUDIENCE ] ) ) : '';
		if ( ! isset( self::AUDIENCES[ $key ] ) ) {
			Reign_Admin_Page::flash( 'error', __( 'Pick who sees Reign checkout, then press Go live.', 'reign-com-checkout' ) );
			self::go( 5 );
		}

		// The settings handler accepts only a connected store with no legacy plugin active. Anywhere
		// else its refusal is the answer, so nothing goes out to Reign and the share stays where it is.
		if ( Reign_Secrets::is_connected() && ! Reign_Settings::legacy_plugin_active() ) {
			$problem = self::currency_problem();
			if ( '' !== $problem ) {
				Reign_Admin_Page::flash( 'error', $problem );
				self::go( 5 );
			}

			// A store with no product yet passes: it has nothing to sell and nothing to break.
			$check = Reign_Preview::preflight();
			if ( ! $check['ok'] ) {
				Reign_Admin_Page::flash( 'error', Reign_Preview::fix_for( $check['code'] ) );
				self::go( 5 );
			}

			// The share is stored ahead of the switch, so the takeover never reaches more shoppers
			// than the merchant chose.
			Reign_Proof::set_share( self::AUDIENCES[ $key ] );
		}

		$_POST[ Reign_Settings::FIELD_ENABLED ]    = 'yes';
		$_REQUEST[ Reign_Settings::FIELD_ENABLED ] = 'yes';

		Reign_Settings::handle_save();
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

		$live = 'yes' === Reign_Settings::get( 'enabled' );
		$html = $live ? self::live_html( Reign_Proof::share() ) : self::not_live_html();

		return $html . self::progress_html( $live );
	}

	/**
	 * Send the merchant to a stop and end the request.
	 *
	 * @param int $stop The stop number.
	 * @return void
	 */
	private static function go( $stop ) {
		wp_safe_redirect( Reign_Admin_Page::url( $stop ) );
		exit;
	}

	/**
	 * The stop while the switch is off.
	 *
	 * @return string HTML.
	 */
	private static function not_live_html(): string {
		return '<p>' . esc_html__( 'Choose who sees Reign checkout. Anyone else stays on your WooCommerce checkout, and every failure falls back to it.', 'reign-com-checkout' ) . '</p>'
			. Reign_Admin_Ui::post_button(
				self::ACTION,
				self::SETTINGS_ACTION,
				__( 'Go live', 'reign-com-checkout' ),
				array( 'controls_html' => self::audience_control( array( 'everyone', 'ten' ), 'everyone' ) )
			);
	}

	/**
	 * The stop while the switch is on.
	 *
	 * @param int $share The share of shoppers on Reign, in percent.
	 * @return string HTML.
	 */
	private static function live_html( $share ): string {
		$sentence = 100 === $share
			? __( 'Reign checkout is live for everyone.', 'reign-com-checkout' )
			: sprintf(
				/* translators: %d: the share of shoppers who see Reign checkout, in percent. */
				__( 'Proof mode is on: %d%% of shoppers see Reign checkout.', 'reign-com-checkout' ),
				$share
			);

		$html = '<p>' . esc_html( $sentence ) . '</p>';

		if ( Reign_Proof::is_active() ) {
			$html .= Reign_Admin_Ui::post_button(
				self::ACTION,
				self::SETTINGS_ACTION,
				__( 'Update', 'reign-com-checkout' ),
				array( 'controls_html' => self::audience_control( array( 'ten', 'half', 'everyone' ), (string) array_search( $share, self::AUDIENCES, true ) ) )
			)
				. '<p class="description">' . esc_html__( 'A shopper already assigned stays on their side for up to 30 days.', 'reign-com-checkout' ) . '</p>';
		}

		// Pausing skips the readiness read and goes straight to the settings handler, because turning
		// the takeover off must work whatever Reign answers.
		$html .= Reign_Admin_Ui::post_button(
			self::SETTINGS_ACTION,
			self::SETTINGS_ACTION,
			__( 'Pause Reign checkout', 'reign-com-checkout' ),
			array(
				'primary' => false,
				'fields'  => array( Reign_Settings::FIELD_ENABLED => 'no' ),
			)
		);

		if ( ! Reign_Settings::is_live() ) {
			$html .= Reign_Admin_Page::notice_html( 'warning', __( 'Reign checkout is switched on but not running. Run the check-up to see why.', 'reign-com-checkout' ) );
		}

		return $html;
	}

	/**
	 * The finish line once the first live session exists, or the wait for it while the switch is on.
	 *
	 * The finish line needs the activation clock as well as the badge, so without the clock only the
	 * link is printed.
	 *
	 * @param bool $live Whether the switch is on.
	 * @return string HTML, or an empty string while the switch is off and no session exists.
	 */
	private static function progress_html( $live ): string {
		if ( Reign_Badges::has( 'live' ) ) {
			$finish = Reign_Badges::finish_line();
			$html   = '' !== $finish ? '<p class="reign-finish">' . esc_html( $finish ) . '</p>' : '';

			return $html . '<p><a href="' . esc_url( Reign_Admin_Page::url( 6 ) ) . '">' . esc_html__( 'See your scoreboard', 'reign-com-checkout' ) . '</a></p>';
		}

		if ( $live ) {
			return '<p>' . esc_html__( 'Waiting for your first shopper. This stop lights up when your first live checkout starts.', 'reign-com-checkout' ) . '</p>';
		}

		return '';
	}

	/**
	 * The radios that pick who sees Reign checkout.
	 *
	 * @param array  $keys    The keys of AUDIENCES to offer, in the order they are drawn.
	 * @param string $checked The key that starts checked.
	 * @return string HTML.
	 */
	private static function audience_control( array $keys, $checked ): string {
		$labels = array(
			'everyone' => __( 'Everyone', 'reign-com-checkout' ),
			/* translators: A choice of who sees the checkout. The percent sign is a plain character. */
			'half'     => __( '50% of shoppers', 'reign-com-checkout' ),
			/* translators: A choice of who sees the checkout. The percent sign is a plain character. */
			'ten'      => __( 'Start with 10%', 'reign-com-checkout' ),
		);

		$html = '<fieldset><legend>' . esc_html__( 'Who sees Reign checkout?', 'reign-com-checkout' ) . '</legend>';

		foreach ( $keys as $key ) {
			$id    = 'reign-audience-' . $key;
			$html .= '<p><input type="radio" id="' . esc_attr( $id ) . '" name="' . esc_attr( self::FIELD_AUDIENCE ) . '" value="' . esc_attr( $key ) . '"' . checked( $checked, $key, false ) . '>'
				. ' <label for="' . esc_attr( $id ) . '">' . esc_html( $labels[ $key ] ) . '</label></p>';
		}

		return $html . '</fieldset>';
	}
}
