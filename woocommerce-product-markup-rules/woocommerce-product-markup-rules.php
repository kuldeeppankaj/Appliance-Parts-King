<?php
/**
 * Plugin Name:       WooCommerce Product Markup Rules
 * Plugin URI:        https://example.com/woocommerce-product-markup-rules
 * Description:       Apply configurable percentage markups to WooCommerce product prices based on price ranges.
 * Version:           1.0.0
 * Requires at least: 5.8
 * Requires PHP:      8.0
 * Author:            Dotsquares
 * Author URI:        https://www.dotsquares.com
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       wc-product-markup-rules
 * Domain Path:       /languages
 * Requires Plugins:  woocommerce
 * WC requires at least: 5.0
 * WC tested up to:   8.5
 *
 * @package WC_Product_Markup_Rules
 */

declare( strict_types=1 );

namespace WC_Product_Markup_Rules;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Plugin version.
 */
define( 'WC_PMR_VERSION', '1.0.0' );

/**
 * Absolute path to the plugin directory (with trailing slash).
 */
define( 'WC_PMR_PATH', plugin_dir_path( __FILE__ ) );

/**
 * URL to the plugin directory (with trailing slash).
 */
define( 'WC_PMR_URL', plugin_dir_url( __FILE__ ) );

/**
 * Main plugin file path.
 */
define( 'WC_PMR_FILE', __FILE__ );

/**
 * Option name used to store the markup settings.
 */
define( 'WC_PMR_OPTION', 'markup_rules' );

// Load the class files.
require_once WC_PMR_PATH . 'includes/class-plugin.php';
require_once WC_PMR_PATH . 'includes/class-markup-calculator.php';
require_once WC_PMR_PATH . 'includes/class-admin-settings.php';
require_once WC_PMR_PATH . 'includes/class-hooks.php';
require_once WC_PMR_PATH . 'includes/functions.php';

/**
 * Activation callback.
 *
 * Creates default settings without overwriting existing ones.
 *
 * @return void
 */
function activate(): void {
	Plugin::activate();
}
register_activation_hook( __FILE__, __NAMESPACE__ . '\\activate' );

/**
 * Bootstrap the plugin once all plugins are loaded.
 *
 * @return void
 */
function bootstrap(): void {
	Plugin::instance()->init();
}
add_action( 'plugins_loaded', __NAMESPACE__ . '\\bootstrap' );
