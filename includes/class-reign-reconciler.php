<?php
/**
 * The reconciler: the Action Scheduler backstop that completes a paid checkout draft when neither
 * the shopper's return nor Reign's event completed it. It also finishes a pending order whose
 * completion stopped before the paid marker (Reign_Order_Writer::is_unfinished()).
 *
 * A recurring action runs it every INTERVAL seconds while the store is connected. A run reads only
 * drafts and unfinished pending orders whose session is open and that nothing changed for MIN_IDLE
 * seconds, so the return and the event go first. It checks at most MAX_PER_RUN orders and starts no
 * check once TIME_BUDGET seconds have passed. A check reads every session stored on the order, the
 * current one last, so a payment on an older session is recorded and a draft leaves the list only
 * after all of its sessions have answered. An older session that cannot be read does not keep a paid
 * current session from being recorded. A check that settles nothing doubles the wait before the
 * next one, up to BACKOFF_MAX. A session that still cannot be read GIVE_UP_AFTER seconds past its
 * expiry is not checked again: its order goes on hold with a note naming every session it had,
 * because WooCommerce deletes a checkout draft a day after its last change, and is flagged stuck for
 * the merchant, as is an order whose paid session the writer cannot record.
 *
 * Orders are listed through wc_get_orders() and written through the order objects only, so the
 * posts store and the orders tables both work. Logs carry order ids, session ids, codes and counts,
 * never buyer fields.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Reign_Reconciler {

	/** Seconds between two runs. */
	const INTERVAL = 300;

	/** Orders one run checks at most; each check reads at most SESSION_LIMIT sessions of the order. */
	const MAX_PER_RUN = 50;

	/** Orders one query lists. */
	const CANDIDATES = 100;

	/** Pages of orders one run lists at most. */
	const MAX_PAGES = 20;

	/**
	 * Seconds from the start of a run after which it starts no read, so the run ends inside the
	 * 30 seconds Action Scheduler gives a batch (ActionScheduler_Abstract_QueueRunner::get_time_limit(),
	 * packages/action-scheduler/classes/abstracts/ActionScheduler_Abstract_QueueRunner.php:317).
	 */
	const TIME_BUDGET = 25;

	/** Seconds an order stays unchanged before a run reads its session, so the return and the event go first. */
	const MIN_IDLE = 300;

	/** Longest wait between two checks of one order, in seconds. */
	const BACKOFF_MAX = 7200;

	/** Seconds past its expiry after which a session that cannot be read is not checked again. */
	const GIVE_UP_AFTER = 7200;

	/** Seconds before the watchdog looks again, once the run is scheduled. */
	const WATCHDOG_SECONDS = 3600;

	/** Seconds before the watchdog looks again, while it cannot schedule the run. */
	const WATCHDOG_RETRY_SECONDS = 300;

	/**
	 * Writer errors that are not a failed read: the write itself failed, or Reign answered a complete
	 * session the writer cannot record. Either can leave a paid session without its order, so each
	 * flags the order stuck for the merchant.
	 */
	const STUCK_CODES = array( 'reign_write_failed', 'reign_session_malformed' );

	/**
	 * Hook the run and the watchdog.
	 *
	 * Action Scheduler fires action_scheduler_init from its init callback at priority 1, or at once
	 * when it loads after init, and its store is ready before either (ActionScheduler::init(),
	 * packages/action-scheduler/classes/abstracts/ActionScheduler.php:212-219 and :229-236). The
	 * plugin boots on plugins_loaded, earlier, so the watchdog hears it on every request.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( Reign_Keys::ACTION_RECONCILE, array( __CLASS__, 'run' ) );
		add_action( 'action_scheduler_init', array( __CLASS__, 'watchdog' ) );
	}

	/**
	 * Keep the run scheduled.
	 *
	 * A transient keeps the schedule query off most requests. Once the run is scheduled the watchdog
	 * looks again after WATCHDOG_SECONDS, and while it cannot be, after WATCHDOG_RETRY_SECONDS, so a
	 * store that connects later gets its run within minutes.
	 *
	 * @return void
	 */
	public static function watchdog() {
		if ( false !== get_transient( Reign_Keys::TRANSIENT_WATCHDOG ) ) {
			return;
		}

		$ok = self::ensure_scheduled();
		set_transient( Reign_Keys::TRANSIENT_WATCHDOG, time(), $ok ? self::WATCHDOG_SECONDS : self::WATCHDOG_RETRY_SECONDS );
	}

	/**
	 * Schedule the recurring run unless it is scheduled.
	 *
	 * @return bool True when the run is scheduled; false without Action Scheduler, while the store is
	 *              not connected, or when Action Scheduler did not add the run.
	 */
	public static function ensure_scheduled(): bool {
		if ( ! function_exists( 'as_has_scheduled_action' ) || ! Reign_Secrets::is_connected() ) {
			return false;
		}

		if ( as_has_scheduled_action( Reign_Keys::ACTION_RECONCILE, array(), Reign_Keys::ACTION_GROUP ) ) {
			return true;
		}

		// Unique, so two requests that both find no run add one between them: the insert adds no row
		// while a pending or running action has the same hook, group and arguments
		// (ActionScheduler_DBStore::build_where_clause_for_insert(),
		// packages/action-scheduler/classes/data-stores/ActionScheduler_DBStore.php:228-232).
		return 0 !== as_schedule_recurring_action(
			time() + self::INTERVAL,
			self::INTERVAL,
			Reign_Keys::ACTION_RECONCILE,
			array(),
			Reign_Keys::ACTION_GROUP,
			true
		);
	}

	/**
	 * The Action Scheduler callback.
	 *
	 * An error stops here: Action Scheduler schedules no next instance of a recurring action that
	 * failed when the last five of its hook all failed
	 * (ActionScheduler_Abstract_QueueRunner::schedule_next_instance(),
	 * packages/action-scheduler/classes/abstracts/ActionScheduler_Abstract_QueueRunner.php:207-219,
	 * the five at :246). Only the error's class is logged, since its message can carry order or buyer
	 * data.
	 *
	 * @return void
	 */
	public static function run() {
		try {
			self::reconcile( time() );
		} catch ( Throwable $e ) {
			Reign_Logger::error( 'reign_reconcile_failed', array( 'error' => get_class( $e ) ) );
		}
	}

	/**
	 * Whether an order's session is due for a check.
	 *
	 * Due when never checked, or once INTERVAL has passed, doubled for each check in a row that
	 * settled nothing and never more than BACKOFF_MAX. The power stops at 5, already past the cap, so
	 * no count can overflow it.
	 *
	 * @param int $now          The current time as a Unix timestamp.
	 * @param int $last_checked The time of the order's last check; 0 when it has none.
	 * @param int $failures     Checks in a row that settled nothing; a count below 0 reads as 0.
	 * @return bool
	 */
	public static function is_due( $now, $last_checked, $failures ): bool {
		if ( 0 === (int) $last_checked ) {
			return true;
		}

		$wait = min( self::INTERVAL * ( 2 ** min( max( 0, (int) $failures ), 5 ) ), self::BACKOFF_MAX );

		return (int) $now - (int) $last_checked >= $wait;
	}

	/**
	 * One page of the drafts and pending orders whose current session is open and that nothing
	 * changed for MIN_IDLE seconds, the longest unchanged first.
	 *
	 * A pending order is listed for the completion that stopped before the paid marker. The list
	 * cannot tell such an order from one another gateway took, so reconcile() checks only the
	 * unfinished ones. Paid statuses stay out: the return and the takeover recover those.
	 *
	 * The two stores read the arguments differently; each file:line is in WooCommerce 11.2.1.
	 * - page: wc_get_orders() answers page 1 by default (includes/abstracts/abstract-wc-object-query.php:85).
	 *   The posts store passes it on as paged (includes/data-stores/class-wc-order-data-store-cpt.php:932),
	 *   and the orders tables read it (src/Internal/DataStores/Orders/OrdersTableQuery.php:1422).
	 * - date_modified: a bare timestamp is UTC. The posts store compares it to post_modified_gmt, to
	 *   the second (class-wc-order-data-store-cpt.php:974, includes/data-stores/class-wc-data-store-wp.php:399).
	 *   The orders tables compare it to date_updated_gmt (OrdersTableQuery.php:293, :466 and :501),
	 *   and sort modified on the same column (OrdersTableQuery.php:729).
	 * - The session state is named with meta_key, meta_value and meta_compare only. The posts store
	 *   refuses meta_query with a doing_it_wrong notice (class-wc-order-data-store-cpt.php:1084), and
	 *   the orders tables turn the three into their meta query (OrdersTableQuery.php:316-331).
	 *
	 * @param int $now  The current time as a Unix timestamp.
	 * @param int $page The page, from 1.
	 * @return int[] Order ids.
	 */
	public static function candidates( $now, $page = 1 ): array {
		$ids = wc_get_orders(
			array(
				'type'          => 'shop_order',
				'status'        => array( 'wc-checkout-draft', 'wc-pending' ),
				'limit'         => self::CANDIDATES,
				'page'          => max( 1, (int) $page ),
				'orderby'       => 'modified',
				'order'         => 'ASC',
				'date_modified' => '<' . ( (int) $now - self::MIN_IDLE ),
				'meta_key'      => Reign_Keys::META_SESSION_STATE, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'    => 'open', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				'meta_compare'  => '=',
				'return'        => 'ids',
			)
		);

		return is_array( $ids ) ? array_values( array_map( 'intval', $ids ) ) : array();
	}

	/**
	 * One run: check the due drafts and unfinished orders, the longest unchanged first.
	 *
	 * Each check touches its order, which takes it out of the list, so the later pages shift by the
	 * orders checked and a few can be passed over. The next run lists them again.
	 *
	 * @param int $now The current time as a Unix timestamp.
	 * @return array Counts: checked, paid, expired, open, failed, skipped (not due yet) and stuck.
	 */
	public static function reconcile( $now ): array {
		$now   = (int) $now;
		$stats = array(
			'checked' => 0,
			'paid'    => 0,
			'expired' => 0,
			'open'    => 0,
			'failed'  => 0,
			'skipped' => 0,
			'stuck'   => 0,
		);

		if ( ! Reign_Secrets::is_connected() ) {
			return $stats;
		}

		$started = microtime( true );

		for ( $page = 1; $page <= self::MAX_PAGES; $page++ ) {
			$ids = self::candidates( $now, $page );

			foreach ( $ids as $order_id ) {
				if ( $stats['checked'] >= self::MAX_PER_RUN || microtime( true ) - $started >= self::TIME_BUDGET ) {
					break 2;
				}

				// The list can be stale by the time an order comes up, so the order is read again.
				$order = wc_get_order( $order_id );
				if ( ! $order instanceof WC_Order || ! self::is_reconcilable( $order ) ) {
					continue;
				}

				$session_id = $order->get_meta( Reign_Keys::META_SESSION_ID );
				$open       = 'open' === $order->get_meta( Reign_Keys::META_SESSION_STATE );
				$unpaid     = '' === (string) $order->get_meta( Reign_Keys::META_ORDER_ID );
				if ( ! $open || ! $unpaid || ! is_string( $session_id ) || '' === $session_id ) {
					continue;
				}

				$last_checked = (int) $order->get_meta( Reign_Keys::META_LAST_CHECKED );
				$failures     = (int) $order->get_meta( Reign_Keys::META_CHECK_FAILURES );
				if ( ! self::is_due( $now, $last_checked, $failures ) ) {
					++$stats['skipped'];
					continue;
				}

				// Every session of the order is read, the current one last: the shopper may have paid an
				// older one while the current one is open or expired.
				++$stats['checked'];
				$result = Reign_Order_Writer::complete_any( $order, 'reconciler', true );
				self::record( (int) $order->get_id(), $session_id, $result, $now, $stats );
			}

			if ( count( $ids ) < self::CANDIDATES ) {
				break;
			}
		}

		if ( $stats['checked'] > 0 ) {
			Reign_Logger::info( 'reign_reconcile_run', $stats );
		}

		return $stats;
	}

	/**
	 * Count a check's answer, then touch the draft or unfinished order under the order lock.
	 *
	 * The touch records the check and the wait before the next one. It also keeps WooCommerce's daily
	 * cleanup of checkout drafts off a draft whose session is still open
	 * (src/Blocks/Domain/Services/DraftOrders.php:192-199), and moves the order to the back of the
	 * next run's list.
	 *
	 * The lock and the fresh read keep the touch from undoing another path's payment. In the posts
	 * store a save that changes the modified date writes post_status from the copy in memory
	 * (Abstract_WC_Order_Data_Store_CPT::update(), includes/data-stores/abstract-wc-order-data-store-cpt.php:230-253),
	 * so a copy read before the payment would put the draft status back.
	 *
	 * When a session of the order cannot be read long after the current session expired, the check is
	 * the last one: the state turns expired, the order is flagged stuck, and the draft or pending order
	 * goes on hold with a note naming every session it had. The cleanup would delete a draft with no
	 * touch to keep it, and a session may be paid. The order is neither paid nor marked, since nothing
	 * says Reign was paid.
	 *
	 * @param int             $order_id   The draft or unfinished order.
	 * @param string          $session_id The order's current session.
	 * @param string|WP_Error $result     What Reign_Order_Writer::complete_any() answered.
	 * @param int             $now        The time of the run as a Unix timestamp.
	 * @param array           $stats      The run's counts, updated in place.
	 * @return void
	 */
	private static function record( $order_id, $session_id, $result, $now, array &$stats ) {
		// Another path holds the order and writes it, so this check settles nothing and records nothing.
		if ( 'locked' === $result ) {
			return;
		}

		$reset = false;
		$stuck = false;
		$code  = '';

		if ( is_wp_error( $result ) ) {
			++$stats['failed'];
			$code = (string) $result->get_error_code();

			if ( in_array( $code, self::STUCK_CODES, true ) ) {
				$stuck = true;
				Reign_Order_Writer::flag( 'stuck', $order_id );
				Reign_Logger::error(
					'woo_order_stuck',
					array(
						'order_id'   => $order_id,
						'session_id' => $session_id,
						'code'       => $code,
					)
				);
				++$stats['stuck'];
			}
		} elseif ( in_array( $result, array( 'paid', 'already_paid', 'on_hold' ), true ) ) {
			++$stats['paid'];
			$reset = true;
		} elseif ( 'expired' === $result ) {
			++$stats['expired'];
			$reset = true;
		} else {
			// open, or another answer that settles nothing, such as not_ours: the wait grows.
			++$stats['open'];
		}

		$lock  = Reign_Order_Writer::lock_name( $order_id );
		$token = Reign_Lock::acquire( $lock );
		if ( false === $token ) {
			return;
		}

		try {
			$order = Reign_Order_Lookup::fresh( $order_id );
			if ( ! $order instanceof WC_Order || ! self::is_reconcilable( $order ) ) {
				return;
			}

			$failures = $reset ? 0 : (int) $order->get_meta( Reign_Keys::META_CHECK_FAILURES ) + 1;

			// Without an end, an order whose session never reads again would be read every BACKOFF_MAX
			// seconds for as long as the touches keep it. Long past the session's expiry its state
			// turns expired, which takes the order out of the list. The state describes the current
			// session only, so an order that moved to another session in between keeps its state.
			$current = (string) $order->get_meta( Reign_Keys::META_SESSION_ID ) === $session_id;
			$held    = false;
			if ( is_wp_error( $result ) && ! $stuck && $current ) {
				$expires = (int) $order->get_meta( Reign_Keys::META_SESSION_EXPIRES_AT );
				if ( $expires > 0 && $now > $expires + self::GIVE_UP_AFTER ) {
					$order->update_meta_data( Reign_Keys::META_SESSION_STATE, 'expired' );

					// WooCommerce deletes a checkout draft a day after its last change
					// (DraftOrders::delete_expired_draft_orders(), src/Blocks/Domain/Services/DraftOrders.php:179),
					// and no check touches this order again, so it waits on hold for the merchant. The order is
					// not marked paid and gets no paid marker: nothing says that Reign was paid. The save below
					// writes the status, and the note follows it.
					if ( $order->has_status( array( 'checkout-draft', 'pending' ) ) ) {
						$order->set_status( 'on-hold' );
						$held = true;
					}

					// No check reads the session again, and it may be paid, so the merchant settles the
					// order. The flag is an option, not the order, so it is safe under the lock.
					Reign_Order_Writer::flag( 'stuck', $order_id );
					Reign_Logger::warning(
						'reign_reconcile_gave_up',
						array(
							'order_id'   => $order_id,
							'session_id' => $session_id,
							'code'       => $code,
						)
					);
				}
			}

			$order->update_meta_data( Reign_Keys::META_LAST_CHECKED, (int) $now );
			$order->update_meta_data( Reign_Keys::META_CHECK_FAILURES, $failures );
			$order->set_date_modified( time() );
			$order->save();

			// The note goes on after the save, so it is the newest note on every WooCommerce version.
			// WooCommerce 9.2.5 writes a status note for a change from a draft and 11.2.1 does not
			// (WC_Order::status_transition(), includes/class-wc-order.php:463), and the stock the change
			// reduces writes notes of its own.
			if ( $held ) {
				$order->add_order_note( self::give_up_note( $order, $session_id ) );
			}
		} catch ( Throwable $e ) {
			// An order that cannot be saved stays first in the list, so a run that stopped on it would
			// stop on it every time. The run goes on to the next order instead.
			Reign_Logger::error(
				'reign_reconcile_touch_failed',
				array(
					'order_id'   => $order_id,
					'session_id' => $session_id,
					'error'      => get_class( $e ),
				)
			);
		} finally {
			Reign_Lock::release( $lock, $token );
		}
	}

	/**
	 * The note of an order the reconciler gave up on.
	 *
	 * The read that failed can be an older session's, and any session of the order may be the one
	 * Reign charged, so an order with several sessions gets all of them named: the sessions in its
	 * META_SESSION rows, the current one last.
	 *
	 * @param WC_Order $order      The order.
	 * @param string   $session_id The order's current session.
	 * @return string
	 */
	private static function give_up_note( WC_Order $order, $session_id ): string {
		$sessions = array();
		foreach ( (array) $order->get_meta( Reign_Keys::META_SESSION, false ) as $meta ) {
			$value = $meta instanceof WC_Meta_Data ? $meta->value : $meta;
			if ( is_string( $value ) && '' !== $value && $session_id !== $value && ! in_array( $value, $sessions, true ) ) {
				$sessions[] = $value;
			}
		}

		if ( empty( $sessions ) ) {
			return sprintf(
				'Reign could not be reached to confirm whether checkout session %s was paid, so this order was kept on hold. Check the session in Reign: if it was paid, set this order to Processing; if not, cancel it.',
				$session_id
			);
		}

		$sessions[] = $session_id;

		return sprintf(
			'Reign could not be reached to confirm whether any of the checkout sessions %s was paid, so this order was kept on hold. Check each session in Reign: if one was paid, set this order to Processing; if none was, cancel it.',
			implode( ', ', $sessions )
		);
	}

	/**
	 * Whether the reconciler checks and touches an order: a checkout draft, or an order whose
	 * completion stopped before the paid marker.
	 *
	 * A pending order another gateway took is neither, so the reconciler never reads its session
	 * or writes it.
	 *
	 * @param WC_Order $order The order.
	 * @return bool
	 */
	private static function is_reconcilable( WC_Order $order ): bool {
		return 'checkout-draft' === $order->get_status() || Reign_Order_Writer::is_unfinished( $order );
	}
}
