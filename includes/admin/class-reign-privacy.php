<?php
/**
 * The text this plugin suggests for the site's privacy policy.
 *
 * WordPress shows it in the policy guide under Settings, Privacy, for the site owner to copy into
 * their policy. It names what the store sends Reign at checkout and the proof mode cookie. It
 * changes nothing on its own.
 *
 * The text is translated on admin_init, after the text domain loaded on init.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Reign_Privacy {

	/** The name the policy guide shows the text under. */
	const PLUGIN_NAME = 'Reign.com Checkout';

	/** The company that runs Reign. It stays out of the translated text, as names are not translated. */
	const COMPANY = 'Phoenix Ecommerce Technologies, Inc.';

	/** Address of Reign's privacy policy. */
	const POLICY_URL = 'https://reign.com/legal/privacy-policy';

	/** Reign's terms of service. */
	const TERMS_URL = 'https://reign.com/legal/terms';

	/**
	 * Suggest the text on admin_init, the earliest action wp_add_privacy_policy_content() accepts.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'admin_init', array( __CLASS__, 'suggest_policy_text' ) );
	}

	/**
	 * Hand the text to WordPress's policy guide.
	 *
	 * @return void
	 */
	public static function suggest_policy_text() {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}

		wp_add_privacy_policy_content( self::PLUGIN_NAME, wp_kses_post( wpautop( self::text() ) ) );
	}

	/**
	 * The suggested text, as plain paragraphs.
	 *
	 * The cookie's name and lifetime come from Reign_Proof, so the text says what the code does.
	 *
	 * @return string
	 */
	public static function text(): string {
		$sent = sprintf(
			/* translators: 1: the company that runs Reign, 2: the address of Reign's privacy policy. */
			__( 'When a shopper checks out with Reign.com Checkout, this store sends Reign, a service of %1$s, the cart (products, quantities, prices, discounts, shipping, tax and totals), the order ID and the details the shopper has entered: email, name, phone and address. Reign uses them to run the hosted checkout and take the payment. Card details are entered on Reign\'s checkout and never reach this site. Reign\'s privacy policy: %2$s', 'reign-com-checkout' ),
			self::COMPANY,
			self::POLICY_URL
		);

		$cookie = sprintf(
			/* translators: 1: the cookie's name, 2: how many days the cookie lasts. */
			__( 'If the store is running a checkout test (proof mode), it sets a cookie named %1$s for %2$d days, so a returning shopper sees the same checkout.', 'reign-com-checkout' ),
			Reign_Proof::COOKIE,
			Reign_Proof::COOKIE_DAYS
		);

		return $sent . "\n\n" . $cookie;
	}
}
