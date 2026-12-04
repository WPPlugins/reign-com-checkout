<?php
/**
 * Badges: nine marks of progress that a store earns once and keeps.
 *
 * Each badge comes from something the plugin can prove on its own: a connect that passed the identity
 * check, a preview read as viewed, a live session, a paid order, how many orders are paid, and a week
 * with no order stuck or mismatched. Nothing a merchant clicks or claims awards one. The listeners
 * answer actions the plugin fires, and they run on storefront, REST and cron requests as well as in
 * wp-admin, so nothing here prints or redirects.
 *
 * The badge looks_like_you has no listener in this class. Whatever proves it awards it with award().
 *
 * Both options hold only badge ids and times, and both stay out of the autoload list because only the
 * admin reads them. Starting the listeners and awarding a badge never translate text: the text domain
 * loads on init, after this runs, so a label is built when the admin asks for it.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Reign_Badges {

	/** Option that holds the earned badges, as badge id => the Unix time of the award. */
	const OPTION = 'reign_checkout_badges';

	/** Option that holds the ids earned since the admin last showed them. */
	const OPTION_UNSEEN = 'reign_checkout_badges_unseen';

	/** Option that holds when the first admin request after activation happened. Reign_Admin writes it. */
	const OPTION_ACTIVATED_AT = 'reign_checkout_activated_at';

	/** Fired when a connect passed the identity check. Reign_Connection fires it with the path taken. */
	const ACTION_CONNECTED = 'reign_checkout_admin_connected';

	/** Fired when the merchant's preview of the checkout is read as viewed. */
	const ACTION_PREVIEW_VIEWED = 'reign_checkout_admin_preview_viewed';

	/** Seconds without a stuck or mismatched order that earn the clean streak: seven days. */
	const STREAK_SECONDS = 604800;

	/** Every badge id, in the order the admin lists them. */
	const ALL = array(
		'plugged_in',
		'looks_like_you',
		'test_pilot',
		'live',
		'first_sale',
		'orders_10',
		'orders_100',
		'orders_1000',
		'clean_streak',
	);

	/** The paid orders each count badge needs. */
	private const MILESTONES = array(
		'orders_10'   => 10,
		'orders_100'  => 100,
		'orders_1000' => 1000,
	);

	/**
	 * Start the listeners.
	 *
	 * Calling this twice adds nothing: WordPress keeps one entry per callable and priority.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( self::ACTION_CONNECTED, array( __CLASS__, 'on_connected' ) );
		add_action( self::ACTION_PREVIEW_VIEWED, array( __CLASS__, 'on_preview_viewed' ) );
		add_action( Reign_Keys::ACTION_SESSION_CREATED, array( __CLASS__, 'on_session_created' ), 10, 2 );
		add_action( Reign_Keys::ACTION_ORDER_PAID, array( __CLASS__, 'on_order_paid' ), 10, 3 );
	}

	/**
	 * The badges earned, with the time of each award.
	 *
	 * Anything in the stored value that is not a badge id with a Unix time is left out, so a damaged
	 * option cannot show a badge the plugin does not define.
	 *
	 * @return array Badge id => Unix time, in the order they were earned.
	 */
	public static function earned(): array {
		$stored = get_option( self::OPTION, array() );
		if ( ! is_array( $stored ) ) {
			return array();
		}

		$earned = array();
		foreach ( $stored as $id => $time ) {
			if ( in_array( $id, self::ALL, true ) && is_int( $time ) ) {
				$earned[ $id ] = $time;
			}
		}

		return $earned;
	}

	/**
	 * Whether a badge is earned.
	 *
	 * @param mixed $id A badge id.
	 * @return bool
	 */
	public static function has( $id ): bool {
		$earned = self::earned();

		return is_string( $id ) && isset( $earned[ $id ] );
	}

	/**
	 * Earn a badge. A badge is earned once: a second call changes nothing, so the first time stays.
	 *
	 * @param mixed    $id  A badge id.
	 * @param int|null $now The time to record, or null for the current time.
	 * @return bool True when this call earned the badge, false for an id the plugin does not define
	 *              and for a badge already earned.
	 */
	public static function award( $id, $now = null ): bool {
		$earned = self::earned();
		if ( ! in_array( $id, self::ALL, true ) || isset( $earned[ $id ] ) ) {
			return false;
		}

		$earned[ $id ] = null === $now ? time() : (int) $now;
		update_option( self::OPTION, $earned, false );

		$unseen   = self::unseen();
		$unseen[] = $id;
		update_option( self::OPTION_UNSEEN, $unseen, false );

		return true;
	}

	/**
	 * The badges earned since the admin last showed them, and forget that they are unseen.
	 *
	 * Taking the list does not take any badge back.
	 *
	 * @return array Badge ids, in the order they were earned.
	 */
	public static function take_unseen(): array {
		$unseen = self::unseen();
		delete_option( self::OPTION_UNSEEN );

		return $unseen;
	}

	/**
	 * The name of a badge as the admin shows it.
	 *
	 * @param mixed $id A badge id.
	 * @return string The translated name, or an empty string for an id the plugin does not define.
	 */
	public static function label( $id ): string {
		$labels = self::labels();

		// Only text names a badge, and an array or object is not a valid key to look up.
		return is_string( $id ) && isset( $labels[ $id ] ) ? $labels[ $id ] : '';
	}

	/**
	 * Every badge, earned or not, for the admin to draw.
	 *
	 * @return array One array( 'label' => string, 'earned_at' => int ) per badge, in the order of ALL.
	 *               earned_at is 0 for a badge not earned.
	 */
	public static function list_items(): array {
		$labels = self::labels();
		$earned = self::earned();
		$items  = array();

		foreach ( self::ALL as $id ) {
			$items[] = array(
				'label'     => $labels[ $id ],
				'earned_at' => $earned[ $id ] ?? 0,
			);
		}

		return $items;
	}

	/**
	 * A connect passed the identity check: the store is plugged in.
	 *
	 * @return void
	 */
	public static function on_connected() {
		self::award( 'plugged_in' );
	}

	/**
	 * The preview of the checkout is read as viewed: the merchant took the test drive.
	 *
	 * @return void
	 */
	public static function on_preview_viewed() {
		self::award( 'test_pilot' );
	}

	/**
	 * A checkout session is created for an order: the store is live.
	 *
	 * @param mixed $order   The order the session belongs to. Not read.
	 * @param array $session The session. Not read.
	 * @return void
	 */
	public static function on_session_created( $order = null, $session = array() ) {
		self::award( 'live' );
	}

	/**
	 * An order is announced as paid.
	 *
	 * The order writer also announces an order it holds for review, which is not a sale, so the order
	 * itself is asked whether it is paid. The count badges compare with a minimum, so a badge missed
	 * by an earlier failure is earned on the next paid order.
	 *
	 * The writer announces the order inside its own error handling, so nothing may leave this
	 * listener: a throw would report an order that is paid as a failed write. A failure is logged by
	 * its class name only, and the badges wait for the next paid order.
	 *
	 * @param mixed  $order   The order.
	 * @param array  $session The session. Not read.
	 * @param string $source  Which path announced it. Not read.
	 * @return void
	 */
	public static function on_order_paid( $order, $session = array(), $source = '' ) {
		if ( ! $order instanceof WC_Order || ! $order->is_paid() ) {
			return;
		}

		try {
			self::award( 'first_sale' );

			// The biggest milestone ends the counting, so a store past it never pays for the query again.
			if ( ! self::has( 'orders_1000' ) ) {
				$count = self::paid_order_count();
				foreach ( self::MILESTONES as $id => $needed ) {
					if ( $count >= $needed ) {
						self::award( $id );
					}
				}
			}

			self::refresh_streak();
		} catch ( Throwable $e ) {
			Reign_Logger::warning( 'reign_badges_failed', array( 'error' => get_class( $e ) ) );
		}
	}

	/**
	 * How many orders paid through Reign are in a paid status.
	 *
	 * Both order stores answer the same query. The limit of one loads at most one id, and the total
	 * still counts every match.
	 *
	 * @return int
	 */
	public static function paid_order_count(): int {
		$result = wc_get_orders(
			array(
				'type'           => 'shop_order',
				'payment_method' => Reign_Keys::GATEWAY_ID,
				'status'         => wc_get_is_paid_statuses(),
				'limit'          => 1,
				'paginate'       => true,
				'return'         => 'ids',
			)
		);

		return (int) $result->total;
	}

	/**
	 * The flagged orders of a kind that still need the merchant.
	 *
	 * The order writer clears a stuck flag only when it pays the order, and it never clears a mismatch
	 * flag. A renewal order's stuck flag is also cleared once its lines are written at last, or, after a
	 * wait for its subscription marker, once a delivery writes the renewal's mark with the marker kept.
	 * A flag therefore outlives an order the merchant finished, settled or deleted, and this read counts a
	 * flagged order only in the statuses below. A stuck flag counts while its order is a checkout draft
	 * or pending, the statuses the reconciler looks at, or on hold, where the reconciler leaves an order
	 * it gave up on and the writer keeps one whose stock is gone or whose payment step keeps failing, so
	 * an order the merchant finished is left out. The one exception is a stuck renewal order whose
	 * payment no delivery recorded: it counts in every other status too, a completed one included, but
	 * cancelled and the trash. One that left Pending payment before its lines were all written is
	 * flagged in whatever status it went to, and waits there for the merchant to set it back to Pending
	 * payment or cancel it. A mismatch flag counts while its order is on hold, so one the merchant
	 * settled is left out. An order deleted for good loads as nothing, and one in the trash has the
	 * status trash, so neither counts.
	 *
	 * It only reads, and sets or clears no flag. The writer keeps at most FLAG_LIMIT flags of a kind,
	 * so one load per flag stays cheap.
	 *
	 * @param mixed $kind stuck or mismatch.
	 * @return array Order id => time of the flag, in the writer's order. Empty for any other kind.
	 */
	public static function open_flags( $kind ): array {
		if ( 'stuck' === $kind ) {
			$statuses = array( 'checkout-draft', 'pending', 'on-hold' );
		} elseif ( 'mismatch' === $kind ) {
			$statuses = array( 'on-hold' );
		} else {
			return array();
		}

		$open = array();
		foreach ( Reign_Order_Writer::flagged( $kind ) as $order_id => $time ) {
			$order = wc_get_order( $order_id );
			if ( ! $order instanceof WC_Order ) {
				continue;
			}

			if ( $order->has_status( $statuses ) || ( 'stuck' === $kind && self::unrecorded_renewal( $order ) ) ) {
				$open[ $order_id ] = $time;
			}
		}

		return $open;
	}

	/**
	 * Whether the order is a renewal order whose payment no delivery recorded
	 * (Reign_Renewals::is_unrecorded()), in any status but cancelled and the trash, the two a delivery
	 * leaves as the merchant's decision. Reign charged the renewal, so such an order needs the merchant in
	 * whatever status it is in, until a delivery records the payment or the merchant cancels it.
	 *
	 * @param WC_Order $order The order.
	 * @return bool
	 */
	private static function unrecorded_renewal( WC_Order $order ): bool {
		return Reign_Renewals::is_unrecorded( $order ) && ! $order->has_status( array( 'cancelled', 'trash' ) );
	}

	/**
	 * Earn the clean streak when seven days have passed without trouble.
	 *
	 * The count starts at the first sale. A stuck flag blocks the streak while open_flags() counts
	 * it: while its order is still a checkout draft, pending or on hold, or is a renewal order
	 * whose payment no delivery recorded, in any status but cancelled and the trash. A mismatch
	 * restarts the count from the time of the newest one, settled or not, because settling the order
	 * does not undo the mismatch.
	 *
	 * @param int|null $now The time to judge at and to record, or null for the current time.
	 * @return bool True when this call earned the badge.
	 */
	public static function refresh_streak( $now = null ): bool {
		$now    = null === $now ? time() : (int) $now;
		$earned = self::earned();

		if ( ! isset( $earned['first_sale'] ) || array() !== self::open_flags( 'stuck' ) ) {
			return false;
		}

		$since    = $earned['first_sale'];
		$mismatch = Reign_Order_Writer::flagged( 'mismatch' );
		if ( array() !== $mismatch ) {
			$since = max( $since, max( $mismatch ) );
		}

		if ( $now - $since < self::STREAK_SECONDS ) {
			return false;
		}

		return self::award( 'clean_streak', $now );
	}

	/**
	 * Seconds from the activation clock to the live badge.
	 *
	 * @return int 0 when the clock or the badge is missing. Never negative.
	 */
	public static function time_to_live(): int {
		$activated = (int) get_option( self::OPTION_ACTIVATED_AT, 0 );
		$earned    = self::earned();

		if ( $activated <= 0 || empty( $earned['live'] ) ) {
			return 0;
		}

		return max( 0, $earned['live'] - $activated );
	}

	/**
	 * A span of time in the two largest units it needs.
	 *
	 * @param int $seconds The span. A negative span reads as none.
	 * @return string For example "52 s", "4 min 12 s", "1 h 1 min" or "2 days".
	 */
	public static function format_duration( $seconds ): string {
		$seconds = max( 0, (int) $seconds );

		if ( $seconds < 60 ) {
			/* translators: %d: a number of seconds. */
			return sprintf( __( '%d s', 'reign-com-checkout' ), $seconds );
		}

		if ( $seconds < 3600 ) {
			/* translators: 1: a number of minutes, 2: a number of seconds. */
			return sprintf( __( '%1$d min %2$d s', 'reign-com-checkout' ), intdiv( $seconds, 60 ), $seconds % 60 );
		}

		if ( $seconds < 86400 ) {
			/* translators: 1: a number of hours, 2: a number of minutes. */
			return sprintf( __( '%1$d h %2$d min', 'reign-com-checkout' ), intdiv( $seconds, 3600 ), intdiv( $seconds % 3600, 60 ) );
		}

		$days = intdiv( $seconds, 86400 );

		/* translators: %d: a number of days. */
		return sprintf( _n( '%d day', '%d days', $days, 'reign-com-checkout' ), $days );
	}

	/**
	 * The sentence that says how long the store took to go live.
	 *
	 * @return string An empty string until both the activation clock and the live badge exist.
	 */
	public static function finish_line(): string {
		$seconds = self::time_to_live();
		if ( 0 === $seconds ) {
			return '';
		}

		/* translators: %s: how long it took, for example "4 min 12 s". */
		return sprintf( __( 'You went live in %s', 'reign-com-checkout' ), self::format_duration( $seconds ) );
	}

	/**
	 * The ids earned and not yet shown, without anything the plugin does not define and without repeats.
	 *
	 * @return array Badge ids.
	 */
	private static function unseen(): array {
		$stored = get_option( self::OPTION_UNSEEN, array() );
		if ( ! is_array( $stored ) ) {
			return array();
		}

		$ids = array();
		foreach ( $stored as $id ) {
			if ( in_array( $id, self::ALL, true ) && ! in_array( $id, $ids, true ) ) {
				$ids[] = $id;
			}
		}

		return $ids;
	}

	/**
	 * The translated name of every badge.
	 *
	 * @return array Badge id => name.
	 */
	private static function labels(): array {
		return array(
			'plugged_in'     => __( 'Plugged in', 'reign-com-checkout' ),
			'looks_like_you' => __( 'Looks like you', 'reign-com-checkout' ),
			'test_pilot'     => __( 'Test pilot', 'reign-com-checkout' ),
			'live'           => __( 'Live', 'reign-com-checkout' ),
			'first_sale'     => __( 'First sale', 'reign-com-checkout' ),
			'orders_10'      => __( '10 orders', 'reign-com-checkout' ),
			'orders_100'     => __( '100 orders', 'reign-com-checkout' ),
			'orders_1000'    => __( '1,000 orders', 'reign-com-checkout' ),
			'clean_streak'   => __( '7-day clean streak', 'reign-com-checkout' ),
		);
	}
}
