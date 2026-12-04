<?php
/**
 * The REST routes Reign calls on this site, all under the reign/v1 namespace.
 *
 * Quote and ping need a Reign-Signature made with the callback secret, and events one made with the
 * separate event secret, within the tolerance Reign_Signature allows. Connect-proof needs no
 * signature, because the site holds no secret yet at that step: it answers the public PKCE challenge
 * stored for a state and never the verifier. Every route keeps answering while the takeover is off,
 * because open sessions must still quote and complete.
 *
 * A valid request can be sent again inside the tolerance, so handlers spot a replay through a key
 * made from the signature. The Reign-Delivery-Id header is not signed, and a captured request sent
 * again with a new id would pass a cache keyed on it. Two requests with the same t and the same body
 * are therefore one delivery. Reign signs each attempt afresh, so a retry has a new t; a quote sent
 * twice in one second with the same body answers the second as a replay.
 *
 * Nothing here logs a header value, a secret or a request body.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Reign_Rest {

	/**
	 * Seconds a delivery stays remembered. A signature holds for its tolerance on either side of the
	 * signed time, so twice the tolerance covers every moment the same request can be accepted.
	 */
	const REPLAY_SECONDS = 600;

	/**
	 * The replay key of each request verify() accepted, made on first use.
	 *
	 * The store is keyed by the request object and not by spl_object_hash(): a freed request's hash
	 * can be reused by a later request in the same process, which would hand it a stale key.
	 *
	 * @var SplObjectStorage|null
	 */
	private static $replay_keys = null;

	/**
	 * Hook the routes.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
	}

	/**
	 * Register the routes.
	 *
	 * @return void
	 */
	public static function register_routes() {
		register_rest_route(
			Reign_Keys::REST_NAMESPACE,
			'/quote',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'handle_quote' ),
				'permission_callback' => array( __CLASS__, 'verify_callback_signature' ),
			)
		);

		register_rest_route(
			Reign_Keys::REST_NAMESPACE,
			'/events',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'handle_events' ),
				'permission_callback' => array( __CLASS__, 'verify_event_signature' ),
			)
		);

		register_rest_route(
			Reign_Keys::REST_NAMESPACE,
			'/ping',
			array(
				'methods'             => array( 'GET', 'POST' ),
				'callback'            => array( __CLASS__, 'handle_ping' ),
				'permission_callback' => array( __CLASS__, 'verify_callback_signature' ),
			)
		);

		// Public by design: the site holds no secret yet when Reign asks for the challenge. It answers
		// only the PKCE code challenge of a pending connect state of 16 to 128 URL-safe characters,
		// never the verifier stored beside it. It holds no secret, writes nothing, and every answer
		// carries Cache-Control: no-store. A state that is unknown or malformed gets a 404.
		register_rest_route(
			Reign_Keys::REST_NAMESPACE,
			'/connect-proof',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'handle_connect_proof' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * Permission check of the routes signed with the callback secret.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return true|WP_Error
	 */
	public static function verify_callback_signature( WP_REST_Request $request ) {
		return self::verify( $request, 'callback_secret' );
	}

	/**
	 * Permission check of the route signed with the event secret.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return true|WP_Error
	 */
	public static function verify_event_signature( WP_REST_Request $request ) {
		return self::verify( $request, 'event_secret' );
	}

	/**
	 * The key that tells this request from any other signed request, once verify() accepted it.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return string 64 hex characters, or empty when verify() has not accepted the request.
	 */
	public static function replay_key( WP_REST_Request $request ): string {
		$keys = self::replay_store();

		return isset( $keys[ $request ] ) ? $keys[ $request ] : '';
	}

	/**
	 * The Reign-Delivery-Id header, for logs only. Nothing signs it, so it never decides whether a
	 * request is a replay: replay_key() does that.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return string The id, or empty when the header is missing or malformed.
	 */
	public static function delivery_id( WP_REST_Request $request ): string {
		$id = $request->get_header( 'Reign-Delivery-Id' );

		return is_string( $id ) && 1 === preg_match( '/\A[A-Za-z0-9_-]{1,128}\z/', $id ) ? $id : '';
	}

	/**
	 * Whether a delivery has been remembered.
	 *
	 * @param string $key The value of replay_key(). Handlers skip this call when it is empty.
	 * @return bool
	 */
	public static function delivery_seen( $key ): bool {
		return false !== get_transient( Reign_Keys::TRANSIENT_DELIVERY_PREFIX . sha1( $key ) );
	}

	/**
	 * Remember a delivery, so the same request sent again can be spotted.
	 *
	 * Handlers decide when: quote remembers on arrival, events only after success, so a failed
	 * delivery can be retried.
	 *
	 * @param string $key The value of replay_key(). Handlers skip this call when it is empty.
	 * @return void
	 */
	public static function remember_delivery( $key ) {
		set_transient( Reign_Keys::TRANSIENT_DELIVERY_PREFIX . sha1( $key ), 1, self::REPLAY_SECONDS );
	}

	/**
	 * Answer a quote request.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return mixed What Reign_Quote answers, or a WP_Error while that class is not there.
	 */
	public static function handle_quote( WP_REST_Request $request ) {
		return class_exists( 'Reign_Quote' )
			? Reign_Quote::handle( $request )
			: new WP_Error( 'reign_not_ready', 'Not ready.', array( 'status' => 501 ) );
	}

	/**
	 * Answer an event delivery.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return mixed What Reign_Events answers, or a WP_Error while that class is not there.
	 */
	public static function handle_events( WP_REST_Request $request ) {
		return class_exists( 'Reign_Events' )
			? Reign_Events::handle( $request )
			: new WP_Error( 'reign_not_ready', 'Not ready.', array( 'status' => 501 ) );
	}

	/**
	 * Answer a health check: versions, where the routes live, and the counts an operator needs. No
	 * buyer data and no secret.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response
	 */
	public static function handle_ping( WP_REST_Request $request ) {
		$response = new WP_REST_Response(
			array(
				'ok'               => true,
				'plugin'           => REIGN_CHECKOUT_VERSION,
				'woocommerce'      => WC_VERSION,
				'wordpress'        => get_bloginfo( 'version' ),
				'site'             => home_url(),
				'restBase'         => rest_url( Reign_Keys::REST_NAMESPACE . '/' ),
				'enabled'          => 'yes' === Reign_Settings::get( 'enabled' ),
				'live'             => Reign_Settings::is_live(),
				'stuckOrders'      => count( Reign_Order_Writer::flagged( 'stuck' ) ),
				'amountMismatches' => count( Reign_Order_Writer::flagged( 'mismatch' ) ),
			),
			200
		);
		$response->header( 'Cache-Control', 'no-store' );

		return $response;
	}

	/**
	 * Answer the PKCE challenge stored for a state, and never the verifier stored beside it.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function handle_connect_proof( WP_REST_Request $request ) {
		// A query such as state[]=x gives an array, which casting to a string would warn about.
		$param = $request->get_param( 'state' );
		$state = is_scalar( $param ) ? (string) $param : '';

		$stored = 1 === preg_match( '/\A[A-Za-z0-9_-]{16,128}\z/', $state )
			? get_transient( Reign_Keys::TRANSIENT_CONNECT_PREFIX . $state )
			: false;

		if ( ! is_array( $stored ) || ! isset( $stored['code_challenge'] ) || ! is_string( $stored['code_challenge'] ) || '' === $stored['code_challenge'] ) {
			return new WP_Error( 'reign_unknown_state', 'No connection is waiting for this state.', array( 'status' => 404 ) );
		}

		$response = new WP_REST_Response(
			array(
				'state'         => $state,
				'codeChallenge' => $stored['code_challenge'],
			),
			200
		);
		$response->header( 'Cache-Control', 'no-store' );

		return $response;
	}

	/**
	 * Check a request's signature under one secret, and keep its replay key when it passes.
	 *
	 * The event endpoint has no event secret on a store connected with general webhooks off. It then
	 * answers reign_not_connected, and the return and the reconciler still complete orders.
	 *
	 * @param WP_REST_Request $request     The request.
	 * @param string          $secret_name The name of the secret, as Reign_Secrets knows it.
	 * @return true|WP_Error
	 */
	private static function verify( WP_REST_Request $request, $secret_name ) {
		$keys = self::replay_store();

		// A request can be verified more than once, so a refusal must not leave the key of an
		// earlier pass.
		unset( $keys[ $request ] );

		$secret = Reign_Secrets::get( $secret_name );
		if ( null === $secret ) {
			return new WP_Error( 'reign_not_connected', 'This site is not connected to Reign.', array( 'status' => 401 ) );
		}

		$match = Reign_Signature::match( $request->get_body(), $request->get_header( 'Reign-Signature' ), $secret );
		if ( array() === $match ) {
			return new WP_Error( 'reign_signature_invalid', 'The signature is not valid.', array( 'status' => 401 ) );
		}

		// Only the signed time and the v1 that matched, so padding the header cannot change the key.
		$keys[ $request ] = hash( 'sha256', $match['t'] . '.' . $match['v1'] );

		return true;
	}

	/**
	 * The store of replay keys, made on first use.
	 *
	 * @return SplObjectStorage
	 */
	private static function replay_store(): SplObjectStorage {
		if ( null === self::$replay_keys ) {
			self::$replay_keys = new SplObjectStorage();
		}

		return self::$replay_keys;
	}
}
