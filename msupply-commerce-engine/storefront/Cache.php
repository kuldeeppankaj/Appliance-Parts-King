<?php
/**
 * @package MSCE
 */

namespace MSCE\Storefront;

use MSCE\Catalog\CatalogBuilder;

defined( 'ABSPATH' ) || exit;

/**
 * Short-lived object-cache layer for catalogue reads (page id lists, category / brand lookups,
 * product rows, search ids). Uses the site's existing persistent object cache (Redis); without one
 * it does nothing, so behaviour is identical.
 *
 *  - Every key contains the catalogue GENERATION (build id + finish time). A rebuild therefore makes
 *    all old entries unreachable at once - no purge needed, no stale lists after an import.
 *  - While a build is running nothing is cached (the lists change under it).
 *  - TTL is capped at 3600 s (the Redis max TTL of this site) and is set on the Catalogue tab
 *    (default 600 s, 0 = off).
 *  - Live stock / price / cart data is never cached here.
 */
final class Cache {

    const GROUP   = 'msce_catalog';
    const MAX_TTL = 3600;

    /** @var string|null */
    private static $generation = null;

    public static function reset() {
        self::$generation = null;
    }

    /** Seconds entries live (0 = caching off). */
    public static function ttl() {
        $s   = CatalogBuilder::settings();
        $ttl = isset( $s['cache_ttl'] ) ? (int) $s['cache_ttl'] : 600;
        return max( 0, min( self::MAX_TTL, $ttl ) );
    }

    /** Is the cache usable right now? */
    public static function active() {
        return self::ttl() > 0
            && function_exists( 'wp_using_ext_object_cache' ) && wp_using_ext_object_cache()
            && self::generation() !== '';
    }

    /** '' while a build is running (or never built): nothing may be cached then. */
    public static function generation() {
        if ( self::$generation === null ) {
            $st = CatalogBuilder::state();
            self::$generation = ( $st['status'] === 'completed' || $st['status'] === 'idle' ) && (int) $st['build_id'] > 0
                ? (int) $st['build_id'] . '-' . preg_replace( '/\D/', '', (string) $st['finished_at'] )
                : '';
        }
        return self::$generation;
    }

    /**
     * Return the cached value for $key, or compute it with $compute and keep it.
     *
     * @param callable $compute fn(): mixed
     * @return mixed
     */
    public static function remember( $key, $compute, $ttl = null ) {
        if ( ! self::active() ) {
            return call_user_func( $compute );
        }
        $full  = self::generation() . ':' . $key;
        $found = false;
        $hit   = wp_cache_get( $full, self::GROUP, false, $found );
        if ( $found ) {
            return $hit;
        }
        $value = call_user_func( $compute );
        // A failed / timed-out query must not be kept.
        if ( ! Db::failed() ) {
            wp_cache_set( $full, $value, self::GROUP, $ttl === null ? self::ttl() : min( self::MAX_TTL, (int) $ttl ) );
        }
        return $value;
    }
}
