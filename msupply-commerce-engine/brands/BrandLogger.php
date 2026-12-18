<?php
/**
 * @package MSCE
 */

namespace MSCE\Brands;

use MSCE\Database\Schema;

defined( 'ABSPATH' ) || exit;

final class BrandLogger {

    const STATUS_CREATED              = 'created';
    const STATUS_EXISTING             = 'existing';
    const STATUS_IMAGE_ASSIGNED       = 'image_assigned';
    const STATUS_IMAGE_FAILED         = 'image_failed';
    const STATUS_DOWNLOAD_FAILED      = 'download_failed';
    const STATUS_NO_TEMPLATE_MATCH    = 'no_template_match';
    const STATUS_PLACEHOLDER_ASSIGNED = 'placeholder_assigned';
    const STATUS_ALIAS_MISMATCH       = 'alias_mismatch';
    const STATUS_FAILED               = 'failed';

    public static function log( $brand_name, $status, array $context = [] ) {
        global $wpdb;
        $wpdb->insert( Schema::table_name( 'brand_logs' ), [
            'import_uid'      => isset( $context['import_uid'] ) ? (string) $context['import_uid'] : '',
            'brand_name'      => mb_substr( (string) $brand_name, 0, 150 ),
            'normalized_name' => mb_substr( (string) ( $context['normalized_name'] ?? '' ), 0, 150 ),
            'taxonomy'        => mb_substr( (string) ( $context['taxonomy'] ?? 'product_brand' ), 0, 50 ),
            'term_id'         => isset( $context['term_id'] ) ? (int) $context['term_id'] : null,
            'attachment_id'   => isset( $context['attachment_id'] ) ? (int) $context['attachment_id'] : null,
            'image_url'       => mb_substr( (string) ( $context['image_url'] ?? '' ), 0, 500 ),
            'status'          => mb_substr( (string) $status, 0, 50 ),
            'error_message'   => mb_substr( (string) ( $context['error_message'] ?? '' ), 0, 500 ),
            'created_at'      => current_time( 'mysql', true ),
        ] );
    }

    public static function recent( $limit = 50 ) {
        global $wpdb;
        return $wpdb->get_results( $wpdb->prepare(
            "SELECT * FROM " . Schema::table_name( 'brand_logs' ) . " ORDER BY id DESC LIMIT %d",
            max( 1, (int) $limit )
        ), ARRAY_A ) ?: [];
    }
}
