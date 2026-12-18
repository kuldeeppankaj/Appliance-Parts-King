<?php
/**
 * @package MSCE
 */

namespace MSCE\Storefront;

use MSCE\Database\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * Per-part key/value store for catalogue parts (replaces post meta of the deleted
 * WooCommerce products, e.g. the cached Zoho product id). Lives in its own small table
 * because the catalogue tables are rebuilt from scratch on every price import.
 */
final class PartMeta {

    public static function get( $part_id, $key, $default = '' ) {
        global $wpdb;
        $v = $wpdb->get_var( $wpdb->prepare(
            'SELECT meta_value FROM ' . Schema::table_name( 'part_meta' ) . ' WHERE part_id = %d AND meta_key = %s',
            (int) $part_id,
            (string) $key
        ) );
        return $v === null ? $default : (string) $v;
    }

    public static function set( $part_id, $key, $value ) {
        global $wpdb;
        if ( (int) $part_id <= 0 || (string) $key === '' ) {
            return false;
        }
        $wpdb->query( $wpdb->prepare(
            'REPLACE INTO ' . Schema::table_name( 'part_meta' ) . ' (part_id, meta_key, meta_value) VALUES (%d, %s, %s)',
            (int) $part_id,
            substr( (string) $key, 0, 64 ),
            (string) $value
        ) );
        return $wpdb->last_error === '';
    }
}
