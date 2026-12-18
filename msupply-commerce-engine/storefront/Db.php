<?php
/**
 * @package MSCE
 */

namespace MSCE\Storefront;

use MSCE\Catalog\CatalogBuilder;

defined( 'ABSPATH' ) || exit;

/**
 * Protects the database from a runaway catalogue query (a deep page, a heavy search term).
 *
 *  - guard(): adds MySQL's MAX_EXECUTION_TIME(ms) optimizer hint to a SELECT, so the server stops it
 *    after the limit (default 5 s) instead of letting it pile up. MariaDB and older MySQL ignore the
 *    hint (it is a comment), so this is harmless there.
 *  - failed(): did a guarded query end in an error (timeout, lost connection)? Callers then answer
 *    "busy, try again" (HTTP 503, never cached) instead of an empty result page.
 */
final class Db {

    /** @var bool */
    private static $failed = false;

    public static function timeout_ms() {
        $s = CatalogBuilder::settings();
        return max( 0, min( 60000, isset( $s['query_timeout_ms'] ) ? (int) $s['query_timeout_ms'] : 5000 ) );
    }

    /** "SELECT ..." becomes "SELECT /*+ MAX_EXECUTION_TIME(n) *\/ ..." (plain SELECT statements only). */
    public static function guard( $sql ) {
        $ms = self::timeout_ms();
        if ( $ms <= 0 || ! preg_match( '/^\s*SELECT\s/i', $sql ) || strpos( $sql, 'MAX_EXECUTION_TIME' ) !== false ) {
            return $sql;
        }
        return preg_replace( '/^\s*SELECT\s/i', 'SELECT /*+ MAX_EXECUTION_TIME(' . $ms . ') */ ', $sql, 1 );
    }

    /**
     * Run a guarded single-column query; remember whether it failed.
     *
     * @return array<int,mixed>
     */
    public static function col( $sql ) {
        global $wpdb;
        $wpdb->last_error = '';
        $rows = (array) $wpdb->get_col( self::guard( $sql ) );
        if ( ! empty( $wpdb->last_error ) ) {
            self::$failed = true;
            if ( function_exists( 'error_log' ) ) {
                error_log( '[msce] catalogue query failed: ' . substr( (string) $wpdb->last_error, 0, 200 ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
            }
            return [];
        }
        return $rows;
    }

    public static function failed() {
        return self::$failed;
    }

    public static function reset() {
        self::$failed = false;
    }
}
