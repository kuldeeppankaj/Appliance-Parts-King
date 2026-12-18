<?php
/**
 * @package MSCE
 */

namespace MSCE\Admin;

use MSCE\Api\AuthManager;
use MSCE\Database\Schema;

defined( 'ABSPATH' ) || exit;

final class Dashboard {

    public static function render() {
        if ( ! current_user_can( Admin::CAPABILITY ) ) {
            wp_die( esc_html__( 'You do not have permission to view this page.', 'msupply-commerce-engine' ) );
        }

        $stats = self::collect_stats();
        include MSCE_PATH . 'templates/admin/dashboard.php';
    }

    public static function collect_stats() {
        global $wpdb;

        $parts          = Schema::table_name( 'parts' );
        $queue          = Schema::table_name( 'sync_queue' );
        $import_logs    = Schema::table_name( 'import_logs' );
        $failed_records = Schema::table_name( 'failed_records' );

        $queue_breakdown = $wpdb->get_results(
            "SELECT status, COUNT(*) AS total FROM {$queue} GROUP BY status",
            ARRAY_A
        ) ?: [];
        $queue_counts = [ 'pending' => 0, 'processing' => 0, 'completed' => 0, 'failed' => 0 ];
        foreach ( $queue_breakdown as $row ) {
            $queue_counts[ $row['status'] ] = (int) $row['total'];
        }

        return [
            'total_parts'    => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$parts}" ),
            'queue'          => $queue_counts,
            'failed_records' => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$failed_records} WHERE status='failed'" ),
            'api_errors_24h' => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$api_logs} WHERE created_at > NOW() - INTERVAL 1 DAY AND response_code >= 400" ),
            'last_import'    => $wpdb->get_row( "SELECT * FROM {$import_logs} WHERE import_type NOT IN ('wc_sync','brand_sync') ORDER BY id DESC LIMIT 1", ARRAY_A ),
            // Queue is drained on admin_init now, not via WP-Cron. The
            // template renders a "Lazy drain on admin browse" label when
            // this is empty, instead of a misleading "Not scheduled" error.
            'cron_next'      => wp_next_scheduled( 'msce_inventory_cache_purge' ),
            'queue_pending'  => \MSCE\Queues\Queue::has_pending(),
            'storage'        => self::storage_breakdown(),
            'db_health'      => SystemHealth::db_health(),
            'api_status'     => self::api_status_summary(),
            'token_status'   => ( new AuthManager() )->status(),
        ];
    }

    private static function storage_breakdown() {
        global $wpdb;

        $like = $wpdb->esc_like( $wpdb->prefix . MSCE_TABLE_PREFIX ) . '%';
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT table_name AS name,
                    ROUND( ((data_length + index_length) / 1024 / 1024), 2 ) AS size_mb,
                    table_rows AS rows_estimate
             FROM information_schema.tables
             WHERE table_schema = %s AND table_name LIKE %s
             ORDER BY (data_length + index_length) DESC",
            DB_NAME,
            $like
        ), ARRAY_A ) ?: [];

        $total = 0.0;
        foreach ( $rows as $r ) {
            $total += (float) $r['size_mb'];
        }

        return [
            'tables'   => $rows,
            'total_mb' => round( $total, 2 ),
        ];
    }

    private static function api_status_summary() {
        global $wpdb;
        $api_logs = Schema::table_name( 'api_logs' );

        $row = $wpdb->get_row(
            "SELECT response_code, created_at
             FROM {$api_logs}
             ORDER BY id DESC
             LIMIT 1",
            ARRAY_A
        );

        if ( ! $row ) {
            return [ 'status' => 'unknown', 'last_code' => null, 'last_at' => null ];
        }

        $code = (int) $row['response_code'];
        return [
            'status'    => ( $code >= 200 && $code < 400 ) ? 'ok' : 'error',
            'last_code' => $code,
            'last_at'   => $row['created_at'],
        ];
    }
}
