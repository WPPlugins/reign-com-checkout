<?php
/**
 * The bound connect: the merchant presses Connect in WordPress, approves the store in Reign, and the
 * plugin trades the one-time code for the keys in a call from this server to Reign's.
 *
 * Pressing Connect makes a random state and a PKCE verifier (RFC 7636) and keeps them for ten
 * minutes under the state, bound to the admin who pressed. Only the S256 challenge goes to the
 * portal with the merchant, and Reign reads it back from the connect-proof route to learn that the
 * request came from this site. The portal sends the merchant back with a one-time code and the
 * state. The return is taken only from the admin who started the flow, only once, and only in the
 * shapes Reign hands out. Then the code goes to Reign with its verifier, so the code alone, seen in
 * an address bar or a Referer, opens nothing.
 *
 * The keys travel only in that server-to-server answer, which names the site they are for, and
 * Reign_Connection::finish() proves them before anything is stored. On a first connect the answer is
 * held, sealed and bound to the admin, and stored only once the admin confirms the store Reign named,
 * so a portal link that someone else approved into their own store gives itself away. No message, address or log line
 * here carries a code, a verifier, a state, a key, a secret or a host: the log holds statuses and
 * error codes only.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Reign_Connect {

	/** The admin-post action of the Connect button, and the action its nonce is made for. */
	const ACTION = 'reign_checkout_connect';

	/** How long a started flow waits for the merchant to come back from Reign, in seconds. */
	const STATE_SECONDS = 600;

	/** The admin-post action that stores a first connect's answer once the admin confirms its store. */
	const ACTION_CONFIRM = 'reign_checkout_connect_confirm';

	/** The admin-post action that drops a first connect's answer the admin did not confirm. */
	const ACTION_CANCEL = 'reign_checkout_connect_cancel';

	/** How long a first connect's answer waits for the admin to confirm its store, in seconds. */
	const PENDING_SECONDS = 600;

	/** Seconds the exchange may take. Reign spends the code when it reads it, so the call waits longer than a read. */
	const EXCHANGE_TIMEOUT = 15;

	/** A version in the form Reign takes. One it would refuse is left out, since a refused field costs the code. */
	const VERSION_PATTERN = '/\A[0-9A-Za-z.+-]{1,32}\z/';

	/**
	 * Hook the start and the return into WordPress.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'handle_start' ) );
		add_action( Reign_Admin_Page::LOAD_ACTION, array( __CLASS__, 'maybe_handle_return' ) );
		add_action( 'admin_post_' . self::ACTION_CONFIRM, array( __CLASS__, 'handle_confirm' ) );
		add_action( 'admin_post_' . self::ACTION_CANCEL, array( __CLASS__, 'handle_cancel' ) );
	}

	/**
	 * The site address the portal shows the merchant and checks the other two against.
	 *
	 * @return string
	 */
	public static function site_url(): string {
		return home_url();
	}

	/**
	 * The host of an address in the form Reign answers the exchange with as siteHost.
	 *
	 * Reign makes the site address of the connect link canonical in four steps, and these are the
	 * same four: trim the address and put it in lower case; take its host, with any letters outside
	 * ASCII written in punycode by the nontransitional rules of UTS 46; strip the dots at its end; then
	 * drop a leading www label for as long as more than two labels remain, so www.com stays whole.
	 *
	 * @param mixed $url The address.
	 * @return string The host, or an empty string when the address names none Reign could answer.
	 */
	public static function canonical_host( $url ): string {
		$value = strtolower( trim( (string) $url ) );
		$host  = wp_parse_url( $value, PHP_URL_HOST );
		if ( ! is_string( $host ) ) {
			return '';
		}

		if ( 1 === preg_match( '/[\x80-\xff]/', $host ) ) {
			if ( function_exists( 'idn_to_ascii' ) ) {
				$host = idn_to_ascii( $host, IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46 );
				if ( false === $host ) {
					return '';
				}
			} else {
				// A site without intl still has the Requests library, whose autoloader WordPress registers
				// on every load (wp-includes/class-wp-http.php:18). Its encoder writes each label that
				// holds such a letter in punycode and leaves the other labels as they are.
				try {
					$host = \WpOrg\Requests\IdnaEncoder::encode( $host );
				} catch ( \Exception $e ) {
					return '';
				}
			}
		}

		$host = rtrim( $host, '.' );
		while ( 0 === strpos( $host, 'www.' ) && substr_count( $host, '.' ) >= 2 ) {
			$host = substr( $host, 4 );
		}

		return $host;
	}

	/**
	 * The base of the plugin's REST routes, where Reign finds connect-proof.
	 *
	 * rest_url() keeps the trailing slash with pretty and plain permalinks alike, where the route
	 * goes after rest_route= (wp-includes/rest-api.php:532, 543 and 554), and Reign adds
	 * connect-proof right after it.
	 *
	 * @return string
	 */
	public static function rest_base(): string {
		return rest_url( Reign_Keys::REST_NAMESPACE . '/' );
	}

	/**
	 * The screen the portal sends the merchant back to.
	 *
	 * https is asked for because admin_url() otherwise follows the scheme of the current request
	 * (set_url_scheme() in wp-includes/link-template.php:3936), and the portal takes only https. The
	 * form is fixed: Reign refuses a return address with a fragment, or with a query that already
	 * names code or state.
	 *
	 * @return string
	 */
	public static function return_url(): string {
		return admin_url( 'admin.php?page=' . Reign_Admin_Page::SLUG, 'https' );
	}

	/**
	 * The portal page that asks the merchant to approve this site.
	 *
	 * @param string $state     The state of the started flow.
	 * @param string $challenge The S256 challenge of its verifier.
	 * @return string
	 */
	public static function connect_url( $state, $challenge ): string {
		return Reign_Client::app_base() . '/app/connect/woocommerce?' . http_build_query(
			array(
				'site'           => self::site_url(),
				'rest'           => self::rest_base(),
				'state'          => $state,
				'code_challenge' => $challenge,
				'return'         => self::return_url(),
				'v'              => REIGN_CHECKOUT_VERSION,
			),
			'',
			'&',
			PHP_QUERY_RFC3986
		);
	}

	/**
	 * Answer the Connect button: start a flow and send the merchant to the portal.
	 *
	 * @return void
	 */
	public static function handle_start() {
		if ( ! current_user_can( Reign_Admin_Page::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to connect this site.', 'reign-com-checkout' ), '', array( 'response' => 403 ) );
		}

		check_admin_referer( self::ACTION );

		// The check-up gates only the first connect. finish() clears the cached check-up and a
		// check-up lives ten minutes, so asking for it again would send every reconnect back to stop 1.
		$first_connect = ! Reign_Secrets::is_connected() && ! Reign_Secrets::needs_reconnect();
		if ( $first_connect && ! Reign_Checkup::blocking_ok( Reign_Checkup::latest() ) ) {
			Reign_Admin_Page::flash( 'error', __( 'Run the check-up and fix what it lists, then press Connect to Reign.', 'reign-com-checkout' ) );
			self::go( 1 );
		}

		if ( ! Reign_Connection::pkce_available() ) {
			Reign_Admin_Page::flash( 'error', __( 'Sandbox connects with a key. Use Connect with a key instead.', 'reign-com-checkout' ) );
			self::go( 2 );
		}

		if ( '' !== Reign_Checkup::connect_url_problem( self::site_url(), self::rest_base(), self::return_url() ) ) {
			Reign_Admin_Page::flash( 'error', __( 'One-click connect needs https, no port number, and wp-admin under your site address. Use Connect with a key instead.', 'reign-com-checkout' ) );
			self::go( 2 );
		}

		$state     = Reign_Pkce::state();
		$verifier  = Reign_Pkce::verifier();
		$challenge = Reign_Pkce::challenge( $verifier );

		// connect-proof reads the first three keys and answers only the challenge. user_id binds the
		// return to the admin who pressed Connect.
		set_transient(
			Reign_Keys::TRANSIENT_CONNECT_PREFIX . $state,
			array(
				'code_verifier'  => $verifier,
				'code_challenge' => $challenge,
				'created_at'     => time(),
				'user_id'        => get_current_user_id(),
			),
			self::STATE_SECONDS
		);

		// The portal is another host, which wp_safe_redirect() accepts only through
		// allowed_redirect_hosts. The filter is added for this redirect alone and allows only the app
		// host of the chosen environment. The address is built from that base, never from the request.
		add_filter( 'allowed_redirect_hosts', array( __CLASS__, 'allow_app_host' ), 10, 2 );
		wp_safe_redirect( self::connect_url( $state, $challenge ), 302, 'Reign.com Checkout' );
		exit;
	}

	/**
	 * Add the app host of the chosen environment to the hosts wp_safe_redirect() accepts.
	 *
	 * @param mixed $hosts The hosts WordPress accepts.
	 * @param mixed $host  The host of the destination, as WordPress parsed it.
	 * @return array
	 */
	public static function allow_app_host( $hosts, $host = '' ): array {
		return self::allow_host( $hosts, (string) wp_parse_url( Reign_Client::app_base(), PHP_URL_HOST ), $host );
	}

	/**
	 * Add one host to the hosts wp_safe_redirect() accepts: in lowercase, and also as the destination
	 * wrote it when the two differ only in case, because WordPress compares the destination's host as
	 * written (wp_validate_redirect(), in_array() with strict matching). An empty host adds nothing.
	 *
	 * @param mixed  $hosts   The hosts WordPress accepts.
	 * @param string $allowed The host to allow.
	 * @param mixed  $host    The host of the destination, as WordPress parsed it.
	 * @return array
	 */
	public static function allow_host( $hosts, string $allowed, $host ): array {
		$hosts   = is_array( $hosts ) ? $hosts : array();
		$allowed = strtolower( $allowed );
		if ( '' === $allowed ) {
			return $hosts;
		}

		$hosts[] = $allowed;
		$host    = is_string( $host ) ? $host : '';
		if ( $host !== $allowed && strtolower( $host ) === $allowed ) {
			$hosts[] = $host;
		}

		return $hosts;
	}

	/**
	 * Answer the portal's return: check the link, trade the code for the keys, prove and store them.
	 *
	 * The portal cannot carry a nonce of this site, so the state stands in for one: it is random,
	 * bound to the admin who started the flow, and used once.
	 *
	 * @return void
	 */
	public static function maybe_handle_return() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! isset( $_GET['code'], $_GET['state'] ) ) {
			return;
		}

		if ( ! current_user_can( Reign_Admin_Page::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to connect this site.', 'reign-com-checkout' ), '', array( 'response' => 403 ) );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$code = sanitize_text_field( wp_unslash( $_GET['code'] ) );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$state = sanitize_text_field( wp_unslash( $_GET['state'] ) );

		if ( 1 !== preg_match( Reign_Pkce::CODE_PATTERN, $code ) || 1 !== preg_match( Reign_Pkce::STATE_PATTERN, $state ) ) {
			self::refuse_link();
		}

		$transient = Reign_Keys::TRANSIENT_CONNECT_PREFIX . $state;
		$stored    = get_transient( $transient );
		if ( ! is_array( $stored ) || ! isset( $stored['code_verifier'], $stored['user_id'] ) || ! is_string( $stored['code_verifier'] ) || (int) $stored['user_id'] !== get_current_user_id() ) {
			self::refuse_link();
		}

		// The state is spent before Reign is asked, and only the request whose delete removed it goes
		// on, so two returns racing with one state send one exchange. delete_option() answers true only
		// when its own DELETE removed the row (wp-includes/option.php:1229 and :1253).
		if ( ! delete_transient( $transient ) ) {
			self::refuse_link();
		}

		// Reign retires the key a site holds when it answers the exchange, and an answer lost on its way
		// back looks the same here as a request that never left. So a site that held a connection keeps
		// a warning on stop 2 until a connect finishes, where a message would show once and be gone.
		$had_connection = Reign_Secrets::is_connected() || Reign_Secrets::needs_reconnect();

		$kit    = Reign_Brand_Kit::for_exchange();
		$answer = self::exchange( $code, $state, $stored['code_verifier'], $kit );
		if ( is_wp_error( $answer ) ) {
			if ( $had_connection && 'reign_exchange_unreachable' === $answer->get_error_code() ) {
				Reign_Connection::mark_reconnect_needed();
				self::go( 2 );
			}

			Reign_Admin_Page::flash( 'error', $answer->get_error_message() );
			self::go( 2 );
		}

		// A first connect has no store of its own yet, and a reconnect may name another store, so in both
		// cases the store Reign approved is shown to the admin, and nothing is stored until they confirm
		// it. Someone handed this flow's portal link could approve the site into their own store and send
		// the admin back here; the store's name is what gives it away. Only a reconnect to the store this
		// site already holds goes straight on.
		if ( ! $had_connection || ! self::same_store( $answer ) ) {
			self::hold_for_confirm( $answer, array() !== $kit, $had_connection );
		}

		self::complete( $answer, array() !== $kit );
	}

	/**
	 * Prove and store an exchange answer, then take the merchant to stop 3.
	 *
	 * @param array $answer     The exchange answer.
	 * @param bool  $brand_sent Whether a brand kit went with the exchange.
	 * @return void
	 */
	private static function complete( array $answer, $brand_sent ) {
		$done = Reign_Connection::finish( $answer, 'pkce' );
		if ( is_wp_error( $done ) ) {
			// Reign answered the exchange, which retired any key it gave this site before, and the new
			// key did not prove, so stop 2 keeps the warning in place of a message.
			if ( 'reign_connect_unproven' === $done->get_error_code() ) {
				Reign_Connection::mark_reconnect_needed();
				self::go( 2 );
			}

			Reign_Admin_Page::flash( 'error', Reign_Connection::message_for( $done, 'pkce' ) );
			self::go( 2 );
		}

		update_option( Reign_Connection::OPTION_BRAND_SENT, $brand_sent ? time() : 0, false );

		$store = Reign_Settings::get( 'store' );
		$name  = is_array( $store ) && isset( $store['name'] ) && is_string( $store['name'] ) ? $store['name'] : '';

		Reign_Admin_Page::flash(
			'success',
			sprintf(
				/* translators: %s: the store's name in Reign. */
				__( 'Connected to Reign as %s.', 'reign-com-checkout' ),
				$name
			)
		);

		// The redirect also takes the code off the address bar and out of any Referer.
		self::go( 3 );
	}

	/**
	 * Keep a first connect's answer, sealed, until the admin who started it confirms the store.
	 *
	 * @param array $answer     The exchange answer.
	 * @param bool  $brand_sent     Whether a brand kit went with the exchange.
	 * @param bool  $had_connection Whether the site held a connection, whose key the exchange retired.
	 * @return void
	 */
	private static function hold_for_confirm( array $answer, $brand_sent, $had_connection ) {
		// Reign retired the key this site held when it answered, so stop 2 warns from now on, also if
		// the answer cannot be held or the admin never confirms. finish() clears the warning once a new
		// key is stored.
		if ( $had_connection ) {
			Reign_Connection::mark_reconnect_needed();
		}

		$encoded = wp_json_encode( $answer );
		$sealed  = is_string( $encoded ) ? Reign_Secrets::seal( $encoded ) : null;
		if ( null === $sealed ) {
			Reign_Admin_Page::flash( 'error', __( 'This site could not keep the connection safely. Use Connect with a key instead.', 'reign-com-checkout' ) );
			self::go( 2 );
		}

		$store = isset( $answer['store'] ) && is_array( $answer['store'] ) ? $answer['store'] : array();

		set_transient(
			self::pending_key( get_current_user_id() ),
			array(
				'id'         => bin2hex( random_bytes( 16 ) ),
				'sealed'     => $sealed,
				'brand_sent' => (bool) $brand_sent,
				'name'       => isset( $store['name'] ) && is_string( $store['name'] ) ? $store['name'] : '',
				'code'       => isset( $store['code'] ) && is_scalar( $store['code'] ) ? (string) $store['code'] : '',
				'livemode'   => ! empty( $answer['livemode'] ),
			),
			self::PENDING_SECONDS
		);

		// The redirect also takes the code off the address bar and out of any Referer.
		self::go( 2 );
	}

	/**
	 * Whether an exchange answer names the store this site already holds.
	 *
	 * @param array $answer The exchange answer.
	 * @return bool False when either side names no store.
	 */
	private static function same_store( array $answer ): bool {
		$stored = Reign_Settings::get( 'store' );
		$held   = is_array( $stored ) && isset( $stored['id'] ) && is_string( $stored['id'] ) ? $stored['id'] : '';
		$store  = isset( $answer['store'] ) && is_array( $answer['store'] ) ? $answer['store'] : array();
		$named  = isset( $store['code'] ) && is_scalar( $store['code'] ) ? (string) $store['code'] : '';

		return '' !== $held && $held === $named;
	}

	/**
	 * The name of the transient that holds an admin's unconfirmed connect.
	 *
	 * @param int $user_id The admin.
	 * @return string
	 */
	public static function pending_key( $user_id ): string {
		return Reign_Keys::TRANSIENT_CONNECT_PENDING_PREFIX . (int) $user_id;
	}

	/**
	 * What stop 2 shows of the current admin's unconfirmed connect.
	 *
	 * @return array|null id, name, code and livemode, or null when nothing waits.
	 */
	public static function pending(): ?array {
		$pending = get_transient( self::pending_key( get_current_user_id() ) );
		if ( ! is_array( $pending ) || ! isset( $pending['sealed'], $pending['id'] ) || ! is_string( $pending['id'] ) ) {
			return null;
		}

		return array(
			'id'       => $pending['id'],
			'name'     => isset( $pending['name'] ) ? (string) $pending['name'] : '',
			'code'     => isset( $pending['code'] ) ? (string) $pending['code'] : '',
			'livemode' => ! empty( $pending['livemode'] ),
		);
	}

	/**
	 * Store the connect the admin confirmed.
	 *
	 * @return void
	 */
	public static function handle_confirm() {
		if ( ! current_user_can( Reign_Admin_Page::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to connect this site.', 'reign-com-checkout' ), '', array( 'response' => 403 ) );
		}

		check_admin_referer( self::ACTION_CONFIRM );

		$key     = self::pending_key( get_current_user_id() );
		$pending = get_transient( $key );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- check_admin_referer() ran above.
		$shown = isset( $_POST['pending'] ) && is_string( $_POST['pending'] ) ? sanitize_text_field( wp_unslash( $_POST['pending'] ) ) : '';

		// The confirm names the answer its page showed. A later return for this admin replaces the held
		// answer, so a page that showed another store confirms nothing and the newer answer stays.
		if ( is_array( $pending ) && isset( $pending['id'] ) && is_string( $pending['id'] ) && ! hash_equals( $pending['id'], $shown ) ) {
			Reign_Admin_Page::flash( 'error', __( 'The store to confirm changed. Check the store shown and confirm again.', 'reign-com-checkout' ) );
			self::go( 2 );
		}

		// Spent before it is used, and only the request whose delete removed it goes on, so a double
		// press stores once.
		if ( ! is_array( $pending ) || ! isset( $pending['sealed'] ) || ! delete_transient( $key ) ) {
			Reign_Admin_Page::flash( 'error', __( 'This connect expired. Press Connect to Reign again.', 'reign-com-checkout' ) );
			self::go( 2 );
		}

		$opened = Reign_Secrets::open( $pending['sealed'] );
		$answer = is_string( $opened ) ? json_decode( $opened, true ) : null;
		if ( ! is_array( $answer ) ) {
			Reign_Admin_Page::flash( 'error', __( 'This connect expired. Press Connect to Reign again.', 'reign-com-checkout' ) );
			self::go( 2 );
		}

		self::complete( $answer, ! empty( $pending['brand_sent'] ) );
	}

	/**
	 * Drop the connect the admin did not confirm. Nothing of it was stored.
	 *
	 * @return void
	 */
	public static function handle_cancel() {
		if ( ! current_user_can( Reign_Admin_Page::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to connect this site.', 'reign-com-checkout' ), '', array( 'response' => 403 ) );
		}

		check_admin_referer( self::ACTION_CANCEL );
		// A held reconnect already left the reconnect warning, since Reign retired the old key.
		delete_transient( self::pending_key( get_current_user_id() ) );

		Reign_Admin_Page::flash( 'info', __( 'Not connected, and nothing was saved. Press Connect to Reign and approve your own store.', 'reign-com-checkout' ) );
		self::go( 2 );
	}

	/**
	 * Take the merchant back to the screen, at a stop.
	 *
	 * @param int $stop The stop number.
	 * @return void
	 */
	private static function go( $stop ) {
		wp_safe_redirect( Reign_Admin_Page::url( $stop ) );
		exit;
	}

	/**
	 * Refuse a return link that cannot finish the flow.
	 *
	 * Every link problem gets the same sentence, so the answer says nothing about which check failed.
	 *
	 * @return void
	 */
	private static function refuse_link() {
		Reign_Admin_Page::flash( 'error', __( 'This link was already used. Press Connect again.', 'reign-com-checkout' ) );
		self::go( 2 );
	}

	/**
	 * Trade the one-time code and its verifier for the keys, in a call from this server to Reign's.
	 *
	 * Reign spends the code before it checks the body, so the body holds only fields it takes: a
	 * version that does not match VERSION_PATTERN is left out, and so is an empty brand kit. The
	 * pricing mode is left out too, since Reign picks its own default and the plugin sends the mode
	 * with every session. An answer for a site other than this one is refused.
	 *
	 * @param string $code     The one-time code.
	 * @param string $state    The state of the flow.
	 * @param string $verifier The verifier kept for the state.
	 * @param array  $kit      The brand kit, cleaned for the exchange.
	 * @return array|WP_Error The answer, or an error whose message is safe to show.
	 */
	private static function exchange( $code, $state, $verifier, array $kit ) {
		$body = array(
			'code'         => $code,
			'codeVerifier' => $verifier,
			'state'        => $state,
		);

		$versions = array(
			'pluginVersion'   => REIGN_CHECKOUT_VERSION,
			'platformVersion' => defined( 'WC_VERSION' ) ? WC_VERSION : '',
			'cmsVersion'      => get_bloginfo( 'version' ),
		);
		foreach ( $versions as $field => $version ) {
			if ( is_string( $version ) && 1 === preg_match( self::VERSION_PATTERN, $version ) ) {
				$body[ $field ] = $version;
			}
		}

		if ( array() !== $kit ) {
			$body['brandKit'] = $kit;
		}

		// The code is the credential, so no Authorization header goes with it. Zero redirects keep the
		// code and the verifier on the address they are meant for, and sslverify keeps WordPress's
		// default (wp-includes/class-wp-http.php:228).
		$response = wp_remote_post(
			Reign_Client::portal_api_base() . '/connect/woocommerce/exchange',
			array(
				'timeout'     => self::EXCHANGE_TIMEOUT,
				'redirection' => 0,
				'headers'     => array(
					'Content-Type' => 'application/json',
					'Accept'       => 'application/json',
				),
				'body'        => wp_json_encode( $body ),
			)
		);

		if ( is_wp_error( $response ) ) {
			// The transport's message can name hosts and addresses, so only the status is logged.
			Reign_Logger::warning( 'reign_connect_exchange_failed', array( 'status' => 0 ) );

			return new WP_Error( 'reign_exchange_unreachable', __( 'Reign could not be reached. Press Connect again in a minute.', 'reign-com-checkout' ) );
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 !== $status ) {
			Reign_Logger::warning( 'reign_connect_exchange_failed', array( 'status' => $status ) );

			return new WP_Error( 'reign_exchange_refused', self::refusal_message( $status ), array( 'status' => $status ) );
		}

		$decoded = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $decoded ) || ! self::filled( $decoded, 'secretKey' ) || ! self::filled( $decoded, 'callbackSecret' ) || ! self::filled( $decoded, 'checkoutHost' ) || ! self::filled( $decoded, 'siteHost' ) ) {
			return new WP_Error( 'reign_exchange_malformed', __( 'Reign could not finish connecting. Press Connect again.', 'reign-com-checkout' ) );
		}

		// Reign names the site the merchant approved, already in its canonical form, so siteHost is
		// compared as it came. Keys meant for another site are refused before they are proven or stored.
		if ( self::canonical_host( self::site_url() ) !== $decoded['siteHost'] ) {
			Reign_Logger::warning( 'reign_connect_exchange_failed', array( 'code' => 'reign_site_host_mismatch' ) );

			return new WP_Error( 'reign_site_host_mismatch', __( 'This store is set up for another site.', 'reign-com-checkout' ) );
		}

		return $decoded;
	}

	/**
	 * The merchant's sentence for a refused exchange.
	 *
	 * Reign answers every credential refusal with 401, whether the code is spent, expired or never
	 * issued, so that one sentence covers them all.
	 *
	 * @param int $status The HTTP status of the refusal.
	 * @return string
	 */
	private static function refusal_message( $status ): string {
		switch ( $status ) {
			case 401:
				return __( 'This link was already used. Press Connect again.', 'reign-com-checkout' );

			case 429:
				return __( 'Too many tries. Wait a minute, then press Connect again.', 'reign-com-checkout' );

			case 503:
				return __( 'Reign could not finish connecting. Press Connect again.', 'reign-com-checkout' );
		}

		return __( 'Reign refused this connection. Press Connect again, or use Connect with a key instead.', 'reign-com-checkout' );
	}

	/**
	 * Whether a field of an answer is a non-empty string.
	 *
	 * @param array  $fields The answer.
	 * @param string $name   The field.
	 * @return bool
	 */
	private static function filled( array $fields, $name ): bool {
		return isset( $fields[ $name ] ) && is_string( $fields[ $name ] ) && '' !== $fields[ $name ];
	}
}
