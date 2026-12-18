<?php
/**
 * Uninstall handler — fires only when the plugin is deleted from the WP admin.
 *
 * @package MSCE
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
    exit;
}

global $wpdb;

$prefix = $wpdb->prefix . 'msce_';
$tables = [
    'parts',
    'products',
    'brand_logs',
    'category_logs',
    'product_image_logs',
    'import_logs',
    'order_logs',
    'api_logs',
    'failed_records',
    'sync_queue',
    'inventory_logs',
    'inventory_cache',
    'prices',    // deprecated, dropped for legacy installs
    'inventory', // deprecated, dropped for legacy installs
    // Custom catalogue (replaces the WooCommerce products for mSupply parts).
    'cat_categories',
    'cat_brands',
    'cat_products',
    'cat_product_category',
    'part_meta',
    'shipping_methods',
    'zoho_logs',
];

// Also clear module-specific options.
delete_option( 'msce_settings_brands' );
delete_option( 'msce_settings_categories' );
delete_option( 'msce_brand_placeholder_attachment' );
delete_option( 'msce_category_map' );
// Removed in 1.6.0 — leftover option rows from deleted tabs.
delete_option( 'msce_settings_logging' );
delete_option( 'msce_settings_queue' );
delete_option( 'msce_settings_cron' );
delete_option( 'msce_settings_performance' );

foreach ( $tables as $table ) {
    $wpdb->query( "DROP TABLE IF EXISTS `{$prefix}{$table}`" );
}

delete_option( 'msce_db_version' );
delete_option( 'msce_installed_at' );
delete_option( 'msce_settings' );
delete_option( 'msce_settings_api' );
delete_option( 'msce_settings_import' );
delete_option( 'msce_settings_mapping' );
delete_option( 'msce_category_map' );
delete_option( 'msce_settings_catalog' );
delete_option( 'msce_catalog_build' );
delete_option( 'msce_catalog_totals' );
delete_option( 'msce_storefront_rewrite_sig' );
delete_transient( 'msce_catalog_counts' );
delete_transient( 'msce_parts_total' );
delete_option( 'msce_oauth_token' );
delete_option( 'msce_oauth_last_error' );
delete_transient( 'msce_oauth_token_cache' );

// Plugin-owned brand attachments (created by LocalBrandImage). Each one was
// tagged with `_msce_brand_attachment = 1` at creation time so we can find
// them now without disturbing admin-uploaded media. wp_delete_attachment()
// removes the wp_posts row, postmeta, and the underlying uploaded file.
$brand_attachment_ids = $wpdb->get_col( $wpdb->prepare(
    "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s",
    '_msce_brand_attachment'
) );
foreach ( (array) $brand_attachment_ids as $att_id ) {
    wp_delete_attachment( (int) $att_id, true );
}

// Clean up the empty msce-brands/ folder under uploads. The files inside it
// were already removed by wp_delete_attachment above; we just remove the
// directory itself so it doesn't linger.
$upload = wp_upload_dir();
if ( empty( $upload['error'] ) ) {
    $brand_dir = trailingslashit( $upload['basedir'] ) . 'msce-brands';
    if ( is_dir( $brand_dir ) ) {
        // Nuke any stragglers (sub-sized images, .htaccess, index.html).
        $remaining = @glob( $brand_dir . '/*' );
        if ( is_array( $remaining ) ) {
            foreach ( $remaining as $file ) {
                if ( is_file( $file ) ) {
                    @unlink( $file );
                }
            }
        }
        @rmdir( $brand_dir );
    }
}
