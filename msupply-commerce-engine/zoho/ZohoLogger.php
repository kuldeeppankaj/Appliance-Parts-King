<?php
/**
 * @package MSCE
 */

namespace MSCE\Zoho;

use MSCE\Database\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * Audit log writer for the Zoho sync flow.
 *
 * One row per attempt — visible in the Zoho settings tab "Recent activity"
 * table and used by other code to find a stuck record's last error without
 * grepping wp-content/debug.log.
 */
final class ZohoLogger {

    const ENTITY_PRODUCT = 'product';
    const ENTITY_CONTACT = 'contact';
    const ENTITY_ORDER   = 'order';

    const ACTION_CREATE  = 'create';
    const ACTION_UPDATE  = 'update';
    const ACTION_DELETE  = 'delete';
    const ACTION_SEARCH  = 'search';
    const ACTION_BULK    = 'bulk';

    const STATUS_SUCCESS = 'success';
    const STATUS_FAILED  = 'failed';
    const STATUS_SKIPPED = 'skipped';

    /**
     * @param array{
     *   entity_type:string,
     *   wc_id?:int,
     *   zoho_id?:string,
     *   action:string,
     *   status:string,
     *   request_payload?:array,
     *   response_payload?:array,
     *   error_message?:string,
     *   duration_ms?:int
     * } $row
     */
    public static function log( array $row ) {
        global $wpdb;
        $table = Schema::table_name( 'zoho_logs' );
        $wpdb->insert( $table, [
            'entity_type'       => substr( (string) ( $row['entity_type'] ?? '' ), 0, 32 ),
            'wc_id'             => isset( $row['wc_id'] )   ? (int) $row['wc_id']   : null,
            'zoho_id'           => isset( $row['zoho_id'] ) ? substr( (string) $row['zoho_id'], 0, 64 ) : null,
            'action'            => substr( (string) ( $row['action'] ?? '' ), 0, 32 ),
            'status'            => substr( (string) ( $row['status'] ?? '' ), 0, 20 ),
            'request_payload'   => isset( $row['request_payload'] )  ? self::encode( $row['request_payload'] )  : null,
            'response_payload'  => isset( $row['response_payload'] ) ? self::encode( $row['response_payload'] ) : null,
            'error_message'     => isset( $row['error_message'] )    ? substr( (string) $row['error_message'], 0, 1000 ) : null,
            'duration_ms'       => isset( $row['duration_ms'] )      ? (int) $row['duration_ms'] : null,
            'created_at'        => current_time( 'mysql', true ),
        ] );
        return (int) $wpdb->insert_id;
    }

    public static function recent( $limit = 50, $entity_type = null ) {
        global $wpdb;
        $table = Schema::table_name( 'zoho_logs' );
        if ( $entity_type ) {
            $rows = $wpdb->get_results( $wpdb->prepare(
                "SELECT * FROM {$table} WHERE entity_type = %s ORDER BY id DESC LIMIT %d",
                (string) $entity_type, max( 1, (int) $limit )
            ), ARRAY_A );
        } else {
            $rows = $wpdb->get_results( $wpdb->prepare(
                "SELECT * FROM {$table} ORDER BY id DESC LIMIT %d", max( 1, (int) $limit )
            ), ARRAY_A );
        }
        return is_array( $rows ) ? $rows : [];
    }

    /** Aggregate counts for the dashboard card. */
    public static function summary( $hours = 24 ) {
        global $wpdb;
        $table = Schema::table_name( 'zoho_logs' );
        $rows  = $wpdb->get_results( $wpdb->prepare(
            "SELECT entity_type, status, COUNT(*) AS n
             FROM {$table}
             WHERE created_at > DATE_SUB( NOW(), INTERVAL %d HOUR )
             GROUP BY entity_type, status",
            max( 1, (int) $hours )
        ), ARRAY_A );
        $out = [];
        foreach ( $rows as $r ) {
            $out[ $r['entity_type'] ][ $r['status'] ] = (int) $r['n'];
        }
        return $out;
    }

    private static function encode( $payload ) {
        $json = wp_json_encode( $payload );
        // Cap stored payloads at 256KB so a runaway response doesn't blow up
        // the logs table.
        if ( is_string( $json ) && strlen( $json ) > 262144 ) {
            $json = substr( $json, 0, 262144 ) . '...[truncated]';
        }
        return $json;
    }
}
