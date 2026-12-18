<?php
/**
 * @package MSCE
 */

namespace MSCE\Helpers;

defined( 'ABSPATH' ) || exit;

/**
 * Cross-process locking using MySQL named locks.
 *
 * GET_LOCK is session-scoped so it works correctly across PHP-FPM workers
 * sharing the same MySQL connection model used by WordPress.
 */
final class Lock {

    public static function acquire( $key, $timeout = 5 ) {
        global $wpdb;
        $name   = self::name( $key );
        $result = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $name, max( 0, (int) $timeout ) ) );
        return $result === '1' || $result === 1;
    }

    public static function release( $key ) {
        global $wpdb;
        $name = self::name( $key );
        $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
    }

    private static function name( $key ) {
        return 'msce_' . substr( md5( (string) $key ), 0, 28 );
    }
}
