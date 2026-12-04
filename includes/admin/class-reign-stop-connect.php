<?php
/**
 * The panel of stop 2 of the Reign.com Checkout screen: connect the store to Reign.
 *
 * Before a connection the panel offers one Connect to Reign button once the check-up's blocking
 * checks pass, the choice of environment, and a form that connects with a key pasted from the
 * store's WooCommerce card in Reign. Once connected it shows the store, the environment, the last
 * four characters of the key and the checkout host, with Reconnect and Disconnect. A site whose
 * stored keys no longer open gets Disconnect in place of the choice of environment, and a one-click
 * connect that may have cost the site its key leaves a warning on either panel until one finishes.
 *
 * Each builder returns escaped HTML and echoes nothing. The screen prints the stop's title, so the
 * panel adds no heading. No secret is ever printed, and no input of the key form carries a value.
 *
 * No form sits inside a paragraph or a list, because an HTML parser closes the paragraph or the
 * list where a form starts.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Reign_Stop_Connect {

	/**
	 * The admin-post.php action of one-click connect, which is also the action of its nonce.
	 *
	 * The same string as Reign_Connect::ACTION. It is written out so the panel draws whether or not
	 * that class is loaded.
	 */
	const CONNECT_ACTION = 'reign_checkout_connect';

	/** The admin-post.php action of the settings handler, Reign_Settings::SAVE_ACTION, which is also the action of its nonce. */
	const SETTINGS_ACTION = 'reign_checkout_save_settings';

	/** The admin-post.php action that confirms a first connect's store, Reign_Connect::ACTION_CONFIRM. */
	const CONFIRM_ACTION = 'reign_checkout_connect_confirm';

	/** The admin-post.php action that drops a first connect's answer, Reign_Connect::ACTION_CANCEL. */
	const CANCEL_ACTION = 'reign_checkout_connect_cancel';

	/**
	 * The panel.
	 *
	 * @return string
	 */
	public static function html(): string {
		// A connect waiting for the admin to confirm its store comes first, also on a reconnect.
		$pending = class_exists( 'Reign_Connect' ) ? Reign_Connect::pending() : null;
		if ( null !== $pending ) {
			return self::confirm_html( $pending );
		}

		return Reign_Secrets::is_connected() ? self::connected_html() : self::start_html();
	}

	/**
	 * Why the portal would refuse this site's one-click connect link.
	 *
	 * The return address is asked for in https, as one-click connect sends it: the portal accepts
	 * only https, and admin_url() otherwise follows the scheme of the request.
	 *
	 * @return string Empty when the portal would accept the link.
	 */
	private static function url_problem(): string {
		return Reign_Checkup::connect_url_problem(
			home_url(),
			rest_url( 'reign/v1/' ),
			admin_url( 'admin.php?page=' . Reign_Admin_Page::SLUG, 'https' )
		);
	}

	/**
	 * The panel before the store is connected.
	 *
	 * @return string
	 */
	private static function start_html(): string {
		$html = '';

		if ( Reign_Secrets::needs_reconnect() ) {
			$html .= Reign_Admin_Page::notice_html( 'warning', __( 'Reconnect to Reign. Your stored keys can no longer be read, usually because REIGN_CHECKOUT_SECRET or the plugin\'s site key changed. Checkout stays on WooCommerce until you reconnect.', 'reign-com-checkout' ) );
		} else {
			// Keys that no longer open already ask for a reconnect, so the panel asks once.
			$html .= self::reconnect_notice();
		}

		// A site whose stored keys no longer open passed the check-up when it first connected, and the
		// cached check-up is gone by the time the merchant comes back, so it may reconnect without a
		// fresh one.
		$latest = Reign_Checkup::latest();
		$passed = Reign_Checkup::blocking_ok( $latest ) || Reign_Secrets::needs_reconnect();

		if ( ! Reign_Connection::pkce_available() ) {
			$html .= '<p>' . esc_html__( "Sandbox connects with a key. Create one on your store's WooCommerce card in the Reign sandbox.", 'reign-com-checkout' ) . '</p>';
		} elseif ( ! $passed ) {
			$html .= '<p>' . esc_html__( 'Finish the check-up first.', 'reign-com-checkout' )
				. ' <a href="' . esc_url( Reign_Admin_Page::url( 1 ) ) . '">' . esc_html__( 'Go to the check-up', 'reign-com-checkout' ) . '</a></p>';
		} elseif ( '' !== self::url_problem() ) {
			$html .= '<p>' . esc_html__( 'One-click connect needs https, no port number, and wp-admin under your site address. Use Connect with a key instead.', 'reign-com-checkout' ) . '</p>';
		} else {
			$html .= Reign_Admin_Ui::post_button(
				self::CONNECT_ACTION,
				self::CONNECT_ACTION,
				__( 'Connect to Reign', 'reign-com-checkout' ),
				array( 'new_tab' => true )
			);
			$html .= '<p class="description">' . esc_html__( 'A Reign tab opens. Approve there, then come back: this page updates by itself.', 'reign-com-checkout' )
				. ' <a href="' . esc_url( Reign_Admin_Page::url( 2 ) ) . '">' . esc_html__( 'Refresh this page', 'reign-com-checkout' ) . '</a></p>';
		}

		if ( Reign_Secrets::needs_reconnect() ) {
			$html .= Reign_Admin_Ui::post_button(
				Reign_Connect_Key::ACTION_DISCONNECT,
				Reign_Connect_Key::ACTION_DISCONNECT,
				__( 'Disconnect', 'reign-com-checkout' ),
				array( 'primary' => false )
			);
		} else {
			$html .= self::environment_form();
		}

		return $html . self::key_form( $latest ) . self::terms_html();
	}

	/**
	 * Links to Reign's terms and privacy policy, which the WooCommerce Marketplace asks a plugin to
	 * show in its settings for the service it connects to.
	 *
	 * @return string
	 */
	private static function terms_html(): string {
		// Each link opens a new tab and says so to screen readers, as WordPress writes the hint.
		$hint = '<span class="screen-reader-text"> '
			/* translators: Hidden accessibility text. */
			. esc_html__( '(opens in a new tab)', 'reign-com-checkout' )
			. '</span>';

		return '<p class="description">'
			. sprintf(
				/* translators: 1: a link that reads "Terms of Service", 2: a link that reads "Privacy Policy". */
				esc_html__( "Your Reign account follows Reign's %1\$s and %2\$s.", 'reign-com-checkout' ),
				'<a href="' . esc_url( Reign_Privacy::TERMS_URL ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Terms of Service', 'reign-com-checkout' ) . $hint . '</a>',
				'<a href="' . esc_url( Reign_Privacy::POLICY_URL ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Privacy Policy', 'reign-com-checkout' ) . $hint . '</a>'
			)
			. '</p>';
	}

	/**
	 * The panel that asks the admin to confirm the store Reign approved before anything is stored.
	 *
	 * @param array $pending name, code and livemode of the waiting connect.
	 * @return string
	 */
	private static function confirm_html( array $pending ): string {
		$name = '' !== $pending['name'] ? $pending['name'] : __( '(no name)', 'reign-com-checkout' );
		$mode = $pending['livemode'] ? __( 'live', 'reign-com-checkout' ) : __( 'sandbox', 'reign-com-checkout' );

		$html  = Reign_Admin_Page::notice_html( 'warning', __( 'Check the Reign store before you connect. Orders paid on Reign.com Checkout are paid to this store.', 'reign-com-checkout' ) );
		$html .= '<p class="reign-confirm-store">'
			. sprintf(
				/* translators: 1: the store's name in Reign, 2: its store code, 3: live or sandbox. */
				esc_html__( 'Reign approved this site for the store %1$s (store code %2$s, %3$s).', 'reign-com-checkout' ),
				'<strong><bdi>' . esc_html( $name ) . '</bdi></strong>',
				'<code>' . esc_html( $pending['code'] ) . '</code>',
				esc_html( $mode )
			)
			. '</p>';
		$html .= '<p>' . esc_html__( 'If this is not your store, or you did not just approve it yourself, press Cancel. Nothing is saved until you confirm.', 'reign-com-checkout' ) . '</p>';
		$html .= Reign_Admin_Ui::post_button(
			self::CONFIRM_ACTION,
			self::CONFIRM_ACTION,
			__( 'Connect to this store', 'reign-com-checkout' ),
			array( 'fields' => array( 'pending' => $pending['id'] ) )
		);
		$html .= Reign_Admin_Ui::post_button(
			self::CANCEL_ACTION,
			self::CANCEL_ACTION,
			__( 'Cancel', 'reign-com-checkout' ),
			array( 'primary' => false )
		);

		return $html;
	}

	/**
	 * The warning a one-click connect leaves when it may have cost the site its key.
	 *
	 * @return string Empty while no such connect has failed since the last one that finished.
	 */
	private static function reconnect_notice(): string {
		if ( ! Reign_Connection::reconnect_needed() ) {
			return '';
		}

		return Reign_Admin_Page::notice_html( 'warning', __( 'Reconnect to Reign. The last connect did not finish, and any key this site holds may no longer work. Checkout may stay on WooCommerce until you reconnect.', 'reign-com-checkout' ) );
	}

	/**
	 * The choice of environment, posted to the settings handler.
	 *
	 * The form is drawn only while no connection is stored, so the handler reading a missing switch
	 * as off is right, since the takeover cannot be on. A site whose stored keys no longer open gets
	 * Disconnect instead, because its switch may still be on.
	 *
	 * @return string
	 */
	private static function environment_form(): string {
		$current = Reign_Settings::get( 'environment' );
		$choices = array(
			'production' => __( 'Production', 'reign-com-checkout' ),
			'sandbox'    => __( 'Sandbox', 'reign-com-checkout' ),
		);

		$fieldset = '<fieldset><legend>' . esc_html__( 'Environment', 'reign-com-checkout' ) . '</legend>';
		foreach ( $choices as $value => $label ) {
			$id        = 'reign-env-' . $value;
			$fieldset .= '<p><input type="radio" id="' . esc_attr( $id ) . '" name="' . esc_attr( Reign_Settings::FIELD_ENVIRONMENT ) . '" value="' . esc_attr( $value ) . '"' . checked( $current, $value, false ) . '>'
				. ' <label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label></p>';
		}
		$fieldset .= '</fieldset>';

		return Reign_Admin_Ui::post_button(
			self::SETTINGS_ACTION,
			self::SETTINGS_ACTION,
			__( 'Save environment', 'reign-com-checkout' ),
			array(
				'primary'       => false,
				'controls_html' => $fieldset,
			)
		);
	}

	/**
	 * Connect with a key instead: the two addresses Reign asks for, then the form for the key.
	 *
	 * The form opens by itself when one-click connect is not on offer. On the connected panel it
	 * stays closed, since the connection is the news there.
	 *
	 * The two addresses sit outside the form and have no name, so they are never posted; the merchant
	 * can tab to one and copy it. The inputs inside the form never carry a value, so a secret is
	 * never printed back.
	 *
	 * @param array $latest   The latest check-up, or an empty list when none is kept.
	 * @param bool  $may_open Whether the form may open by itself.
	 * @return string
	 */
	private static function key_form( array $latest, $may_open = true ): string {
		// Secrets typed into a page served over plain http cross the network in the clear, so the form
		// is not drawn at all.
		if ( ! is_ssl() ) {
			return '<p>' . esc_html__( 'Turn on HTTPS for your site and set its WordPress address to https, then press Run check-up again.', 'reign-com-checkout' ) . '</p>';
		}

		if ( array() !== $latest && ! Reign_Checkup::key_fallback_ok( $latest ) ) {
			return '<p>' . esc_html__( 'Fix what the check-up lists first, then you can connect with a key.', 'reign-com-checkout' ) . '</p>';
		}

		$open = $may_open && ( ! Reign_Connection::pkce_available() || '' !== self::url_problem() );

		return '<details class="reign-key-form"' . ( $open ? ' open' : '' ) . '>'
			. '<summary>' . esc_html__( 'Connect with a key instead', 'reign-com-checkout' ) . '</summary>'
			. '<p>' . esc_html__( "On your store's WooCommerce card in Reign, press Create a connection key and enter these two addresses:", 'reign-com-checkout' ) . '</p>'
			. self::address_html( 'reign-key-site', __( 'Site address', 'reign-com-checkout' ), home_url() )
			. self::address_html( 'reign-key-rest', __( 'REST address', 'reign-com-checkout' ), rest_url( 'reign/v1/' ) )
			. '<p>' . esc_html__( 'Reign shows the key once, so paste its values here now.', 'reign-com-checkout' ) . '</p>'
			. '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" autocomplete="off">'
			. '<input type="hidden" name="action" value="' . esc_attr( Reign_Connect_Key::ACTION_KEY ) . '">'
			// Written by hand, since wp_nonce_field() always prints id="_wpnonce"
			// (wp-includes/functions.php:1908) and the panel holds several forms.
			. '<input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( Reign_Connect_Key::ACTION_KEY ) ) . '">'
			. self::input_html( 'reign-key-secret', 'reign_checkout_secret_key', __( 'Connection key', 'reign-com-checkout' ), 'password', true )
			. self::input_html( 'reign-key-callback', 'reign_checkout_callback_secret', __( 'Callback secret', 'reign-com-checkout' ), 'password', true )
			. self::input_html( 'reign-key-event', 'reign_checkout_event_secret', __( 'Order updates secret (if shown)', 'reign-com-checkout' ), 'password', false )
			. self::input_html( 'reign-key-host', 'reign_checkout_checkout_host', __( 'Checkout host', 'reign-com-checkout' ), 'text', true )
			. '<button type="submit" class="button">' . esc_html__( 'Connect with this key', 'reign-com-checkout' ) . '</button>'
			. '</form>'
			. '</details>';
	}

	/**
	 * One address for the merchant to copy into Reign, read-only and never posted.
	 *
	 * @param string $id    The input's id.
	 * @param string $label The label.
	 * @param string $value The address.
	 * @return string
	 */
	private static function address_html( $id, $label, $value ): string {
		return '<p><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label><br>'
			. '<input id="' . esc_attr( $id ) . '" type="text" class="regular-text" readonly value="' . esc_attr( $value ) . '"></p>';
	}

	/**
	 * One input of the key form. It never carries a value.
	 *
	 * @param string $id       The input's id.
	 * @param string $name     The field name the handler reads.
	 * @param string $label    The label.
	 * @param string $type     password or text.
	 * @param bool   $required Whether the browser asks for a value before it posts.
	 * @return string
	 */
	private static function input_html( $id, $name, $label, $type, $required ): string {
		return '<p><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label><br>'
			. '<input id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" type="' . esc_attr( $type ) . '" class="regular-text" autocomplete="off"' . ( $required ? ' required' : '' ) . '></p>';
	}

	/**
	 * The panel once the store is connected.
	 *
	 * @return string
	 */
	private static function connected_html(): string {
		// The connection keeps the store as Reign sent it, so the name is checked before it is used.
		$store = Reign_Settings::get( 'store' );
		$name  = is_array( $store ) && isset( $store['name'] ) && is_string( $store['name'] ) ? $store['name'] : '';
		$env   = 'sandbox' === Reign_Settings::get( 'environment' )
			? __( 'Sandbox', 'reign-com-checkout' )
			: __( 'Production', 'reign-com-checkout' );

		// The warning comes before the figures, since they describe a key that may no longer work.
		$html = self::reconnect_notice();

		// stats() takes each value as HTML and runs only wp_kses_post() on it, which keeps tags such as
		// b, so every value is escaped here as plain text.
		$html .= Reign_Admin_Ui::stats(
			array(
				array( __( 'Reign store', 'reign-com-checkout' ), esc_html( $name ) ),
				array( __( 'Environment', 'reign-com-checkout' ), esc_html( $env ) ),
				array( __( 'Key ending in', 'reign-com-checkout' ), esc_html( Reign_Secrets::last4( 'secret_key' ) ) ),
				array( __( 'Checkout host', 'reign-com-checkout' ), esc_html( (string) Reign_Settings::get( 'checkout_host' ) ) ),
			)
		);

		// A reconnect is how a site gets the event secret, so no secret ever crosses the portal.
		if ( null === Reign_Secrets::get( 'event_secret' ) ) {
			$html .= '<p>' . esc_html__( 'Order updates are off, so refunds wait for the next read. After Reign turns them on for your account, press Reconnect.', 'reign-com-checkout' ) . '</p>';
		}

		if ( Reign_Connection::pkce_available() && '' === self::url_problem() ) {
			$html .= Reign_Admin_Ui::post_button(
				self::CONNECT_ACTION,
				self::CONNECT_ACTION,
				__( 'Reconnect', 'reign-com-checkout' ),
				array(
					'primary' => false,
					'new_tab' => true,
				)
			);
		} else {
			$html .= self::key_form( array(), false );
		}

		$html .= Reign_Admin_Ui::post_button(
			Reign_Connect_Key::ACTION_DISCONNECT,
			Reign_Connect_Key::ACTION_DISCONNECT,
			__( 'Disconnect', 'reign-com-checkout' ),
			array( 'primary' => false )
		);

		return $html . '<p><a href="' . esc_url( Reign_Admin_Page::url( 3 ) ) . '">' . esc_html__( 'Continue to Make it yours', 'reign-com-checkout' ) . '</a></p>';
	}
}
