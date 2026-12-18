<?php
/**
 * @package MSCE
 */

namespace MSCE\Queues;

use MSCE\Database\Schema;
use MSCE\Helpers\Lock;

defined( 'ABSPATH' ) || exit;

final class Queue {

    const STATUS_PENDING    = 'pending';
    const STATUS_PROCESSING = 'processing';
    const STATUS_COMPLETED  = 'completed';
    const STATUS_FAILED     = 'failed';

    public static function enqueue( $task_type, array $payload, array $opts = [] ) {
        global $wpdb;
        $wpdb->insert( Schema::table_name( 'sync_queue' ), [
            'task_type'     => $task_type,
            'task_group'    => isset( $opts['group'] ) ? $opts['group'] : null,
            'reference_key' => isset( $opts['reference'] ) ? $opts['reference'] : null,
            'payload'       => wp_json_encode( $payload ),
            'priority'      => isset( $opts['priority'] ) ? (int) $opts['priority'] : 10,
            'status'        => self::STATUS_PENDING,
            'max_attempts'  => isset( $opts['max_attempts'] ) ? (int) $opts['max_attempts'] : 3,
            'available_at'  => isset( $opts['available_at'] ) ? gmdate( 'Y-m-d H:i:s', (int) $opts['available_at'] ) : current_time( 'mysql', true ),
        ] );
        return (int) $wpdb->insert_id;
    }

    /**
     * Cheap "is there anything to do" probe — used by the admin_init lazy
     * drain so we don't acquire the queue lock + claim row unless work
     * actually exists. Indexed on (status, priority, available_at) so this
     * scans a single B-tree branch, not the table.
     */
    public static function has_pending() {
        global $wpdb;
        $table = Schema::table_name( 'sync_queue' );
        $row   = $wpdb->get_var( $wpdb->prepare(
            "SELECT 1 FROM {$table}
             WHERE status = %s
               AND available_at <= UTC_TIMESTAMP()
             LIMIT 1",
            self::STATUS_PENDING
        ) );
        return (bool) $row;
    }

    public static function claim_next( $worker_id ) {
        global $wpdb;
        $table = Schema::table_name( 'sync_queue' );

        if ( ! Lock::acquire( 'queue_claim', 5 ) ) {
            return null;
        }
        try {
            $now = current_time( 'mysql', true );
            $row = $wpdb->get_row( $wpdb->prepare(
                "SELECT * FROM {$table}
                 WHERE status = %s AND available_at <= %s
                 ORDER BY priority DESC, id ASC
                 LIMIT 1",
                self::STATUS_PENDING,
                $now
            ), ARRAY_A );
            if ( ! $row ) {
                return null;
            }
            $wpdb->update( $table, [
                'status'    => self::STATUS_PROCESSING,
                'attempts'  => (int) $row['attempts'] + 1,
                'locked_at' => $now,
                'locked_by' => $worker_id,
            ], [ 'id' => $row['id'] ] );
            return $row;
        } finally {
            Lock::release( 'queue_claim' );
        }
    }

    public static function complete( $id ) {
        global $wpdb;
        $wpdb->update( Schema::table_name( 'sync_queue' ), [
            'status'       => self::STATUS_COMPLETED,
            'processed_at' => current_time( 'mysql', true ),
            'locked_at'    => null,
            'locked_by'    => null,
        ], [ 'id' => (int) $id ] );
    }

    public static function fail( $id, $error, $retry = true ) {
        global $wpdb;
        $table = Schema::table_name( 'sync_queue' );
        $row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", (int) $id ), ARRAY_A );
        if ( ! $row ) {
            return;
        }
        $error_short = substr( (string) $error, 0, 1000 );
        if ( $retry && (int) $row['attempts'] < (int) $row['max_attempts'] ) {
            $delay = self::backoff_seconds( (int) $row['attempts'] );
            $wpdb->update( $table, [
                'status'       => self::STATUS_PENDING,
                'available_at' => gmdate( 'Y-m-d H:i:s', time() + $delay ),
                'last_error'   => $error_short,
                'locked_at'    => null,
                'locked_by'    => null,
            ], [ 'id' => (int) $id ] );
        } else {
            $wpdb->update( $table, [
                'status'       => self::STATUS_FAILED,
                'last_error'   => $error_short,
                'processed_at' => current_time( 'mysql', true ),
                'locked_at'    => null,
                'locked_by'    => null,
            ], [ 'id' => (int) $id ] );
        }
    }

    private static function backoff_seconds( $attempt ) {
        $cfg  = get_option( 'msce_settings_queue', [] );
        $base = isset( $cfg['backoff_base'] ) ? max( 1, (int) $cfg['backoff_base'] ) : 30;
        return $base * ( 1 << min( 8, max( 0, $attempt ) ) );
    }
}
