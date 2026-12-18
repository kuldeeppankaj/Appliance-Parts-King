<?php
/**
 * @package MSCE
 */

namespace MSCE\Orders;

use MSCE\Database\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * Audit log writer for the mSupply order-submission flow.
 *
 * One row per step / per attempt. Rows are written:
 *   - During pre-validation, before a WC order exists (wc_order_id is NULL,
 *     session_key carries the WC session id so admins can still group rows).
 *   - During post-payment purchase order submission (wc_order_id populated).
 *
 * Used by:
 *   - OrdersTab admin viewer ("Recent submissions")
 *   - Order edit-screen meta box (per-order step history)
 */
final class OrderSubmissionLogger {

    const STEP_CART_ORDER       = 'cartorder';
    const STEP_CART_STATUS      = 'cartstatus';
    const STEP_VALIDATE_ADDRESS = 'validateaddress';
    const STEP_PURCHASE_ORDER   = 'purchaseorder';

    const STATUS_SUCCESS          = 'success';
    const STATUS_FAILED           = 'failed';
    const STATUS_ADDRESS_INVALID  = 'address_invalid';

    /**
     * @param array{
     *   wc_order_id?:int,
     *   session_key?:string,
     *   customer_id?:int,
     *   step:string,
     *   status:string,
     *   msupply_cart_id?:int,
     *   msupply_order_number?:string,
     *   transaction_id?:string,
     *   request_payload?:array,
     *   response_payload?:array,
     *   error_message?:string,
     *   duration_ms?:int
     * } $row
     */
    public static function log( array $row ) {
        global $wpdb;
        $table = Schema::table_name( 'order_logs' );

        $insert = [
            'wc_order_id'           => isset( $row['wc_order_id'] )    ? (int) $row['wc_order_id']    : null,
            'session_key'           => isset( $row['session_key'] )    ? substr( (string) $row['session_key'], 0, 64 ) : null,
            'customer_id'           => isset( $row['customer_id'] )    ? (int) $row['customer_id']   : null,
            'step'                  => substr( (string) ( $row['step']   ?? '' ), 0, 32 ),
            'status'                => substr( (string) ( $row['status'] ?? '' ), 0, 20 ),
            'msupply_cart_id'       => isset( $row['msupply_cart_id'] )       ? (int) $row['msupply_cart_id']         : null,
            'msupply_order_number'  => isset( $row['msupply_order_number'] )  ? substr( (string) $row['msupply_order_number'], 0, 64 ) : null,
            'transaction_id'        => isset( $row['transaction_id'] )        ? substr( (string) $row['transaction_id'], 0, 64 )       : null,
            'request_payload'       => isset( $row['request_payload'] )       ? wp_json_encode( $row['request_payload'] )              : null,
            'response_payload'      => isset( $row['response_payload'] )      ? wp_json_encode( $row['response_payload'] )             : null,
            'error_message'         => isset( $row['error_message'] )         ? substr( (string) $row['error_message'], 0, 1000 )      : null,
            'duration_ms'           => isset( $row['duration_ms'] )           ? (int) $row['duration_ms']                              : null,
            'created_at'            => current_time( 'mysql', true ),
        ];
        $wpdb->insert( $table, $insert );
        return (int) $wpdb->insert_id;
    }

    /** Backfill rows recorded during pre-validation once the WC order exists. */
    public static function attach_wc_order( $session_key, $wc_order_id, $customer_id = 0 ) {
        global $wpdb;
        $table = Schema::table_name( 'order_logs' );
        $wpdb->update(
            $table,
            [ 'wc_order_id' => (int) $wc_order_id, 'customer_id' => (int) $customer_id ],
            [ 'session_key' => (string) $session_key, 'wc_order_id' => null ],
            [ '%d', '%d' ],
            [ '%s', '%s' ]
        );
    }

    /** Per-order history for the edit-screen meta box. */
    public static function for_order( $wc_order_id ) {
        global $wpdb;
        $table = Schema::table_name( 'order_logs' );
        $rows  = $wpdb->get_results( $wpdb->prepare(
            "SELECT * FROM {$table} WHERE wc_order_id = %d ORDER BY id ASC",
            (int) $wc_order_id
        ), ARRAY_A );
        return is_array( $rows ) ? $rows : [];
    }

    /** Recent rows for the admin "Order submission log" table. */
    public static function recent( $limit = 30 ) {
        global $wpdb;
        $table = Schema::table_name( 'order_logs' );
        $rows  = $wpdb->get_results( $wpdb->prepare(
            "SELECT * FROM {$table} ORDER BY id DESC LIMIT %d",
            max( 1, (int) $limit )
        ), ARRAY_A );
        return is_array( $rows ) ? $rows : [];
    }
}
