<?php
/**
 * Every name the plugin stores or listens under, in one place.
 *
 * Options, transients, order meta, WooCommerce session keys, query arguments and hook names are
 * spelled here and nowhere else, so a rename or a collision check touches a single file and no
 * caller types one of these strings by hand.
 *
 * Pure PHP: constants only, so unit tests include this file directly.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Reign_Keys {

	// Identity.

	/** Source that WooCommerce groups this plugin's log lines under. */
	const LOG_SOURCE = 'reign-checkout';

	/** Start of every option and transient name, so one prefix finds everything the plugin stores. */
	const OPTION_PREFIX = 'reign_checkout_';

	/** Oldest WooCommerce the plugin runs on; the plugin header and CI use the same number. */
	const WC_MIN_VERSION = '9.2';

	/** Id of the payment gateway, which WooCommerce stores on an order as its payment method. */
	const GATEWAY_ID = 'reign';

	/** Namespace of the plugin's REST routes. */
	const REST_NAMESPACE = 'reign/v1';

	// Options.

	/** Merchant settings; autoloaded because every checkout page reads them. */
	const OPTION_SETTINGS = 'reign_checkout_settings';

	/** Connection secrets, kept apart from the autoloaded settings. */
	const OPTION_SECRETS = 'reign_checkout_secrets';

	/** The random key the sealing and signing keys come from when REIGN_CHECKOUT_SECRET is not defined. */
	const OPTION_SITE_KEY = 'reign_checkout_site_key';

	/** Record of the shoppers who were sent to the native checkout instead. */
	const OPTION_FALLBACKS = 'reign_checkout_fallbacks';

	/** Orders the reconciler could not settle. */
	const OPTION_STUCK = 'reign_checkout_stuck';

	/** State the reconciler keeps between runs. */
	const OPTION_RECONCILER = 'reign_checkout_reconciler';

	/** Start of the name of a lock; a lock is an option row, so only one request can create it. */
	const LOCK_PREFIX = 'reign_checkout_lock_';

	/** Start of the name of the row that remembers a renewal whose order a delivery found settled under the renewal's lock, or found or wrote holding its subscription marker, followed by the renewal's Reign order id (ord_...). The row holds only the time it was written. */
	const RECORDED_RENEWAL_PREFIX = 'reign_checkout_recorded_';

	// Transients.

	/** Start of the name of the transient that holds one pending connect handshake. */
	const TRANSIENT_CONNECT_PREFIX = 'reign_checkout_connect_';

	/** Start of the name of the transient that holds a first connect's answer until the admin confirms its store. */
	const TRANSIENT_CONNECT_PENDING_PREFIX = 'reign_checkout_cpend_';

	/** Start of the name of the transient that remembers one delivery already handled. */
	const TRANSIENT_DELIVERY_PREFIX = 'reign_checkout_dlv_';

	/** Cached update manifest. */
	const TRANSIENT_MANIFEST = 'reign_checkout_manifest';

	/** Marker that the watchdog ran recently, so it does not run on every request. */
	const TRANSIENT_WATCHDOG = 'reign_checkout_watchdog';

	/** User meta: this user dismissed the setup notice on the plugins screen. */
	const USER_META_NOTICE_DISMISSED = 'reign_checkout_setup_notice_dismissed';

	// Order meta.

	/** Id of the current gateway session of the order. */
	const META_SESSION_ID = '_reign_session_id';

	/** One non-unique row per session ever created for the order. */
	const META_SESSION = '_reign_session';

	/** When the current session expires. */
	const META_SESSION_EXPIRES_AT = '_reign_session_expires_at';

	/** State of the current session: open or expired. */
	const META_SESSION_STATE = '_reign_session_state';

	/** Idempotency key of the latest create request. */
	const META_IDEM_KEY = '_reign_idem_key';

	/** Hash of the request that key belongs to, so the key is not reused for a different cart. */
	const META_IDEM_HASH = '_reign_idem_hash';

	/** State of the create request: pending while it runs, answered once the gateway replied. */
	const META_IDEM_STATE = '_reign_idem_state';

	/** When the idempotency key stops being reusable. */
	const META_IDEM_EXPIRES = '_reign_idem_expires';

	/** Id of the open session an unknown create answer already held the shopper for, so each session holds once. */
	const META_UNKNOWN_HELD = '_reign_unknown_held';

	/** Id of the WooCommerce session of the shopper who started the order. */
	const META_WC_SESSION = '_reign_wc_session';

	/** How the order is priced. */
	const META_PRICING_MODE = '_reign_pricing_mode';

	/** Paid marker: the gateway order id (ord_...) once the order is paid. */
	const META_ORDER_ID = '_reign_order_id';

	/** Id of the session that paid the order. */
	const META_PAID_SESSION_ID = '_reign_paid_session_id';

	/** Time of payment. */
	const META_PAID_AT = '_reign_paid_at';

	/** Ids of further sessions that also paid the same order. */
	const META_EXTRA_PAID = '_reign_extra_paid_sessions';

	/** When the reconciler last asked the gateway about the order. */
	const META_LAST_CHECKED = '_reign_last_checked';

	/** Number of reconciler checks that failed in a row. */
	const META_CHECK_FAILURES = '_reign_check_failures';

	/** When WooCommerce's payment step first failed for a session Reign had paid. */
	const META_PAY_FAILED_AT = '_reign_pay_failed_at';

	/** On a renewal order: when a delivery first found it pending without the built marker. The merchant is told once it has been Reign_Order_Writer::PAY_RETRY_SECONDS. */
	const META_RENEWAL_UNBUILT_AT = '_reign_renewal_unbuilt_at';

	/** On a renewal order: when a delivery first could not make it keep the renewal's subscription marker (META_RENEWAL_SUBSCRIPTION_ID). The merchant is told once it has been Reign_Order_Writer::PAY_RETRY_SECONDS. */
	const META_RENEWAL_SUBSCRIPTION_UNSAVED_AT = '_reign_renewal_subscription_unsaved_at';

	/** Id of the price quote behind the session. */
	const META_QUOTE_ID = '_reign_quote_id';

	/** Total of that quote in minor units. */
	const META_QUOTE_TOTAL = '_reign_quote_total';

	/** Hash of the cart the quote priced, so a changed cart is noticed. */
	const META_QUOTE_HASH = '_reign_quote_hash';

	/** When the quote expires. */
	const META_QUOTE_EXPIRES_AT = '_reign_quote_expires_at';

	/** Quotes the draft answered, keyed by quote id, so the paid one can rebuild the draft. */
	const META_QUOTES = '_reign_checkout_quotes';

	/** Gateway refund id; stored on WooCommerce refunds, not on orders. */
	const META_REFUND_ID = '_reign_refund_id';

	/** One non-unique row per Reign subscription (sub_...) the order started. */
	const META_SUBSCRIPTION = '_reign_subscription';

	/** One non-unique row per renewal (its Reign order id, ord_...) recorded for a subscription the order started. */
	const META_RENEWAL = '_reign_renewal';

	/** On a renewal order: the Reign subscription (sub_...) it renews. */
	const META_RENEWAL_SUBSCRIPTION_ID = '_reign_renewal_subscription_id';

	/** On a renewal order: the Reign order (ord_...) of the subscription's first order. */
	const META_RENEWAL_PARENT_ORDER_ID = '_reign_renewal_parent_order_id';

	/** On a renewal order: which renewal of the subscription it is, 1 for the first. */
	const META_RENEWAL_NUMBER = '_reign_renewal_number';

	/** On a renewal order: the time at which every line of the renewal read had been saved on it. The payment waits for it. */
	const META_RENEWAL_BUILT = '_reign_renewal_built';

	// WooCommerce session keys.

	/** Id of the draft checkout kept in the shopper's WooCommerce session. */
	const WC_SESSION_DRAFT = 'reign_checkout_draft_id';

	/** Time until which the shopper stays on the native checkout. */
	const WC_SESSION_NATIVE_UNTIL = 'reign_checkout_native_until';

	/** Number of attempts to start a session during this shopper session. */
	const WC_SESSION_ATTEMPTS = 'reign_checkout_attempts';

	/** Marker that tells the return handler to pull the order state from the gateway. */
	const WC_SESSION_PULL = 'reign_checkout_pull';

	/** Hold after a 409 CONFLICT that keeps the native checkout closed: array( 'order_id' => int, 'until' => int ). */
	const WC_SESSION_PAYMENT_HOLD = 'reign_checkout_payment_hold';

	/**
	 * Sessions the plugin could not confirm closed when the shopper left for the store's checkout,
	 * which that checkout asks about before it takes an order: a list of
	 * array( 'order_id' => int, 'session_id' => string, 'until' => int ).
	 */
	const WC_SESSION_UNCLOSED = 'reign_checkout_unclosed';

	// Query arguments and the WooCommerce API endpoint.

	/** Query argument that carries the signed return token. */
	const QUERY_RETURN_TOKEN = 'reign_rt';

	/** Query argument that carries the order id on the way back. */
	const QUERY_BACK_ORDER = 'reign_o';

	/** Query argument that carries the session token on the way back. */
	const QUERY_BACK_TOKEN = 'reign_s';

	/** Name of the wc-api endpoint the shopper returns through. */
	const WC_API_BACK = 'reign_back';

	// Hooks.

	/** Action Scheduler hook of the reconciler run. */
	const ACTION_RECONCILE = 'reign_checkout_reconcile';

	/** Action Scheduler group of every action the plugin schedules. */
	const ACTION_GROUP = 'reign-checkout';

	/** Filter that lets a site keep the plugin from taking over a checkout. */
	const FILTER_TAKE_OVER = 'reign_checkout_take_over';

	/** Filter that lets a site refuse a cart every eligibility check accepts. */
	const FILTER_CART_ELIGIBILITY = 'reign_checkout_cart_eligibility';

	/** Filter that answers a session read before any request is made, for tests and for sites. */
	const FILTER_PRE_READ_SESSION = 'reign_checkout_pre_read_session';

	/** Filter that answers the link for an order's Reign transaction id; an empty string prints no link. */
	const FILTER_TRANSACTION_URL = 'reign_checkout_transaction_url';

	/** Action that fires after a gateway session is created for an order. */
	const ACTION_SESSION_CREATED = 'reign_checkout_session_created';

	/** Action that fires after an order is marked paid. */
	const ACTION_ORDER_PAID = 'reign_checkout_order_paid';

	/** Action that fires when a shopper falls back to the native checkout. */
	const ACTION_FALLBACK = 'reign_checkout_fallback';
}
