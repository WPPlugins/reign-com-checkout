<?php
/**
 * The Reign.com Checkout screen under the WooCommerce menu.
 *
 * This class owns the frame of the screen and nothing that goes inside it: the menu entry, the
 * links that lead to it, the heading, the notices and the panel of the current stop. The six
 * stops, the journey that says which one comes next, the badges and the page builders each live
 * in their own class. All of them are optional here, so the frame stays up while a part is missing.
 *
 * Text is translated only inside a callback that runs on or after init, never in a constant, because
 * the text domain loads on init.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Reign_Admin_Page {

	/** Slug of the screen, which is the page argument of its address. */
	const SLUG = 'reign-checkout';

	/** Capability that may use the screen; WooCommerce gives it to shop managers and administrators. */
	const CAPABILITY = 'manage_woocommerce';

	/** The top-level menu the screen sits under. */
	const PARENT = 'woocommerce';

	/** Action that fires as the screen starts loading, before it prints anything. */
	const LOAD_ACTION = 'reign_checkout_admin_load';

	/** Start of the transient name that holds one user's one-time message. The user id follows. */
	const FLASH_PREFIX = 'reign_checkout_flash_';

	/** How long a one-time message waits to be shown, in seconds. */
	const FLASH_SECONDS = 120;

	/** The class that draws the panel of each stop, by stop number. */
	const STOPS = array(
		1 => 'Reign_Stop_Checkup',
		2 => 'Reign_Stop_Connect',
		3 => 'Reign_Stop_Brand',
		4 => 'Reign_Stop_Preview',
		5 => 'Reign_Stop_Live',
		6 => 'Reign_Stop_Score',
	);

	/** The kinds of notice. Each is also the end of the WordPress class that colours it. */
	const NOTICE_TYPES = array( 'success', 'error', 'warning', 'info' );

	/** The handle of the stylesheet and of the script. */
	const HANDLE = 'reign-checkout-admin';

	/** admin-post action that remembers a dismissed setup notice. */
	const DISMISS_ACTION = 'reign_checkout_dismiss_notice';

	/** Script handle of the setup notice's dismiss request. */
	const NOTICE_HANDLE = 'reign-checkout-notice';

	/**
	 * The page hook of the screen, or '' while it is not in the menu.
	 *
	 * @var string
	 */
	private static $hook = '';

	/**
	 * Hook the screen into WordPress.
	 *
	 * @return void
	 */
	public static function init() {
		// WooCommerce builds its top-level menu early on admin_menu. Priority 70 comes late, so the
		// parent exists and the entry sits near the end of the WooCommerce submenu.
		add_action( 'admin_menu', array( __CLASS__, 'register' ), 70 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_action( 'admin_notices', array( __CLASS__, 'plugins_notice' ) );
		add_action( 'admin_post_' . self::DISMISS_ACTION, array( __CLASS__, 'dismiss_notice' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( REIGN_CHECKOUT_FILE ), array( __CLASS__, 'action_links' ) );
	}

	/**
	 * Add the screen to the WooCommerce menu.
	 *
	 * WordPress refuses the entry to someone without the capability, and then there is no page hook.
	 *
	 * @return void
	 */
	public static function register() {
		$hook = add_submenu_page(
			self::PARENT,
			__( 'Reign.com Checkout', 'reign-com-checkout' ),
			__( 'Reign.com Checkout', 'reign-com-checkout' ),
			self::CAPABILITY,
			self::SLUG,
			array( __CLASS__, 'render' )
		);

		if ( ! is_string( $hook ) ) {
			self::$hook = '';
			return;
		}

		self::$hook = $hook;
		add_action( 'load-' . $hook, array( __CLASS__, 'on_load' ) );
	}

	/**
	 * The page hook of the screen.
	 *
	 * @return string The hook, or '' while the screen is not in the menu.
	 */
	public static function hook(): string {
		return self::$hook;
	}

	/**
	 * Let other parts of the admin do their work before the screen prints.
	 *
	 * A part that redirects or sets a message does it here, because after the first byte of output a
	 * redirect no longer works.
	 *
	 * @return void
	 */
	public static function on_load() {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- The hook name is a class constant that starts with reign_checkout_.
		do_action( self::LOAD_ACTION );
	}

	/**
	 * The address of the screen, or of one of its stops.
	 *
	 * @param int   $stop A stop number from 1 to 6. Any other number gives the address of the screen itself.
	 * @param array $args More query arguments to add.
	 * @return string The address, not yet escaped for HTML.
	 */
	public static function url( $stop = 0, array $args = array() ): string {
		$query = array( 'page' => self::SLUG );
		$stop  = (int) $stop;

		if ( isset( self::STOPS[ $stop ] ) ) {
			$query['stop'] = $stop;
		}

		return add_query_arg( array_merge( $query, $args ), admin_url( 'admin.php' ) );
	}

	/**
	 * Keep a one-time message for the current user, to show on the next load of the screen.
	 *
	 * The message waits in a transient under the user's id, so another merchant never sees it. The
	 * transient expires, so a message nobody came back for does not turn up days later.
	 *
	 * @param string $type success, error, warning or info.
	 * @param string $text The message, as plain text.
	 * @return void
	 */
	public static function flash( $type, $text ) {
		set_transient(
			self::FLASH_PREFIX . get_current_user_id(),
			array(
				'type' => (string) $type,
				'text' => (string) $text,
			),
			self::FLASH_SECONDS
		);
	}

	/**
	 * The current user's one-time message, left in place.
	 *
	 * @return array|null array( 'type' => ..., 'text' => ... ), or null when there is none.
	 */
	public static function flash_peek(): ?array {
		$flash = get_transient( self::FLASH_PREFIX . get_current_user_id() );

		if ( ! is_array( $flash ) || ! isset( $flash['type'], $flash['text'] ) ) {
			return null;
		}

		return $flash;
	}

	/**
	 * The current user's one-time message, used up: the next call finds none.
	 *
	 * @return array|null As flash_peek() returns it.
	 */
	public static function flash_take(): ?array {
		$flash = self::flash_peek();

		delete_transient( self::FLASH_PREFIX . get_current_user_id() );

		return $flash;
	}

	/**
	 * The title of each stop.
	 *
	 * @return array Title by stop number.
	 */
	public static function stop_titles(): array {
		return array(
			1 => __( 'Check-up', 'reign-com-checkout' ),
			2 => __( 'Connect', 'reign-com-checkout' ),
			3 => __( 'Make it yours', 'reign-com-checkout' ),
			4 => __( 'Test drive', 'reign-com-checkout' ),
			5 => __( 'Go live', 'reign-com-checkout' ),
			6 => __( 'Scoreboard', 'reign-com-checkout' ),
		);
	}

	/**
	 * The stop to show: the one in the address, else the one the journey says is next, else the first.
	 *
	 * @return int A stop number from 1 to 6.
	 */
	public static function current_stop(): int {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only: picks the setup step to display; nothing is saved.
		if ( isset( $_GET['stop'] ) && is_scalar( $_GET['stop'] ) ) {
			$stop = absint( wp_unslash( $_GET['stop'] ) );
			// phpcs:enable WordPress.Security.NonceVerification.Recommended

			if ( isset( self::STOPS[ $stop ] ) ) {
				return $stop;
			}
		}

		$stop = (int) self::optional_call( 'Reign_Journey', 'current' );

		return isset( self::STOPS[ $stop ] ) ? $stop : 1;
	}

	/**
	 * A notice in the markup WordPress styles, with the text escaped.
	 *
	 * An error is announced at once. The other kinds are announced when the reader is next free.
	 *
	 * @param string $type  success, error, warning or info. Anything else reads as info.
	 * @param string $text  The message, as plain text.
	 * @param string $class One more class for the notice, or ''.
	 * @return string
	 */
	public static function notice_html( $type, $text, $class = '' ): string {
		$type    = in_array( $type, self::NOTICE_TYPES, true ) ? $type : 'info';
		$role    = 'error' === $type ? 'alert' : 'status';
		$classes = 'notice notice-' . $type . ' inline' . ( '' !== $class ? ' ' . $class : '' );

		return '<div class="' . esc_attr( $classes ) . '" role="' . esc_attr( $role ) . '"><p>' . esc_html( (string) $text ) . '</p></div>';
	}

	/**
	 * Load the stylesheet and the script where they are used.
	 *
	 * The screen gets both. The dashboard gets the stylesheet for its widget. Nothing loads on any
	 * other admin page, and nothing loads from outside the plugin.
	 *
	 * @param string $hook_suffix The admin page being loaded.
	 * @return void
	 */
	public static function enqueue( $hook_suffix ) {
		$on_screen    = '' !== self::$hook && self::$hook === $hook_suffix;
		$on_dashboard = 'index.php' === $hook_suffix && current_user_can( self::CAPABILITY );

		if ( ! $on_screen && ! $on_dashboard ) {
			return;
		}

		wp_enqueue_style( self::HANDLE, plugins_url( 'assets/css/reign-admin.css', REIGN_CHECKOUT_FILE ), array(), REIGN_CHECKOUT_VERSION );

		if ( $on_screen ) {
			wp_enqueue_script( self::HANDLE, plugins_url( 'assets/js/reign-admin.js', REIGN_CHECKOUT_FILE ), array(), REIGN_CHECKOUT_VERSION, true );
		}
	}

	/**
	 * Add a Set up link to the plugin's row on the plugins screen.
	 *
	 * @param array $links The links WordPress has for the row.
	 * @return array The links, with ours first for someone who may use the screen.
	 */
	public static function action_links( $links ) {
		if ( ! is_array( $links ) || ! current_user_can( self::CAPABILITY ) ) {
			return $links;
		}

		array_unshift( $links, '<a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Set up', 'reign-com-checkout' ) . '</a>' );

		return $links;
	}

	/**
	 * Point a merchant who has not connected yet to the check-up, on the plugins screen only.
	 *
	 * @return void
	 */
	public static function plugins_notice() {
		if ( ! function_exists( 'get_current_screen' ) || ! current_user_can( self::CAPABILITY ) ) {
			return;
		}

		$screen = get_current_screen();
		if ( ! $screen || 'plugins' !== $screen->id || Reign_Secrets::is_connected()
			|| get_user_meta( get_current_user_id(), Reign_Keys::USER_META_NOTICE_DISMISSED, true ) ) {
			return;
		}

		$link = '<a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Run the check-up', 'reign-com-checkout' ) . '</a>';
		/* translators: %s: a link that reads "Run the check-up". */
		$text = sprintf( esc_html__( 'Reign.com Checkout is installed. %s to start.', 'reign-com-checkout' ), $link );

		printf( '<div id="reign-checkout-setup-notice" class="notice notice-info is-dismissible"><p>%s</p></div>', wp_kses_post( $text ) );

		// WordPress adds the close button (wp-admin/js/common.js); this script remembers the click for
		// the user. It loads in the footer, which WordPress prints after the notices.
		wp_register_script( self::NOTICE_HANDLE, false, array( 'common' ), REIGN_CHECKOUT_VERSION, true );
		wp_enqueue_script( self::NOTICE_HANDLE );
		wp_add_inline_script(
			self::NOTICE_HANDLE,
			sprintf(
				'document.addEventListener("click",function(e){if(!e.target.closest||!e.target.closest("#reign-checkout-setup-notice .notice-dismiss")){return;}var b=new FormData();b.append("action",%1$s);b.append("_wpnonce",%2$s);fetch(%3$s,{method:"POST",credentials:"same-origin",redirect:"manual",body:b});});',
				wp_json_encode( self::DISMISS_ACTION ),
				wp_json_encode( wp_create_nonce( self::DISMISS_ACTION ) ),
				wp_json_encode( admin_url( 'admin-post.php' ) )
			)
		);
	}

	/**
	 * Remember that the user closed the setup notice, then go back to the plugins screen.
	 *
	 * @return void
	 */
	public static function dismiss_notice() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( '', '', array( 'response' => 403 ) );
		}

		// A nonce that does not verify ends the request here with a 403, through wp_nonce_ays().
		check_admin_referer( self::DISMISS_ACTION );

		update_user_meta( get_current_user_id(), Reign_Keys::USER_META_NOTICE_DISMISSED, '1' );

		wp_safe_redirect( admin_url( 'plugins.php' ) );
		exit;
	}

	/**
	 * Print the screen.
	 *
	 * @return void
	 */
	public static function render() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die(
				esc_html__( 'You are not allowed to use Reign.com Checkout here.', 'reign-com-checkout' ),
				'',
				array( 'response' => 403 )
			);
		}

		$stop   = self::current_stop();
		$titles = self::stop_titles();

		$html  = '<div class="wrap reign-admin">';
		$html .= '<h1>' . esc_html__( 'Reign.com Checkout', 'reign-com-checkout' ) . '</h1>';
		$html .= self::save_notice_html();

		$flash = self::flash_take();
		if ( null !== $flash ) {
			$html .= self::notice_html( $flash['type'], $flash['text'] );
		}

		// The WooCommerce payments onboarding guidelines ask for an inline warning in the plugin's
		// settings until the provider is ready to take payments.
		if ( ! Reign_Settings::is_live() ) {
			$html .= self::notice_html( 'warning', __( "Reign.com Checkout isn't taking payments yet. Shoppers check out on your WooCommerce checkout until you go live.", 'reign-com-checkout' ), 'reign-not-live' );
		}

		$html .= self::celebration_html();
		$html .= self::nav_html( $stop );
		$html .= '<section class="reign-panel" aria-labelledby="reign-panel-title">';
		$html .= '<h2 id="reign-panel-title">' . esc_html( $titles[ $stop ] ) . '</h2>';
		$html .= self::stop_html( $stop );
		$html .= '</section></div>';

		// Each part is escaped where it is built, and the stop classes return escaped HTML.
		echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	/**
	 * The notice for the code the settings handler put in the address after a save.
	 *
	 * @return string Empty when there is no code or the code is not one the handler uses.
	 */
	private static function save_notice_html(): string {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only: picks the notice to display; nothing is saved.
		if ( ! isset( $_GET[ Reign_Settings::QUERY_NOTICE ] ) || ! is_scalar( $_GET[ Reign_Settings::QUERY_NOTICE ] ) ) {
			return '';
		}

		$code    = sanitize_key( wp_unslash( $_GET[ Reign_Settings::QUERY_NOTICE ] ) );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$notices = array(
			'saved'            => array( 'success', __( 'Saved.', 'reign-com-checkout' ) ),
			'not_connected'    => array( 'error', __( 'Connect to Reign first, then turn Reign.com Checkout on.', 'reign-com-checkout' ) ),
			'legacy_active'    => array( 'error', __( 'The old Shopify bridge plugin is active. Deactivate it, then turn Reign.com Checkout on.', 'reign-com-checkout' ) ),
			'disconnect_first' => array( 'error', __( 'Disconnect from Reign before you change the environment.', 'reign-com-checkout' ) ),
			'invalid'          => array( 'error', __( 'That choice is not valid. Pick one of the options and save again.', 'reign-com-checkout' ) ),
		);

		if ( ! isset( $notices[ $code ] ) ) {
			return '';
		}

		return self::notice_html( $notices[ $code ][0], $notices[ $code ][1] );
	}

	/**
	 * The notice that tells the merchant a badge has just been earned.
	 *
	 * The badges are only taken once the notice can be drawn, so one is never used up unseen.
	 *
	 * @return string Empty when no badge is new.
	 */
	private static function celebration_html(): string {
		if ( ! class_exists( 'Reign_Admin_Ui' ) || ! is_callable( array( 'Reign_Admin_Ui', 'celebrate' ) ) || ! is_callable( array( 'Reign_Badges', 'label' ) ) ) {
			return '';
		}

		$ids = self::optional_call( 'Reign_Badges', 'take_unseen' );
		if ( ! is_array( $ids ) || array() === $ids ) {
			return '';
		}

		return (string) Reign_Admin_Ui::celebrate( array_map( array( 'Reign_Badges', 'label' ), $ids ) );
	}

	/**
	 * The track of stops above the panel.
	 *
	 * @param int $stop The stop being shown.
	 * @return string Empty while the track or the journey that feeds it is missing.
	 */
	private static function nav_html( $stop ): string {
		if ( ! class_exists( 'Reign_Admin_Ui' ) || ! is_callable( array( 'Reign_Admin_Ui', 'stops_nav' ) ) ) {
			return '';
		}

		$stops = self::optional_call( 'Reign_Journey', 'stops' );
		if ( ! is_array( $stops ) ) {
			return '';
		}

		return (string) Reign_Admin_Ui::stops_nav( $stops, $stop );
	}

	/**
	 * The panel of a stop.
	 *
	 * @param int $stop The stop being shown, from 1 to 6.
	 * @return string The stop's own HTML, already escaped, or a short line while the stop is missing.
	 */
	private static function stop_html( $stop ): string {
		$html = self::optional_call( self::STOPS[ $stop ], 'html' );

		if ( ! is_string( $html ) ) {
			return '<p>' . esc_html__( 'This step is not ready yet.', 'reign-com-checkout' ) . '</p>';
		}

		return $html;
	}

	/**
	 * Call a static method of a class that another part of the plugin may not have yet.
	 *
	 * @param string $class  The class name.
	 * @param string $method The static method.
	 * @return mixed What the method answered, or null when the class or the method is missing.
	 */
	private static function optional_call( $class, $method ) {
		if ( ! class_exists( $class ) || ! is_callable( array( $class, $method ) ) ) {
			return null;
		}

		return call_user_func( array( $class, $method ) );
	}
}
