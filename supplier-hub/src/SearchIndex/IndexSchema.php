<?php

declare( strict_types=1 );

namespace SupplierHub\SearchIndex;

/**
 * The mSupply search index table: one narrow row per WooCommerce product.
 *
 *   product_id   PK
 *   sku_lc       lower-cased _sku
 *   make_lc      lower-cased _msce_make
 *   search_text  lower-cased title + "\n" + content (capped), what the keyword search matches
 *   post_date    for "newest first" ordering
 *
 * It is a read model built from posts / postmeta. Nothing existing is altered.
 */
final class IndexSchema {

	public const VERSION = '1';
	public const OPTION  = 'shub_msidx_schema';

	public static function table(): string {
		global $wpdb;

		return $wpdb->prefix . 'shub_msupply_search';
	}

	/** Create / upgrade the table (idempotent; CLI, admin and the scheduled job only — never on a front-end request). */
	public static function create(): void {
		global $wpdb;

		$table   = self::table();
		$collate = method_exists( $wpdb, 'get_charset_collate' ) ? $wpdb->get_charset_collate() : '';

		$sql = "CREATE TABLE {$table} (
			product_id BIGINT(20) UNSIGNED NOT NULL,
			sku_lc VARCHAR(120) NOT NULL DEFAULT '',
			make_lc VARCHAR(160) NOT NULL DEFAULT '',
			search_text VARCHAR(600) NOT NULL DEFAULT '',
			post_date DATETIME NOT NULL,
			PRIMARY KEY  (product_id),
			KEY idx_date (post_date, product_id)
		) {$collate};";

		if ( ! function_exists( 'dbDelta' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}
		dbDelta( $sql );
		update_option( self::OPTION, self::VERSION, true );
	}

	public static function exists(): bool {
		global $wpdb;
		$table = self::table();

		return $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table;
	}

	public static function drop(): void {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS ' . self::table() ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		delete_option( self::OPTION );
		delete_option( IndexMode::STATE_OPTION );
	}
}
