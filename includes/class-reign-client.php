<?php
/**
 * The one client of the Reign gateway.
 *
 * Each call goes to the API base of the environment the merchant chose, with the secret key as a
 * Bearer token. Each POST carries a v4 Idempotency-Key, so the same call sent again under the same
 * key cannot act twice. Redirects are never followed, so the key never travels on to another
 * address. The answer comes back as a Reign_Api_Result: an RFC 9457 Problem keeps its code,
 * detail and request id, and retryable says whether the same call may go again under the same
 * key.
 *
 * Nothing here logs. A failed transport is named by a fixed code and never by its message, which
 * can name hosts and addresses, and no text here repeats the key or a field of the request. A
 * caller that logs code and status therefore logs no secret and no buyer data.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Reign_Client {

	/**
	 * Seconds a create may take. The gateway gives the CRM up to 7 seconds, so the caller gets the
	 * gateway's answer rather than a timeout of its own.
	 */
	const TIMEOUT_CREATE = 8;

	/** Seconds a session read may take. */
	const TIMEOUT_READ = 5;

	/** Seconds an expire may take. The gateway gives the CRM up to 7 seconds here as well. */
	const TIMEOUT_EXPIRE = 8;

	/** Seconds GET /v1/me may take. */
	const TIMEOUT_ME = 10;

	/**
	 * A checkout session id: chs_ and 26 lowercase base32 characters. The id goes into the path, so
	 * nothing else may pass.
	 */
	const SESSION_ID_PATTERN = '/\Achs_[a-z2-7]{26}\z/';

	/** A Reign order id: ord_ and 26 lowercase base32 characters. It goes into the path as well. */
	const ORDER_ID_PATTERN = '/\Aord_[a-z2-7]{26}\z/';

	/** The API base of each environment. */
	const API_BASES = array(
		'production' => 'https://api.reign.com',
		'sandbox'    => 'https://api.reign-sandbox.com',
	);

	/** The Reign app's base of each environment. */
	const APP_BASES = array(
		'production' => 'https://app.reign.com',
		'sandbox'    => 'https://app.reign-sandbox.com',
	);

	/** The portal API's base of each environment. */
	const PORTAL_API_BASES = array(
		'production' => 'https://portal-api.reign.com/portal/api',
		'sandbox'    => 'https://portal-api.phoenix-sandbox.com/portal/api',
	);

	/**
	 * The API base, without a trailing slash.
	 *
	 * @var string
	 */
	private $base_url;

	/**
	 * The Reign secret key. It leaves this object only in the Authorization header.
	 *
	 * @var string
	 */
	private $secret_key;

	/**
	 * A client for one API base and key.
	 *
	 * @param string $base_url   The API base; a trailing slash is dropped.
	 * @param string $secret_key The Reign secret key.
	 */
	public function __construct( $base_url, $secret_key ) {
		$this->base_url   = rtrim( $base_url, '/' );
		$this->secret_key = $secret_key;
	}

	/**
	 * What var_dump() and print_r() show of a client: its base, never its key.
	 *
	 * @return array
	 */
	public function __debugInfo(): array {
		return array( 'base_url' => $this->base_url );
	}

	/**
	 * A base address from a constant a developer may define, or the default.
	 *
	 * The constant counts only as an https address, or as an http one on a site whose environment
	 * type is local: plain http would carry the key in clear.
	 *
	 * @param mixed       $constant         The constant's value; '' when it is not defined.
	 * @param string      $default          The environment's own base.
	 * @param string|null $environment_type The site's environment type; null reads wp_get_environment_type().
	 * @return string The base, without a trailing slash.
	 */
	public static function base_from( $constant, $default, $environment_type = null ): string {
		if ( null === $environment_type ) {
			$environment_type = wp_get_environment_type();
		}

		if ( ! is_string( $constant ) || '' === $constant ) {
			return $default;
		}

		if ( 0 === strpos( $constant, 'https://' ) || ( 'local' === $environment_type && 0 === strpos( $constant, 'http://' ) ) ) {
			return rtrim( $constant, '/' );
		}

		return $default;
	}

	/**
	 * The API base.
	 *
	 * @param string|null $environment production or sandbox; null reads the setting.
	 * @return string
	 */
	public static function api_base( $environment = null ): string {
		return self::base_from(
			defined( 'REIGN_CHECKOUT_API_BASE' ) ? constant( 'REIGN_CHECKOUT_API_BASE' ) : '',
			self::pick( self::API_BASES, $environment )
		);
	}

	/**
	 * The Reign app's base.
	 *
	 * @param string|null $environment production or sandbox; null reads the setting.
	 * @return string
	 */
	public static function app_base( $environment = null ): string {
		return self::base_from(
			defined( 'REIGN_CHECKOUT_APP_BASE' ) ? constant( 'REIGN_CHECKOUT_APP_BASE' ) : '',
			self::pick( self::APP_BASES, $environment )
		);
	}

	/**
	 * The portal API's base.
	 *
	 * @param string|null $environment production or sandbox; null reads the setting.
	 * @return string
	 */
	public static function portal_api_base( $environment = null ): string {
		return self::base_from(
			defined( 'REIGN_CHECKOUT_PORTAL_API_BASE' ) ? constant( 'REIGN_CHECKOUT_PORTAL_API_BASE' ) : '',
			self::pick( self::PORTAL_API_BASES, $environment )
		);
	}

	/**
	 * A client for the connected store, on the API base of the chosen environment.
	 *
	 * Nothing is requested here. A key of the other mode is refused before any call, so a live key
	 * never goes to sandbox and a test key never goes to production.
	 *
	 * @return Reign_Client|WP_Error
	 */
	public static function from_settings() {
		$key = Reign_Secrets::get( 'secret_key' );
		if ( ! is_string( $key ) || '' === $key ) {
			return new WP_Error( 'reign_not_connected', 'The store is not connected to Reign.' );
		}

		$environment = 'sandbox' === Reign_Settings::get( 'environment' ) ? 'sandbox' : 'production';
		$prefix      = 'sandbox' === $environment ? 'reign_test_' : 'reign_live_';
		if ( 0 !== strpos( $key, $prefix ) ) {
			return new WP_Error( 'reign_key_mode_mismatch', 'A live Reign key works only in production, and a test key only in sandbox.' );
		}

		return new self( self::api_base( $environment ), $key );
	}

	/**
	 * POST /v1/checkout-sessions.
	 *
	 * @param array  $payload         The create body, with amounts in integer minor units.
	 * @param string $idempotency_key A v4 UUID. A retry of the same create sends the same key.
	 * @return Reign_Api_Result
	 */
	public function create_session( array $payload, $idempotency_key ): Reign_Api_Result {
		if ( ! self::is_idempotency_key( $idempotency_key ) ) {
			return self::refused( 'reign_bad_idempotency_key' );
		}

		return $this->request(
			'POST',
			'/v1/checkout-sessions',
			$payload,
			self::TIMEOUT_CREATE,
			array( 'Idempotency-Key' => $idempotency_key )
		);
	}

	/**
	 * GET /v1/checkout-sessions/<id>.
	 *
	 * @param string $session_id The session id.
	 * @return Reign_Api_Result
	 */
	public function get_session( $session_id ): Reign_Api_Result {
		if ( ! self::is_session_id( $session_id ) ) {
			return self::refused( 'reign_bad_session_id' );
		}

		return $this->request( 'GET', '/v1/checkout-sessions/' . $session_id, null, self::TIMEOUT_READ, array() );
	}

	/**
	 * GET /v1/woocommerce/renewal-orders/<id>: a paid renewal of a subscription whose first order came
	 * from this store's WooCommerce checkout. Its fields have the formats of the session read.
	 *
	 * @param string $order_id The renewal's Reign order id (ord_...).
	 * @return Reign_Api_Result
	 */
	public function renewal_order( $order_id ): Reign_Api_Result {
		if ( ! self::is_order_id( $order_id ) ) {
			return self::refused( 'reign_bad_order_id' );
		}

		return $this->request( 'GET', '/v1/woocommerce/renewal-orders/' . $order_id, null, self::TIMEOUT_READ, array() );
	}

	/**
	 * POST /v1/checkout-sessions/<id>/expire, with no body.
	 *
	 * @param string      $session_id      The session id.
	 * @param string|null $idempotency_key A v4 UUID; null sends a new one.
	 * @return Reign_Api_Result
	 */
	public function expire_session( $session_id, $idempotency_key = null ): Reign_Api_Result {
		if ( ! self::is_session_id( $session_id ) ) {
			return self::refused( 'reign_bad_session_id' );
		}

		if ( null === $idempotency_key ) {
			$idempotency_key = wp_generate_uuid4();
		} elseif ( ! self::is_idempotency_key( $idempotency_key ) ) {
			return self::refused( 'reign_bad_idempotency_key' );
		}

		return $this->request(
			'POST',
			'/v1/checkout-sessions/' . $session_id . '/expire',
			null,
			self::TIMEOUT_EXPIRE,
			array( 'Idempotency-Key' => $idempotency_key )
		);
	}

	/**
	 * GET /v1/me: the key, its scopes and its account.
	 *
	 * @return Reign_Api_Result
	 */
	public function get_me(): Reign_Api_Result {
		return $this->request( 'GET', '/v1/me', null, self::TIMEOUT_ME, array() );
	}

	/**
	 * Sends one request and reads its answer.
	 *
	 * @param string     $method  GET or POST.
	 * @param string     $path    The path under the API base.
	 * @param array|null $body    Sent as JSON; null sends no body.
	 * @param int        $timeout Seconds the whole request may take.
	 * @param array      $headers Headers besides Authorization, Accept and Content-Type.
	 * @return Reign_Api_Result
	 */
	private function request( $method, $path, $body, $timeout, array $headers ): Reign_Api_Result {
		$headers['Authorization'] = 'Bearer ' . $this->secret_key;
		$headers['Accept']        = 'application/json';

		$args = array(
			'method'      => $method,
			'timeout'     => $timeout,
			// Zero stops WP_Http from following a redirect (wp-includes/class-wp-http.php:359-360), so
			// the Authorization header never reaches another address.
			'redirection' => 0,
			'user-agent'  => self::user_agent(),
		);

		if ( null !== $body ) {
			$json = wp_json_encode( $body );

			// The transport throws InvalidArgument for a body that is neither a string, an array nor
			// null (wp-includes/Requests/src/Transport/Curl.php:158-163). WP_Http catches only
			// WpOrg\Requests\Exception (wp-includes/class-wp-http.php:424), which InvalidArgument
			// does not extend, so a payload JSON cannot carry stops here.
			if ( ! is_string( $json ) ) {
				return self::refused( 'reign_bad_payload' );
			}

			$headers['Content-Type'] = 'application/json';
			$args['body']            = $json;
		}

		$args['headers'] = $headers;

		$response = wp_remote_request( $this->base_url . $path, $args );

		if ( is_wp_error( $response ) ) {
			return self::from_transport_error( $response );
		}

		return self::from_response( $response );
	}

	/**
	 * A request that got no answer.
	 *
	 * Its message stays out of the result, since it can name hosts and addresses. Both codes may go
	 * again under the same key: the gateway answers a repeat of a request it already ran with that
	 * request's own outcome.
	 *
	 * @param WP_Error $error What wp_remote_request() returned.
	 * @return Reign_Api_Result
	 */
	private static function from_transport_error( WP_Error $error ): Reign_Api_Result {
		$message = $error->get_error_message();
		$code    = false !== stripos( $message, 'timed out' ) || false !== strpos( $message, 'cURL error 28' )
			? 'reign_timeout'
			: 'reign_transport';

		return new Reign_Api_Result(
			array(
				'ok'        => false,
				'status'    => 0,
				'code'      => $code,
				'detail'    => $code,
				'retryable' => true,
			)
		);
	}

	/**
	 * A request that got an answer.
	 *
	 * @param array $response What wp_remote_request() returned.
	 * @return Reign_Api_Result
	 */
	private static function from_response( $response ): Reign_Api_Result {
		$status     = (int) wp_remote_retrieve_response_code( $response );
		$decoded    = self::json_object( wp_remote_retrieve_body( $response ) );
		$data       = null === $decoded ? array() : $decoded;
		$request_id = self::request_id( $response, $data );

		if ( $status >= 200 && $status < 300 ) {
			if ( null === $decoded ) {
				return new Reign_Api_Result(
					array(
						'ok'         => false,
						'status'     => $status,
						'code'       => 'reign_bad_json',
						'detail'     => 'reign_bad_json',
						'request_id' => $request_id,
						'retryable'  => false,
					)
				);
			}

			return new Reign_Api_Result(
				array(
					'ok'         => true,
					'status'     => $status,
					'data'       => $decoded,
					'request_id' => $request_id,
				)
			);
		}

		$code = isset( $data['code'] ) && is_string( $data['code'] ) && '' !== $data['code']
			? $data['code']
			: 'reign_http_' . $status;

		return new Reign_Api_Result(
			array(
				'ok'         => false,
				'status'     => $status,
				'code'       => $code,
				'detail'     => isset( $data['detail'] ) && is_string( $data['detail'] ) ? $data['detail'] : '',
				'data'       => $data,
				'request_id' => $request_id,
				'retryable'  => self::retryable( $status, $code ),
			)
		);
	}

	/**
	 * Whether a refusal may go again under the same Idempotency-Key.
	 *
	 * A 5xx, a 429 and a key whose first request is still running may. OUTCOME_UNKNOWN never may,
	 * whatever its status: the gateway keeps the key of a write that may have run, so the same key
	 * only brings the same answer back. The caller reads the session instead.
	 *
	 * @param int    $status The HTTP status.
	 * @param string $code   The refusal's code.
	 * @return bool
	 */
	private static function retryable( $status, $code ): bool {
		if ( 'OUTCOME_UNKNOWN' === $code ) {
			return false;
		}

		return $status >= 500 || 429 === $status || 'IDEMPOTENCY_IN_FLIGHT' === $code;
	}

	/**
	 * A body decoded, when it is a JSON object.
	 *
	 * @param mixed $body The response body.
	 * @return array|null Null for anything else, a JSON list or a bare string included.
	 */
	private static function json_object( $body ) {
		if ( ! is_string( $body ) || '{' !== substr( ltrim( $body ), 0, 1 ) ) {
			return null;
		}

		$decoded = json_decode( $body, true );

		return is_array( $decoded ) ? $decoded : null;
	}

	/**
	 * The gateway's id of the request: the Problem's requestId, else the X-Request-Id header.
	 *
	 * @param array $response What wp_remote_request() returned.
	 * @param array $data     The decoded body.
	 * @return string Empty when the answer names none.
	 */
	private static function request_id( $response, array $data ): string {
		if ( isset( $data['requestId'] ) && is_string( $data['requestId'] ) && '' !== $data['requestId'] ) {
			return $data['requestId'];
		}

		// A header sent twice reads as an array (wp-includes/class-wp-http-requests-response.php:70-73).
		$header = wp_remote_retrieve_header( $response, 'x-request-id' );

		return is_string( $header ) ? $header : '';
	}

	/**
	 * A call refused before any request.
	 *
	 * @param string $code Why.
	 * @return Reign_Api_Result
	 */
	private static function refused( $code ): Reign_Api_Result {
		return new Reign_Api_Result(
			array(
				'ok'        => false,
				'status'    => 0,
				'code'      => $code,
				'detail'    => $code,
				'retryable' => false,
			)
		);
	}

	/**
	 * Whether a session id has the gateway's format.
	 *
	 * @param mixed $session_id The id to check.
	 * @return bool
	 */
	private static function is_session_id( $session_id ): bool {
		return is_string( $session_id ) && 1 === preg_match( self::SESSION_ID_PATTERN, $session_id );
	}

	/**
	 * Whether a Reign order id has the gateway's format.
	 *
	 * @param mixed $order_id The id to check.
	 * @return bool
	 */
	private static function is_order_id( $order_id ): bool {
		return is_string( $order_id ) && 1 === preg_match( self::ORDER_ID_PATTERN, $order_id );
	}

	/**
	 * Whether a key is a v4 UUID and nothing more.
	 *
	 * wp_is_uuid() ends its pattern with $, which lets a final line break through
	 * (wp-includes/functions.php:8135), and the key goes into a header. The length shuts that out.
	 *
	 * @param mixed $key The key to check.
	 * @return bool
	 */
	private static function is_idempotency_key( $key ): bool {
		return wp_is_uuid( $key, 4 ) && 36 === strlen( $key );
	}

	/**
	 * The user agent of every request to Reign: the plugin, WordPress and WooCommerce, each with its
	 * version, and never the site's address.
	 *
	 * @return string
	 */
	public static function user_agent(): string {
		return 'ReignCheckoutWoo/' . REIGN_CHECKOUT_VERSION
			. ' WordPress/' . get_bloginfo( 'version' )
			. ' WooCommerce/' . ( defined( 'WC_VERSION' ) ? WC_VERSION : '' );
	}

	/**
	 * The base of one environment.
	 *
	 * @param array       $bases       The base of each environment.
	 * @param string|null $environment production or sandbox; null reads the setting.
	 * @return string The sandbox base for sandbox, the production base for anything else.
	 */
	private static function pick( array $bases, $environment ): string {
		if ( null === $environment ) {
			$environment = Reign_Settings::get( 'environment' );
		}

		return 'sandbox' === $environment ? $bases['sandbox'] : $bases['production'];
	}
}
