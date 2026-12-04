<?php
/**
 * Plugin Name:          Reign.com Checkout
 * Plugin URI:           https://reign.com/woocommerce
 * Description:          Checks out WooCommerce carts on Reign's hosted checkout and falls back to the WooCommerce checkout on any error.
 * Version:              1.0.0
 * Requires at least:    6.5
 * Requires PHP:         7.4
 * Requires Plugins:     woocommerce
 * WC requires at least: 9.2
 * WC tested up to:      11.3
 * Author:               Reign
 * Author URI:           https://reign.com
 * Developer:            Reign
 * Developer URI:        https://reign.com
 * License:              GPL v2 or later
 * License URI:          https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:          reign-com-checkout
 * Domain Path:          /languages
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'REIGN_CHECKOUT_VERSION' ) ) {
	define( 'REIGN_CHECKOUT_VERSION', '1.0.0' );
}

if ( ! defined( 'REIGN_CHECKOUT_FILE' ) ) {
	define( 'REIGN_CHECKOUT_FILE', __FILE__ );
}

if ( ! function_exists( 'reign_checkout_autoload' ) ) {
	/**
	 * Load a plugin class the first time PHP asks for it.
	 *
	 * Reign_Money maps to includes/class-reign-money.php, and a class that is not there is looked for
	 * in includes/admin/ next. Names without the Reign_ prefix belong to other code and are left
	 * alone. A name with any character beyond letters, digits and underscores is refused, so a class
	 * name built from a request can never walk out of the plugin folder.
	 *
	 * @param string $class The class name PHP is looking for.
	 * @return void
	 */
	function reign_checkout_autoload( $class ) {
		if ( 0 !== strpos( $class, 'Reign_' ) || 1 !== preg_match( '/\AReign_[A-Za-z0-9_]+\z/', $class ) ) {
			return;
		}

		$file = 'class-' . str_replace( '_', '-', strtolower( $class ) ) . '.php';

		foreach ( array( __DIR__ . '/includes/', __DIR__ . '/includes/admin/' ) as $folder ) {
			if ( is_readable( $folder . $file ) ) {
				require_once $folder . $file;
				return;
			}
		}
	}
}

spl_autoload_register( 'reign_checkout_autoload' );

// The hooks name the class as a string, so no class file loads until WordPress runs one of them.
register_activation_hook( __FILE__, array( 'Reign_Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'Reign_Plugin', 'deactivate' ) );
add_action( 'before_woocommerce_init', array( 'Reign_Plugin', 'declare_compatibility' ) );
add_action( 'plugins_loaded', array( 'Reign_Plugin', 'boot' ), 20 );
