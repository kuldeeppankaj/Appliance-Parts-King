<?php
/**
 * Plugin Name:       APK Blocks
 * Plugin URI:        https://appliancepartsking.com/
 * Description:       A collection of custom Gutenberg blocks for WooCommerce. Includes the APK Product Sidebar block and is built to be easily extended with additional blocks.
 * Version:           1.0.0
 * Requires at least: 6.8
 * Requires PHP:      8.1
 * Author:            Appliance Parts King
 * Author URI:        https://appliancepartsking.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       apk-blocks
 * Domain Path:       /languages
 *
 * WC requires at least: 8.0
 * WC tested up to:      9.9
 *
 * @package APK\Blocks
 */

declare( strict_types=1 );

namespace APK;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// -----------------------------------------------------------------------------
// Plugin constants.
// -----------------------------------------------------------------------------

/**
 * Current plugin version.
 *
 * @var string
 */
const VERSION = '1.0.0';

/**
 * Minimum PHP version required by the plugin.
 *
 * @var string
 */
const MINIMUM_PHP_VERSION = '8.1';

/**
 * Absolute path to the main plugin file.
 */
define( 'APK\PLUGIN_FILE', __FILE__ );

/**
 * Absolute path to the plugin directory, with a trailing slash.
 */
define( 'APK\PLUGIN_DIR', plugin_dir_path( __FILE__ ) );

/**
 * URL to the plugin directory, with a trailing slash.
 */
define( 'APK\PLUGIN_URL', plugin_dir_url( __FILE__ ) );

/**
 * Absolute path to the compiled build directory, with a trailing slash.
 */
define( 'APK\BUILD_DIR', PLUGIN_DIR . 'build/' );

/**
 * URL to the compiled build directory, with a trailing slash.
 */
define( 'APK\BUILD_URL', PLUGIN_URL . 'build/' );

// -----------------------------------------------------------------------------
// Bootstrap.
// -----------------------------------------------------------------------------

require_once PLUGIN_DIR . 'includes/helpers.php';
require_once PLUGIN_DIR . 'includes/class-block-loader.php';
require_once PLUGIN_DIR . 'includes/class-plugin.php';

/**
 * Returns the main plugin instance.
 *
 * @return Plugin
 */
function apk_blocks(): Plugin {
	return Plugin::instance();
}

// Kick everything off.
apk_blocks();
