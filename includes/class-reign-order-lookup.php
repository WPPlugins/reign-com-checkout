<?php
/**
 * Finds the one order that carries a meta value, through wc_get_orders(), so the posts store and
 * the orders table store both answer.
 *
 * The query names the value with meta_key and meta_value only: the posts store passes them on to
 * WP_Query, and the orders table store turns them into its meta query
 * (src/Internal/DataStores/Orders/OrdersTableQuery.php:316-331). meta_query is never passed: the
 * posts store refuses it with a doing_it_wrong notice
 * (includes/data-stores/class-wc-order-data-store-cpt.php:1090). Each order that comes back is
 * checked again against its own meta, so an order without the value is never returned, and two
 * orders with the same value read as none.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Reign_Order_Lookup {

	/**
	 * The one order whose meta holds a value, in any status, drafts included, and trashed orders as
	 * well when asked.
	 *
	 * WP_Query keeps the result of a query, an empty one included, in the post-queries cache group and
	 * answers the same query again from it for as long as this request reads the same last_changed
	 * value of the posts group (wp-includes/class-wp-query.php:3264-3275, :3329-3336 and :3463-3472
	 * in WordPress 7.1.4). Another PHP process that writes an order changes that value in its own
	 * cache, and in a shared one only for the requests that read it again, so a lookup that ran
	 * before the write can go on answering that no order holds the value. $uncached asks the posts
	 * store's query not to read or write that cache: it passes cache_results => false, which
	 * WP_Query reads at those lines (default true, :1983-1984) and the posts store hands on to
	 * WP_Query unchanged (includes/data-stores/class-wc-data-store-wp.php:324 in WooCommerce
	 * 11.2.1). That is local to the one query: it does not move last_changed and leaves the cached
	 * result of every other query as it is. The orders tables' query keeps no result at all
	 * (src/Internal/DataStores/Orders/OrdersTableQuery.php:1452-1456 in WooCommerce 11.2.1), so the
	 * flag changes nothing there. The order that comes back may still be a copy this request loaded
	 * earlier; fresh() reads it again.
	 *
	 * @param string $key        The meta key.
	 * @param string $value      The value to find.
	 * @param bool   $with_trash Whether a trashed order counts. Default false.
	 * @param bool   $uncached   Whether the query skips WP_Query's result cache. Default false.
	 * @return WC_Order|null Null when no order holds the value, or more than one does.
	 */
	public static function by_meta( $key, $value, bool $with_trash = false, bool $uncached = false ): ?WC_Order {
		if ( ! is_string( $key ) || '' === $key || ! is_scalar( $value ) || '' === (string) $value ) {
			return null;
		}

		$value = (string) $value;

		$args = array(
			'type'         => 'shop_order',
			'limit'        => 2,
			'status'       => array_values( array_unique( array_merge( array_keys( wc_get_order_statuses() ), array( 'wc-checkout-draft' ), $with_trash ? array( 'trash' ) : array() ) ) ),
			'meta_key'     => $key, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			'meta_value'   => $value, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			'meta_compare' => '=',
		);

		if ( $uncached ) {
			$args['cache_results'] = false;
		}

		$orders = wc_get_orders( $args );

		$found = array();
		foreach ( is_array( $orders ) ? $orders : array() as $order ) {
			if ( $order instanceof WC_Order && self::has_meta_value( $order, $key, $value ) ) {
				$found[] = $order;
			}
		}

		if ( count( $found ) > 1 ) {
			Reign_Logger::warning(
				'reign_order_lookup_ambiguous',
				array(
					// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- A log field named meta_key, not a query argument.
					'meta_key' => $key,
					'count'    => count( $found ),
				)
			);

			return null;
		}

		return 1 === count( $found ) ? $found[0] : null;
	}

	/**
	 * The order of a Reign checkout session: any session the order ever had, not only its current one.
	 *
	 * @param string $session_id The session id (chs_...).
	 * @return WC_Order|null
	 */
	public static function by_session( $session_id ): ?WC_Order {
		return self::by_meta( Reign_Keys::META_SESSION, $session_id );
	}

	/**
	 * The order a Reign order paid.
	 *
	 * @param string $reign_order_id The Reign order id (ord_...).
	 * @param bool   $with_trash     Whether a trashed order counts. Default false.
	 * @param bool   $uncached       Whether the query skips WP_Query's result cache, as by_meta() says.
	 * @return WC_Order|null
	 */
	public static function by_reign_order( $reign_order_id, bool $with_trash = false, bool $uncached = false ): ?WC_Order {
		return self::by_meta( Reign_Keys::META_ORDER_ID, $reign_order_id, $with_trash, $uncached );
	}

	/**
	 * Whether any meta row of a key on the order holds the value exactly.
	 *
	 * A key can have several rows, as META_SESSION has one per session, so every row counts.
	 *
	 * @param WC_Order $order The order.
	 * @param string   $key   The meta key.
	 * @param string   $value The value to look for.
	 * @return bool
	 */
	public static function has_meta_value( WC_Order $order, $key, $value ): bool {
		if ( ! is_scalar( $value ) || '' === (string) $value ) {
			return false;
		}

		$value = (string) $value;
		foreach ( (array) $order->get_meta( $key, false ) as $meta ) {
			$stored = $meta instanceof WC_Meta_Data ? $meta->value : $meta;
			if ( is_scalar( $stored ) && (string) $stored === $value ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The order as the database holds it now, past every copy this request keeps of it.
	 *
	 * Another request can write the order after this one loaded it. That request clears the shared
	 * caches, but the copies this request already holds stay, so a plain wc_get_order() can answer
	 * with the order as it was before the other write. Each copy is dropped first. A call that an
	 * older WooCommerce lacks is checked before use, so such a version drops the caches it has.
	 *
	 * @param int|string $order_id The order id: an int, or a string of digits.
	 * @return WC_Order|null Null when the id loads no order. An id that is not a positive whole
	 *                       number answers null at once and drops no cache.
	 */
	public static function fresh( $order_id ): ?WC_Order {
		if ( ! is_int( $order_id ) && ! ( is_string( $order_id ) && 1 === preg_match( '/\A[0-9]+\z/', $order_id ) ) ) {
			return null;
		}

		$order_id = (int) $order_id;
		if ( $order_id <= 0 ) {
			return null;
		}

		self::forget( $order_id );

		$order = wc_get_order( $order_id );

		return $order instanceof WC_Order ? $order : null;
	}

	/**
	 * Drop every copy of an order this request keeps, so the next load reads the database.
	 *
	 * Each file:line is in WordPress, or in WooCommerce 11.2.1.
	 *
	 * @param int $order_id The order id, above 0.
	 * @return void
	 */
	private static function forget( $order_id ) {
		// The posts store loads the order's post with get_post(), which WP_Post::get_instance()
		// serves from the posts group (wp-includes/class-wp-post.php:286).
		wp_cache_delete( $order_id, 'posts' );

		// The posts store reads the order's fields with get_post_meta() (read_order_data(),
		// includes/data-stores/abstract-wc-order-data-store-cpt.php:439), which get_metadata_raw()
		// serves from the post_meta group (wp-includes/meta.php:673).
		wp_cache_delete( $order_id, 'post_meta' );

		// read_items() serves the order's item rows from order-items-<id> in the orders group
		// (abstract-wc-order-data-store-cpt.php:547, set at :557 and when orders are primed at :641).
		// The orders table store inherits it.
		wp_cache_delete( 'order-items-' . $order_id, 'orders' );

		// WC_Data::read_meta_data() serves the order's meta rows from this key in the orders group
		// (includes/abstracts/abstract-wc-data.php:717, set at :728 and when orders are primed at :667;
		// the key is built at :652, the group named at includes/abstracts/abstract-wc-order.php:161).
		if ( method_exists( 'WC_Order', 'generate_meta_cache_key' ) ) {
			wp_cache_delete( WC_Order::generate_meta_cache_key( $order_id, 'orders' ), 'orders' );
		}

		if ( ! function_exists( 'wc_get_container' ) ) {
			return;
		}

		// While the orders tables are in use, wc_get_order() answers from OrderCache without reading
		// the order (WC_Order_Factory::get_order(), includes/class-wc-order-factory.php:34-40, set at
		// :51). remove() drops the order from it (src/Caching/ObjectCache.php:258).
		if ( class_exists( \Automattic\WooCommerce\Caches\OrderCache::class ) ) {
			$order_cache = wc_get_container()->get( \Automattic\WooCommerce\Caches\OrderCache::class );
			if ( is_callable( array( $order_cache, 'remove' ) ) ) {
				$order_cache->remove( $order_id );
			}
		}

		$order_util = \Automattic\WooCommerce\Utilities\OrderUtil::class;
		$engine     = \Automattic\WooCommerce\Caching\WPCacheEngine::class;
		if ( ! self::hpos_on() || ! method_exists( $order_util, 'custom_orders_table_datastore_cache_enabled' )
			|| ! $order_util::custom_orders_table_datastore_cache_enabled() || ! class_exists( $engine ) ) {
			return;
		}

		// With their own caches on, the orders tables serve the order's row from the orders_data group
		// and its meta rows from the orders_meta group, both through WPCacheEngine (in WooCommerce
		// 11.3.0: src/Internal/DataStores/Orders/OrdersTableDataStore.php:628 and :2067,
		// OrdersTableDataStoreMeta.php:23, src/Caching/WPCacheEngine.php:107). The stores' own
		// clear_cached_data() is internal code (OrdersTableDataStore.php:639), which the WooCommerce
		// Marketplace does not allow, so both entries are dropped through the public engine. Each is
		// dropped on its own: a persistent cache can answer that another request already deleted the
		// shared row while this request still holds a copy of the meta.
		$cache = wc_get_container()->get( $engine );
		foreach ( array( 'orders_data', 'orders_meta' ) as $group ) {
			$cache->delete_cached_object( (string) $order_id, $group );
		}
	}

	/**
	 * Whether the orders tables hold the orders (OrderUtil::custom_orders_table_usage_is_enabled(),
	 * src/Utilities/OrderUtil.php:39).
	 *
	 * @return bool
	 */
	private static function hpos_on(): bool {
		$util = \Automattic\WooCommerce\Utilities\OrderUtil::class;

		return class_exists( $util )
			&& is_callable( array( $util, 'custom_orders_table_usage_is_enabled' ) )
			&& true === call_user_func( array( $util, 'custom_orders_table_usage_is_enabled' ) );
	}
}
