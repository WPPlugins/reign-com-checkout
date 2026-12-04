<?php
/**
 * Preview sessions: a real product of the store on Reign's hosted checkout, in a session that can
 * never be paid.
 *
 * Before going live, the merchant sees one of their own products at its own price on the checkout
 * their shoppers will get. Reign prices a session from an order, so a draft order of one product is
 * built for the create and deleted before create() returns. The draft holds no stock and carries no
 * session, and no session or payment action fires for it, so nothing that settles or counts real
 * checkouts ever sees it. The session's mode is preview, which Reign shows and never charges.
 *
 * Only the session id and its expiry are kept, never the hosted URL: its query holds the cart's
 * possession token. Later page loads ask Reign whether the merchant opened the preview, and the
 * first view fires ACTION_VIEWED once.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Reign_Preview {

	/** Option that holds the preview waiting for its first view: its session id and expiry, never its URL. */
	const OPTION_PENDING = 'reign_checkout_preview';

	/** Transient that keeps the reads of the pending preview READ_EVERY seconds apart. */
	const TRANSIENT_READ = 'reign_checkout_preview_read';

	/** Seconds between two reads of the pending preview, so a burst of page loads asks Reign once. */
	const READ_EVERY = 15;

	/** Life of a preview session in minutes; a look at the page needs far less than a checkout's life. */
	const EXPIRES_MINUTES = 60;

	/** The created_via of a preview's draft, so a draft a crash left behind is told apart from a shopper's. */
	const CREATED_VIA = 'reign-checkout-preview';

	/** Action that fires once Reign says the merchant opened the preview; the test pilot badge hears it. */
	const ACTION_VIEWED = 'reign_checkout_admin_preview_viewed';

	/**
	 * The products a preview can show, newest first: published simple and variable products in stock,
	 * each listed as what an order line would hold.
	 *
	 * A variable product is listed as its first variation that can be sold, because an order line
	 * holds a variation and never the variable product itself.
	 *
	 * @param int $limit The most products read.
	 * @return array A list of array( 'id' => int, 'name' => string ).
	 */
	public static function candidates( $limit = 20 ): array {
		$products = wc_get_products(
			array(
				'status'       => 'publish',
				'type'         => array( 'simple', 'variable' ),
				'limit'        => (int) $limit,
				'orderby'      => 'date',
				'order'        => 'DESC',
				'stock_status' => 'instock',
			)
		);

		if ( ! is_array( $products ) ) {
			return array();
		}

		$candidates = array();
		foreach ( $products as $product ) {
			if ( ! $product instanceof WC_Product ) {
				continue;
			}

			$sellable = self::sellable( $product );
			if ( null !== $sellable ) {
				$candidates[] = array(
					'id'   => $sellable->get_id(),
					'name' => $sellable->get_name(),
				);
			}
		}

		return $candidates;
	}

	/**
	 * The product a preview shows.
	 *
	 * @param int $id The product the merchant chose, or 0 for the newest one that can be sold.
	 * @return WC_Product|null Null when there is none.
	 */
	public static function product( $id = 0 ) {
		$id = (int) $id;

		if ( $id > 0 ) {
			$product = wc_get_product( $id );

			return $product instanceof WC_Product ? self::sellable( $product ) : null;
		}

		$candidates = self::candidates();
		if ( array() === $candidates ) {
			return null;
		}

		$product = wc_get_product( $candidates[0]['id'] );

		return $product instanceof WC_Product ? $product : null;
	}

	/**
	 * Create a preview session of a product, through the client and the body builder a shopper's
	 * checkout uses, and delete its draft before returning.
	 *
	 * @param int $product_id The product the merchant chose, or 0 for the newest one that can be sold.
	 * @return array ok; code, empty when ok; status, the HTTP status of Reign's answer and 0 when the
	 *               plugin itself stopped; url, the hosted page; session_id; and expires_at, a Unix
	 *               time. url and session_id are '' and expires_at is 0 unless ok. An answer missing
	 *               what a session has, a host that is not this store's, and a session that is not a
	 *               preview are refused with status 0, and the URL of a refused answer is never
	 *               handed back.
	 */
	public static function create( $product_id = 0 ): array {
		$product = self::product( $product_id );
		if ( null === $product ) {
			return self::refused( 'no_product' );
		}

		$client = Reign_Client::from_settings();
		if ( is_wp_error( $client ) ) {
			return self::refused( $client->get_error_code() );
		}

		// WC_Abstract_Order::save() catches only an Exception (includes/abstracts/abstract-wc-order.php:304),
		// so an Error thrown by a save hook reaches this catch too.
		try {
			$order = self::draft( $product );
		} catch ( Throwable $e ) {
			Reign_Logger::warning( 'reign_preview_draft_failed', array( 'error' => get_class( $e ) ) );

			return self::refused( 'draft_failed' );
		}

		try {
			$payload = Reign_Payload::from_order(
				$order,
				array(
					'mode'         => 'preview',
					'pricing_mode' => 'fixed',
				)
			);
			if ( is_wp_error( $payload ) ) {
				return self::refused( $payload->get_error_code() );
			}

			$payload['expiresInMinutes'] = self::EXPIRES_MINUTES;

			// Leaving the preview brings the merchant back to the preview stop. The body builder's return
			// URLs are https, and admin_url() picks https only on an https request (set_url_scheme(),
			// wp-includes/link-template.php:3936), so https is asked for here too.
			$payload['returnUrls']['cancel'] = admin_url( 'admin.php?page=reign-checkout&stop=4', 'https' );

			// Each press of the button is a new preview, so each create gets a new key.
			$result = $client->create_session( $payload, wp_generate_uuid4() );
		} finally {
			self::discard( $order );
		}

		if ( ! $result->ok ) {
			Reign_Logger::warning(
				'reign_preview_refused',
				array(
					'code'   => $result->code,
					'status' => $result->status,
				)
			);

			return self::refused( $result->code, $result->status );
		}

		// checked_url() answers '' both for an answer it cannot read and for a host that is not this
		// store's. An answer missing what a session has is no reason to reconnect, so it is told apart first.
		if ( ! self::well_formed( $result->data ) ) {
			Reign_Logger::error( 'reign_preview_malformed', array( 'status' => $result->status ) );

			return self::refused( 'reign_preview_malformed' );
		}

		$url = Reign_Takeover::checked_url( $result->data );
		if ( '' === $url ) {
			Reign_Logger::error( 'reign_preview_host_mismatch', array( 'status' => $result->status ) );

			return self::refused( 'host_mismatch' );
		}

		// Only a preview session can never be charged. An answer of any other mode is dropped with its
		// URL, so nobody can reach a payable session whose draft is already gone.
		if ( 'preview' !== ( $result->data['mode'] ?? '' ) ) {
			Reign_Logger::error(
				'reign_preview_wrong_mode',
				array(
					'session_id' => $result->data['id'],
					'status'     => $result->status,
				)
			);

			return self::refused( 'reign_preview_wrong_mode' );
		}

		Reign_Logger::info( 'reign_preview_created', array( 'session_id' => $result->data['id'] ) );

		return array(
			'ok'         => true,
			'code'       => '',
			'status'     => $result->status,
			'url'        => $url,
			'session_id' => (string) $result->data['id'],
			'expires_at' => (int) strtotime( (string) $result->data['expiresAt'] ),
		);
	}

	/**
	 * Try a preview, to see whether Reign would take a checkout of this store.
	 *
	 * A store with no product that can be sold passes untried, since there is nothing to send yet.
	 *
	 * @return array What create() answers, and no_product, true when there is nothing to try.
	 */
	public static function preflight(): array {
		if ( null === self::product() ) {
			$answer               = self::refused( '' );
			$answer['ok']         = true;
			$answer['no_product'] = true;

			return $answer;
		}

		$answer               = self::create();
		$answer['no_product'] = false;

		return $answer;
	}

	/**
	 * Keep the preview the merchant opened, so later page loads can ask Reign whether anyone has viewed it.
	 *
	 * Only the id and the expiry are kept. The row stays out of autoload because only the admin reads it.
	 *
	 * @param string $session_id The session id.
	 * @param int    $expires_at When the session expires, as a Unix time.
	 * @return void
	 */
	public static function remember( $session_id, $expires_at ) {
		update_option(
			self::OPTION_PENDING,
			array(
				'session_id' => (string) $session_id,
				'expires_at' => (int) $expires_at,
			),
			false
		);
	}

	/**
	 * The preview waiting for its first view.
	 *
	 * @return array|null array( 'session_id' => string, 'expires_at' => int ), or null when none waits.
	 */
	public static function pending() {
		$pending = get_option( self::OPTION_PENDING );
		if ( ! is_array( $pending ) || ! isset( $pending['session_id'] ) || ! is_string( $pending['session_id'] ) || '' === $pending['session_id'] ) {
			return null;
		}

		return array(
			'session_id' => $pending['session_id'],
			'expires_at' => isset( $pending['expires_at'] ) ? (int) $pending['expires_at'] : 0,
		);
	}

	/**
	 * Ask Reign whether the merchant opened the pending preview, and fire ACTION_VIEWED on the first view.
	 *
	 * A preview past its expiry is dropped without a read, so a session nobody opened is not asked
	 * about forever. A failed read changes nothing, and a later page load asks again.
	 *
	 * @param int|null $now The time to hold the expiry against, or null for time().
	 * @return bool True only on the call that saw the first view.
	 */
	public static function check_first_view( $now = null ): bool {
		$now     = null === $now ? time() : (int) $now;
		$pending = self::pending();
		if ( null === $pending ) {
			return false;
		}

		if ( $pending['expires_at'] <= $now ) {
			delete_option( self::OPTION_PENDING );

			return false;
		}

		if ( false !== get_transient( self::TRANSIENT_READ ) ) {
			return false;
		}
		set_transient( self::TRANSIENT_READ, 1, self::READ_EVERY );

		$session = Reign_Plugin::read_session( $pending['session_id'] );
		if ( is_wp_error( $session ) || empty( $session['firstViewedAt'] ) ) {
			return false;
		}

		delete_option( self::OPTION_PENDING );
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- The hook name is a class constant that starts with reign_checkout_.
		do_action( self::ACTION_VIEWED );

		return true;
	}

	/**
	 * What the merchant can do when a preview is refused.
	 *
	 * Lines for failures the plugin makes itself never blame Reign, since nothing reached it.
	 *
	 * @param string $code The code create() answered.
	 * @return string Plain text; the caller escapes it.
	 */
	public static function fix_for( $code ): string {
		$code = (string) $code;

		switch ( $code ) {
			case 'no_product':
				return __( 'Add a published product with a price, then press this button again.', 'reign-com-checkout' );

			case 'reign_not_connected':
			case 'reign_key_mode_mismatch':
			case 'CONNECTION_NOT_ACTIVE':
			case 'INVALID_API_KEY':
			case 'reign_http_401':
				return __( 'Reconnect to Reign on the Connect step, then press this button again.', 'reign-com-checkout' );

			case 'NOT_FOUND':
			case 'reign_http_404':
				return __( "Reign could not find this store's connection. Press Reconnect on the Connect step, or ask Reign support.", 'reign-com-checkout' );

			case 'TOKENIZER_NOT_SPREEDLY':
				return __( 'This store must take cards through Spreedly before it can go live. Ask Reign support to move it, then press this button again.', 'reign-com-checkout' );

			case 'STORE_NOT_CHARGEABLE':
				return __( 'Your Reign store has no processor that can take this charge yet. Finish payments setup in Reign, then press this button again.', 'reign-com-checkout' );

			case 'NO_BILLING_TYPE':
				return __( 'Finish your store setup in Reign first: it has no default billing type yet.', 'reign-com-checkout' );

			case 'DIRECT_SALES_BLOCKED':
				return __( 'This store blocks direct sales, so it cannot take checkouts. Allow direct sales in Reign, then press this button again.', 'reign-com-checkout' );

			case 'STORE_NOT_ACCEPTING_PAYMENTS':
				return __( 'Your Reign store is not accepting payments yet. Finish setup in Reign, then press this button again.', 'reign-com-checkout' );

			case 'RETURN_URL_NOT_ALLOWED':
				return __( "Reign's Domain URL for this store does not match this site. Fix the store's Domain URL in Reign, then press this button again.", 'reign-com-checkout' );

			case 'host_mismatch':
				return __( 'Reign answered with a different checkout host. Press Reconnect on the Connect step, then try again.', 'reign-com-checkout' );

			case 'reign_currency_not_supported':
				return __( 'Reign.com Checkout takes USD only for now. Change the store currency in WooCommerce settings, then press this button again.', 'reign-com-checkout' );

			case 'reign_amount_over_limit':
			case 'AMOUNT_LIMIT_EXCEEDED':
				return __( "This product's price is over Reign's limit. Pick another product.", 'reign-com-checkout' );

			case 'RATE_LIMITED':
				return __( 'Too many tries. Wait a minute, then press this button again.', 'reign-com-checkout' );

			case 'reign_timeout':
			case 'reign_transport':
				return self::no_answer();

			case 'reign_preview_malformed':
			case 'reign_bad_json':
				return __( "Reign's answer could not be read. Press this button again in a minute, or ask Reign support if it keeps happening.", 'reign-com-checkout' );

			case 'reign_preview_wrong_mode':
				return __( 'Reign answered with a session that is not a preview, so it was not used. Ask Reign support before you go live.', 'reign-com-checkout' );

			case 'draft_failed':
				return __( 'WooCommerce could not save a test order, so nothing was sent to Reign. Press this button again. If it keeps happening, open WooCommerce > Status > Logs and look for reign-checkout.', 'reign-com-checkout' );

			case 'reign_totals_mismatch':
				return __( "The totals WooCommerce worked out for this product do not add up, so nothing was sent to Reign. Check the product's price and your tax settings, or pick another product.", 'reign-com-checkout' );

			case 'reign_negative_fee':
				return __( 'Something on your store adds a fee below zero, which Reign.com Checkout cannot send, so nothing was sent to Reign. Turn off what adds that fee, then press this button again.', 'reign-com-checkout' );

			case 'reign_bad_payload':
			case 'reign_bad_idempotency_key':
			case 'reign_bad_session_id':
				return __( 'Reign.com Checkout stopped before sending anything to Reign. Press this button again, and if it keeps happening, ask Reign support.', 'reign-com-checkout' );
		}

		if ( 0 === strpos( $code, 'reign_http_5' ) ) {
			return self::no_answer();
		}

		return sprintf(
			/* translators: %s: the code Reign refused the preview with, such as STORE_SUSPENDED. */
			__( 'Reign refused this (%s). Press this button again, or ask Reign support with that code.', 'reign-com-checkout' ),
			$code
		);
	}

	/**
	 * Delete a draft for good, with its notes.
	 *
	 * WooCommerce 9.2 leaves an order's notes in the comments table when it deletes an order kept in
	 * its own order tables, so the notes go first. The draft goes even when deleting a note throws.
	 *
	 * @param WC_Order $order The draft.
	 * @return void
	 */
	private static function discard( WC_Order $order ) {
		// An order_id of 0 would read every order's notes, since a post_id of 0 filters nothing
		// (WP_Comment_Query::get_comment_ids(), wp-includes/class-wp-comment-query.php:729), and a draft
		// with no id has nothing stored.
		$id = (int) $order->get_id();
		if ( 0 >= $id ) {
			return;
		}

		try {
			foreach ( wc_get_order_notes( array( 'order_id' => $id ) ) as $note ) {
				wc_delete_order_note( (int) $note->id );
			}
		} finally {
			$order->delete( true );
		}
	}

	/**
	 * A draft order for one unit of the product, priced by WooCommerce, for create() to send and delete.
	 *
	 * No stock is held: the draft lives for one request and can never be paid, so a hold would only
	 * keep the stock from shoppers meanwhile. The draft carries no session, so nothing that settles
	 * Reign orders ever looks for it.
	 *
	 * @param WC_Product $product A product sellable() accepted.
	 * @return WC_Order The saved draft.
	 * @throws Exception When WooCommerce could not save the draft. Whatever a save hook throws also
	 *                   leaves here, after the draft and its notes are deleted.
	 */
	private static function draft( WC_Product $product ): WC_Order {
		$order = new WC_Order();
		$order->set_status( 'checkout-draft' );
		$order->set_created_via( self::CREATED_VIA );
		$order->set_currency( get_woocommerce_currency() );
		$order->set_prices_include_tax( 'yes' === get_option( 'woocommerce_prices_include_tax' ) );

		try {
			// add_product() saves its line at once, under the order's id at that moment
			// (includes/abstracts/abstract-wc-order.php:2138), so the order is saved first and a
			// failed save leaves no line without an order.
			$order->save();

			// save() logs an Exception itself and returns. When the Exception stopped the create, the
			// order has no id.
			if ( 0 >= (int) $order->get_id() ) {
				throw new Exception( 'not_saved' );
			}

			$order->add_product( $product, 1 );
			$order->calculate_totals();
			$order->save();
		} catch ( Throwable $e ) {
			self::discard( $order );

			throw $e;
		}

		return $order;
	}

	/**
	 * What the merchant can do when Reign gave no answer.
	 *
	 * @return string
	 */
	private static function no_answer(): string {
		return __( 'Reign did not answer. Press this button again in a minute.', 'reign-com-checkout' );
	}

	/**
	 * The answer create() gives when it refuses a preview.
	 *
	 * @param string $code   Why.
	 * @param int    $status The HTTP status of Reign's refusal, or 0 when the plugin itself stopped.
	 * @return array
	 */
	private static function refused( $code, $status = 0 ): array {
		return array(
			'ok'         => false,
			'code'       => (string) $code,
			'status'     => (int) $status,
			'url'        => '',
			'session_id' => '',
			'expires_at' => 0,
		);
	}

	/**
	 * The product, or the first variation of a variable product, when it can be sold: purchasable,
	 * in stock and priced above zero.
	 *
	 * WooCommerce counts a product at a price of 0 as purchasable (WC_Product::is_purchasable(),
	 * includes/abstracts/abstract-wc-product.php:1785), so the price is checked here too: a preview
	 * at no price shows nothing of a real charge.
	 *
	 * @param WC_Product $product A product.
	 * @return WC_Product|null Null when nothing of it can be sold.
	 */
	private static function sellable( WC_Product $product ) {
		$choices = $product->is_type( 'variable' ) ? $product->get_children() : array( $product );

		foreach ( $choices as $choice ) {
			$choice = $choice instanceof WC_Product ? $choice : wc_get_product( $choice );

			if ( $choice instanceof WC_Product && $choice->is_purchasable() && $choice->is_in_stock() && (float) $choice->get_price() > 0 ) {
				return $choice;
			}
		}

		return null;
	}

	/**
	 * Whether a created session's answer holds what create() reads: an id of Reign's form, a URL with a
	 * scheme and a host, and an expiry strtotime() can read.
	 *
	 * @param mixed $data The decoded answer.
	 * @return bool
	 */
	private static function well_formed( $data ): bool {
		if ( ! is_array( $data ) ) {
			return false;
		}

		foreach ( array( 'id', 'url', 'expiresAt' ) as $key ) {
			if ( ! isset( $data[ $key ] ) || ! is_string( $data[ $key ] ) || '' === $data[ $key ] ) {
				return false;
			}
		}

		if ( 1 !== preg_match( Reign_Client::SESSION_ID_PATTERN, $data['id'] ) || false === strtotime( $data['expiresAt'] ) ) {
			return false;
		}

		$parts = wp_parse_url( $data['url'] );

		return is_array( $parts ) && isset( $parts['scheme'], $parts['host'] );
	}
}
