<?php
/**
 * The takeover of the store's checkout page: a shopper who opens it with a cart Reign can sell is
 * sent with one 302 to a Reign checkout session made from this WooCommerce session's draft order.
 *
 * Only the checkout page itself is taken over, classic or block, on a plain GET. Order received,
 * order pay and every other endpoint render as WooCommerce renders them, and no URL of the site
 * changes. Every failure before the shopper reaches Reign falls open: the shopper stays on the
 * store's checkout in the same request, the draft lets go of its stock and coupon holds, and the
 * fallback is counted. After a failed create the session stays on the store's checkout for ten
 * minutes.
 *
 * A paid draft, or Reign's answer that a session of the order is complete, sends the shopper to
 * the paid order and never to a second payment. An order whose completion keeps failing is shown
 * only to the cart Reign charged, and any other cart checks out as usual. A payment that may be in
 * flight keeps the store's checkout closed for a minute (Reign_Payment_Hold), and an unknown
 * answer to a create does so once for each open session.
 *
 * The session URL is never logged, stored or passed on: its query holds the cart's possession
 * token. Logs carry ids, codes and reasons only. No card data passes here.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Reign_Takeover {

	/** Seconds the session stays on the store's checkout after a failed hand-off. */
	const NATIVE_SECONDS = 600;

	/** Creates one session may attempt within ATTEMPT_WINDOW. */
	const MAX_ATTEMPTS = 10;

	/** Seconds over which the attempts are counted. */
	const ATTEMPT_WINDOW = 3600;

	/** Seconds the return token of a redirect to a paid order stays valid. */
	const SUCCESS_TOKEN_SECONDS = 3600;

	/** The request headers a browser sends with a prefetch or a prerender. */
	const PURPOSE_HEADERS = array( 'HTTP_SEC_PURPOSE', 'HTTP_PURPOSE', 'HTTP_X_PURPOSE', 'HTTP_X_MOZ' );

	/**
	 * The order lock this request holds now, or ''. Only hand_off() sets and clears it.
	 *
	 * @var string
	 */
	private static $locked = '';

	/**
	 * Hook the takeover.
	 *
	 * Block checkout renders no PHP checkout hook, so the page itself is the trigger. Priority 5
	 * runs before WooCommerce's own template_redirect work at 10 and wc_clear_cart_after_payment()
	 * at 20 (includes/wc-cart-functions.php:231).
	 *
	 * A store checkout page opened before a payment hold started can still be submitted, so
	 * both of WooCommerce's checkouts refuse an order while the hold stands: the classic one before
	 * it creates the order, the Store API one before payment. At the same two points, live or not,
	 * they ask Reign again about a session it did not confirm closed, or the draft's own session that
	 * is still open, and refuse the order until Reign does (Reign_Unclosed_Session). Core's
	 * speculation rules leave the checkout out, so a press never prefetches it.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'template_redirect', array( __CLASS__, 'maybe_take_over' ), 5 );
		add_action( 'woocommerce_checkout_process', array( 'Reign_Payment_Hold', 'refuse_classic_checkout' ) );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( 'Reign_Payment_Hold', 'refuse_blocks_checkout' ), 10, 2 );
		add_action( 'woocommerce_checkout_process', array( 'Reign_Unclosed_Session', 'refuse_classic_checkout' ) );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( 'Reign_Unclosed_Session', 'refuse_blocks_checkout' ), 10, 2 );
		add_filter( 'wp_speculation_rules_href_exclude_paths', array( __CLASS__, 'exclude_checkout_from_speculation' ) );
	}

	/**
	 * Send the shopper on the checkout page to Reign, or let WooCommerce render its own checkout.
	 *
	 * A plain return renders the store's checkout. Every way there that a cart can pay by first
	 * closes the draft's open Reign session, so the order cannot be paid both there and on Reign.
	 * An empty cart cannot pay, so it closes nothing.
	 *
	 * @return void
	 */
	public static function maybe_take_over() {
		if ( ! self::applies() ) {
			return;
		}

		if ( self::is_speculative() ) {
			self::refuse_speculative();
		}

		// While a payment for the draft may be in flight, the store's checkout stays closed, its
		// own link included, so the order is never paid twice.
		if ( Reign_Payment_Hold::stands( (int) WC()->session->get( Reign_Keys::WC_SESSION_DRAFT ) ) ) {
			$paid = self::paid_prior_draft();
			if ( $paid instanceof WC_Order ) {
				self::redirect_to_order( $paid );

				return;
			}

			Reign_Payment_Hold::confirming();

			return;
		}

		// The shopper paid on Reign and came back without passing the order received page, or
		// another plugin's payment hook stopped the completion. This runs before the store
		// checkout's window, so a paid draft is never offered a second payment there.
		// An order whose completion still fails is shown only to the cart Reign charged.
		if ( self::show_charged_order() ) {
			return;
		}

		if ( (int) WC()->session->get( Reign_Keys::WC_SESSION_NATIVE_UNTIL ) > time() ) {
			self::settle_open_session();

			return;
		}

		// WooCommerce sends an empty checkout to the cart itself.
		if ( WC()->cart->is_empty() ) {
			return;
		}

		// Fees exist only after a calculation, and WooCommerce's own checkout calculates here too
		// (includes/shortcodes/class-wc-shortcode-checkout.php:364).
		WC()->cart->calculate_totals();

		$check = Reign_Eligibility::check_cart( WC()->cart );
		if ( empty( $check['ok'] ) ) {
			self::settle_open_session();
			self::fallback( isset( $check['reason'] ) ? (string) $check['reason'] : '', null, false );

			return;
		}

		if ( self::has_negative_fee( WC()->cart ) ) {
			self::settle_open_session();
			self::fallback( 'negative_fee', null, false );

			return;
		}

		// The store asks for an account the hosted page cannot create
		// (includes/class-wc-checkout.php:213, templates/checkout/form-checkout.php:25).
		if ( WC()->checkout()->is_registration_required() && ! is_user_logged_in() ) {
			self::settle_open_session();
			self::fallback( 'login_required', null, false );

			return;
		}

		// A site that keeps this cart on its own checkout is not a fallback, so nothing is counted.
		if ( ! apply_filters( Reign_Keys::FILTER_TAKE_OVER, true, WC()->cart ) ) {
			self::settle_open_session();
			self::release_draft();

			return;
		}

		if ( self::throttled() ) {
			self::settle_open_session();
			self::fallback( 'throttled', null, true );

			return;
		}

		// A session Reign did not confirm closed can still be paid in its hosted tab, and only a create
		// for the same order closes it, not a fresh draft's. So no new session is opened until Reign
		// settles it, and the shopper stays on the store's checkout, which refuses the order.
		$unclosed = Reign_Unclosed_Session::before_new_session();
		if ( 'paid' === $unclosed ) {
			return;
		}

		if ( 'clear' !== $unclosed ) {
			self::fallback( 'session_unclosed', null, true );

			return;
		}

		self::hand_off();
	}

	/**
	 * Whether this request is the shopper's own view of the checkout page, with the takeover live.
	 *
	 * is_checkout() is also true on order received and order pay
	 * (includes/wc-conditional-functions.php:126-134 and :170-192), so every endpoint is left out.
	 * The cheap checks come first, so other pages never decrypt the connection.
	 *
	 * @return bool
	 */
	private static function applies(): bool {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
		if ( 'GET' !== $method ) {
			return false;
		}

		if ( ! function_exists( 'is_checkout' ) || ! is_checkout() || is_wc_endpoint_url() ) {
			return false;
		}

		if ( ! isset( WC()->session ) || ! WC()->cart instanceof WC_Cart ) {
			return false;
		}

		return Reign_Settings::is_live();
	}

	/**
	 * Whether the browser asked for the page ahead of a visit, as a prefetch or a prerender.
	 *
	 * WooCommerce prints a prerender hint for the checkout URL on block cart pages
	 * (src/Blocks/AssetsController.php:289-304), so without this every cart view would create a
	 * session. Sec-Purpose names a prerender prefetch;prerender, and the older Purpose header can
	 * name it prerender alone.
	 *
	 * @return bool
	 */
	private static function is_speculative(): bool {
		foreach ( self::PURPOSE_HEADERS as $header ) {
			if ( ! isset( $_SERVER[ $header ] ) ) {
				continue;
			}

			$purpose = sanitize_text_field( wp_unslash( $_SERVER[ $header ] ) );
			if ( false !== stripos( $purpose, 'prefetch' ) || false !== stripos( $purpose, 'prerender' ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Answer a prefetch or a prerender of the checkout with a 503 that no cache keeps.
	 *
	 * The store's checkout rendered into a prefetch would be served for the shopper's click, so
	 * the shopper would never reach Reign. A browser drops a speculative answer that is not 2xx,
	 * and the click then makes a plain GET that takes over. Nothing is read or written first: no
	 * draft, no create, no hold, no attempt and no count.
	 *
	 * @return void
	 */
	private static function refuse_speculative() {
		if ( ! headers_sent() ) {
			header( 'Cache-Control: no-store' );
		}

		status_header( 503 );
		exit;
	}

	/**
	 * Leave the checkout out of core's speculation rules, so no press or hover prefetches it.
	 *
	 * WordPress prints the rules for logged-out visitors with pretty permalinks
	 * (wp-includes/speculative-loading.php:26-35) and puts the home path in front of each pattern
	 * itself (:254), so a pattern here starts with a slash, relative to home, and * is a wildcard.
	 * With plain permalinks the checkout's path is the home page's, so nothing is added: the whole
	 * site is never left out.
	 *
	 * @param mixed $paths The path patterns left out so far.
	 * @return array
	 */
	public static function exclude_checkout_from_speculation( $paths ): array {
		$paths = is_array( $paths ) ? $paths : array();
		if ( ! Reign_Settings::is_live() ) {
			return $paths;
		}

		$path = (string) wp_parse_url( wc_get_checkout_url(), PHP_URL_PATH );
		$home = untrailingslashit( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ) );
		if ( '' !== $home && ( $path === $home || 0 === strpos( $path, $home . '/' ) ) ) {
			$path = (string) substr( $path, strlen( $home ) );
		}

		if ( '' === $path || '/' === $path ) {
			return $paths;
		}

		$paths[] = untrailingslashit( $path );
		$paths[] = trailingslashit( $path ) . '*';

		return $paths;
	}

	/**
	 * The session's draft when Reign already paid it and the shopper is still the one who opened it.
	 *
	 * The order is read with Reign_Order_Lookup::fresh(), so a payment another request wrote is seen.
	 *
	 * @return WC_Order|null
	 */
	private static function paid_prior_draft(): ?WC_Order {
		$order = Reign_Order_Lookup::fresh( (int) WC()->session->get( Reign_Keys::WC_SESSION_DRAFT ) );
		if ( null === $order || '' === (string) $order->get_meta( Reign_Keys::META_ORDER_ID ) ) {
			return null;
		}

		return (string) WC()->session->get_customer_id() === (string) $order->get_meta( Reign_Keys::META_WC_SESSION ) ? $order : null;
	}

	/**
	 * The session's order when a completion of it stopped and the shopper is still the one who
	 * opened it.
	 *
	 * Reign_Draft_Order::current() names checkout-draft orders only, and a completion that a
	 * payment hook stopped leaves the order out of checkout-draft, paid on Reign with no Reign order
	 * id, so this reads the order the session names. It is read with Reign_Order_Lookup::fresh(),
	 * so a completion another request finished is seen.
	 *
	 * @return WC_Order|null
	 */
	private static function unfinished_prior_draft(): ?WC_Order {
		$order = Reign_Order_Lookup::fresh( (int) WC()->session->get( Reign_Keys::WC_SESSION_DRAFT ) );
		if ( null === $order || (string) WC()->session->get_customer_id() !== (string) $order->get_meta( Reign_Keys::META_WC_SESSION ) ) {
			return null;
		}

		return Reign_Order_Writer::is_unfinished( $order ) ? $order : null;
	}

	/**
	 * Send the shopper to the session's order when Reign took its payment, so a cart Reign charged
	 * never gets a fresh draft and a second create.
	 *
	 * A paid order is shown. When another plugin's payment hook stopped its completion, the order
	 * waits in pending, out of checkout-draft, and is finished first. A finished order, or one
	 * settled on hold, is shown. An order that stays unfinished is shown only to the cart Reign
	 * charged: a cart that is not empty and holds only products the order holds. Any other cart
	 * checks out as usual, on a fresh draft, so a payment step that keeps failing never closes
	 * every checkout of the session. The unfinished order is left as it is for the event, the
	 * reconciler and the order received page to finish.
	 *
	 * @return bool True once the shopper is sent to the order, false when neither applies.
	 */
	private static function show_charged_order(): bool {
		$paid = self::paid_prior_draft();
		if ( $paid instanceof WC_Order ) {
			self::redirect_to_order( $paid );

			return true;
		}

		$unfinished = self::unfinished_prior_draft();
		if ( ! $unfinished instanceof WC_Order ) {
			return false;
		}

		$answer = Reign_Order_Writer::complete_any( $unfinished, 'takeover' );
		$stored = Reign_Order_Lookup::fresh( $unfinished->get_id() );
		$order  = $stored ? $stored : $unfinished;

		$settled = is_string( $answer ) && in_array( $answer, Reign_Payment_Hold::PAID_ANSWERS, true );
		if ( $settled || ( ! WC()->cart->is_empty() && Reign_Return::cart_matches( WC()->cart, $order ) ) ) {
			self::redirect_to_order( $order );

			return true;
		}

		return false;
	}

	/**
	 * Close the draft's open Reign session before the shopper goes on to the store's checkout, so
	 * the order cannot be paid both there and on Reign.
	 *
	 * Reign_Back::expire_session() takes the order lock itself, so a caller must not hold it
	 * (self::$locked is set): an exit under the lock would leave it held. A paid session sends the
	 * shopper to the order, a payment that may be in flight sends them to the cart under the
	 * payment hold, and a released draft returns, so the caller goes on to the store's checkout.
	 *
	 * @return void
	 */
	private static function settle_open_session() {
		$draft = Reign_Draft_Order::current();
		if ( ! $draft instanceof WC_Order ) {
			return;
		}

		$session_id = $draft->get_meta( Reign_Keys::META_SESSION_ID );
		if ( ! is_string( $session_id ) || '' === $session_id || 'open' !== $draft->get_meta( Reign_Keys::META_SESSION_STATE ) ) {
			return;
		}

		$answer = Reign_Back::expire_session( $draft, $session_id, 'takeover' );
		if ( 'paid' === $answer ) {
			$stored = Reign_Order_Lookup::fresh( $draft->get_id() );
			self::redirect_to_order( $stored ? $stored : $draft );

			return;
		}

		if ( 'held' === $answer ) {
			Reign_Payment_Hold::confirming();
		}
	}

	/**
	 * Send the shopper to an order's order received page, with a signed return token.
	 *
	 * @param WC_Order $order The paid order.
	 * @return void
	 */
	private static function redirect_to_order( WC_Order $order ) {
		wp_safe_redirect( Reign_Payload::success_url( $order, time() + self::SUCCESS_TOKEN_SECONDS ) );
		exit;
	}

	/**
	 * Whether the cart has a fee below zero, which the hosted page cannot sell.
	 *
	 * Fees are read as WC_Cart::get_fees() keeps them (includes/class-wc-cart.php:2313), each with
	 * an amount (includes/class-wc-cart-fees.php:34-41).
	 *
	 * @param WC_Cart $cart A cart whose totals are calculated.
	 * @return bool
	 */
	public static function has_negative_fee( WC_Cart $cart ): bool {
		foreach ( $cart->get_fees() as $fee ) {
			if ( is_object( $fee ) && isset( $fee->amount ) && (float) $fee->amount < 0 ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The times of this session's create attempts within the last ATTEMPT_WINDOW seconds.
	 *
	 * @return int[]
	 */
	private static function attempts(): array {
		$stored = WC()->session->get( Reign_Keys::WC_SESSION_ATTEMPTS );
		$since  = time() - self::ATTEMPT_WINDOW;
		$kept   = array();

		foreach ( is_array( $stored ) ? $stored : array() as $stamp ) {
			if ( is_numeric( $stamp ) && (int) $stamp > $since ) {
				$kept[] = (int) $stamp;
			}
		}

		return $kept;
	}

	/**
	 * Whether this session made MAX_ATTEMPTS creates within the window.
	 *
	 * @return bool
	 */
	private static function throttled(): bool {
		return count( self::attempts() ) >= self::MAX_ATTEMPTS;
	}

	/**
	 * Count a create attempt of this session.
	 *
	 * @return void
	 */
	private static function record_attempt() {
		$attempts   = self::attempts();
		$attempts[] = time();

		WC()->session->set( Reign_Keys::WC_SESSION_ATTEMPTS, $attempts );
	}

	/**
	 * Create the Reign session of the draft and send the shopper on.
	 *
	 * An existing draft is refreshed only under its order lock, the lock the writer, the quote, the
	 * back link and the reconciler take, so a hand-off never rewrites a draft another request is
	 * completing, quoting or reconciling. The draft is read again once the lock is held. No redirect
	 * and no exit sit inside the try: an exit there would skip the finally and leave the lock held,
	 * and the writer answers locked while this request holds it.
	 *
	 * Every way to the store's checkout from here closes the draft's open Reign session first,
	 * once the lock is free, since the expire takes the lock itself. create() answers where to fall
	 * open instead of falling open under the lock.
	 *
	 * @return void
	 */
	private static function hand_off() {
		$lock    = '';
		$token   = false;
		$current = Reign_Draft_Order::current();

		// A completion in another tab can take the draft out of checkout-draft after this request's
		// first checks, and current() then names no draft. They run again here, so a cart Reign
		// charged gets the order and not a fresh draft with a second session.
		if ( ! $current instanceof WC_Order && self::show_charged_order() ) {
			return;
		}

		if ( $current instanceof WC_Order ) {
			$lock  = Reign_Order_Writer::lock_name( $current->get_id() );
			$token = Reign_Lock::acquire( $lock );
			if ( false === $token ) {
				// The lock is another request's, so the expire writes nothing under it.
				self::settle_open_session();
				self::fallback( 'busy', $current, false );

				return;
			}

			self::$locked = $lock;

			// Another request may have completed or closed the draft between the first read and
			// the lock. A completion that landed or stopped sends the shopper to the order, and for
			// a closed draft for_cart() makes a fresh one, which needs no lock.
			$again = Reign_Draft_Order::current();
			if ( ! $again instanceof WC_Order || $again->get_id() !== $current->get_id() ) {
				Reign_Lock::release( $lock, $token );
				self::$locked = '';
				$lock         = '';
				$token        = false;

				if ( self::show_charged_order() ) {
					return;
				}
			}
		}

		$outcome = null;
		$failed  = false;

		try {
			$outcome = self::create();
		} catch ( Throwable $e ) {
			// The class only: a message can carry customer data.
			Reign_Logger::error( 'reign_takeover_failed', array( 'class' => get_class( $e ) ) );
			$outcome = null;
			$failed  = true;
		} finally {
			if ( '' !== $lock ) {
				Reign_Lock::release( $lock, $token );
				self::$locked = '';
			}
		}

		// The lock is free again, so the expire and the fallback can take it to let go of the
		// draft's holds.
		if ( $failed ) {
			self::settle_open_session();
			self::fallback( 'takeover_failed', null, true );

			return;
		}

		if ( ! is_array( $outcome ) ) {
			return;
		}

		if ( isset( $outcome['native'] ) ) {
			$native = $outcome['native'];
			self::settle_open_session();
			self::fallback( $native['reason'], $native['order'], $native['sticky'] );

			return;
		}

		// Reign says a session of this order is paid, so the shopper must not pay again. The order
		// received page retries a completion that does not land here.
		if ( isset( $outcome['paid'] ) ) {
			$order = $outcome['paid'];
			Reign_Order_Writer::complete_any( $order, 'takeover' );
			$stored = Reign_Order_Lookup::fresh( $order->get_id() );
			self::redirect_to_order( $stored ? $stored : $order );

			return;
		}

		if ( isset( $outcome['held'] ) ) {
			$order = $outcome['held'];
			if ( Reign_Payment_Hold::after_conflict( $order, 'takeover' ) ) {
				$stored = Reign_Order_Lookup::fresh( $order->get_id() );
				self::redirect_to_order( $stored ? $stored : $order );

				return;
			}

			Reign_Payment_Hold::confirming();

			return;
		}

		if ( isset( $outcome['url'] ) ) {
			// wp_redirect(), not wp_safe_redirect(): the checkout host is another site, and
			// checked_url() checked it.
			wp_redirect( $outcome['url'], 302, 'Reign.com Checkout' ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect
			exit;
		}
	}

	/**
	 * Build or refresh the draft from the cart and create its Reign session.
	 *
	 * Runs inside hand_off()'s try, under the order lock of an existing draft, so it never falls
	 * back itself: closing an open session takes the lock. A failure answers the store's checkout,
	 * and hand_off() falls back once the lock is free.
	 *
	 * @return array array( 'url' => string ) to send the shopper to Reign, array( 'paid' => WC_Order
	 *               ) when Reign says a session of the draft is complete, array( 'held' => WC_Order )
	 *               when a payment for the draft may be in flight, or array( 'native' => array(
	 *               'reason' => string, 'order' => WC_Order|null, 'sticky' => bool ) ) to leave the
	 *               shopper on the store's checkout.
	 */
	private static function create(): array {
		$draft = Reign_Draft_Order::for_cart( WC()->cart );
		if ( is_wp_error( $draft ) ) {
			// for_cart() already deleted a fresh draft, and the fallback lets go of a kept draft's
			// holds.
			return self::native( 'reign_stock_unavailable' === $draft->get_error_code() ? 'stock_unavailable' : 'draft_failed', null, false );
		}

		$order = $draft['order'];
		$fresh = (bool) $draft['fresh'];

		// A stable expiry keeps the body of a retry byte-equal, so the retry keeps its key.
		$order->update_meta_data( Reign_Keys::META_PRICING_MODE, Reign_Payload::pricing_mode_for( WC()->cart ) );
		$expires = Reign_Payload::token_expiry( (int) Reign_Settings::get( 'expires_minutes' ), (int) $order->get_meta( Reign_Keys::META_IDEM_EXPIRES ) );
		$order->update_meta_data( Reign_Keys::META_IDEM_EXPIRES, $expires );
		$order->save();

		$payload = Reign_Payload::from_order( $order, array( 'token_expires_at' => $expires ) );
		if ( is_wp_error( $payload ) ) {
			return self::fall_open( $order, $fresh, 'payload_failed' );
		}

		$client = Reign_Client::from_settings();
		if ( is_wp_error( $client ) ) {
			return self::fall_open( $order, $fresh, 'not_connected' );
		}

		$key = Reign_Draft_Order::idempotency_key( $order, Reign_Payload::hash( $payload ) );
		self::record_attempt();
		$result = $client->create_session( $payload, $key );

		if ( $result->ok ) {
			$url = self::checked_url( $result->data );
			if ( '' === $url ) {
				Reign_Draft_Order::mark_answered( $order );
				Reign_Logger::error( 'reign_checkout_host_mismatch', array( 'order_id' => $order->get_id() ) );

				return self::fall_open( $order, $fresh, 'host_mismatch' );
			}

			// The CRM expires any earlier open session of the same platform order, so the draft's
			// previous session is superseded. It stays in META_SESSION for the writer.
			Reign_Draft_Order::remember_session( $order, $result->data );
			Reign_Draft_Order::mark_answered( $order );
			Reign_Logger::info(
				'reign_checkout_session_created',
				array(
					'order_id'     => $order->get_id(),
					'session_id'   => (string) $result->data['id'],
					'pricing_mode' => (string) $order->get_meta( Reign_Keys::META_PRICING_MODE ),
				)
			);
			do_action( Reign_Keys::ACTION_SESSION_CREATED, $order, array_diff_key( $result->data, array( 'url' => true ) ) );

			return array( 'url' => $url );
		}

		// A session of this order is paid. The Problem names no session and its detail is never
		// parsed: the writer reads the sessions stored on the draft, newest first. A draft with no
		// stored session has nothing the writer could finish, so a hold would come back at every
		// press and the shopper could never check out; it falls open instead.
		if ( 'CHECKOUT_SESSION_COMPLETE' === $result->code ) {
			Reign_Draft_Order::mark_answered( $order );
			$sessions = $order->get_meta( Reign_Keys::META_SESSION, false );
			if ( ! empty( $sessions ) ) {
				return array( 'paid' => $order );
			}

			Reign_Logger::error( 'reign_session_complete_without_session', array( 'order_id' => $order->get_id() ) );

			return self::fall_open( $order, $fresh, 'complete_without_session' );
		}

		// A payment may be under way: the draft keeps its holds and the shopper stays off the
		// store's checkout. The gateway answers a repeated key with the same 409, so the attempt is
		// answered and the retry after the minute gets a new key.
		if ( Reign_Payment_Hold::is_conflict( $result ) ) {
			Reign_Draft_Order::mark_answered( $order );

			return array( 'held' => $order );
		}

		// Nobody knows whether Reign replaced the open session with a new one the shopper may be
		// paying, so the store's checkout stays closed as for a payment in flight, and the holds
		// stay for the payment that may be under way. After a timeout or a lost connection the key
		// stays pending, so the press after the hold replays the same create. The gateway keeps an
		// OUTCOME_UNKNOWN under its key and answers the same key with it again, so that attempt is
		// answered and the press after the hold sends a new key.
		//
		// The hold is kept once for each open session. The press after it falls open: hand_off()
		// expires the session first, and a Reign that can still answer says the session is complete
		// (the order is shown) or answers a 409 (held again), so only a Reign that cannot answer at
		// all sends the shopper to the store's checkout.
		if ( 'open' === $order->get_meta( Reign_Keys::META_SESSION_STATE ) && in_array( (string) $result->code, array( 'reign_timeout', 'reign_transport', 'OUTCOME_UNKNOWN' ), true ) ) {
			if ( 'OUTCOME_UNKNOWN' === $result->code ) {
				Reign_Draft_Order::mark_answered( $order );
			}

			Reign_Logger::warning(
				'reign_session_create_unknown',
				array(
					'order_id'   => $order->get_id(),
					'code'       => $result->code,
					'status'     => $result->status,
					'request_id' => $result->request_id,
				)
			);

			$session_id = (string) $order->get_meta( Reign_Keys::META_SESSION_ID );
			if ( '' !== $session_id && $session_id === (string) $order->get_meta( Reign_Keys::META_UNKNOWN_HELD ) ) {
				return self::fall_open( $order, $fresh, 'reign_timeout' === $result->code ? 'create_timeout' : 'create_failed' );
			}

			// The marker is saved here, under the order lock hand_off() holds for a kept draft.
			$order->update_meta_data( Reign_Keys::META_UNKNOWN_HELD, $session_id );
			$order->save();

			return array( 'held' => $order );
		}

		// A retry of the same body reuses a key Reign did not answer.
		if ( ! $result->retryable ) {
			Reign_Draft_Order::mark_answered( $order );
		}

		Reign_Logger::warning(
			'reign_session_create_failed',
			array(
				'order_id'   => $order->get_id(),
				'code'       => $result->code,
				'status'     => $result->status,
				'request_id' => $result->request_id,
				'retryable'  => $result->retryable,
			)
		);

		// A timeout is an unknown answer, never a refusal: the key stays pending, and the next
		// create reuses it, so the CRM supersedes any session the lost answer made.
		return self::fall_open( $order, $fresh, 'reign_timeout' === $result->code ? 'create_timeout' : 'create_failed' );
	}

	/**
	 * Answer the store's checkout for a draft the create did not hand off.
	 *
	 * A kept draft whose Reign session is open keeps its holds: once the lock is free,
	 * Reign_Back::expire_session() lets go of them, unless a payment of that session may be in
	 * flight. A fresh draft, or a kept one with no open session, lets go of them here.
	 *
	 * @param WC_Order $order  The draft.
	 * @param bool     $fresh  Whether this request created it.
	 * @param string   $reason Why the shopper stays.
	 * @return array The native answer of create(), sticky, about the kept draft or about none.
	 */
	private static function fall_open( WC_Order $order, $fresh, $reason ): array {
		if ( $fresh || 'open' !== $order->get_meta( Reign_Keys::META_SESSION_STATE ) ) {
			self::abandon( $order, $fresh );
		}

		return self::native( $reason, $fresh ? null : $order, true );
	}

	/**
	 * The answer of create() that leaves the shopper on the store's checkout.
	 *
	 * @param string        $reason Why the shopper stays.
	 * @param WC_Order|null $order  The kept draft the fallback is about, or null.
	 * @param bool          $sticky Whether the session stays on the store's checkout for a while.
	 * @return array
	 */
	private static function native( $reason, $order, $sticky ): array {
		return array(
			'native' => array(
				'reason' => (string) $reason,
				'order'  => $order instanceof WC_Order ? $order : null,
				'sticky' => (bool) $sticky,
			),
		);
	}

	/**
	 * Let go of a draft the create did not hand off: a fresh draft is deleted, a kept draft lets go
	 * of its holds.
	 *
	 * The store's checkout counts other orders' holds against the shopper
	 * (WC_Cart::check_cart_item_stock(), includes/class-wc-cart.php:882-928), so a kept draft must
	 * not keep holding stock.
	 *
	 * @param WC_Order $order The draft.
	 * @param bool     $fresh Whether this request created it.
	 * @return void
	 */
	private static function abandon( WC_Order $order, $fresh ) {
		if ( $fresh ) {
			Reign_Draft_Order::discard_fresh( $order );
		} else {
			Reign_Draft_Order::release( $order );
		}
	}

	/**
	 * The hosted page's URL of a created session, when it may be followed.
	 *
	 * The session id must have Reign's form, its expiry must read as a time, and the URL must be
	 * https on the exchange's checkout host, with no user, no password and no port, 443 included.
	 *
	 * @param array $data The created session.
	 * @return string The URL, or '' when anything is off.
	 */
	public static function checked_url( array $data ): string {
		foreach ( array( 'id', 'url', 'expiresAt' ) as $field ) {
			if ( ! isset( $data[ $field ] ) || ! is_string( $data[ $field ] ) ) {
				return '';
			}
		}

		if ( 1 !== preg_match( Reign_Client::SESSION_ID_PATTERN, $data['id'] ) || false === strtotime( $data['expiresAt'] ) ) {
			return '';
		}

		$parts = wp_parse_url( $data['url'] );
		if ( ! is_array( $parts ) || ! isset( $parts['scheme'], $parts['host'] ) || 'https' !== $parts['scheme'] ) {
			return '';
		}

		if ( array_key_exists( 'user', $parts ) || array_key_exists( 'pass', $parts ) || array_key_exists( 'port', $parts ) ) {
			return '';
		}

		$expected = (string) Reign_Settings::get( 'checkout_host' );
		if ( '' === $expected || ! hash_equals( $expected, strtolower( (string) $parts['host'] ) ) ) {
			return '';
		}

		return $data['url'];
	}

	/**
	 * Let go of the stock and coupon holds of the session's draft, before the shopper reaches the
	 * store's checkout, which counts other orders' holds against the shopper.
	 *
	 * The holds are let go only under the draft's order lock: this request's own, or one taken
	 * here. While another request holds the lock it owns the draft, so the holds stay until the
	 * next checkout visit; letting go without the lock could undo a quote's coupon hold.
	 *
	 * @return void
	 */
	private static function release_draft() {
		if ( ! isset( WC()->session ) ) {
			return;
		}

		$draft = Reign_Draft_Order::current();
		if ( ! $draft instanceof WC_Order ) {
			return;
		}

		$lock = Reign_Order_Writer::lock_name( $draft->get_id() );
		if ( $lock === self::$locked ) {
			Reign_Draft_Order::release( $draft );

			return;
		}

		$token = Reign_Lock::acquire( $lock );
		if ( false === $token ) {
			return;
		}

		try {
			$draft = Reign_Draft_Order::current();
			if ( $draft instanceof WC_Order && Reign_Order_Writer::lock_name( $draft->get_id() ) === $lock ) {
				Reign_Draft_Order::release( $draft );
			}
		} finally {
			Reign_Lock::release( $lock, $token );
		}
	}

	/**
	 * Leave the shopper on the store's checkout: let go of the draft's holds, count the fallback
	 * and, when sticky, keep this session on the store's checkout for NATIVE_SECONDS.
	 *
	 * The count is kept in OPTION_FALLBACKS, never autoloaded, as array( 'counts' => array( reason
	 * => int ), 'last_reason' => string, 'last_at' => int ).
	 *
	 * @param string        $reason Why the shopper stays.
	 * @param WC_Order|null $order  The kept draft the fallback is about, or null.
	 * @param bool          $sticky Whether the session stays on the store's checkout for a while.
	 * @return void
	 */
	public static function fallback( $reason, $order, $sticky ) {
		$reason = (string) $reason;

		self::release_draft();

		$stored = get_option( Reign_Keys::OPTION_FALLBACKS );
		$counts = array();
		if ( is_array( $stored ) && isset( $stored['counts'] ) && is_array( $stored['counts'] ) ) {
			foreach ( $stored['counts'] as $name => $count ) {
				$counts[ (string) $name ] = (int) $count;
			}
		}

		$counts[ $reason ] = ( isset( $counts[ $reason ] ) ? $counts[ $reason ] : 0 ) + 1;
		update_option(
			Reign_Keys::OPTION_FALLBACKS,
			array(
				'counts'      => $counts,
				'last_reason' => $reason,
				'last_at'     => time(),
			),
			false
		);

		if ( $sticky && isset( WC()->session ) ) {
			WC()->session->set( Reign_Keys::WC_SESSION_NATIVE_UNTIL, time() + self::NATIVE_SECONDS );
		}

		$order = $order instanceof WC_Order ? $order : null;
		Reign_Logger::info(
			'reign_checkout_fallback',
			array(
				'reason'   => $reason,
				'order_id' => null === $order ? 0 : $order->get_id(),
			)
		);
		do_action( Reign_Keys::ACTION_FALLBACK, $reason, $order );
	}
}
