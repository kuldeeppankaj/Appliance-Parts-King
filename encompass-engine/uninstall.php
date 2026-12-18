<?php
/**
 * Uninstall handler.
 *
 * Fires only on full deletion of the plugin. Removes the cache table and
 * plugin options. Self-contained on purpose (the plugin is not booted during
 * uninstall, so we don't rely on the autoloader/classes).
 *
 * @package EncompassEngine
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;

// Drop the bounded cache table (mirrors EncompassEngine\Support\Schema).
$table = $wpdb->prefix . 'encompass_cache';
// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
$wpdb->query( "DROP TABLE IF EXISTS {$table}" );

// Remove plugin options.
delete_option( 'encompass_engine_db_version' );

// Clear any scheduled GC events.
wp_clear_scheduled_hook( 'encompass_engine_cache_gc' );
