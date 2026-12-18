<?php
/**
 * @package MSCE
 */

namespace MSCE\Helpers;

defined( 'ABSPATH' ) || exit;

/**
 * Shared image-into-media-library helper.
 *
 * Dedup strategy (in order):
 *   1) Source URL — exact match on the _msce_source_url postmeta.
 *   2) Content hash — sha256 of the downloaded bytes. Catches the case where
 *      multiple supplier URLs all resolve to the same "image not found" payload.
 *
 * Reject before upload:
 *   - URLs that fail wp_http_validate_url()
 *   - Files below MIN_SIZE_BYTES (treated as supplier placeholder/error pages)
 *   - Files whose mime type isn't on the allow-list
 *
 * Caller-facing return: int attachment_id on success, WP_Error on rejection.
 */
final class MediaSideloader {

    const SOURCE_URL_META   = '_msce_source_url';
    const CONTENT_HASH_META = '_msce_content_hash';

    /** Anything smaller than this is treated as a placeholder/error response, not a real image. */
    const MIN_SIZE_BYTES = 1024;

    const ALLOWED_MIME = [ 'image/jpeg', 'image/png', 'image/gif', 'image/webp' ];

    /**
     * @return int|\WP_Error Attachment ID on success.
     */
    public static function sideload( $image_url, $title = '', $parent_id = 0 ) {
        $image_url = (string) $image_url;
        if ( $image_url === '' || ! wp_http_validate_url( $image_url ) ) {
            return new \WP_Error( 'msce_invalid_url', __( 'Invalid image URL.', 'msupply-commerce-engine' ) );
        }

        // (1) Same URL already imported — instant return.
        $existing = self::find_by_source_url( $image_url );
        if ( $existing ) {
            return (int) $existing;
        }

        self::ensure_media_api();

        $temp = download_url( $image_url, 30 );
        if ( is_wp_error( $temp ) ) {
            return $temp;
        }

        // Reject tiny payloads — almost always a "no image" 404 page from the supplier
        // returned with HTTP 200 + image/* content-type.
        $size = file_exists( $temp ) ? filesize( $temp ) : 0;
        if ( $size === false || $size < self::MIN_SIZE_BYTES ) {
            @unlink( $temp );
            return new \WP_Error( 'msce_image_too_small', sprintf(
                /* translators: 1: actual bytes, 2: minimum bytes */
                __( 'Image rejected — %1$d bytes is below the %2$d-byte threshold (likely an error/placeholder response).', 'msupply-commerce-engine' ),
                (int) $size,
                self::MIN_SIZE_BYTES
            ) );
        }

        $name = basename( parse_url( $image_url, PHP_URL_PATH ) ?: 'msce-image' );
        $info = wp_check_filetype_and_ext( $temp, $name );
        $type = $info['type'] ?? '';
        if ( $type === '' || ! in_array( $type, self::ALLOWED_MIME, true ) ) {
            @unlink( $temp );
            return new \WP_Error( 'msce_bad_mime', sprintf(
                /* translators: %s: detected mime type */
                __( 'Unsupported image mime type: %s', 'msupply-commerce-engine' ),
                $type !== '' ? $type : __( 'unknown', 'msupply-commerce-engine' )
            ) );
        }

        // (2) Content-hash dedup. Bind this URL to the existing attachment so future
        // requests by *this* URL skip the download entirely.
        $hash = @hash_file( 'sha256', $temp );
        if ( $hash ) {
            $existing_by_hash = self::find_by_content_hash( $hash );
            if ( $existing_by_hash ) {
                @unlink( $temp );
                self::bind_source_url( $existing_by_hash, $image_url );
                return (int) $existing_by_hash;
            }
        }

        if ( ! preg_match( '/\.[A-Za-z0-9]{2,5}$/', $name ) ) {
            $name .= '.' . str_replace( 'image/', '', $type );
        }

        $file_array = [
            'name'     => sanitize_file_name( $name ),
            'tmp_name' => $temp,
        ];

        $attachment_id = media_handle_sideload( $file_array, (int) $parent_id, $title !== '' ? $title : null );
        if ( file_exists( $temp ) ) {
            @unlink( $temp );
        }
        if ( is_wp_error( $attachment_id ) ) {
            return $attachment_id;
        }

        self::bind_source_url( (int) $attachment_id, $image_url );
        if ( $hash ) {
            update_post_meta( (int) $attachment_id, self::CONTENT_HASH_META, $hash );
        }
        return (int) $attachment_id;
    }

    public static function find_by_source_url( $image_url ) {
        global $wpdb;
        $id = $wpdb->get_var( $wpdb->prepare(
            "SELECT post_id FROM {$wpdb->postmeta}
             WHERE meta_key = %s AND meta_value = %s
             LIMIT 1",
            self::SOURCE_URL_META,
            (string) $image_url
        ) );
        return $id ? (int) $id : null;
    }

    public static function find_by_content_hash( $hash ) {
        global $wpdb;
        $id = $wpdb->get_var( $wpdb->prepare(
            "SELECT post_id FROM {$wpdb->postmeta}
             WHERE meta_key = %s AND meta_value = %s
             LIMIT 1",
            self::CONTENT_HASH_META,
            (string) $hash
        ) );
        return $id ? (int) $id : null;
    }

    /**
     * Allow multiple source URLs to point at the same attachment via separate
     * postmeta rows (so find_by_source_url() short-circuits in the future).
     * Skips inserting a duplicate row when the same (attachment, URL) pair exists.
     */
    private static function bind_source_url( $attachment_id, $image_url ) {
        global $wpdb;
        $exists = $wpdb->get_var( $wpdb->prepare(
            "SELECT meta_id FROM {$wpdb->postmeta}
             WHERE post_id = %d AND meta_key = %s AND meta_value = %s
             LIMIT 1",
            (int) $attachment_id,
            self::SOURCE_URL_META,
            (string) $image_url
        ) );
        if ( ! $exists ) {
            add_post_meta( (int) $attachment_id, self::SOURCE_URL_META, $image_url );
        }
    }

    private static function ensure_media_api() {
        if ( ! function_exists( 'media_handle_sideload' ) ) {
            require_once ABSPATH . 'wp-admin/includes/media.php';
            require_once ABSPATH . 'wp-admin/includes/file.php';
            require_once ABSPATH . 'wp-admin/includes/image.php';
        }
    }
}
