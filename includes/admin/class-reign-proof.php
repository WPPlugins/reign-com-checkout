<?php
/**
 * Proof mode: puts a share of shoppers on Reign and the rest on WooCommerce's own checkout, then
 * counts how each group does.
 *
 * A shopper is put in an arm once. The arm sits in the reign_bucket cookie for 30 days, so a
 * returning shopper meets the same checkout. The native arm is WooCommerce's checkout, untouched.
 * Nothing here reads or changes a price, a tax, a cart line or an order total, so both arms see the
 * same prices.
 *
 * Started and completed checkouts are counted per arm from the plugin's own data. The verdict says
 * too early to call until each arm has MIN_SAMPLE started checkouts. With the share at 100 nobody
 * gets a cookie, no order is stamped and no start is counted. An order stamped earlier still counts
 * its completion, so a run that is switched off keeps the checkouts it already started.
 *
 * Reign_Admin starts this class on every request, because the events it listens to happen on the
 * storefront, in REST and in cron. Each listener therefore leaves at once when it has nothing to do.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Reign_Proof {

	/** Cookie that holds the arm a shopper is in. */
	const COOKIE = 'reign_bucket';

	/** How long the cookie lasts, so a returning shopper meets the same checkout. */
	const COOKIE_DAYS = 30;

	/** The arm that gets the Reign checkout. */
	const ARM_REIGN = 'reign';

	/** The arm that gets WooCommerce's own checkout. */
	const ARM_NATIVE = 'native';

	/** Option that holds the share of shoppers on Reign, in percent. It autoloads because every checkout page view reads it. */
	const OPTION_SHARE = 'reign_checkout_proof_share';

	/** The shares a merchant can pick. 100 is everyone, which leaves proof mode off. */
	const SHARES = array( 10, 50, 100 );

	/** Start of the four counter option names. It sits under the plugin's option prefix, so the uninstall sweep takes the counters too. */
	const COUNT_PREFIX = 'reign_checkout_proof_';

	/** Order meta that holds the arm an order belongs to. */
	const META_BUCKET = '_reign_bucket';

	/** Order meta set once the order's completion is counted, so a repeated event adds nothing. */
	const META_COUNTED = '_reign_proof_counted';

	/** WooCommerce session key that marks a native checkout already counted as started. */
	const SESSION_STARTED = 'reign_checkout_proof_started';

	/** Started checkouts each arm needs before a result is called. */
	const MIN_SAMPLE = 100;

	/**
	 * Hook the take-over filter, the Reign events and the WooCommerce order events.
	 *
	 * @return void
	 */
	public static function init() {
		add_filter( Reign_Keys::FILTER_TAKE_OVER, array( __CLASS__, 'filter_take_over' ), 10, 2 );
		add_action( Reign_Keys::ACTION_SESSION_CREATED, array( __CLASS__, 'on_session_created' ), 10, 2 );
		add_action( Reign_Keys::ACTION_ORDER_PAID, array( __CLASS__, 'on_order_paid' ), 10, 3 );

		// The classic checkout and the block checkout announce a new order on different hooks.
		add_action( 'woocommerce_checkout_order_created', array( __CLASS__, 'stamp_native' ) );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( __CLASS__, 'stamp_native' ) );
		add_action( 'woocommerce_order_status_changed', array( __CLASS__, 'on_status_changed' ), 10, 4 );
	}

	/**
	 * The share of shoppers on Reign, in percent.
	 *
	 * A stored value that is not one of the offered shares reads as 100, so a bad value leaves proof
	 * mode off instead of splitting shoppers by accident.
	 *
	 * @return int 10, 50 or 100.
	 */
	public static function share(): int {
		$share = (int) get_option( self::OPTION_SHARE, 100 );

		return in_array( $share, self::SHARES, true ) ? $share : 100;
	}

	/**
	 * Store the share.
	 *
	 * update_option() answers false when the stored share already equals the new one, and that still
	 * counts as saved.
	 *
	 * @param mixed $share A share from the merchant's form.
	 * @return bool False when the value is not one of the offered shares.
	 */
	public static function set_share( $share ): bool {
		$share = (int) $share;

		if ( ! in_array( $share, self::SHARES, true ) ) {
			return false;
		}

		update_option( self::OPTION_SHARE, $share, true );

		return true;
	}

	/**
	 * Whether shoppers are being split between the two arms.
	 *
	 * @return bool
	 */
	public static function is_active(): bool {
		return self::share() < 100;
	}

	/**
	 * The arm a dice roll lands in.
	 *
	 * Rolls run from 1 to 100, so a share of N sends exactly N of the 100 possible rolls to Reign.
	 *
	 * @param int $roll  A roll from 1 to 100.
	 * @param int $share The share of shoppers on Reign, in percent.
	 * @return string
	 */
	public static function arm_for_roll( $roll, $share ): string {
		return (int) $roll <= (int) $share ? self::ARM_REIGN : self::ARM_NATIVE;
	}

	/**
	 * The arm of the current shopper, assigned on the first call.
	 *
	 * The roll happens once and the cookie keeps its result. The cookie array is set too, because the
	 * browser sends the new cookie only from its next request on, and the rest of this request must
	 * see the same arm.
	 *
	 * @return string 'reign' or 'native'.
	 */
	public static function bucket(): string {
		$current = self::cookie_arm();
		if ( '' !== $current ) {
			return $current;
		}

		$arm = self::arm_for_roll( wp_rand( 1, 100 ), self::share() );

		wc_setcookie( self::COOKIE, $arm, time() + self::COOKIE_DAYS * DAY_IN_SECONDS, wc_site_is_https(), true );
		$_COOKIE[ self::COOKIE ] = $arm;

		return $arm;
	}

	/**
	 * Decide whether the plugin takes over this checkout.
	 *
	 * An earlier no stays a no. With the share at 100 the answer passes through before anything is
	 * read from the shopper, so no cookie is written. The native arm counts its start here, because
	 * no draft order exists for a shopper who is kept out.
	 *
	 * @param bool        $take Whether the plugin would take over.
	 * @param object|null $cart The cart being checked. Not read.
	 * @return bool
	 */
	public static function filter_take_over( $take, $cart = null ) {
		if ( ! $take ) {
			return $take;
		}

		if ( ! self::is_active() ) {
			return $take;
		}

		if ( self::ARM_NATIVE === self::bucket() ) {
			self::count_native_start();

			return false;
		}

		return $take;
	}

	/**
	 * A Reign session is created: the draft order joins the reign arm, once.
	 *
	 * The order's meta decides, not the session. A draft can get more than one session and it is
	 * still one started checkout.
	 *
	 * @param mixed $order   The draft order.
	 * @param array $session The session. Not read.
	 * @return void
	 */
	public static function on_session_created( $order, $session = array() ) {
		if ( ! self::is_active() || ! $order instanceof WC_Order ) {
			return;
		}

		if ( ! empty( $order->get_meta( self::META_BUCKET ) ) ) {
			return;
		}

		$order->update_meta_data( self::META_BUCKET, self::ARM_REIGN );
		$order->save();

		self::bump( self::ARM_REIGN, 'started' );
	}

	/**
	 * A Reign order is announced as paid or held: count its completion once.
	 *
	 * The order writer announces the same order from the return page, the event and the reconciler,
	 * so the meta on the order is what keeps the count at one. A failure is logged by its class name
	 * only, and the order is not counted.
	 *
	 * @param mixed  $order   The order.
	 * @param array  $session The session. Not read.
	 * @param string $source  Which path announced it. Not read.
	 * @return void
	 */
	public static function on_order_paid( $order, $session = array(), $source = '' ) {
		if ( ! $order instanceof WC_Order ) {
			return;
		}

		// The order writer announces a paid order inside its own error handling, so nothing may leave
		// this listener. A throw would report the paid order as a failed write and stop the listeners
		// after this one.
		try {
			if ( self::ARM_REIGN !== $order->get_meta( self::META_BUCKET ) ) {
				return;
			}

			if ( ! empty( $order->get_meta( self::META_COUNTED ) ) ) {
				return;
			}

			$order->update_meta_data( self::META_COUNTED, 1 );
			$order->save();

			self::bump( self::ARM_REIGN, 'completed' );
		} catch ( Throwable $e ) {
			Reign_Logger::warning( 'reign_proof_failed', array( 'error' => get_class( $e ) ) );
		}
	}

	/**
	 * A WooCommerce checkout made an order: stamp it native when the shopper holds the native cookie
	 * and the checkout was counted as started.
	 *
	 * Only the cookie and the session are read. A reign shopper who falls back to the WooCommerce
	 * checkout keeps the reign cookie, so that order stays unstamped. A native shopper whose cart
	 * another filter kept from the takeover was never counted as started, so that order stays
	 * unstamped too, and the native arm never completes more checkouts than it started. The session
	 * marker is cleared, so the shopper's next checkout counts as a new start.
	 *
	 * @param mixed $order The new order.
	 * @return void
	 */
	public static function stamp_native( $order ) {
		if ( ! $order instanceof WC_Order || ! self::is_active() || self::ARM_NATIVE !== self::cookie_arm() ) {
			return;
		}

		if ( ! WC()->session || ! WC()->session->get( self::SESSION_STARTED ) ) {
			return;
		}

		$order->update_meta_data( self::META_BUCKET, self::ARM_NATIVE );
		$order->save();

		WC()->session->set( self::SESSION_STARTED, null );
	}

	/**
	 * A WooCommerce order changed status: count a native order's completion once.
	 *
	 * Paid and on hold both count, because a shopper who chose a bank transfer finished the checkout.
	 * The new status is checked before the order is loaded, so a status change on an unrelated order
	 * costs no query.
	 *
	 * @param int           $order_id The order id.
	 * @param string        $from     The old status.
	 * @param string        $to       The new status.
	 * @param WC_Order|null $order    The order, when WooCommerce passes it.
	 * @return void
	 */
	public static function on_status_changed( $order_id, $from, $to, $order = null ) {
		if ( ! in_array( $to, array_merge( wc_get_is_paid_statuses(), array( 'on-hold' ) ), true ) ) {
			return;
		}

		if ( ! $order instanceof WC_Order ) {
			$order = wc_get_order( $order_id );
		}

		if ( ! $order instanceof WC_Order || self::ARM_NATIVE !== $order->get_meta( self::META_BUCKET ) ) {
			return;
		}

		if ( ! empty( $order->get_meta( self::META_COUNTED ) ) ) {
			return;
		}

		$order->update_meta_data( self::META_COUNTED, 1 );
		$order->save();

		self::bump( self::ARM_NATIVE, 'completed' );
	}

	/**
	 * Add one to a counter.
	 *
	 * One statement inserts the row or raises it, so two checkouts that finish together both count. A
	 * read, an add and a write would lose one of them. The row stays out of autoload because only the
	 * admin reads it. The cached copy is dropped so nothing keeps reading the old number.
	 *
	 * @param string $arm   'reign' or 'native'.
	 * @param string $field 'started' or 'completed'.
	 * @return void
	 */
	public static function bump( $arm, $field ) {
		global $wpdb;

		$name = self::count_name( $arm, $field );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic counter increment.
		$wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, '1', 'no') ON DUPLICATE KEY UPDATE option_value = option_value + 1",
				$name
			)
		);

		wp_cache_delete( $name, 'options' );
	}

	/**
	 * The four counters.
	 *
	 * They are read from the table, not with get_option(). A read before the first count caches a
	 * miss for the name, and that miss would hide every count made after it.
	 *
	 * @return array array( 'reign' => array( 'started' => int, 'completed' => int ), 'native' => array( ... ) ).
	 */
	public static function counts(): array {
		return array(
			self::ARM_REIGN  => array(
				'started'   => self::read_count( self::ARM_REIGN, 'started' ),
				'completed' => self::read_count( self::ARM_REIGN, 'completed' ),
			),
			self::ARM_NATIVE => array(
				'started'   => self::read_count( self::ARM_NATIVE, 'started' ),
				'completed' => self::read_count( self::ARM_NATIVE, 'completed' ),
			),
		);
	}

	/**
	 * What the scoreboard shows.
	 *
	 * The lift is the reign arm's completion rate minus the native arm's, in percentage points. It
	 * stays null until both arms have MIN_SAMPLE started checkouts, because a rate over a handful of
	 * checkouts says nothing.
	 *
	 * @return array {
	 *     @type bool       $ready       Whether both arms have MIN_SAMPLE started checkouts.
	 *     @type array      $reign       The started count, the completed count and the rate of the reign arm.
	 *     @type array      $native      The same for the native arm.
	 *     @type float|null $lift        Reign rate minus native rate, or null while it is too early.
	 *     @type bool       $started_any Whether any checkout is counted yet.
	 * }
	 */
	public static function verdict(): array {
		$counts = self::counts();
		$arms   = array();

		foreach ( $counts as $arm => $row ) {
			$arms[ $arm ] = array(
				'started'   => $row['started'],
				'completed' => $row['completed'],
				'rate'      => $row['started'] > 0 ? round( $row['completed'] * 100 / $row['started'], 1 ) : null,
			);
		}

		$reign  = $arms[ self::ARM_REIGN ];
		$native = $arms[ self::ARM_NATIVE ];
		$ready  = $reign['started'] >= self::MIN_SAMPLE && $native['started'] >= self::MIN_SAMPLE;

		return array(
			'ready'       => $ready,
			'reign'       => $reign,
			'native'      => $native,
			'lift'        => $ready ? round( $reign['rate'] - $native['rate'], 1 ) : null,
			'started_any' => $reign['started'] > 0 || $native['started'] > 0,
		);
	}

	/**
	 * The arm in the shopper's cookie, without assigning one.
	 *
	 * A cookie that holds anything but an arm reads as none, and so does one that is not text.
	 *
	 * @return string 'reign', 'native' or '' when the shopper holds no arm.
	 */
	private static function cookie_arm(): string {
		if ( ! isset( $_COOKIE[ self::COOKIE ] ) ) {
			return '';
		}

		$arm = sanitize_key( wp_unslash( $_COOKIE[ self::COOKIE ] ) );

		return in_array( $arm, array( self::ARM_REIGN, self::ARM_NATIVE ), true ) ? $arm : '';
	}

	/**
	 * Count a native checkout as started, once per session until the shopper places an order.
	 *
	 * The takeover asks on every checkout page view, so the session marks what is counted. Without a
	 * session a new visit cannot be told from a repeated one, so nothing is counted.
	 *
	 * @return void
	 */
	private static function count_native_start() {
		if ( ! WC()->session || WC()->session->get( self::SESSION_STARTED ) ) {
			return;
		}

		WC()->session->set( self::SESSION_STARTED, 1 );
		self::bump( self::ARM_NATIVE, 'started' );
	}

	/**
	 * The option name of one counter.
	 *
	 * @param string $arm   'reign' or 'native'.
	 * @param string $field 'started' or 'completed'.
	 * @return string
	 */
	private static function count_name( $arm, $field ): string {
		return self::COUNT_PREFIX . $arm . '_' . $field;
	}

	/**
	 * One counter, read from the table.
	 *
	 * @param string $arm   'reign' or 'native'.
	 * @param string $field 'started' or 'completed'.
	 * @return int Zero when the counter has no row yet.
	 */
	private static function read_count( $arm, $field ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Fresh read of the counter.
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT option_value FROM {$wpdb->options} WHERE option_name = %s",
				self::count_name( $arm, $field )
			)
		);
	}
}
