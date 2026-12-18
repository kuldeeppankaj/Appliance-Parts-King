<?php
/**
 * @package MSCE
 */

namespace MSCE\Storefront;

use MSCE\Inventory\InventoryCache;

defined( 'ABSPATH' ) || exit;

/**
 * Builds the display-ready view of one product page (/product/<slug>/).
 * The template only prints it; it never queries anything itself.
 */
final class ProductPage {

    /**
     * @param string        $slug
     * @param callable|null $inventory fn( string $sku, string $make ): ?array - live inventory row (default: InventoryCache)
     * @param int|null      $related_n number of related products (default: theme option, 6)
     * @return array<string,mixed>|null null = unknown product (404)
     */
    public static function build( $slug, $inventory = null, $related_n = null ) {
        $p = ProductData::by_slug( $slug );
        if ( ! $p ) {
            return null;
        }
        $id   = (int) $p['id'];
        $part = ProductData::part( $id );
        $cats = ProductData::categories( $id );

        $entry = null;
        try {
            if ( $inventory === null ) {
                $inventory = static function ( $sku, $make ) {
                    return class_exists( InventoryCache::class ) ? ( new InventoryCache() )->get_or_fetch( $sku, $make ) : null;
                };
            }
            $entry = call_user_func( $inventory, (string) $p['sku'], (string) $p['make'] );
        } catch ( \Throwable $e ) {
            $entry = null; // keep the stored stock value.
        }
        $entry = is_array( $entry ) ? $entry : null;

        $in_stock = $p['stock_status'] === 'instock';
        if ( $entry !== null && array_key_exists( 'total_warehouse_qty', $entry ) ) {
            $in_stock = ( (int) $entry['total_warehouse_qty'] > 0 ) && empty( $entry['is_discontinued'] );
        }

        $price = Pricing::display( $p['regular_price'] );
        $image = (string) $p['image_url'];
        if ( $image === '' && self::use_placeholder() && function_exists( 'wc_placeholder_img_src' ) ) {
            $image = (string) wc_placeholder_img_src( 'woocommerce_single' );
        }

        // Breadcrumbs: Home > Shop > (parent) > category > product
        $crumbs = [ [ self::t( 'Home' ), home_url( '/' ) ], [ self::t( 'Shop' ), Urls::shop() ] ];
        foreach ( $cats as $c ) {
            if ( $c['primary'] ) {
                if ( $c['parent_slug'] !== '' ) {
                    $crumbs[] = [ $c['parent_name'], Urls::category( $c['parent_slug'] ) ];
                }
                $crumbs[] = [ $c['name'], $c['url'] ];
                break;
            }
        }

        $long = trim( (string) ( $part['description'] ?? '' ) );
        $n    = $related_n !== null ? (int) $related_n : (int) ( function_exists( 'techone_get_option' ) ? techone_get_option( 'woo_related_perpage', 6 ) : 6 );

        return [
            'kind'        => 'product',
            'id'          => $id,
            'sku'         => (string) $p['sku'],
            'slug'        => (string) $p['slug'],
            'make'        => (string) $p['make'],
            'title'       => (string) $p['title'],
            'url'         => Urls::product( (string) $p['slug'] ),
            'image'       => $image,
            'price'       => $price,
            'price_html'  => $price === null ? '' : Pricing::html( $price ),
            'in_stock'    => $in_stock,
            'brand'       => ( $p['brand_name'] ?? '' ) !== '' ? [
                'name' => (string) $p['brand_name'],
                'url'  => Urls::brand( (string) $p['brand_slug'] ),
                'logo' => (string) ( $p['brand_logo'] ?? '' ),
            ] : null,
            'categories'  => $cats,
            'description' => $long !== '' ? $long : (string) $p['title'],
            'weight'      => self::positive( $entry['weight'] ?? null ),
            'dimensions'  => self::dimensions( $entry ),
            'entry'       => $entry,
            'breadcrumbs' => $crumbs,
            'related'     => Related::cards( $p, $n > 0 ? $n : 6 ),
            'product_row' => $p,
            // The cart slot: the cart module (Phase 5) fills it through do_action( 'msce_catalog_pdp_cart', $view ).
            'canonical'   => Urls::product( (string) $p['slug'] ),
        ];
    }

    /** "5" x 3" x 2"" from the cm values of the inventory row (same formatting the theme used). */
    public static function dimensions( $entry ) {
        if ( ! is_array( $entry ) ) {
            return '';
        }
        $l = (float) ( $entry['length'] ?? 0 );
        $w = (float) ( $entry['width'] ?? 0 );
        $h = (float) ( $entry['height'] ?? 0 );
        if ( ! $l && ! $w && ! $h ) {
            return '';
        }
        $in = static function ( $cm ) {
            return $cm ? round( $cm / 2.54 ) . '"' : '0"';
        };
        return sprintf( '%s x %s x %s', $in( $l ), $in( $w ), $in( $h ) );
    }

    private static function positive( $v ) {
        return ( $v !== null && (float) $v > 0 ) ? (float) $v : null;
    }

    private static function use_placeholder() {
        $g = get_option( 'msce_settings_general', [] );
        return ! is_array( $g ) || ! isset( $g['use_placeholder_for_products'] ) || ! empty( $g['use_placeholder_for_products'] );
    }

    private static function t( $s ) {
        return function_exists( '__' ) ? __( $s, 'woocommerce' ) : $s;
    }
}
