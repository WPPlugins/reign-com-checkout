<?php
/**
 * Answers the events Reign delivers to POST reign/v1/events, once the route's permission check has
 * verified the signature.
 *
 * checkout_session.completed completes the session's order through the order writer, then mirrors
 * the session's refunds. refund.succeeded mirrors the refunds of the order a Reign order paid, a
 * checkout's order or a renewal's. subscription.renewed records a paid renewal through
 * Reign_Renewals: a paid WooCommerce order when the renewal asks for a store order, a note on the
 * subscription's first order when it does not, nothing when Reign answers its read with NOT_FOUND. Then
 * it mirrors the refunds of the renewal's order, as checkout_session.completed does for its order,
 * but answers a mirror that fails with a retry: the refund's own event was answered for good when
 * it found no order.
 * subscription.created stores the subscription on the order that started it, and
 * subscription.renewal_failed and subscription.canceled are noted on that order. Any other type is
 * acknowledged and changes nothing.
 *
 * A delivery is remembered only after it succeeded. A failure answers 503 and stays unremembered,
 * so Reign's next attempt runs it again, while a delivery seen before answers 200 with no work. The
 * replay key comes from the signature, because nothing signs the delivery id.
 *
 * Logs carry event types, ids, amounts and outcomes, never a body, a header or a buyer field.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Reign_Events {

	/** A Reign checkout session id. */
	const SESSION_PATTERN = '/\Achs_[a-z2-7]{26}\z/';

	/** A Reign order id. */
	const ORDER_PATTERN = '/\Aord_[a-z2-7]{26}\z/';

	/** A Reign event id, checked before it goes into a log. */
	const EVENT_ID_PATTERN = '/\Aevt_[a-z2-7]{26}\z/';

	/** A Reign subscription id. */
	const SUBSCRIPTION_PATTERN = '/\Asub_[a-z2-7]{26}\z/';

	/** The subscription types that are noted on the order holding the subscription, besides subscription.renewed. */
	const SUBSCRIPTION_TYPES = array( 'subscription.created', 'subscription.renewal_failed', 'subscription.canceled' );

	/**
	 * Answer one delivery.
	 *
	 * @param WP_REST_Request $request The request, its signature verified.
	 * @return WP_REST_Response|WP_Error 200 once the delivery succeeded or when it was seen before,
	 *                                   400 for an event that cannot be read, 503 for one to send again.
	 */
	public static function handle( WP_REST_Request $request ) {
		$event = json_decode( (string) $request->get_body(), true );
		if ( ! self::readable( $event ) ) {
			return self::malformed();
		}

		$key = Reign_Rest::replay_key( $request );
		if ( '' !== $key && Reign_Rest::delivery_seen( $key ) ) {
			return self::response(
				array(
					'received'  => true,
					'duplicate' => true,
				)
			);
		}

		$type   = $event['type'];
		$object = $event['data']['object'];

		if ( 'checkout_session.completed' === $type ) {
			$outcome = self::completed( $object );
		} elseif ( 'refund.succeeded' === $type ) {
			$outcome = self::refunded( $object );
		} elseif ( 'subscription.renewed' === $type ) {
			$outcome = self::renewed( $object );
		} elseif ( in_array( $type, self::SUBSCRIPTION_TYPES, true ) ) {
			$outcome = self::subscription( $type, $object );
		} else {
			$outcome = array( 'result' => 'ignored' );
		}

		// A failure stays unremembered, so Reign's next attempt runs it again.
		if ( is_wp_error( $outcome ) ) {
			return $outcome;
		}

		if ( '' !== $key ) {
			Reign_Rest::remember_delivery( $key );
		}

		Reign_Logger::info(
			'woo_event_delivered',
			array(
				'type'        => $type,
				'result'      => $outcome['result'],
				'event_id'    => self::event_id( $event ),
				'delivery_id' => Reign_Rest::delivery_id( $request ),
			)
		);

		return self::response( array_merge( array( 'received' => true ), $outcome ) );
	}

	/**
	 * Whether a decoded body has the shape of an event: object event, a type, and an object in data.
	 *
	 * @param mixed $event The decoded body.
	 * @return bool
	 */
	private static function readable( $event ): bool {
		return is_array( $event )
			&& isset( $event['object'], $event['type'], $event['data'] )
			&& 'event' === $event['object']
			&& is_string( $event['type'] )
			&& '' !== $event['type']
			&& is_array( $event['data'] )
			&& isset( $event['data']['object'] )
			&& is_array( $event['data']['object'] );
	}

	/**
	 * Complete the order of a session Reign reports complete, then mirror the session's refunds.
	 *
	 * @param array $object The event's data.object, a checkout session.
	 * @return array|WP_Error The outcome, or the error to answer.
	 */
	private static function completed( array $object ) {
		$session_id = isset( $object['id'] ) ? $object['id'] : null;
		if ( ! is_string( $session_id ) || 1 !== preg_match( self::SESSION_PATTERN, $session_id ) ) {
			return self::malformed();
		}

		$order = Reign_Order_Lookup::by_session( $session_id );
		if ( null === $order ) {
			Reign_Logger::warning( 'woo_event_unknown_session', array( 'session_id' => $session_id ) );

			return array( 'result' => 'unknown_session' );
		}

		$result = Reign_Order_Writer::complete( $order, $session_id, 'event' );
		if ( is_wp_error( $result ) || 'open' === $result || 'locked' === $result ) {
			$why = is_wp_error( $result ) ? $result->get_error_code() : $result;
			Reign_Logger::warning(
				'woo_event_retry',
				array(
					'session_id' => $session_id,
					'result'     => $why,
				)
			);

			return self::retry( $why );
		}

		// Reign can book a refund before this event arrives, and the other paths that complete an
		// order record no refund, so an order this event finds paid or puts on hold mirrors them as
		// well. A held order carries the paid session too, which is all the mirror reads.
		if ( in_array( $result, array( 'paid', 'already_paid', 'on_hold' ), true ) ) {
			$mirrored = Reign_Refunds::mirror( $order );
			if ( is_wp_error( $mirrored ) ) {
				Reign_Logger::warning(
					'woo_event_refunds_not_mirrored',
					array(
						'session_id' => $session_id,
						'order_id'   => (int) $order->get_id(),
						'code'       => $mirrored->get_error_code(),
					)
				);
			}
		}

		return array( 'result' => $result );
	}

	/**
	 * Mirror the refunds of the order a Reign order paid.
	 *
	 * @param array $object The event's data.object, a refund.
	 * @return array|WP_Error The outcome, or the error to answer.
	 */
	private static function refunded( array $object ) {
		$reign_order_id = isset( $object['orderId'] ) ? $object['orderId'] : null;
		if ( ! is_string( $reign_order_id ) || 1 !== preg_match( self::ORDER_PATTERN, $reign_order_id ) ) {
			return self::malformed();
		}

		$order = Reign_Order_Lookup::by_reign_order( $reign_order_id );
		if ( null === $order ) {
			Reign_Logger::warning( 'woo_event_unknown_order', array( 'reign_order_id' => $reign_order_id ) );

			return array( 'result' => 'unknown_order' );
		}

		$count = Reign_Refunds::mirror( $order );
		if ( is_wp_error( $count ) ) {
			Reign_Logger::warning(
				'woo_event_retry',
				array(
					'reign_order_id' => $reign_order_id,
					'order_id'       => (int) $order->get_id(),
					'result'         => $count->get_error_code(),
				)
			);

			return self::retry( $count->get_error_code() );
		}

		return array(
			'result' => 'recorded',
			'count'  => $count,
		);
	}

	/**
	 * Record a paid renewal: a paid order when it asks for a store order, a note when it does not.
	 * Then mirror the refunds of the renewal's order.
	 *
	 * @param array $object The event's data.object, a subscription whose orderId is the renewal's Reign order.
	 * @return array|WP_Error The outcome, or the error to answer.
	 */
	private static function renewed( array $object ) {
		$reign_order_id = isset( $object['orderId'] ) ? $object['orderId'] : null;
		if ( ! is_string( $reign_order_id ) || 1 !== preg_match( self::ORDER_PATTERN, $reign_order_id ) ) {
			return self::malformed();
		}

		$result = Reign_Renewals::renewed( $reign_order_id );
		if ( is_wp_error( $result ) ) {
			Reign_Logger::warning(
				'woo_event_retry',
				array(
					'reign_order_id' => $reign_order_id,
					'result'         => $result->get_error_code(),
				)
			);

			return self::retry( $result->get_error_code() );
		}

		// Reign can book a refund of a renewal before this event writes the renewal's order, and that
		// refund's refund.succeeded then finds no order and is answered for good. So the order this
		// event writes, puts on hold or finds recorded mirrors the renewal's refunds as well, from a
		// read made once the order exists. A mirror that fails is answered with a retry, because that
		// refund's own event will not come again: Reign sends this event again, and the order it then
		// finds recorded mirrors again. Reign_Renewals::renewed() has released the renewal's lock
		// by now, so the refunds lock is never taken under it.
		if ( in_array( $result, array( 'created', 'on_hold', 'already_recorded' ), true ) ) {
			$mirrored = self::mirror_renewal( $reign_order_id );
			if ( is_wp_error( $mirrored ) ) {
				return self::retry( $mirrored->get_error_code() );
			}
		}

		return array( 'result' => $result );
	}

	/**
	 * Mirror the refunds of the order Reign_Renewals wrote for a renewal. A renewal noted on the
	 * subscription's first order has no such order, and neither has an order no renewal wrote, so
	 * nothing is mirrored for them. A failure is logged and returned; renewed() answers it with a retry.
	 *
	 * The order is looked for past the query cache, as Reign_Renewals does under its lock, and an order in
	 * the trash is left out. This mirror is the only one for a refund Reign booked before the order existed,
	 * because that refund's own event found no order and was answered for good. Another delivery may have
	 * written the order after this request first read the posts group's last_changed, for example while this
	 * request waited for Reign to answer its read of the renewal. The query cache can then answer this
	 * request's lookup with a result stored under that older value, such as the refund event's own "no
	 * order", and the event would be acknowledged with the refund never recorded.
	 *
	 * @param string $reign_order_id The renewal's Reign order id.
	 * @return WP_Error|null The error of a mirror that failed; null when the refunds are recorded, and
	 *                       when there is no renewal order to mirror.
	 */
	private static function mirror_renewal( $reign_order_id ): ?WP_Error {
		$order = Reign_Order_Lookup::by_reign_order( $reign_order_id, false, true );
		if ( null === $order || Reign_Renewals::CREATED_VIA !== $order->get_created_via() ) {
			return null;
		}

		$mirrored = Reign_Refunds::mirror( $order );
		if ( is_wp_error( $mirrored ) ) {
			Reign_Logger::warning(
				'woo_event_refunds_not_mirrored',
				array(
					'reign_order_id' => $reign_order_id,
					'order_id'       => (int) $order->get_id(),
					'code'           => $mirrored->get_error_code(),
				)
			);

			return $mirrored;
		}

		return null;
	}

	/**
	 * Store a new subscription on the order that started it, or note a failed renewal or a
	 * cancellation on that order.
	 *
	 * subscription.created names the order that started the subscription in orderId when its entry
	 * carries one; without one there is nothing to store it on. The checkout_session.completed that
	 * stamps that order can land later, and an order whose payment step keeps failing is stamped only
	 * when it is put on hold, on the first delivery two hours or more after the first failure. So a
	 * start whose order the store does not hold yet is sent again until its occurredAt is twelve hours
	 * old, which reaches Reign's resend after that hold. A failed renewal or a cancellation of a
	 * subscription no order holds yet is sent again within the same wait, counted from its own
	 * occurredAt, so it is noted once the start has been stored.
	 *
	 * @param string $type   One of SUBSCRIPTION_TYPES.
	 * @param array  $object The event's data.object, a subscription.
	 * @return array|WP_Error The outcome, or the error to answer.
	 */
	private static function subscription( $type, array $object ) {
		$subscription_id = isset( $object['id'] ) ? $object['id'] : null;
		if ( ! is_string( $subscription_id ) || 1 !== preg_match( self::SUBSCRIPTION_PATTERN, $subscription_id ) ) {
			return self::malformed();
		}

		$occurred_at = isset( $object['occurredAt'] ) && is_string( $object['occurredAt'] ) ? $object['occurredAt'] : '';

		if ( 'subscription.created' !== $type ) {
			$failure_code = isset( $object['failureCode'] ) && is_string( $object['failureCode'] ) ? $object['failureCode'] : '';

			$noted = Reign_Renewals::noted( $type, $subscription_id, $failure_code, $occurred_at );
			if ( is_wp_error( $noted ) ) {
				Reign_Logger::warning(
					'woo_event_retry',
					array(
						'subscription_id' => $subscription_id,
						'result'          => $noted->get_error_code(),
					)
				);

				return self::retry( $noted->get_error_code() );
			}

			return array( 'result' => $noted );
		}

		$reign_order_id = isset( $object['orderId'] ) ? $object['orderId'] : null;
		if ( null === $reign_order_id ) {
			return array( 'result' => 'ignored' );
		}

		if ( ! is_string( $reign_order_id ) || 1 !== preg_match( self::ORDER_PATTERN, $reign_order_id ) ) {
			return self::malformed();
		}

		$result = Reign_Renewals::created( $subscription_id, $reign_order_id, $occurred_at );
		if ( is_wp_error( $result ) ) {
			Reign_Logger::warning(
				'woo_event_retry',
				array(
					'reign_order_id'  => $reign_order_id,
					'subscription_id' => $subscription_id,
					'result'          => $result->get_error_code(),
				)
			);

			return self::retry( $result->get_error_code() );
		}

		return array( 'result' => $result );
	}

	/**
	 * The answer to an event that cannot be read. Sending it again changes nothing, so it is a 400.
	 *
	 * @return WP_Error
	 */
	private static function malformed(): WP_Error {
		return new WP_Error( 'reign_event_malformed', 'The event is not readable.', array( 'status' => 400 ) );
	}

	/**
	 * The answer to an event that can succeed later, which Reign sends again.
	 *
	 * @param mixed $why The writer's answer or the error code that stopped the delivery.
	 * @return WP_Error
	 */
	private static function retry( $why ): WP_Error {
		return new WP_Error(
			'reign_event_retry',
			'Try again later.',
			array(
				'status' => 503,
				'reason' => $why,
			)
		);
	}

	/**
	 * A 200 that no cache keeps.
	 *
	 * @param array $data The data.
	 * @return WP_REST_Response
	 */
	private static function response( array $data ): WP_REST_Response {
		$response = new WP_REST_Response( $data, 200 );
		$response->header( 'Cache-Control', 'no-store' );

		return $response;
	}

	/**
	 * The event id, for logs.
	 *
	 * @param array $event The event.
	 * @return string The id, or empty when it is missing or malformed.
	 */
	private static function event_id( array $event ): string {
		$id = isset( $event['id'] ) ? $event['id'] : null;

		return is_string( $id ) && 1 === preg_match( self::EVENT_ID_PATTERN, $id ) ? $id : '';
	}
}
