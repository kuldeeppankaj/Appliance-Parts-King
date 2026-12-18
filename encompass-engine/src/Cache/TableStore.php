<?php
/**
 * Database-table cache backend (the fallback when no persistent object cache
 * is available).
 *
 * Uses the single {prefix}_encompass_cache table (see Support\Schema). Unlike
 * the theme's /include/db/ folder — which only grew, with lazy + 1%-random
 * cleanup — every row carries an expiry and is reaped by the scheduled GC. The
 * table is queryable and purgeable, so usage stays bounded and observable.
 *
 * @package EncompassEngine
 */

namespace EncompassEngine\Cache;

use EncompassEngine\Support\Schema;

defined( 'ABSPATH' ) || exit;

class TableStore implements CacheInterface {

	/** Default TTL if a caller passes 0 (mirrors the theme's 12h). */
	const DEFAULT_TTL = 43200;

	public function get( $key, $group = 'default' ) {
		global $wpdb;
		$table = Schema::cache_table();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT payload, expires_at FROM {$table} WHERE cache_key = %s",
				$this->hash( $key, $group )
			),
			ARRAY_A
		);

		if ( ! $row ) {
			return null;
		}

		// Expired: drop it lazily and miss.
		if ( (int) $row['expires_at'] > 0 && (int) $row['expires_at'] < time() ) {
			$this->delete( $key, $group );
			return null;
		}

		$decoded = json_decode( $row['payload'], true );
		if ( ! is_array( $decoded ) || ! array_key_exists( 'v', $decoded ) ) {
			return null;
		}
		return $decoded['v'];
	}

	public function set( $key, $value, $ttl, $group = 'default' ) {
		global $wpdb;
		$table = Schema::cache_table();

		$ttl        = (int) $ttl > 0 ? (int) $ttl : self::DEFAULT_TTL;
		$now        = time();
		$payload    = wp_json_encode( array( 'v' => $value ) );

		if ( false === $payload ) {
			return false;
		}

		// REPLACE = insert-or-overwrite on the PRIMARY KEY (cache_key).
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$result = $wpdb->query(
			$wpdb->prepare(
				"REPLACE INTO {$table} (cache_key, cache_group, payload, expires_at, created_at) VALUES (%s, %s, %s, %d, %d)",
				$this->hash( $key, $group ),
				$group,
				$payload,
				$now + $ttl,
				$now
			)
		);

		return false !== $result;
	}

	public function delete( $key, $group = 'default' ) {
		global $wpdb;
		$table = Schema::cache_table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$result = $wpdb->query(
			$wpdb->prepare( "DELETE FROM {$table} WHERE cache_key = %s", $this->hash( $key, $group ) )
		);
		return false !== $result;
	}

	public function flush_group( $group ) {
		global $wpdb;
		$table = Schema::cache_table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$result = $wpdb->query(
			$wpdb->prepare( "DELETE FROM {$table} WHERE cache_group = %s", $group )
		);
		return false !== $result;
	}

	public function flush_all() {
		global $wpdb;
		$table = Schema::cache_table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$result = $wpdb->query( "TRUNCATE TABLE {$table}" );
		return false !== $result;
	}

	public function stats() {
		global $wpdb;
		$table = Schema::cache_table();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$rows    = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$expired = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE expires_at > 0 AND expires_at < %d", time() ) );

		// Approximate on-disk size from information_schema.
		$size_bytes = 0;
		$db_name    = defined( 'DB_NAME' ) ? DB_NAME : '';
		if ( $db_name ) {
			$size_bytes = (int) $wpdb->get_var(
				$wpdb->prepare(
					'SELECT (data_length + index_length) FROM information_schema.TABLES WHERE table_schema = %s AND table_name = %s',
					$db_name,
					Schema::cache_table()
				)
			);
		}

		// Per-group counts.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$by_group = $wpdb->get_results( "SELECT cache_group, COUNT(*) AS c FROM {$table} GROUP BY cache_group ORDER BY c DESC", ARRAY_A );

		return array(
			'backend'     => 'db_table',
			'persistent'  => true,
			'rows'        => $rows,
			'expired'     => $expired,
			'size_bytes'  => $size_bytes,
			'size_human'  => size_format( $size_bytes ),
			'by_group'    => is_array( $by_group ) ? $by_group : array(),
		);
	}

	/**
	 * Compute the 32-char primary key from logical key + group.
	 *
	 * @param string $key   Logical key.
	 * @param string $group Logical group.
	 * @return string md5 hash.
	 */
	private function hash( $key, $group ) {
		return md5( $group . '|' . (string) $key );
	}
}
