<?php
/**
 * @package MSCE
 */

namespace MSCE\Categories;

use MSCE\Database\Schema;

defined( 'ABSPATH' ) || exit;

final class CategoryLogger {

    const STATUS_CREATED  = 'created';
    const STATUS_REUSED   = 'reused';
    const STATUS_ASSIGNED = 'assigned';
    const STATUS_FAILED   = 'failed';
    const STATUS_SKIPPED  = 'skipped';

    public static function log( $name, $status, array $context = [] ) {
        global $wpdb;
        $wpdb->insert( Schema::table_name( 'category_logs' ), [
            'import_uid'    => isset( $context['import_uid'] ) ? (string) $context['import_uid'] : null,
            'name'          => mb_substr( (string) $name, 0, 150 ),
            'path'          => mb_substr( (string) ( $context['path'] ?? '' ), 0, 500 ),
            'taxonomy'      => mb_substr( (string) ( $context['taxonomy'] ?? 'product_cat' ), 0, 50 ),
            'term_id'       => isset( $context['term_id'] ) ? (int) $context['term_id'] : null,
            'parent_id'     => isset( $context['parent_id'] ) ? (int) $context['parent_id'] : null,
            'status'        => mb_substr( (string) $status, 0, 50 ),
            'error_message' => mb_substr( (string) ( $context['error_message'] ?? '' ), 0, 500 ),
            'created_at'    => current_time( 'mysql', true ),
        ] );
    }

    public static function recent( $limit = 50 ) {
        global $wpdb;
        return $wpdb->get_results( $wpdb->prepare(
            "SELECT * FROM " . Schema::table_name( 'category_logs' ) . " ORDER BY id DESC LIMIT %d",
            max( 1, (int) $limit )
        ), ARRAY_A ) ?: [];
    }

    /** @return array{created:int,reused:int,failed:int,total:int} */
    public static function counts() {
        global $wpdb;
        $rows = $wpdb->get_results(
            "SELECT status, COUNT(*) AS c FROM " . Schema::table_name( 'category_logs' ) . " GROUP BY status",
            ARRAY_A
        ) ?: [];
        $out = [ 'created' => 0, 'reused' => 0, 'failed' => 0, 'total' => 0 ];
        foreach ( $rows as $r ) {
            $out[ $r['status'] ] = (int) $r['c'];
            $out['total']      += (int) $r['c'];
        }
        return $out;
    }
}
