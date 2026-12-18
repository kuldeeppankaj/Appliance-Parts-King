<?php
/**
 * Plugin Name:       Supplier Hub
 * Plugin URI:        https://appliancepartsking.com/
 * Description:       Unified orchestration layer that merges mSupply and Encompass into a single WooCommerce shopping experience without modifying the supplier plugins.
 * Version:           0.1.1
 * Requires PHP:      8.0
 * Requires at least: 6.0
 * Author:            Dotsquares
 * License:           proprietary
 * Text Domain:       supplier-hub
 *
 * @package SupplierHub
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/*
|--------------------------------------------------------------------------
| Constants
|--------------------------------------------------------------------------
*/
define( 'SUPPLIER_HUB_VERSION', '0.1.1' );
define( 'SUPPLIER_HUB_FILE', __FILE__ );
define( 'SUPPLIER_HUB_PATH', plugin_dir_path( __FILE__ ) );
define( 'SUPPLIER_HUB_URL', plugin_dir_url( __FILE__ ) );
define( 'SUPPLIER_HUB_BASENAME', plugin_basename( __FILE__ ) );
define( 'SUPPLIER_HUB_MIN_PHP', '8.0' );

/*
|--------------------------------------------------------------------------
| PHP version guard
|--------------------------------------------------------------------------
| Fail loudly (admin notice) rather than fataling on older PHP.
*/
if ( version_compare( PHP_VERSION, SUPPLIER_HUB_MIN_PHP, '<' ) ) {
	add_action(
		'admin_notices',
		static function (): void {
			echo '<div class="notice notice-error"><p>';
			echo esc_html(
				sprintf(
					/* translators: 1: required PHP version, 2: current PHP version */
					'Supplier Hub requires PHP %1$s or higher. This server runs PHP %2$s.',
					SUPPLIER_HUB_MIN_PHP,
					PHP_VERSION
				)
			);
			echo '</p></div>';
		}
	);

	return;
}

/*
|--------------------------------------------------------------------------
| Autoloading
|--------------------------------------------------------------------------
| Prefer Composer if present; otherwise register a lightweight PSR-4
| fallback so the plugin runs without `composer install`.
| (Mirrors the Encompass Engine approach.)
*/
if ( is_readable( SUPPLIER_HUB_PATH . 'vendor/autoload.php' ) ) {
	require_once SUPPLIER_HUB_PATH . 'vendor/autoload.php';
} else {
	spl_autoload_register(
		static function ( string $class ): void {
			$prefix   = 'SupplierHub\\';
			$base_dir = SUPPLIER_HUB_PATH . 'src/';

			$len = strlen( $prefix );
			if ( 0 !== strncmp( $prefix, $class, $len ) ) {
				return;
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
| Activation / Deactivation
|--------------------------------------------------------------------------
*/
register_activation_hook( __FILE__, array( \SupplierHub\Support\Activator::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( \SupplierHub\Support\Deactivator::class, 'deactivate' ) );

/*
|--------------------------------------------------------------------------
| Boot
|--------------------------------------------------------------------------
| Priority 30: after WooCommerce (10), after mSupply (5) and Encompass (20)
| so both supplier plugins are fully booted and their services/helpers exist.
*/
add_action(
	'plugins_loaded',
	static function (): void {
		\SupplierHub\Plugin::instance()->boot();
	},
	30
);

/*
|--------------------------------------------------------------------------
| WP-CLI commands
|--------------------------------------------------------------------------
*/
if ( defined( 'WP_CLI' ) && WP_CLI ) {
	\WP_CLI::add_command( 'supplier-hub', \SupplierHub\Cli\SpikeCommand::class );
}
