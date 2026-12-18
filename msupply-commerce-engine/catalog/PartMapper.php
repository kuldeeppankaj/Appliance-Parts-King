<?php
/**
 * @package MSCE
 */

namespace MSCE\Catalog;

defined( 'ABSPATH' ) || exit;

/**
 * Pure helpers that turn one msce_parts row into catalogue values.
 *
 * The rules are the same ones the retired WooCommerce sync (FastWooSync) used, so
 * titles, slugs, prices and stock status stay identical to what the shop showed:
 *   title   = description with leading junk removed, falling back to the SKU (max 255)
 *   slug    = sanitize_title( SKU )
 *   regular = LIST column, cost = PRICE column
 *   stock   = Y/N flag first, then ONHAND > 0, default "in stock"
 */
final class PartMapper {

    /** Drop everything before the first letter or digit (any script), then trim. */
    public static function clean_name( $name ) {
        $name = trim( (string) $name );
        if ( $name === '' ) {
            return '';
        }
        $cleaned = preg_replace( '/^[^\p{L}\p{N}]+/u', '', $name );
        if ( $cleaned === null ) {
            $cleaned = preg_replace( '/^[^A-Za-z0-9]+/', '', $name );
        }
        return trim( (string) $cleaned );
    }

    public static function title( $description, $sku ) {
        $title = self::clean_name( $description );
        if ( $title === '' ) {
            $title = (string) $sku;
        }
        return function_exists( 'mb_substr' ) ? mb_substr( $title, 0, 255 ) : substr( $title, 0, 255 );
    }

    /** Numeric string (commas removed) or null when blank / not numeric. */
    public static function numeric_or_null( $v ) {
        if ( $v === null || $v === '' ) {
            return null;
        }
        $v = str_replace( ',', '', (string) $v );
        return is_numeric( $v ) ? $v : null;
    }

    public static function int_or_null( $v ) {
        if ( $v === null ) {
            return null;
        }
        $v = trim( (string) $v );
        if ( $v === '' ) {
            return null;
        }
        $v = str_replace( ',', '', $v );
        return is_numeric( $v ) ? (int) $v : null;
    }

    /** @return string 'instock' | 'outofstock' */
    public static function stock_status( $qty, $in_stock_flag ) {
        if ( $in_stock_flag !== null && $in_stock_flag !== '' ) {
            $v = strtolower( trim( (string) $in_stock_flag ) );
            if ( in_array( $v, [ 'y', 'yes', '1', 'true', 't' ], true ) ) {
                return 'instock';
            }
            if ( in_array( $v, [ 'n', 'no', '0', 'false', 'f' ], true ) ) {
                return 'outofstock';
            }
        }
        if ( $qty !== null ) {
            return $qty > 0 ? 'instock' : 'outofstock';
        }
        return 'instock';
    }

    /** Listing order bucket: 0 = in stock (shown first), 1 = everything else. */
    public static function stock_bucket( $stock_status ) {
        return $stock_status === 'instock' ? 0 : 1;
    }

    /**
     * Sort key for listings: the first 60 characters of the title. Listings order
     * by (stock bucket, title key, id); the key is a prefix of the title, so two
     * titles that share their first 60 characters tie and are then ordered by id.
     */
    public static function title_key( $title ) {
        $title = trim( (string) $title );
        return function_exists( 'mb_substr' ) ? mb_substr( $title, 0, 60 ) : substr( $title, 0, 60 );
    }

    /** Supplier CDN image URL as stored (trimmed, max 500 chars). */
    public static function image_url( $url ) {
        $url = trim( (string) $url );
        return strlen( $url ) > 500 ? '' : $url;
    }

    /** Base slug from the SKU; falls back to "part-<id>" when the SKU has no usable characters. */
    public static function base_slug( $sku, $id ) {
        $slug = function_exists( 'sanitize_title' ) ? sanitize_title( (string) $sku ) : strtolower( trim( preg_replace( '/[^A-Za-z0-9]+/', '-', (string) $sku ), '-' ) );
        $slug = substr( $slug, 0, 180 );
        return $slug !== '' ? $slug : 'part-' . (int) $id;
    }
}
