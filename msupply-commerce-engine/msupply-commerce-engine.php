<?php
/**
 * Plugin Name:          mSupply Commerce Engine
 * Plugin URI:           https://applianceparts.king/msupply-commerce-engine
 * Description:          Enterprise-grade WooCommerce integration with mSupply: large inventory imports, daily pricing files, queue-based sync, real-time validation, and order placement.
 * Version:              1.0.0
 * Requires at least:    5.8
 * Requires PHP:         7.4
 * Author:               Appliance Parts King
 * Author URI:           https://applianceparts.king/
 * License:              GPL v2 or later
 * License URI:          https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:          msupply-commerce-engine
 * Domain Path:          /languages
 * WC requires at least: 6.0
 * WC tested up to:      9.0
 *
 * @package MSCE
 */

defined( 'ABSPATH' ) || exit;

if ( defined( 'MSCE_VERSION' ) ) {
    return;
}

define( 'MSCE_VERSION',      '1.17.0' );
define( 'MSCE_DB_VERSION',   '1.16.0' );
define( 'MSCE_FILE',         __FILE__ );
define( 'MSCE_PATH',         plugin_dir_path( __FILE__ ) );
define( 'MSCE_URL',          plugin_dir_url( __FILE__ ) );
define( 'MSCE_BASENAME',     plugin_basename( __FILE__ ) );
define( 'MSCE_SLUG',         'msupply-commerce-engine' );
define( 'MSCE_MIN_PHP',      '7.4' );
define( 'MSCE_MIN_WP',       '5.8' );
define( 'MSCE_MIN_WC',       '6.0' );
define( 'MSCE_TABLE_PREFIX', 'msce_' );

require_once MSCE_PATH . 'includes/Autoloader.php';
\MSCE\Autoloader::register();

add_action( 'before_woocommerce_init', static function () {
    if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', MSCE_FILE, true );
    }
} );

register_activation_hook( __FILE__, [ '\MSCE\Plugin', 'activate' ] );
register_deactivation_hook( __FILE__, [ '\MSCE\Plugin', 'deactivate' ] );

add_action( 'plugins_loaded', static function () {
    \MSCE\Plugin::instance()->boot();
}, 5 );

// Register WP-CLI commands. Loaded after_wp_load so plugins (WooCommerce) are
// available; gated on WP_CLI so we don't pay any cost in web requests.
if ( defined( 'WP_CLI' ) && WP_CLI ) {
    add_action( 'plugins_loaded', static function () {
        \WP_CLI::add_command( 'msce import', [ \MSCE\Cli\SyncCommand::class, 'import' ] );
        \WP_CLI::add_command( 'msce sync',   [ \MSCE\Cli\SyncCommand::class, 'sync' ] );
        \WP_CLI::add_command( 'msce status', [ \MSCE\Cli\SyncCommand::class, 'status' ] );
        \WP_CLI::add_command( 'msce reset',  [ \MSCE\Cli\SyncCommand::class, 'reset' ] );
        \WP_CLI::add_command( 'msce catalog build',  [ \MSCE\Cli\CatalogCommand::class, 'build' ] );
        \WP_CLI::add_command( 'msce catalog status', [ \MSCE\Cli\CatalogCommand::class, 'status' ] );
        \WP_CLI::add_command( 'msce catalog verify', [ \MSCE\Cli\CatalogCommand::class, 'verify' ] );
        \WP_CLI::add_command( 'msce catalog bench',  [ \MSCE\Cli\CatalogCommand::class, 'bench' ] );
        \WP_CLI::add_command( 'msce catalog urls',   [ \MSCE\Cli\CatalogCommand::class, 'urls' ] );
        \WP_CLI::add_command( 'msce cleanup', [ \MSCE\Cli\CleanupCommand::class, 'run' ] );
    }, 20 );
}
