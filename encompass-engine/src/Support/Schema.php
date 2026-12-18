<?php
/**
 * Database schema for the plugin's bounded cache table.
 *
 * This is the fallback cache store used when no persistent object cache
 * (Redis/Memcached) is present. Rows carry an expiry timestamp and are reaped
 * by a scheduled GC event, so — unlike the theme's ever-growing /include/db/
 * JSON folder — disk/DB usage stays bounded.
 *
 * The TableStore (Phase 2) reads/writes this table; defining the schema here in
 * Phase 0 lets activation create it and the GC cron reap it from day one.
 *
 * @package EncompassEngine
 */

namespace EncompassEngine\Support;

defined( 'ABSPATH' ) || exit;

class Schema {

	/** Schema version, bumped when the table structure changes. */
	const DB_VERSION = '1';

	/** Option that stores the installed schema version. */
	const DB_VERSION_OPTION = 'encompass_engine_db_version';

	/**
	 * Fully-qualified cache table name (with the site prefix).
	 *
	 * @return string
	 */
	public static function cache_table() {
		global $wpdb;
		return $wpdb->prefix . 'encompass_cache';
	}

	/**
	 * Create or upgrade the cache table via dbDelta.
	 *
	 * @return void
	 */
	public static function create() {
		global $wpdb;

		$table           = self::cache_table();
		$charset_collate = $wpdb->get_charset_collate();

		// cache_key: md5 hash of group+args. expires_at: unix timestamp (0 = never).
		$sql = "CREATE TABLE {$table} (
			cache_key CHAR(32) NOT NULL,
			cache_group VARCHAR(64) NOT NULL DEFAULT 'default',
			payload LONGTEXT NOT NULL,
			expires_at BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			created_at BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			PRIMARY KEY  (cache_key),
			KEY cache_group (cache_group),
			KEY expires_at (expires_at)
		) {$charset_collate};";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );

		update_option( self::DB_VERSION_OPTION, self::DB_VERSION );
	}

	/**
	 * Drop the cache table. Used on uninstall.
	 *
	 * @return void
	 */
	public static function drop() {
		global $wpdb;
		$table = self::cache_table();
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$wpdb->query( "DROP TABLE IF EXISTS {$table}" );
		delete_option( self::DB_VERSION_OPTION );
	}

	/**
	 * Delete all expired rows. Invoked by the scheduled GC event.
	 *
	 * @return int Number of rows removed.
	 */
	public static function purge_expired() {
		global $wpdb;
		$table = self::cache_table();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$deleted = $wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$table} WHERE expires_at > 0 AND expires_at < %d",
				time()
			)
		);

		return (int) $deleted;
	}

	/**
	 * Ensure the schema is current; create/upgrade if the version differs.
	 * Safe to call on every boot (cheap option read).
	 *
	 * @return void
	 */
	public static function maybe_upgrade() {
		if ( get_option( self::DB_VERSION_OPTION ) !== self::DB_VERSION ) {
			self::create();
		}
	}
}
