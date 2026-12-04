<?php
/**
 * The scoreboard: what Reign did for the store today, and how the two checkouts compare.
 *
 * The panel shows today's Reign orders and revenue, the shoppers who stayed on the store's own
 * checkout because Reign could not take them, and when Reign last did something. The table shows the
 * two sides of Proof mode. The merchant's dashboard and the Scoreboard stop draw the same two pieces.
 *
 * Orders are counted from the store's own orders through wc_get_orders(), so the numbers are right on
 * both order stores. The figures are kept for a few minutes, because a busy store would otherwise
 * count its orders on every dashboard load. A new session or a paid order clears them, so the panel
 * moves as soon as something happens. Nothing about a buyer is read, kept or shown.
 *
 * Starting the listeners translates nothing: the text domain loads on init, after this runs.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Reign_Scoreboard {

	/** Option that holds when Reign last created a session or paid an order, as a Unix time. Stays out of autoload because only the admin reads it. */
	const OPTION_LAST_SYNC = 'reign_checkout_last_sync';

	/** Transient that holds the figures of the panel. It sits under the plugin's prefix, so the uninstall sweep takes it too. */
	const TRANSIENT = 'reign_checkout_score';

	/** How long the figures are kept, in seconds. */
	const TRANSIENT_SECONDS = 300;

	/** The most orders counted for one day. A day that fills it is shown with a plus sign. */
	const TODAY_CAP = 500;

	/** The figures a kept summary must hold to be believed. */
	const SUMMARY_KEYS = array( 'orders', 'revenue', 'capped', 'kept', 'last_sync' );

	/**
	 * Start the listeners.
	 *
	 * Calling this twice adds nothing: WordPress keeps one entry per callable and priority.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( Reign_Keys::ACTION_SESSION_CREATED, array( __CLASS__, 'touch' ) );
		add_action( Reign_Keys::ACTION_ORDER_PAID, array( __CLASS__, 'touch' ) );
	}

	/**
	 * Reign just did something: stamp the time and drop the kept figures.
	 *
	 * Both actions carry an order and a session, and neither is read here.
	 *
	 * @return void
	 */
	public static function touch() {
		update_option( self::OPTION_LAST_SYNC, time(), false );
		delete_transient( self::TRANSIENT );
	}

	/**
	 * When today began in the store's own time zone.
	 *
	 * A day that starts at midnight UTC would cut a store in another zone off in the middle of its
	 * day, so its evening orders would count for tomorrow.
	 *
	 * @param int|null $now The time to find the day of, or null for the current time.
	 * @return int A Unix time.
	 */
	public static function start_of_today( $now = null ): int {
		$now = null === $now ? time() : (int) $now;

		return ( new DateTimeImmutable( '@' . $now ) )->setTimezone( wp_timezone() )->setTime( 0, 0 )->getTimestamp();
	}

	/**
	 * Today's orders paid through Reign, and what they came to.
	 *
	 * An order counts once it holds a paid date from today and sits in a paid status. An order held
	 * for a mismatch has no paid date, and a cancelled or refunded one is not a sale, so neither
	 * counts. An order whose total cannot be read still counts as a sale and adds nothing to the
	 * revenue, so one odd order cannot break the dashboard.
	 *
	 * @param int|null $now The time to find the day of, or null for the current time.
	 * @param int      $cap The most orders to count. The default is the cap the scoreboard shows.
	 * @return array {
	 *     @type int  $orders  How many orders.
	 *     @type int  $revenue Their total, in minor units.
	 *     @type bool $capped  Whether the count reached the cap, so the real number may be higher.
	 * }
	 */
	public static function today( $now = null, $cap = self::TODAY_CAP ): array {
		$cap    = max( 1, (int) $cap );
		$orders = wc_get_orders(
			array(
				'type'           => 'shop_order',
				'payment_method' => Reign_Keys::GATEWAY_ID,
				'status'         => wc_get_is_paid_statuses(),
				'date_paid'      => '>=' . self::start_of_today( $now ),
				'limit'          => $cap,
				'return'         => 'objects',
			)
		);
		$orders = is_array( $orders ) ? $orders : array();

		$revenue = 0;
		foreach ( $orders as $order ) {
			try {
				$revenue += Reign_Money::to_minor( $order->get_total() );
			} catch ( InvalidArgumentException $e ) {
				// The sale stays in the count. A total that is not a number adds nothing to the revenue.
				continue;
			}
		}

		return array(
			'orders'  => count( $orders ),
			'revenue' => $revenue,
			'capped'  => count( $orders ) >= $cap,
		);
	}

	/**
	 * How many shoppers stayed on the store's own checkout because Reign could not take them.
	 *
	 * @return int The sum of the counts of every reason. 0 when nothing is recorded or the record is damaged.
	 */
	public static function sales_kept(): int {
		$data = get_option( Reign_Keys::OPTION_FALLBACKS, array() );

		if ( ! is_array( $data ) || ! isset( $data['counts'] ) || ! is_array( $data['counts'] ) ) {
			return 0;
		}

		$kept = 0;
		foreach ( $data['counts'] as $count ) {
			if ( is_int( $count ) ) {
				$kept += $count;
			}
		}

		return $kept;
	}

	/**
	 * When Reign last created a session or paid an order.
	 *
	 * @return int A Unix time, or 0 before the first.
	 */
	public static function last_sync(): int {
		return (int) get_option( self::OPTION_LAST_SYNC, 0 );
	}

	/**
	 * The figures of the panel, from the kept copy when there is a whole one.
	 *
	 * A copy that is not an array or lacks a figure is counted again, so a damaged transient cannot
	 * blank the panel.
	 *
	 * @return array The keys of SUMMARY_KEYS: orders, revenue, capped, kept and last_sync.
	 */
	public static function summary(): array {
		$kept = get_transient( self::TRANSIENT );

		if ( is_array( $kept ) && array() === array_diff( self::SUMMARY_KEYS, array_keys( $kept ) ) ) {
			return $kept;
		}

		$summary = array_merge(
			self::today(),
			array(
				'kept'      => self::sales_kept(),
				'last_sync' => self::last_sync(),
			)
		);

		set_transient( self::TRANSIENT, $summary, self::TRANSIENT_SECONDS );

		return $summary;
	}

	/**
	 * The four figures and the note that explains sales kept.
	 *
	 * @return string HTML. Every figure is escaped here, because the stats list keeps the tags a post may hold.
	 */
	public static function panel_html(): string {
		$summary = self::summary();
		$plus    = empty( $summary['capped'] ) ? '' : '+';

		$html = Reign_Admin_Ui::stats(
			array(
				array(
					__( "Today's Reign orders", 'reign-com-checkout' ),
					esc_html( number_format_i18n( (int) $summary['orders'] ) . $plus ),
				),
				array(
					__( "Today's Reign revenue", 'reign-com-checkout' ),
					wc_price( Reign_Money::from_minor( (int) $summary['revenue'] ) ) . esc_html( $plus ),
				),
				array(
					__( 'Sales kept', 'reign-com-checkout' ),
					esc_html( number_format_i18n( (int) $summary['kept'] ) ),
				),
				array(
					__( 'Last sync', 'reign-com-checkout' ),
					esc_html( self::last_sync_text( (int) $summary['last_sync'] ) ),
				),
			)
		);

		return $html . '<p class="description">'
			. esc_html__( 'Sales kept counts shoppers who stayed on your own checkout when Reign could not take them.', 'reign-com-checkout' )
			. '</p>';
	}

	/**
	 * The Proof mode table: the two checkouts side by side, and what the numbers say.
	 *
	 * It shows while shoppers are split between the two, and after the split ends for as long as any
	 * checkout is counted, so a merchant can still read the result.
	 *
	 * @return string HTML, or an empty string when Proof mode is off and nothing was counted.
	 */
	public static function arms_html(): string {
		$verdict = Reign_Proof::verdict();

		if ( ! Reign_Proof::is_active() && empty( $verdict['started_any'] ) ) {
			return '';
		}

		$reign  = $verdict['reign'];
		$native = $verdict['native'];

		$html = '<table class="reign-arms"><caption>' . esc_html__( 'Proof mode', 'reign-com-checkout' ) . '</caption>'
			. '<thead><tr><td></td>'
			. '<th scope="col">' . esc_html__( 'Reign checkout', 'reign-com-checkout' ) . '</th>'
			. '<th scope="col">' . esc_html__( 'Your WooCommerce checkout', 'reign-com-checkout' ) . '</th>'
			. '</tr></thead><tbody>'
			. self::arms_row(
				__( 'Started checkouts', 'reign-com-checkout' ),
				number_format_i18n( (int) $reign['started'] ),
				number_format_i18n( (int) $native['started'] )
			)
			. self::arms_row(
				__( 'Completed checkouts', 'reign-com-checkout' ),
				number_format_i18n( (int) $reign['completed'] ),
				number_format_i18n( (int) $native['completed'] )
			)
			. self::arms_row(
				__( 'Conversion', 'reign-com-checkout' ),
				self::rate_text( $reign['rate'] ),
				self::rate_text( $native['rate'] )
			)
			. '</tbody></table>';

		return $html . '<p>' . esc_html( self::verdict_text( $verdict ) ) . '</p>';
	}

	/**
	 * One row of the Proof mode table.
	 *
	 * @param string $label  The name of the row.
	 * @param string $reign  The figure for the Reign checkout, as plain text.
	 * @param string $native The figure for the store's own checkout, as plain text.
	 * @return string
	 */
	private static function arms_row( $label, $reign, $native ): string {
		return '<tr><th scope="row">' . esc_html( $label ) . '</th>'
			. '<td>' . esc_html( $reign ) . '</td>'
			. '<td>' . esc_html( $native ) . '</td></tr>';
	}

	/**
	 * A completion rate as the table writes it.
	 *
	 * @param float|int|null $rate The rate in percent, or null before the first checkout.
	 * @return string One decimal and a percent sign, or a dash while there is nothing to divide.
	 */
	private static function rate_text( $rate ): string {
		if ( null === $rate ) {
			return '-';
		}

		return number_format_i18n( (float) $rate, 1 ) . '%';
	}

	/**
	 * The sentence under the table.
	 *
	 * @param array $verdict What Reign_Proof::verdict() answered.
	 * @return string Plain text.
	 */
	private static function verdict_text( array $verdict ): string {
		if ( empty( $verdict['ready'] ) ) {
			/* translators: %d: the number of started checkouts each side needs before a result is called. */
			return sprintf( __( 'Too early to call: each side needs %d started checkouts.', 'reign-com-checkout' ), Reign_Proof::MIN_SAMPLE );
		}

		$lift = (float) $verdict['lift'];

		if ( $lift > 0 ) {
			/* translators: %s: the lead in percentage points, for example 5.0. */
			return sprintf( __( 'Reign checkout is ahead by %s points.', 'reign-com-checkout' ), number_format_i18n( $lift, 1 ) );
		}

		if ( $lift < 0 ) {
			/* translators: %s: the lead in percentage points, for example 5.0. */
			return sprintf( __( 'Your WooCommerce checkout is ahead by %s points.', 'reign-com-checkout' ), number_format_i18n( abs( $lift ), 1 ) );
		}

		return __( 'Both checkouts convert the same.', 'reign-com-checkout' );
	}

	/**
	 * How long ago Reign last did something, in words.
	 *
	 * @param int $last The Unix time of the last sync, or 0 before the first.
	 * @return string Plain text.
	 */
	private static function last_sync_text( $last ): string {
		if ( $last <= 0 ) {
			return __( 'Not yet', 'reign-com-checkout' );
		}

		/* translators: %s: how long ago, for example "10 minutes". */
		return sprintf( __( '%s ago', 'reign-com-checkout' ), human_time_diff( $last, time() ) );
	}
}
