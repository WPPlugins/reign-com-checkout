<?php
/**
 * The check-up: one pure function per check, a score out of 100, and the rules for the connect link.
 *
 * Each check takes a plain facts array and answers a result: the id, the label, the weight, whether
 * a failure blocks Connect, the status and one plain line that names the fix. No check reads
 * WordPress, WooCommerce, the database or the network, so the rules can be tested with arrays and
 * the code that gathers the facts stays apart from them. Only the words go through the translation
 * function, and the last two public methods keep the latest answer in a transient.
 *
 * The weights add up to 100. A pass earns its whole weight and a heads-up earns half of it, so a
 * store with only heads-ups still sees how much room is left.
 *
 * The words are translated when a check runs, never when the class loads, so call the checks from
 * the init action on.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Reign_Checkup {

	/** The check passes. */
	const PASS = 'pass';

	/** The check found something worth a look that does not stop Connect. */
	const HEADS_UP = 'heads_up';

	/** The check found a problem the merchant has to fix. */
	const FIX = 'fix';

	/** The check cannot tell yet, because it needs a connection first. */
	const WAITING = 'waiting';

	/** The check only informs. */
	const INFO = 'info';

	/** Transient that holds the latest check-up. A new connection deletes it under this same name. */
	const TRANSIENT_LATEST = 'reign_checkout_checkup';

	/** How long the latest check-up is kept, in seconds. */
	const LATEST_SECONDS = 600;

	/** How far past its due time the next WP-Cron run may be before cron counts as stalled, in seconds. */
	const CRON_DRIFT_SECONDS = 900;

	/** The share of products, in whole percent, that should have a SKU and an image. */
	const SHARE_MINIMUM = 80;

	/** The longest address the connect link accepts, in characters. */
	const CONNECT_URL_MAX_CHARS = 2048;

	/** Plugins that rebuild the checkout page, which Reign.com Checkout also replaces. */
	const TAKEOVER_PLUGINS = array(
		'cartflows/cartflows.php',
		'cartflows-pro/cartflows-pro.php',
		'funnel-builder/funnel-builder.php',
		'funnel-builder-pro/funnel-builder-pro.php',
		'woofunnels-aero-checkout/woofunnels-aero-checkout.php',
		'checkout-for-woocommerce/checkout-for-woocommerce.php',
		'fluid-checkout/fluid-checkout.php',
	);

	/**
	 * Page cache plugins that leave the cart and checkout pages alone.
	 *
	 * WooCommerce defines DONOTCACHEPAGE on those pages (WC_Cache_Helper::prevent_caching() and
	 * set_nocache_constants(), includes/class-wc-cache-helper.php:49-67 and :275-276), and these
	 * plugins honor it.
	 */
	const CACHE_RESPECTS_WOOCOMMERCE = array(
		'wp-rocket/wp-rocket.php',
		'litespeed-cache/litespeed-cache.php',
		'w3-total-cache/w3-total-cache.php',
		'wp-super-cache/wp-cache.php',
		'cache-enabler/cache-enabler.php',
	);

	/** Page cache plugins whose cart and checkout exclusion the merchant has to check by hand. */
	const CACHE_CHECK_BY_HAND = array(
		'wp-fastest-cache/wpFastestCache.php',
		'sg-cachepress/sg-cachepress.php',
		'breeze/breeze.php',
		'nitropack/main.php',
		'hummingbird-performance/wp-hummingbird.php',
	);

	/**
	 * Whether the site is served over HTTPS.
	 *
	 * The check needs both facts. is_ssl says this request came over TLS. The saved address, which is
	 * the home option with WP_HOME applied, says what visitors get.
	 *
	 * The saved address is read from the option and not from home_url(). home_url() answers https on
	 * any request that came over TLS (get_home_url() in wp-includes/link-template.php:3471-3477), so
	 * an admin page served over TLS would hide a saved address that says http. A storefront visitor on
	 * such a site gets http, so the takeover never starts.
	 *
	 * @param array $f The facts.
	 * @return array
	 */
	public static function check_https( array $f ): array {
		$label = __( 'Site served over HTTPS', 'reign-com-checkout' );
		$home  = self::url_parts( self::text( $f, 'home_url' ) );
		$https = self::flag( $f, 'is_ssl' ) && isset( $home['scheme'] ) && 'https' === strtolower( $home['scheme'] );

		if ( $https ) {
			return self::result( 'https', $label, 15, true, self::PASS );
		}

		return self::result(
			'https',
			$label,
			15,
			true,
			self::FIX,
			__( 'Turn on HTTPS for your site and set its WordPress address to https, then press Run check-up again.', 'reign-com-checkout' )
		);
	}

	/**
	 * Whether WooCommerce, WordPress and PHP are at least as new as Reign.com Checkout needs.
	 *
	 * A version that is missing is older than any floor, so a fact that could not be read fails
	 * closed. A WooCommerce release in a newer series than the tested one is a heads-up and not a
	 * failure. The series is the first two numbers, so a patch release inside the tested series
	 * does not warn, and the numbers compare as numbers, so 11.10 is newer than 11.2.
	 *
	 * @param array $f The facts.
	 * @return array
	 */
	public static function check_versions( array $f ): array {
		$label  = __( 'WooCommerce, WordPress and PHP versions', 'reign-com-checkout' );
		$floors = array(
			array( 'WooCommerce', self::text( $f, 'wc_version' ), self::text( $f, 'wc_min' ) ),
			array( 'WordPress', self::text( $f, 'wp_version' ), self::text( $f, 'requires_wp' ) ),
			array( 'PHP', self::text( $f, 'php_version' ), self::text( $f, 'requires_php' ) ),
		);

		foreach ( $floors as $floor ) {
			if ( version_compare( $floor[1], $floor[2], '<' ) ) {
				return self::result(
					'versions',
					$label,
					10,
					true,
					self::FIX,
					sprintf(
						/* translators: 1: WooCommerce, WordPress or PHP, whichever is too old. 2: the oldest version of it that Reign.com Checkout works with. */
						__( 'Update %1$s to %2$s or newer, then press Run check-up again.', 'reign-com-checkout' ),
						$floor[0],
						$floor[2]
					)
				);
			}
		}

		$tested = self::text( $f, 'wc_tested' );
		$series = self::series( self::text( $f, 'wc_version' ) );

		if ( '' !== $tested && version_compare( $series, $tested, '>' ) ) {
			return self::result(
				'versions',
				$label,
				10,
				true,
				self::HEADS_UP,
				sprintf(
					/* translators: 1: the WooCommerce version this store runs. 2: the newest WooCommerce version this plugin is tested with. */
					__( 'WooCommerce %1$s is newer than the %2$s this plugin was tested with. It should work. Update Reign.com Checkout when a new version is offered.', 'reign-com-checkout' ),
					self::text( $f, 'wc_version' ),
					$tested
				)
			);
		}

		return self::result( 'versions', $label, 10, true, self::PASS );
	}

	/**
	 * Whether the site's own REST API answers.
	 *
	 * The ping route refuses a call that is not signed with a 401 whose code starts with reign_, and
	 * only that answer passes, because it proves the request reached the plugin. A 200 means
	 * something other than the plugin answered. A 3xx means the site redirects the address, which
	 * Reign does not follow. A 401 without the code comes from something in front of the site, such
	 * as basic auth. A 404 means the route is not registered.
	 *
	 * @param array $f The facts.
	 * @return array
	 */
	public static function check_rest( array $f ): array {
		$label  = __( 'REST API reachable', 'reign-com-checkout' );
		$status = self::whole( $f, 'loopback_status' );
		$code   = self::text( $f, 'loopback_code' );

		if ( 401 === $status && 0 === strpos( $code, 'reign_' ) ) {
			return self::result( 'rest', $label, 15, true, self::PASS );
		}

		if ( 300 <= $status && $status <= 399 ) {
			return self::result(
				'rest',
				$label,
				15,
				true,
				self::FIX,
				__( 'Your site redirects its REST API address. Reign calls that address directly and does not follow a redirect, so remove the redirect, then press Run check-up again.', 'reign-com-checkout' )
			);
		}

		return self::result(
			'rest',
			$label,
			15,
			true,
			self::FIX,
			__( 'WordPress could not reach its own REST API. Check that your site is public and its REST API is on, then press Run check-up again.', 'reign-com-checkout' )
		);
	}

	/**
	 * Whether this site can reach Reign.
	 *
	 * Any HTTP answer counts, even an error page, because it proves the request left the site and
	 * a server answered.
	 *
	 * @param array $f The facts.
	 * @return array
	 */
	public static function check_reach_reign( array $f ): array {
		$label = __( 'This site can reach Reign', 'reign-com-checkout' );

		if ( self::whole( $f, 'reach_status' ) > 0 ) {
			return self::result( 'reach_reign', $label, 15, true, self::PASS );
		}

		return self::result(
			'reach_reign',
			$label,
			15,
			true,
			self::FIX,
			sprintf(
				/* translators: %s: the host name of the Reign API. */
				__( 'This site could not reach Reign. Ask your host to allow outbound HTTPS to %s, then press Run check-up again.', 'reign-com-checkout' ),
				self::text( $f, 'api_host' )
			)
		);
	}

	/**
	 * Whether Reign can reach this site.
	 *
	 * Only the one-click flow proves it, because the portal refuses to approve a site it cannot
	 * reach. A pasted key proves nothing about reach, so the merchant is pointed to Test connection.
	 * The check does not block for the same reason: the portal does the refusing.
	 *
	 * @param array $f The facts.
	 * @return array
	 */
	public static function check_reach_site( array $f ): array {
		$label = __( 'Reign can reach this site', 'reign-com-checkout' );

		if ( ! self::flag( $f, 'connected' ) ) {
			return self::result(
				'reach_site',
				$label,
				10,
				false,
				self::WAITING,
				__( 'Reign checks this when you press Connect.', 'reign-com-checkout' )
			);
		}

		if ( 'pkce' === self::text( $f, 'connect_path' ) ) {
			return self::result( 'reach_site', $label, 10, false, self::PASS );
		}

		return self::result(
			'reach_site',
			$label,
			10,
			false,
			self::HEADS_UP,
			__( "On your store's WooCommerce card in Reign, press Test connection to prove Reign can reach this site.", 'reign-com-checkout' )
		);
	}

	/**
	 * Whether an older Reign plugin is running next to this one.
	 *
	 * Two Reign paths on one store would both try to take the checkout.
	 *
	 * @param array $f The facts.
	 * @return array
	 */
	public static function check_legacy( array $f ): array {
		$label = __( 'No older Reign plugin running', 'reign-com-checkout' );

		if ( ! self::flag( $f, 'legacy' ) ) {
			return self::result( 'legacy', $label, 10, true, self::PASS );
		}

		return self::result(
			'legacy',
			$label,
			10,
			true,
			self::FIX,
			__( 'Deactivate the old Shopify bridge plugin or the old Reign demo plugin, then press Run check-up again. Run one Reign path per store, never two.', 'reign-com-checkout' )
		);
	}

	/**
	 * Whether the shop uses the currency Reign holds for the store, with two decimals.
	 *
	 * Amounts reach Reign as whole minor units, which agree with the shop's prices only when the
	 * currency is the same and has two decimals. Reign's currency is known only after a connect, so
	 * before one there is nothing to compare and the check waits.
	 *
	 * @param array $f The facts.
	 * @return array
	 */
	public static function check_currency( array $f ): array {
		$label = __( 'Store currency matches Reign', 'reign-com-checkout' );
		$store = self::text( $f, 'store_currency' );

		if ( ! self::flag( $f, 'connected' ) || '' === $store ) {
			return self::result(
				'currency',
				$label,
				5,
				true,
				self::WAITING,
				__( "Reign reads your store's currency when you connect.", 'reign-com-checkout' )
			);
		}

		$shop     = self::text( $f, 'wc_currency' );
		$decimals = self::whole( $f, 'wc_decimals' );

		if ( $shop === $store && 2 === $decimals ) {
			return self::result( 'currency', $label, 5, true, self::PASS );
		}

		return self::result(
			'currency',
			$label,
			5,
			true,
			self::FIX,
			sprintf(
				/* translators: 1: the currency code the shop sells in. 2: the number of decimals the shop uses. 3: the currency code Reign holds for the store. */
				__( 'Your shop sells in %1$s with %2$d decimals. Reign.com Checkout takes %3$s with 2 decimals. Change the currency in WooCommerce settings, then press Run check-up again.', 'reign-com-checkout' ),
				$shop,
				$decimals,
				$store
			)
		);
	}

	/**
	 * Whether the key that seals the stored Reign keys lives outside the database.
	 *
	 * The sealing key is REIGN_CHECKOUT_SECRET when wp-config.php defines it. Otherwise it is the
	 * random site key the plugin keeps in an option, in the same database as the keys it seals.
	 *
	 * @param array $f The facts.
	 * @return array
	 */
	public static function check_salts( array $f ): array {
		$label = __( 'Secrets key outside the database', 'reign-com-checkout' );

		if ( self::flag( $f, 'secret_constant' ) ) {
			return self::result( 'salts', $label, 5, false, self::PASS );
		}

		return self::result(
			'salts',
			$label,
			5,
			false,
			self::HEADS_UP,
			__( 'The key that seals your Reign keys is stored in the database, so they are only as safe as the database. Define REIGN_CHECKOUT_SECRET in wp-config.php to keep it out. If you are already connected, press Reconnect afterwards.', 'reign-com-checkout' )
		);
	}

	/**
	 * Whether enough products have a SKU and an image.
	 *
	 * Checkout shows both, so a catalog that mostly lacks them looks unfinished. A share is a whole
	 * percent rounded down, so 79 of 100 never rounds up to the minimum.
	 *
	 * @param array $f The facts.
	 * @return array
	 */
	public static function check_products( array $f ): array {
		$label = __( 'Products have SKUs and images', 'reign-com-checkout' );
		$total = self::whole( $f, 'products_total' );

		if ( $total < 1 ) {
			return self::result(
				'products',
				$label,
				3,
				false,
				self::HEADS_UP,
				__( 'Add a published product so you can test drive your checkout.', 'reign-com-checkout' )
			);
		}

		$skus   = self::share( self::whole( $f, 'products_with_sku' ), $total );
		$images = self::share( self::whole( $f, 'products_with_image' ), $total );

		if ( $skus >= self::SHARE_MINIMUM && $images >= self::SHARE_MINIMUM ) {
			return self::result( 'products', $label, 3, false, self::PASS );
		}

		return self::result(
			'products',
			$label,
			3,
			false,
			self::HEADS_UP,
			sprintf(
				/* translators: 1: the percent of products that have a SKU. 2: the percent of products that have an image. */
				__( '%1$d%% of your products have SKUs and %2$d%% have images. Checkout shows both, so fill in the rest when you can.', 'reign-com-checkout' ),
				$skus,
				$images
			)
		);
	}

	/**
	 * Whether a store that sells physical products has a shipping zone.
	 *
	 * Without a zone, a physical product has no shipping rate at checkout.
	 *
	 * @param array $f The facts.
	 * @return array
	 */
	public static function check_zones( array $f ): array {
		$label = __( 'Shipping zones', 'reign-com-checkout' );

		if ( self::whole( $f, 'products_physical' ) > 0 && self::whole( $f, 'zones' ) < 1 ) {
			return self::result(
				'zones',
				$label,
				3,
				false,
				self::HEADS_UP,
				__( 'You sell physical products but have no shipping zones. Add one under WooCommerce, Settings, Shipping.', 'reign-com-checkout' )
			);
		}

		return self::result( 'zones', $label, 3, false, self::PASS );
	}

	/**
	 * Whether another plugin also rebuilds the checkout page.
	 *
	 * Two plugins that each replace the same page fight over it. When several are active, the one
	 * that comes first in the active list is named.
	 *
	 * @param array $f The facts.
	 * @return array
	 */
	public static function check_takeover( array $f ): array {
		$label  = __( 'No other checkout takeover', 'reign-com-checkout' );
		$plugin = self::first_active( self::active_plugins( $f ), self::TAKEOVER_PLUGINS );

		if ( '' === $plugin ) {
			return self::result( 'takeover', $label, 3, false, self::PASS );
		}

		return self::result(
			'takeover',
			$label,
			3,
			false,
			self::HEADS_UP,
			sprintf(
				/* translators: %s: the folder name of the plugin that also changes the checkout. */
				__( '%s also changes the checkout. Turn it off on checkout pages, or shoppers may see two checkouts.', 'reign-com-checkout' ),
				self::folder_of( $plugin )
			)
		);
	}

	/**
	 * Whether a page cache could serve a stale cart or checkout page.
	 *
	 * A plugin that needs its exclusion checked by hand always warns. A page cache that is on
	 * without a plugin from the honoring list warns too, because nothing vouches for the cart and
	 * checkout pages.
	 *
	 * @param array $f The facts.
	 * @return array
	 */
	public static function check_cache( array $f ): array {
		$label    = __( 'Page cache skips cart and checkout', 'reign-com-checkout' );
		$active   = self::active_plugins( $f );
		$by_hand  = '' !== self::first_active( $active, self::CACHE_CHECK_BY_HAND );
		$honoring = '' !== self::first_active( $active, self::CACHE_RESPECTS_WOOCOMMERCE );

		if ( $by_hand || ( self::flag( $f, 'wp_cache' ) && ! $honoring ) ) {
			return self::result(
				'cache',
				$label,
				3,
				false,
				self::HEADS_UP,
				__( 'A page cache is active. Check that it skips your cart and checkout pages.', 'reign-com-checkout' )
			);
		}

		return self::result( 'cache', $label, 3, false, self::PASS );
	}

	/**
	 * Whether WP-Cron is running.
	 *
	 * A run that is not scheduled, or that is overdue by more than the drift, means nothing is
	 * calling wp-cron.php. Reign.com Checkout relies on cron to finish orders when a shopper never
	 * returns.
	 *
	 * @param array $f The facts.
	 * @return array
	 */
	public static function check_cron( array $f ): array {
		$label = __( 'WP-Cron runs', 'reign-com-checkout' );
		$next  = self::whole( $f, 'cron_next' );
		$now   = self::whole( $f, 'now' );

		if ( $next < 1 || $now - $next > self::CRON_DRIFT_SECONDS ) {
			return self::result(
				'cron',
				$label,
				3,
				false,
				self::HEADS_UP,
				__( 'WP-Cron looks stalled, and Reign.com Checkout uses it to finish orders when a shopper never returns. Ask your host to run wp-cron.php every 5 minutes.', 'reign-com-checkout' )
			);
		}

		return self::result( 'cron', $label, 3, false, self::PASS );
	}

	/**
	 * Whether the one-click connect link would be accepted.
	 *
	 * The check has no weight and blocks nothing, because the merchant can still connect with a key.
	 *
	 * @param array $f The facts.
	 * @return array
	 */
	public static function check_connect_urls( array $f ): array {
		$label   = __( 'One-click connect link', 'reign-com-checkout' );
		$problem = self::connect_url_problem(
			isset( $f['site_url'] ) ? $f['site_url'] : null,
			isset( $f['rest_url'] ) ? $f['rest_url'] : null,
			isset( $f['return_url'] ) ? $f['return_url'] : null
		);

		if ( '' === $problem ) {
			return self::result( 'connect_urls', $label, 0, false, self::PASS );
		}

		return self::result(
			'connect_urls',
			$label,
			0,
			false,
			self::HEADS_UP,
			__( 'One-click connect needs https, no port number, and wp-admin under your site address. Use Connect with a key instead.', 'reign-com-checkout' )
		);
	}

	/**
	 * Which order store the shop uses.
	 *
	 * Both stores work, so this only tells the merchant which one is on.
	 *
	 * @param array $f The facts.
	 * @return array
	 */
	public static function check_hpos( array $f ): array {
		$label = __( 'Order storage', 'reign-com-checkout' );

		if ( self::flag( $f, 'hpos' ) ) {
			$fix = __( 'High-performance order storage is on. Both order stores are supported.', 'reign-com-checkout' );
		} else {
			$fix = __( 'WordPress posts order storage is on. Both order stores are supported.', 'reign-com-checkout' );
		}

		return self::result( 'hpos', $label, 0, false, self::INFO, $fix );
	}

	/**
	 * Runs every check.
	 *
	 * @param array $f The facts.
	 * @return array The results, in the order the screen lists them.
	 */
	public static function evaluate( array $f ): array {
		return array(
			self::check_https( $f ),
			self::check_versions( $f ),
			self::check_rest( $f ),
			self::check_reach_reign( $f ),
			self::check_reach_site( $f ),
			self::check_legacy( $f ),
			self::check_currency( $f ),
			self::check_salts( $f ),
			self::check_products( $f ),
			self::check_zones( $f ),
			self::check_takeover( $f ),
			self::check_cache( $f ),
			self::check_cron( $f ),
			self::check_connect_urls( $f ),
			self::check_hpos( $f ),
		);
	}

	/**
	 * The score out of 100.
	 *
	 * A pass and an info line earn the whole weight, a heads-up earns half of it rounded down, and a
	 * fix or a check that is still waiting earns nothing.
	 *
	 * @param array $results The results of evaluate().
	 * @return int
	 */
	public static function score( array $results ): int {
		$score = 0;

		foreach ( $results as $result ) {
			if ( ! is_array( $result ) ) {
				continue;
			}

			$weight = max( 0, self::whole( $result, 'weight' ) );
			$status = self::text( $result, 'status' );

			if ( self::PASS === $status || self::INFO === $status ) {
				$score += $weight;
			} elseif ( self::HEADS_UP === $status ) {
				$score += intdiv( $weight, 2 );
			}
		}

		return max( 0, min( 100, $score ) );
	}

	/**
	 * Whether Connect may be offered.
	 *
	 * Only a blocking check with the fix status stops it. A check that is waiting is not a failure.
	 * An empty list means no check has run, so Connect is not offered.
	 *
	 * @param array $results The results of evaluate().
	 * @return bool
	 */
	public static function blocking_ok( array $results ): bool {
		if ( array() === $results ) {
			return false;
		}

		foreach ( $results as $result ) {
			if ( is_array( $result ) && self::flag( $result, 'blocking' ) && self::FIX === self::text( $result, 'status' ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Whether the connection key can still be offered when Connect is blocked.
	 *
	 * A failed REST or reach check does not rule the key out, because the key is for sites such as a
	 * staging site behind basic auth. It cannot help a site that is not https, runs software that is
	 * too old, or runs a second Reign plugin.
	 *
	 * @param array $results The results of evaluate().
	 * @return bool
	 */
	public static function key_fallback_ok( array $results ): bool {
		foreach ( $results as $result ) {
			if ( ! is_array( $result ) ) {
				continue;
			}

			if ( in_array( self::text( $result, 'id' ), array( 'https', 'versions', 'legacy' ), true ) && self::FIX === self::text( $result, 'status' ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Why the portal would refuse the one-click connect link.
	 *
	 * This is the plugin's copy of the portal's rules, so a site learns the reason before it
	 * presses Connect. The portal reads an address the way a browser does and PHP splits it a little
	 * differently, so the rules agree on the addresses a WordPress site produces: scheme and host
	 * compare in lower case, an explicit port 443 counts as no port, and an empty name, password or
	 * fragment counts as absent.
	 *
	 * Each address must be a string of at most CONNECT_URL_MAX_CHARS characters that splits into an
	 * https address with a host, no name or password, no fragment, and no port other than 443. The
	 * first address that fails is named, in the order site, rest, return. After that the hosts of
	 * rest and return must equal the site's, the return path must sit under the site's wp-admin
	 * folder, and the rest address must end with a slash. Plain permalinks pass that last rule,
	 * because get_rest_url() puts the route after rest_route= and keeps its trailing slash
	 * (wp-includes/rest-api.php:544-555).
	 *
	 * @param mixed $site   The site address.
	 * @param mixed $rest   The REST API base address.
	 * @param mixed $return The admin address the merchant returns to.
	 * @return string One of site, rest, return, rest_host, return_host, return_path or rest_shape; an empty string when the link is accepted.
	 */
	public static function connect_url_problem( $site, $rest, $return ): string {
		$addresses = array(
			'site'   => $site,
			'rest'   => $rest,
			'return' => $return,
		);
		$parts     = array();

		foreach ( $addresses as $name => $url ) {
			$found = self::connect_url_parts( $url );

			if ( null === $found ) {
				return $name;
			}

			$parts[ $name ] = $found;
		}

		if ( $parts['rest']['host'] !== $parts['site']['host'] ) {
			return 'rest_host';
		}

		if ( $parts['return']['host'] !== $parts['site']['host'] ) {
			return 'return_host';
		}

		// A site kept in a folder keeps its wp-admin inside that folder, and a slash at the end of
		// the site address must not change the answer.
		$admin_path = rtrim( $parts['site']['path'], '/' ) . '/wp-admin/';

		if ( 0 !== strpos( $parts['return']['path'], $admin_path ) ) {
			return 'return_path';
		}

		if ( '/' !== substr( $rest, -1 ) ) {
			return 'rest_shape';
		}

		return '';
	}

	/**
	 * Keeps the latest check-up for a short while.
	 *
	 * @param array $results The results of evaluate().
	 */
	public static function remember( array $results ): void {
		set_transient( self::TRANSIENT_LATEST, $results, self::LATEST_SECONDS );
	}

	/**
	 * The latest check-up that remember() kept.
	 *
	 * @return array The results, or an empty list when none is kept or the stored value is not a list.
	 */
	public static function latest(): array {
		$latest = get_transient( self::TRANSIENT_LATEST );

		return is_array( $latest ) ? $latest : array();
	}

	/**
	 * One check's answer, with the same keys every time.
	 *
	 * @param string $id       The check id.
	 * @param string $label    What the check is called on the screen.
	 * @param int    $weight   How many of the 100 points the check is worth.
	 * @param bool   $blocking Whether a fix status stops Connect.
	 * @param string $status   One of the status constants.
	 * @param string $fix      The plain line that names the fix; empty when nothing is needed.
	 * @return array
	 */
	private static function result( $id, $label, $weight, $blocking, $status, $fix = '' ): array {
		return array(
			'id'       => $id,
			'label'    => $label,
			'weight'   => $weight,
			'blocking' => $blocking,
			'status'   => $status,
			'fix'      => $fix,
		);
	}

	/**
	 * A fact that is true or false.
	 *
	 * @param array  $f   The facts.
	 * @param string $key The fact.
	 * @return bool False when the fact is missing.
	 */
	private static function flag( array $f, $key ): bool {
		return ! empty( $f[ $key ] );
	}

	/**
	 * A fact as a whole number.
	 *
	 * @param array  $f   The facts.
	 * @param string $key The fact.
	 * @return int Zero when the fact is missing or is not a single value.
	 */
	private static function whole( array $f, $key ): int {
		return isset( $f[ $key ] ) && is_scalar( $f[ $key ] ) ? (int) $f[ $key ] : 0;
	}

	/**
	 * A fact as text.
	 *
	 * @param array  $f   The facts.
	 * @param string $key The fact.
	 * @return string Empty when the fact is missing or is not a single value.
	 */
	private static function text( array $f, $key ): string {
		return isset( $f[ $key ] ) && is_scalar( $f[ $key ] ) ? (string) $f[ $key ] : '';
	}

	/**
	 * The active plugins, as a list of plugin file paths.
	 *
	 * @param array $f The facts.
	 * @return array Only the entries that are text; empty when the fact is missing.
	 */
	private static function active_plugins( array $f ): array {
		if ( ! isset( $f['active_plugins'] ) || ! is_array( $f['active_plugins'] ) ) {
			return array();
		}

		return array_values( array_filter( $f['active_plugins'], 'is_string' ) );
	}

	/**
	 * The first active plugin that is in a list.
	 *
	 * @param array $active The active plugins.
	 * @param array $list   The plugin file paths to look for.
	 * @return string Empty when none of them is active.
	 */
	private static function first_active( array $active, array $list ): string {
		foreach ( $active as $plugin ) {
			if ( in_array( $plugin, $list, true ) ) {
				return $plugin;
			}
		}

		return '';
	}

	/**
	 * The folder part of a plugin file path.
	 *
	 * @param string $plugin The path, such as cartflows/cartflows.php.
	 * @return string The text before the first slash, or the whole path when it has none.
	 */
	private static function folder_of( $plugin ): string {
		$slash = strpos( $plugin, '/' );

		return false === $slash ? $plugin : substr( $plugin, 0, $slash );
	}

	/**
	 * The first two numbers of a version, such as 11.2 for 11.2.1.
	 *
	 * @param string $version The version.
	 * @return string Empty when the version does not start with a number.
	 */
	private static function series( $version ): string {
		return 1 === preg_match( '/^\d+(?:\.\d+)?/', $version, $match ) ? $match[0] : '';
	}

	/**
	 * A part of a whole as whole percent, rounded down and kept between 0 and 100.
	 *
	 * @param int $with  How many of them have the thing.
	 * @param int $total How many there are; at least 1.
	 * @return int
	 */
	private static function share( $with, $total ): int {
		return max( 0, min( 100, intdiv( $with * 100, $total ) ) );
	}

	/**
	 * An address split into its parts.
	 *
	 * parse_url() is used instead of wp_parse_url() so that no check calls into WordPress. They
	 * differ only for an address that begins with a slash, which has no scheme and fails every rule
	 * here either way.
	 *
	 * @param mixed $url The address.
	 * @return array The parts; empty when the address is not text or cannot be split.
	 */
	private static function url_parts( $url ): array {
		if ( ! is_string( $url ) ) {
			return array();
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url
		$parts = parse_url( $url );

		return is_array( $parts ) ? $parts : array();
	}

	/**
	 * The host and path of an address the connect link accepts.
	 *
	 * PHP 8 reports an empty name, password or fragment as an empty string and PHP 7.4 leaves the
	 * key out. The portal accepts an empty one, so only a value that is present counts. Port 443 is
	 * the port https uses anyway, and the portal drops it when it reads the address.
	 *
	 * @param mixed $url The address.
	 * @return array|null The lower case host and the path, or null when the address is refused.
	 */
	private static function connect_url_parts( $url ): ?array {
		if ( ! is_string( $url ) || strlen( $url ) > self::CONNECT_URL_MAX_CHARS ) {
			return null;
		}

		$parts  = self::url_parts( $url );
		$scheme = isset( $parts['scheme'] ) ? strtolower( $parts['scheme'] ) : '';
		$host   = isset( $parts['host'] ) ? strtolower( $parts['host'] ) : '';

		if ( 'https' !== $scheme || '' === $host ) {
			return null;
		}

		foreach ( array( 'user', 'pass', 'fragment' ) as $part ) {
			if ( isset( $parts[ $part ] ) && '' !== $parts[ $part ] ) {
				return null;
			}
		}

		if ( isset( $parts['port'] ) && 443 !== (int) $parts['port'] ) {
			return null;
		}

		return array(
			'host' => $host,
			'path' => isset( $parts['path'] ) ? $parts['path'] : '',
		);
	}
}
