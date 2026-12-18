<?php
/**
 * @package MSCE
 */

namespace MSCE\Storefront;

use MSCE\Catalog\CatalogBuilder;

defined( 'ABSPATH' ) || exit;

/**
 * URL helpers for the catalogue storefront. Bases come from WooCommerce's
 * permalink settings (so category and product URLs stay exactly as they were);
 * the brand base is a Catalogue setting (default "brand").
 */
final class Urls {

    public static function category_base() {
        $base = '';
        if ( function_exists( 'wc_get_permalink_structure' ) ) {
            $p    = (array) wc_get_permalink_structure();
            $base = (string) ( $p['category_base'] ?? '' );
        }
        $base = trim( $base, '/' );
        return $base !== '' ? $base : 'product-category';
    }

    public static function product_base() {
        $base = '';
        if ( function_exists( 'wc_get_permalink_structure' ) ) {
            $p    = (array) wc_get_permalink_structure();
            $base = (string) ( $p['product_base'] ?? '' );
        }
        $base = trim( $base, '/' );
        return ( $base === '' || strpos( $base, '%' ) !== false ) ? 'product' : $base;
    }

    public static function brand_base() {
        $s    = CatalogBuilder::settings();
        $base = trim( (string) ( $s['brand_base'] ?? 'brand' ), '/' );
        $base = function_exists( 'sanitize_title' ) ? sanitize_title( $base ) : strtolower( $base );
        return $base !== '' ? $base : 'brand';
    }

    private static function home( $path ) {
        return home_url( '/' . trim( $path, '/' ) . '/' );
    }

    public static function shop() {
        if ( function_exists( 'wc_get_page_permalink' ) ) {
            $u = wc_get_page_permalink( 'shop' );
            if ( is_string( $u ) && $u !== '' ) {
                return $u;
            }
        }
        return self::home( 'shop' );
    }

    /** "parent-slug/child-slug" for a child category, "slug" for a top-level one. */
    public static function category( $slug, $parent_slug = '' ) {
        $path = $parent_slug !== '' ? $parent_slug . '/' . $slug : $slug;
        return self::home( self::category_base() . '/' . $path );
    }

    public static function brand( $slug ) {
        return self::home( self::brand_base() . '/' . $slug );
    }

    public static function product( $slug ) {
        return self::home( self::product_base() . '/' . $slug );
    }

    /** Add /page/N/ (N > 1) to a listing URL and keep the given query args. */
    public static function paged( $url, $page, array $args = [] ) {
        $url = trailingslashit( preg_replace( '#/page/\d+/?$#', '/', $url ) );
        if ( (int) $page > 1 ) {
            $url .= 'page/' . (int) $page . '/';
        }
        return $args ? add_query_arg( $args, $url ) : $url;
    }
}
