<?php

declare( strict_types=1 );

namespace SupplierHub\Presentation;

/**
 * Short-lived cache of the finished search view-data (Redis / persistent object
 * cache), so a repeated search is served without re-running both suppliers'
 * searches, the per-row enrichment, de-dupe and pricing.
 *
 * OFF by default. Enable with `define( 'APK_PERF_SEARCH_CACHE', true );` in
 * wp-config.php. It is also inert unless a persistent object cache is installed
 * (never writes to the database).
 *
 * Safety:
 *  - keyed by the normalised term (lower-case, single spaces) + a version stamp
 *    (flush() invalidates everything in O(1));
 *  - a degraded result (a supplier errored) is kept only briefly, and an
 *    all-suppliers-failed ('error') result is never cached;
 *  - a short lock stops identical concurrent searches from all recomputing;
 *  - the caller refreshes the per-request fields (nonce, typed query) after a hit.
 */
final class SearchCache {

	private const GROUP        = 'shub_search';
	private const LOCK_GROUP   = 'shub_search_lock';
	private const TTL_OK       = 600;
	private const TTL_DEGRADED = 20;
	private const LOCK_TTL     = 30;
	private const WAIT_STEPS   = 25;
	private const WAIT_US      = 120000;

	public static function enabled(): bool {
		return defined( 'APK_PERF_SEARCH_CACHE' ) && APK_PERF_SEARCH_CACHE
			&& function_exists( 'wp_using_ext_object_cache' ) && wp_using_ext_object_cache();
	}

	/** Invalidate every cached search result (bumps the version stamp). */
	public static function flush(): void {
		wp_cache_set( 'ver', (int) wp_cache_get( 'ver', self::GROUP ) + 1, self::GROUP, 0 );
	}

	/**
	 * Return the cached view-data for a term, or build + cache it.
	 *
	 * @param callable():array<string,mixed> $build Builds the view-data; may set `_degraded` (bool).
	 * @return array<string,mixed> View-data without the internal `_degraded` flag.
	 */
	public static function remember( string $term, callable $build ): array {
		$norm = strtolower( trim( (string) preg_replace( '/\s+/', ' ', $term ) ) );
		$key  = 'sd:' . (int) wp_cache_get( 'ver', self::GROUP ) . ':' . md5( $norm );

		$hit = wp_cache_get( $key, self::GROUP );
		if ( is_array( $hit ) ) {
			return $hit;
		}

		$lock = 'lk:' . $key;
		$own  = (bool) wp_cache_add( $lock, 1, self::LOCK_GROUP, self::LOCK_TTL );
		if ( ! $own ) {
			// Someone is already computing this exact search: wait briefly for it.
			for ( $i = 0; $i < self::WAIT_STEPS; $i++ ) {
				usleep( self::WAIT_US );
				$hit = wp_cache_get( $key, self::GROUP );
				if ( is_array( $hit ) ) {
					return $hit;
				}
			}
		}

		try {
			$data = $build();
		} finally {
			if ( $own ) {
				wp_cache_delete( $lock, self::LOCK_GROUP );
			}
		}

		$degraded = ! empty( $data['_degraded'] );
		unset( $data['_degraded'] );

		if ( 'error' !== ( $data['state'] ?? '' ) ) {
			wp_cache_set( $key, $data, self::GROUP, $degraded ? self::TTL_DEGRADED : self::TTL_OK );
		}

		return $data;
	}
}
