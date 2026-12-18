<?php
/**
 * @package MSCE
 */

namespace MSCE\Inventory;

use MSCE\Database\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * Audit-log writer for real-time inventory validation events.
 *
 * One row per (cart item, validation moment). Used by:
 *   - Admin inventory logs viewer
 *   - Debugging "why was this customer's checkout blocked"
 *   - Capacity planning (API response-time percentiles)
 *
 * Result vocabulary:
 *   pass       — supplier qty >= requested qty
 *   fail       — supplier qty < requested qty (or zero)
 *   inactive   — supplier marked the part inactive/discontinued
 *   missing    — part wasn't in the API response at all
 *   api_error  — call to mSupply failed (network, 5xx, parse)
 */
final class InventoryLogger {

    const RESULT_PASS      = 'pass';
    const RESULT_FAIL      = 'fail';
    const RESULT_INACTIVE  = 'inactive';
    const RESULT_MISSING   = 'missing';
    const RESULT_API_ERROR = 'api_error';

    const CONTEXT_CHECKOUT     = 'checkout';
    const CONTEXT_CART         = 'cart';
    const CONTEXT_PRODUCT_PAGE = 'product_page';
    const CONTEXT_MANUAL       = 'manual';

    /**
     * Insert one validation row. Returns the new log ID (or 0 on failure).
     *
     * @param array{
     *   order_id?:int,
     *   customer_id?:int,
     *   session_id?:string,
     *   context?:string,
     *   product_sku:string,
     *   product_part?:string,
     *   product_make?:string,
     *   requested_qty:int,
     *   supplier_qty?:?int,
     *   validation_result:string,
     *   api_response_ms?:int,
     *   cache_hit?:bool,
     *   error_message?:string
     * } $row
     */
    public static function log( array $row ) {
        global $wpdb;
        $table = Schema::table_name( 'inventory_logs' );

        $insert = [
            'order_id'          => isset( $row['order_id'] )    ? (int) $row['order_id']    : null,
            'customer_id'       => isset( $row['customer_id'] ) ? (int) $row['customer_id'] : null,
            'session_id'        => isset( $row['session_id'] )  ? substr( (string) $row['session_id'], 0, 64 ) : null,
            'context'           => isset( $row['context'] )     ? substr( (string) $row['context'], 0, 50 ) : self::CONTEXT_CHECKOUT,
            'product_sku'       => (string) ( $row['product_sku']  ?? '' ),
            'product_part'      => isset( $row['product_part'] ) ? (string) $row['product_part'] : null,
            'product_make'      => isset( $row['product_make'] ) ? (string) $row['product_make'] : null,
            'requested_qty'     => (int) ( $row['requested_qty'] ?? 0 ),
            'supplier_qty'      => isset( $row['supplier_qty'] ) ? (int) $row['supplier_qty'] : null,
            'validation_result' => (string) ( $row['validation_result'] ?? self::RESULT_PASS ),
            'api_response_ms'   => isset( $row['api_response_ms'] ) ? (int) $row['api_response_ms'] : null,
            'cache_hit'         => empty( $row['cache_hit'] ) ? 0 : 1,
            'error_message'     => isset( $row['error_message'] ) ? substr( (string) $row['error_message'], 0, 1000 ) : null,
            'created_at'        => current_time( 'mysql', true ),
        ];

        $wpdb->insert( $table, $insert );
        return (int) $wpdb->insert_id;
    }

    /**
     * Recent log rows for the admin viewer.
     *
     * @return array<int,array<string,mixed>>
     */
    public static function recent( $limit = 50 ) {
        global $wpdb;
        $table = Schema::table_name( 'inventory_logs' );
        return $wpdb->get_results( $wpdb->prepare(
            "SELECT * FROM {$table} ORDER BY id DESC LIMIT %d",
            max( 1, (int) $limit )
        ), ARRAY_A ) ?: [];
    }

    /**
     * Summary counts grouped by result, for the last $hours hours.
     *
     * @return array<string,int>
     */
    public static function summary( $hours = 24 ) {
        global $wpdb;
        $table = Schema::table_name( 'inventory_logs' );
        $rows  = $wpdb->get_results( $wpdb->prepare(
            "SELECT validation_result, COUNT(*) AS n
             FROM {$table}
             WHERE created_at > DATE_SUB( NOW(), INTERVAL %d HOUR )
             GROUP BY validation_result",
            max( 1, (int) $hours )
        ), ARRAY_A ) ?: [];
        $out = [];
        foreach ( $rows as $r ) {
            $out[ $r['validation_result'] ] = (int) $r['n'];
        }
        return $out;
    }
}
