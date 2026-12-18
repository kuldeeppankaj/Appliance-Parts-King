<?php
/**
 * Supplier Hub uninstall routine.
 *
 * Removes only the Hub's own options. It never touches mSupply / Encompass
 * data, WooCommerce products, or the `_shub_*` meta on existing orders
 * (order history must remain auditable).
 *
 * @package SupplierHub
 */

declare( strict_types=1 );

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'supplier_hub_settings' );
delete_option( 'supplier_hub_version' );
