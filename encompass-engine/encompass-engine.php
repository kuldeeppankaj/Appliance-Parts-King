<?php
/**
 * Plugin Name:       Encompass Engine
 * Plugin URI:        https://appliancepartsking.com/
 * Description:        Self-contained engine for the Encompass third-party parts API: search, models, parts (PDP), assemblies, custom cart, order creation, status sync, cancel/return. Replaces the logic previously embedded in the techone-child theme.
 * Version:           0.1.0
 * Requires PHP:      7.4
 * Requires at least: 6.0
 * Author:            Dotsquares
 * Text Domain:       encompass-engine
 * Domain Path:       /languages
 *
 * @package EncompassEngine
 */

defined( 'ABSPATH' ) || exit;

/*
|--------------------------------------------------------------------------
| Constants
|--------------------------------------------------------------------------
*/
define( 'ENCOMPASS_ENGINE_VERSION', '0.1.0' );
define( 'ENCOMPASS_ENGINE_FILE', __FILE__ );
define( 'ENCOMPASS_ENGINE_PATH', plugin_dir_path( __FILE__ ) );
define( 'ENCOMPASS_ENGINE_URL', plugin_dir_url( __FILE__ ) );
define( 'ENCOMPASS_ENGINE_BASENAME', plugin_basename( __FILE__ ) );

/*
|--------------------------------------------------------------------------
| Autoloading
|--------------------------------------------------------------------------
| Prefer Composer's autoloader when the project has been installed with
| `composer install`. Otherwise fall back to a lightweight PSR-4 SPL
| autoloader so the plugin works on hosts where Composer is never run.
*/
if ( file_exists( ENCOMPASS_ENGINE_PATH . 'vendor/autoload.php' ) ) {
	require_once ENCOMPASS_ENGINE_PATH . 'vendor/autoload.php';
} else {
	spl_autoload_register(
		static function ( $class ) {
			$prefix   = 'EncompassEngine\\';
			$base_dir = ENCOMPASS_ENGINE_PATH . 'src/';

			$len = strlen( $prefix );
			if ( 0 !== strncmp( $prefix, $class, $len ) ) {
				return; // Not one of ours.
			}

			$relative = substr( $class, $len );
			$file     = $base_dir . str_replace( '\\', '/', $relative ) . '.php';

			if ( is_readable( $file ) ) {
				require $file;
			}
		}
	);
}

/*
|--------------------------------------------------------------------------
| Theme-facing helper API
|--------------------------------------------------------------------------
| Namespace-free helpers (encompass_part(), encompass_search(), …) that theme
| templates use to pull data without touching the container or class names.
*/
require_once ENCOMPASS_ENGINE_PATH . 'helpers.php';

/*
|--------------------------------------------------------------------------
| Legacy classes (provided to the theme)
|--------------------------------------------------------------------------
| EncompassWpData and CronEncompass_OrderStatusUpdate are still used by theme
| code that hasn't been migrated yet (brands/taxonomy pages, the guest-cancel
| flow). The plugin is now their single source: it defines them here so the
| theme can drop its own require()s and depend on the plugin instead. Guarded
| so they never redeclare if a stray theme include still defines them.
*/
if ( ! class_exists( 'EncompassWpData' ) ) {
	require_once ENCOMPASS_ENGINE_PATH . 'src/Legacy/class-encompass-wp-data.php';
}
if ( ! class_exists( 'CronEncompass_OrderStatusUpdate' ) ) {
	require_once ENCOMPASS_ENGINE_PATH . 'src/Legacy/class-cron-encompass-order-status-update.php';
}

/*
|--------------------------------------------------------------------------
| Activation / Deactivation lifecycle
|--------------------------------------------------------------------------
*/
register_activation_hook( __FILE__, array( '\EncompassEngine\Support\Activator', 'activate' ) );
register_deactivation_hook( __FILE__, array( '\EncompassEngine\Support\Deactivator', 'deactivate' ) );

/*
|--------------------------------------------------------------------------
| Boot
|--------------------------------------------------------------------------
| Boot after all plugins are loaded so WooCommerce is available to the
| integration layers added in later phases.
*/
add_action(
	'plugins_loaded',
	static function () {
		\EncompassEngine\Plugin::instance()->boot();
	},
	20
);

/**
 * Convenience accessor for the booted plugin instance.
 *
 * Lets the theme (during migration) and feature layers resolve services, e.g.:
 *   encompass_engine()->service( \EncompassEngine\Repository\PartRepository::class )
 *
 * @return \EncompassEngine\Plugin
 */
if ( ! function_exists( 'encompass_engine' ) ) {
	function encompass_engine() {
		return \EncompassEngine\Plugin::instance();
	}
}

/**
 * Apply the catalogue price markup.
 *
 * Bridges to the theme's get_markup_price() while it still exists (so pricing
 * is identical during migration); falls back to the raw price otherwise. The
 * markup rule will move into plugin settings in a later phase.
 *
 * @param float|string $price Raw catalogue price.
 * @return float|string
 */
if ( ! function_exists( 'encompass_engine_markup_price' ) ) {
	function encompass_engine_markup_price( $price ) {
		if ( function_exists( 'get_markup_price' ) ) {
			return get_markup_price( $price );
		}
		return $price;
	}
}
