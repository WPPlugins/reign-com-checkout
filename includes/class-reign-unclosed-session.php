<?php
/**
 * The store's checkout asks Reign again before it takes an order from a shopper whose Reign session
 * may still be paid.
 *
 * When the takeover sends a shopper with an open Reign session on to the store's own checkout, it
 * first expires the draft's session (Reign_Back::expire_session()). An expire that gets no answer,
 * or a refusal other than the answers that settle the session, leaves the session open at Reign,
 * and the hosted checkout, still open in another tab, can pay it. The shopper still goes on to the
 * store's checkout, and the session is remembered in their WooCommerce session. Before either of
 * WooCommerce's checkouts takes an order from that shopper (the classic one before it creates the
 * order, the Store API one before payment), the expire is sent again:
 *
 *  - Reign confirms the session closed: the order goes on, and the session is forgotten.
 *  - Reign answers that the session is paid: the payment is recorded on the draft, a cart that
 *    holds nothing the draft does not is emptied, as the return from a paid Reign checkout empties
 *    it, and the shopper is told, once.
 *  - A payment on the session may be in flight: the payment hold starts, and the shopper is asked
 *    to wait a minute.
 *  - Any other answer, or none: the order is refused with a message to try again, and nothing is
 *    charged, so the cart is never paid both on Reign and on the store.
 *
 * Before the takeover opens a new Reign session for that shopper's cart, the expire is sent again
 * too (before_new_session()). Reign's create closes an open session of the same order, but a fresh
 * draft is a new order, whose session would open beside it. A paid session is told once, and until
 * Reign settles a session the shopper stays on the store's checkout, which refuses the order.
 *
 * The takeover closes the draft's open session only on a checkout page it runs on. A store that
 * disconnected or switched Reign.com Checkout off, or a store checkout page opened before the shopper went
 * on to Reign, would take the order with no expire sent while the hosted tab can still pay. So before
 * either checkout takes an order, the shopper's own draft session is remembered too while it is open
 * and inside its bound, and asked about as above (remember_open_draft()).
 *
 * Reign's event can record the payment of the shopper's own draft before they come back through the
 * order received page, which alone forgets the draft and empties the cart Reign charged. The takeover
 * sends such a shopper to their paid order (Reign_Takeover::show_charged_order()). Where it does not
 * run, the store's checkout refuses the order as paid without asking (paid_own_draft()). Once either
 * checkout tells the shopper the cart is paid, their session forgets the paid draft as the order
 * received page does, so they are told once and their next order goes on.
 *
 * Reign takes no payment for a session past its expiry, so a remembered session is forgotten without
 * asking once its expiry and EXPIRY_MARGIN have passed, and only then: a session that may still be
 * paid is never dropped to make room. With no connection the plugin cannot ask, but a disconnect does
 * not close the session at Reign and the hosted checkout can still pay it, so the order is refused as
 * unclosed until the session's bound passes. Logs carry ids and reasons only.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Reign_Unclosed_Session {

	/**
	 * Seconds past a session's expiry before the store's checkout takes it as closed. Reign holds a
	 * session for a payment only while it is open and unexpired, and the hold lasts 900 seconds
	 * (PAYMENT_HOLD_SECONDS in Reign's checkout), so a charge can land up to 15 minutes past the
	 * expiry; 5 minutes more cover clocks that disagree.
	 */
	const EXPIRY_MARGIN = 1200;

	/** The error code each refusal of the Store API checkout carries. */
	const CODES = array(
		'paid'     => 'reign_order_paid',
		'held'     => 'reign_payment_in_flight',
		'unclosed' => 'reign_session_unclosed',
	);

	/**
	 * Remember a session of the draft that Reign did not confirm closed.
	 *
	 * The draft gives the expiry of its current session only. A session remembered before keeps its
	 * bound when the draft does not give its expiry, so asking again never moves the bound.
	 *
	 * @param WC_Order $order      The draft.
	 * @param string   $session_id The session.
	 * @return void
	 */
	public static function remember( WC_Order $order, $session_id ) {
		if ( ! isset( WC()->session ) || ! is_string( $session_id ) || '' === $session_id ) {
			return;
		}

		// Only a mark past its bound is dropped, since Reign can no longer take its payment.
		$marks = array();
		$until = 0;
		foreach ( self::marks() as $mark ) {
			if ( $mark['session_id'] === $session_id ) {
				$until = $mark['until'];
			} elseif ( time() <= $mark['until'] ) {
				$marks[] = $mark;
			}
		}

		$expires = (string) $order->get_meta( Reign_Keys::META_SESSION_ID ) === $session_id
			? (int) $order->get_meta( Reign_Keys::META_SESSION_EXPIRES_AT )
			: 0;
		if ( $expires > 0 ) {
			$until = $expires + self::EXPIRY_MARGIN;
		} elseif ( $until <= 0 ) {
			// An expiry the draft does not hold is bounded by the longest a session can live.
			$until = time() + Reign_Settings::EXPIRES_MAX * MINUTE_IN_SECONDS + self::EXPIRY_MARGIN;
		}

		$marks[] = array(
			'order_id'   => $order->get_id(),
			'session_id' => $session_id,
			'until'      => $until,
		);

		self::save( $marks );
	}

	/**
	 * Forget the remembered sessions of an order, or one of them.
	 *
	 * @param int         $order_id   The draft's id.
	 * @param string|null $session_id The session to forget, or null for every session of the order.
	 * @return bool Whether a session was remembered.
	 */
	public static function forget( $order_id, $session_id = null ): bool {
		$kept   = array();
		$forgot = false;
		foreach ( self::marks() as $mark ) {
			if ( $mark['order_id'] === (int) $order_id && ( null === $session_id || $mark['session_id'] === (string) $session_id ) ) {
				$forgot = true;
			} else {
				$kept[] = $mark;
			}
		}

		if ( $forgot ) {
			self::save( $kept );
		}

		return $forgot;
	}

	/**
	 * The sessions this shopper's WooCommerce session remembers.
	 *
	 * @return array[] Each array( 'order_id' => int, 'session_id' => string, 'until' => int ), oldest first.
	 */
	public static function marks(): array {
		if ( ! isset( WC()->session ) ) {
			return array();
		}

		$stored = WC()->session->get( Reign_Keys::WC_SESSION_UNCLOSED );
		if ( ! is_array( $stored ) ) {
			return array();
		}

		$marks = array();
		foreach ( $stored as $mark ) {
			if ( is_array( $mark )
				&& isset( $mark['order_id'], $mark['session_id'], $mark['until'] )
				&& (int) $mark['order_id'] > 0
				&& is_string( $mark['session_id'] )
				&& '' !== $mark['session_id'] ) {
				$marks[] = array(
					'order_id'   => (int) $mark['order_id'],
					'session_id' => $mark['session_id'],
					'until'      => (int) $mark['until'],
				);
			}
		}

		return $marks;
	}

	/**
	 * Ask Reign about each remembered session before the store's checkout takes an order, or before
	 * the takeover opens a new session.
	 *
	 * The first session that is not settled answers for all, so a shopper waits on one expire at most.
	 *
	 * @param string $event The log event when a session is not settled.
	 * @return string clear when the store's checkout may take the order; paid when Reign took the
	 *                payment of a remembered draft; held when a payment may be in flight; unclosed
	 *                while Reign does not confirm a session closed.
	 */
	public static function settle( $event = 'reign_store_order_refused' ): string {
		$marks = self::marks();
		if ( empty( $marks ) ) {
			return 'clear';
		}

		foreach ( $marks as $mark ) {
			$state = self::settle_one( $mark );
			if ( 'clear' !== $state ) {
				Reign_Logger::warning(
					(string) $event,
					array(
						'order_id' => $mark['order_id'],
						'reason'   => $state,
					)
				);

				return $state;
			}
		}

		return 'clear';
	}

	/**
	 * Settle the remembered sessions before the takeover opens a new Reign session for the cart.
	 *
	 * A remembered session can still be paid in its hosted tab, and a fresh draft's session would open
	 * beside it, so no new session is opened while one is not settled. A paid session is told once,
	 * and its cart is emptied as at the store's checkout.
	 *
	 * @return string clear when the takeover may open a new session, or paid, held or unclosed, as
	 *                settle() answers.
	 */
	public static function before_new_session(): string {
		if ( empty( self::marks() ) ) {
			return 'clear';
		}

		$state = self::settle( 'reign_takeover_held_back' );
		if ( 'paid' === $state ) {
			$text = self::refusal_text( 'paid' );
			if ( ! wc_has_notice( $text, 'notice' ) ) {
				wc_add_notice( $text, 'notice' );
			}
		}

		return $state;
	}

	/**
	 * Refuse an order from the store's classic checkout while the shopper's own draft is paid, or a
	 * remembered session, or the draft's own session that is still open, is not settled.
	 *
	 * WC_Checkout::process_checkout() fires woocommerce_checkout_process before it validates and
	 * creates the order, and creates it only when the session holds no error notice
	 * (includes/class-wc-checkout.php:1392 and :1423). An order another check refused already is not
	 * asked about.
	 *
	 * @return void
	 */
	public static function refuse_classic_checkout() {
		if ( wc_notice_count( 'error' ) > 0 ) {
			return;
		}

		$text = self::refusal_text( self::settle_before_store_order() );
		if ( '' !== $text ) {
			wc_add_notice( $text, 'error' );
		}
	}

	/**
	 * Refuse an order from the store's block checkout while the shopper's own draft is paid, or a
	 * remembered session, or the draft's own session that is still open, is not settled.
	 *
	 * The Store API fires woocommerce_store_api_checkout_update_order_from_request before payment when
	 * the shopper places the order (src/StoreApi/Utilities/CheckoutTrait.php:254), and also on the
	 * block checkout's PUT updates of its draft, which take no payment
	 * (src/StoreApi/Routes/V1/Checkout.php, get_route_update_response()), so only a POST asks.
	 *
	 * @param WC_Order        $order   The order the checkout is filling.
	 * @param WP_REST_Request $request The checkout request.
	 * @return void
	 * @throws \Automattic\WooCommerce\StoreApi\Exceptions\RouteException While a session is not settled.
	 */
	public static function refuse_blocks_checkout( $order, $request ) {
		unset( $order );

		if ( $request instanceof WP_REST_Request && 'POST' !== $request->get_method() ) {
			return;
		}

		$state = self::settle_before_store_order();
		$text  = self::refusal_text( $state );
		if ( '' !== $text ) {
			throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException( esc_html( self::CODES[ $state ] ), esc_html( $text ), 409 );
		}
	}

	/**
	 * Settle the shopper's Reign checkout before the store's checkout takes an order.
	 *
	 * A draft whose payment Reign's event recorded answers paid without asking. Otherwise the draft's
	 * own open session is remembered and every remembered session is settled. Once the answer is
	 * paid, the session forgets its paid draft as the order received page does
	 * (Reign_Return::forget_paid_draft()), so the shopper is told once and the draft is never
	 * answered paid again.
	 *
	 * @return string clear, paid, held or unclosed, as settle() answers.
	 */
	private static function settle_before_store_order(): string {
		$paid = self::paid_own_draft();
		if ( $paid instanceof WC_Order ) {
			Reign_Logger::warning(
				'reign_store_order_refused',
				array(
					'order_id' => $paid->get_id(),
					'reason'   => 'paid',
				)
			);
			$state = 'paid';
		} else {
			self::remember_open_draft();
			$state = self::settle();

			// A paid answer for the draft's own session recorded the payment on the draft.
			$paid = 'paid' === $state ? self::paid_own_draft() : null;
		}

		if ( $paid instanceof WC_Order ) {
			Reign_Return::forget_paid_draft( $paid );
		}

		return $state;
	}

	/**
	 * The session's draft when Reign's payment is recorded on it and the shopper is still the one who
	 * opened it, read as Reign_Takeover::paid_prior_draft() reads it.
	 *
	 * Reign_Draft_Order::current() names unpaid drafts only, so this reads the order the session
	 * names, with Reign_Order_Lookup::fresh(), so a payment another request wrote is seen.
	 *
	 * @return WC_Order|null
	 */
	private static function paid_own_draft(): ?WC_Order {
		if ( ! isset( WC()->session ) ) {
			return null;
		}

		$order = Reign_Order_Lookup::fresh( (int) WC()->session->get( Reign_Keys::WC_SESSION_DRAFT ) );
		if ( null === $order || '' === (string) $order->get_meta( Reign_Keys::META_ORDER_ID ) ) {
			return null;
		}

		return (string) WC()->session->get_customer_id() === (string) $order->get_meta( Reign_Keys::META_WC_SESSION ) ? $order : null;
	}

	/**
	 * Remember the shopper's own draft session while it is open and inside its bound, unless it is
	 * remembered already.
	 *
	 * The takeover expires the draft's open session before the store's checkout renders
	 * (Reign_Takeover::settle_open_session()), and the draft then records the close or the session is
	 * remembered. A checkout that takes an order with the session still open never passed there: the
	 * store disconnected or switched Reign.com Checkout off, or its checkout page was open before the
	 * shopper went on to Reign. The bound is a mark's: the session's expiry plus EXPIRY_MARGIN. A
	 * session whose expiry the draft does not hold is left alone, since it has no bound to keep.
	 *
	 * @return void
	 */
	private static function remember_open_draft() {
		if ( ! isset( WC()->session ) || ! WC()->session->get( Reign_Keys::WC_SESSION_DRAFT ) ) {
			return;
		}

		$draft = Reign_Draft_Order::current();
		if ( null === $draft || 'open' !== $draft->get_meta( Reign_Keys::META_SESSION_STATE ) ) {
			return;
		}

		$session_id = $draft->get_meta( Reign_Keys::META_SESSION_ID );
		$expires    = (int) $draft->get_meta( Reign_Keys::META_SESSION_EXPIRES_AT );
		if ( ! is_string( $session_id ) || '' === $session_id || $expires <= 0 || time() > $expires + self::EXPIRY_MARGIN || self::remembers( $session_id ) ) {
			return;
		}

		self::remember( $draft, $session_id );
	}

	/**
	 * Settle one remembered session.
	 *
	 * A session past its bound, or of a draft that is gone, is forgotten. A draft that records Reign's
	 * payment is paid. Otherwise the expire is sent again, unless the minute of a payment hold for the
	 * draft stands, or the store has no client to send it with, which leaves the session unclosed:
	 * Reign_Back::expire_session() forgets the session when Reign confirms it closed or paid, and
	 * remembers it when Reign does not.
	 *
	 * @param array $mark A mark of marks().
	 * @return string clear, paid, held or unclosed, as settle() answers.
	 */
	private static function settle_one( array $mark ): string {
		if ( time() > $mark['until'] ) {
			self::forget( $mark['order_id'], $mark['session_id'] );

			return 'clear';
		}

		$order = Reign_Order_Lookup::fresh( $mark['order_id'] );
		if ( null === $order ) {
			self::forget( $mark['order_id'] );

			return 'clear';
		}

		if ( '' === (string) $order->get_meta( Reign_Keys::META_ORDER_ID ) ) {
			// Within the minute of a payment hold no second expire is sent.
			if ( Reign_Payment_Hold::stands( $order->get_id() ) ) {
				return 'held';
			}

			// Without a client the session cannot be closed, and Reign_Back::expire_session()
			// remembers nothing then, so the mark stays and the order is refused.
			if ( is_wp_error( Reign_Client::from_settings() ) ) {
				return 'unclosed';
			}

			$answer = Reign_Back::expire_session( $order, $mark['session_id'], 'takeover' );
			if ( 'held' === $answer ) {
				return 'held';
			}

			if ( 'paid' !== $answer ) {
				return self::remembers( $mark['session_id'] ) ? 'unclosed' : 'clear';
			}
		}

		// Reign took the cart's payment, so the store's checkout does what the return from it does.
		self::forget( $order->get_id() );
		self::empty_paid_cart( $order );

		return 'paid';
	}

	/**
	 * Whether a session is still remembered.
	 *
	 * @param string $session_id The session.
	 * @return bool
	 */
	private static function remembers( $session_id ): bool {
		foreach ( self::marks() as $mark ) {
			if ( $mark['session_id'] === $session_id ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Empty the cart when it holds nothing the paid draft does not, as the return from a paid Reign
	 * checkout does, so pressing Place order again does not pay for the same cart a second time.
	 *
	 * @param WC_Order $order The paid draft.
	 * @return void
	 */
	private static function empty_paid_cart( WC_Order $order ) {
		$stored = Reign_Order_Lookup::fresh( $order->get_id() );
		$paid   = $stored instanceof WC_Order ? $stored : $order;
		if ( WC()->cart instanceof WC_Cart && ! WC()->cart->is_empty() && Reign_Return::cart_matches( WC()->cart, $paid ) ) {
			WC()->cart->empty_cart();
		}
	}

	/**
	 * Store the marks, or forget them all.
	 *
	 * @param array[] $marks The marks to keep.
	 * @return void
	 */
	private static function save( array $marks ) {
		WC()->session->set( Reign_Keys::WC_SESSION_UNCLOSED, empty( $marks ) ? null : array_values( $marks ) );
	}

	/**
	 * What the shopper is told when the store's checkout refuses the order.
	 *
	 * @param string $state An answer of settle().
	 * @return string The notice, or '' when the order may go on.
	 */
	private static function refusal_text( $state ): string {
		if ( 'paid' === $state ) {
			return __( 'This cart is already paid on your Reign checkout. Check your email for the order confirmation.', 'reign-com-checkout' );
		}

		if ( 'held' === $state ) {
			return Reign_Payment_Hold::confirming_text();
		}

		if ( 'unclosed' === $state ) {
			return __( 'We could not confirm that your Reign checkout is closed, so this order was not placed and you were not charged. Please wait a minute, then try again.', 'reign-com-checkout' );
		}

		return '';
	}
}
