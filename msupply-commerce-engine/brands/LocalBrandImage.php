<?php
/**
 * @package MSCE
 */

namespace MSCE\Brands;

defined( 'ABSPATH' ) || exit;

/**
 * Back-compat shell for legacy brand-image metadata.
 *
 * As of the cleanup that removed the plugin-side upload UI, brand images
 * are managed exclusively through WP's native brand-edit screen (admin
 * uploads via "Brand Logo / Banner / Thumbnail" — sets `thumbnail_id`
 * term meta). Brands without an admin upload render the auto-generated
 * placeholder served by MSCE\Brands\PlaceholderImage, gated through
 * MSCE\Products\ImageUrlResolver::filter_term_thumbnail_meta.
 *
 * Why this class still exists:
 *   - `ATTACHMENT_FLAG` constant is referenced by ImageUrlResolver's
 *     is_brand_attachment guard so any legacy plugin-created attachments
 *     left over from older versions still get protected from the
 *     product-CDN URL substitution.
 *   - `META_LOCAL_URL` / `META_LOCAL_PATH` / `META_SOURCE_URL` are kept
 *     so back-compat reads on legacy term meta don't throw constant-not-
 *     defined warnings.
 *   - `get_url()` is kept (returns empty string) because at least one
 *     filter callback still calls it — empty result means "fall through
 *     to placeholder or admin upload".
 *
 * Everything else (download_for_brand, attach_from_upload, diagnose,
 * register_attachment_from_local, ensure_attachment_for_term,
 * ensure_storage, bulk_download_missing) was removed along with the
 * upload UI.
 */
final class LocalBrandImage {

    const META_LOCAL_URL    = '_msce_brand_image_url';
    const META_LOCAL_PATH   = '_msce_brand_image_path';
    const META_SOURCE_URL   = '_msce_brand_image_source';
    const ATTACHMENT_FLAG   = '_msce_brand_attachment';
    const UPLOADS_SUBDIR    = 'msce-brands';

    /**
     * Public URL stored as `_msce_brand_image_url` term meta on legacy
     * installs. Returns empty string when no legacy meta exists, which is
     * the normal case after the upload UI was removed.
     */
    public static function get_url( $term_id ) {
        $url = get_term_meta( (int) $term_id, self::META_LOCAL_URL, true );
        return is_string( $url ) ? $url : '';
    }
}
