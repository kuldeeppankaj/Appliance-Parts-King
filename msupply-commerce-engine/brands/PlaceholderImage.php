<?php
/**
 * @package MSCE
 */

namespace MSCE\Brands;

defined( 'ABSPATH' ) || exit;

/**
 * Generates a brand placeholder PNG on first use and caches the resulting
 * media-library attachment ID in an option.
 *
 * The placeholder is intentionally minimal — a soft neutral panel with a
 * single price-tag glyph centered. No text, no big "PLACEHOLDER" stamp.
 * This way it sits quietly next to real brand logos in the storefront
 * (brand archive grid, brand widget, product-page brand link) without
 * screaming "missing".
 *
 * Uses GD (which we already require via SystemHealth). If GD isn't available
 * the helper returns 0 — callers should then log a placeholder-unavailable
 * failure rather than crash.
 */
final class PlaceholderImage {

    const OPTION_KEY       = 'msce_brand_placeholder_attachment';
    const OPTION_VERSION   = 'msce_brand_placeholder_version';
    const PLACEHOLDER_META = '_msce_brand_placeholder';

    /**
     * Bump this when the design of the placeholder changes. Installs whose
     * stored version doesn't match get the old attachment deleted on next
     * access and a fresh one generated with the current design.
     */
    const CURRENT_VERSION = 2;

    public static function attachment_id() {
        $cached     = (int) get_option( self::OPTION_KEY, 0 );
        $cached_ver = (int) get_option( self::OPTION_VERSION, 0 );

        // Refresh if the design version moved on — clean up the stale
        // attachment so wp_posts doesn't accumulate one per design rev.
        if ( $cached > 0 && $cached_ver !== self::CURRENT_VERSION ) {
            wp_delete_attachment( $cached, true );
            $cached = 0;
        }
        if ( $cached > 0 && get_post_status( $cached ) ) {
            return $cached;
        }
        $new = self::generate();
        if ( $new > 0 ) {
            update_option( self::OPTION_KEY,     $new,                      false );
            update_option( self::OPTION_VERSION, self::CURRENT_VERSION,     false );
        }
        return $new;
    }

    private static function generate() {
        if ( ! function_exists( 'imagecreatetruecolor' ) || ! function_exists( 'imagepng' ) ) {
            return 0;
        }

        $size = 600;
        $im   = imagecreatetruecolor( $size, $size );
        if ( ! $im ) {
            return 0;
        }
        // Enable alpha so the placeholder doesn't have a stark black fill
        // behind the rounded-corner masks.
        imagealphablending( $im, true );
        imagesavealpha( $im, true );

        // Palette — designed to read as "subtle neutral" next to real logos.
        $bg          = imagecolorallocate( $im, 247, 248, 250 ); // panel
        $bg_inner    = imagecolorallocate( $im, 240, 242, 245 ); // inset wash
        $glyph       = imagecolorallocate( $im, 156, 163, 175 ); // grey-400
        $glyph_dark  = imagecolorallocate( $im, 107, 114, 128 ); // grey-500
        $accent      = imagecolorallocate( $im, 79,  126, 207 ); // brand-blue tint

        imagefilledrectangle( $im, 0, 0, $size, $size, $bg );

        // Inset rounded-corner panel — softens the square outer crop that
        // theme grids use.
        self::filled_rounded_rect( $im, 24, 24, $size - 24, $size - 24, 32, $bg_inner );

        // Centered price-tag glyph. Two pieces: the tag body (rotated
        // rounded square) and the hole (small circle near top corner).
        // Tag body coordinates — a square rotated 45° around the center.
        $cx       = $size / 2;
        $cy       = $size / 2 + 8;
        $tag_size = 220;

        // Rotate using a polygon — four corners offset from center.
        $half = $tag_size / 2;
        $pts  = [
            $cx,        $cy - $half,        // top
            $cx + $half, $cy,               // right
            $cx,        $cy + $half,        // bottom
            $cx - $half, $cy,               // left
        ];
        imagefilledpolygon( $im, $pts, 4, $glyph );

        // Tag "hole" — a darker dot near the top point.
        $hole_r = 18;
        imagefilledellipse( $im, (int) $cx, (int) ( $cy - $half + 56 ), $hole_r * 2, $hole_r * 2, $bg_inner );

        // Small accent stripe along the bottom — gives the panel a
        // recognisable brand-card silhouette without adding text.
        imagefilledrectangle( $im, (int) ( $size * 0.32 ), $size - 88, (int) ( $size * 0.68 ), $size - 80, $accent );

        // Faint outer border so the panel still reads as a card when the
        // surrounding background is also light.
        imagerectangle( $im, 0, 0, $size - 1, $size - 1, imagecolorallocate( $im, 226, 230, 234 ) );

        $tmp = wp_tempnam( 'msce-brand-placeholder.png' );
        if ( ! $tmp ) {
            imagedestroy( $im );
            return 0;
        }
        imagepng( $im, $tmp );
        imagedestroy( $im );
        unset( $glyph_dark ); // referenced only as palette anchor — silence unused-var linters

        if ( ! function_exists( 'media_handle_sideload' ) ) {
            require_once ABSPATH . 'wp-admin/includes/media.php';
            require_once ABSPATH . 'wp-admin/includes/file.php';
            require_once ABSPATH . 'wp-admin/includes/image.php';
        }

        $file_array = [
            'name'     => 'msce-brand-placeholder.png',
            'tmp_name' => $tmp,
        ];
        $attachment_id = media_handle_sideload( $file_array, 0, __( 'mSupply brand placeholder', 'msupply-commerce-engine' ) );
        if ( file_exists( $tmp ) ) {
            @unlink( $tmp );
        }
        if ( is_wp_error( $attachment_id ) || ! $attachment_id ) {
            return 0;
        }
        update_post_meta( (int) $attachment_id, self::PLACEHOLDER_META, 1 );
        return (int) $attachment_id;
    }

    /** Clear the cached attachment (does not delete the actual media item). */
    public static function reset() {
        delete_option( self::OPTION_KEY );
        delete_option( self::OPTION_VERSION );
    }

    /**
     * Draw a filled rectangle with rounded corners on a GD canvas.
     *
     * GD has no native rounded-rect primitive. We compose one from a
     * filled centre rectangle, two horizontal stripes for the side bands,
     * and four filled ellipses for the corners.
     */
    private static function filled_rounded_rect( $im, $x1, $y1, $x2, $y2, $r, $color ) {
        // Centre + four sides
        imagefilledrectangle( $im, (int) ( $x1 + $r ), (int) $y1,         (int) ( $x2 - $r ), (int) $y2,         $color );
        imagefilledrectangle( $im, (int) $x1,         (int) ( $y1 + $r ), (int) $x2,         (int) ( $y2 - $r ), $color );
        // Four corner discs
        imagefilledellipse( $im, (int) ( $x1 + $r ), (int) ( $y1 + $r ), (int) ( $r * 2 ), (int) ( $r * 2 ), $color );
        imagefilledellipse( $im, (int) ( $x2 - $r ), (int) ( $y1 + $r ), (int) ( $r * 2 ), (int) ( $r * 2 ), $color );
        imagefilledellipse( $im, (int) ( $x1 + $r ), (int) ( $y2 - $r ), (int) ( $r * 2 ), (int) ( $r * 2 ), $color );
        imagefilledellipse( $im, (int) ( $x2 - $r ), (int) ( $y2 - $r ), (int) ( $r * 2 ), (int) ( $r * 2 ), $color );
    }
}
