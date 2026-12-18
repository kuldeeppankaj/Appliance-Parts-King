<?php
/**
 * @package MSCE
 */

namespace MSCE\Storefront;

use MSCE\Database\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * mSupply part search over the catalogue tables (replaces the WooCommerce product lookups).
 *
 * Same four lookups, same order and same "union, first seen wins" rule the Hub used:
 *   1. keyword: every word of the term appears in the title (newest id first)
 *   2. exact part number
 *   3. partial part number
 *   4. brand: supplier make code or brand name contains the term
 * Matching is a case-insensitive substring match, as before.
 */
final class CatalogSearch {

    /**
     * Matching rows in lookup order, at most $limit.
     *
     * @return array<int,array<string,mixed>> id, sku, slug, title, make, brand_name, regular_price, onhand, image_url, alternate_part
     */
    public static function search( $term, $limit = 50 ) {
        $ids = self::ids( $term, $limit );
        if ( ! $ids ) {
            return [];
        }
        return self::rows( $ids );
    }

    /** @return int[] ids in lookup order (de-duplicated, at most $limit) */
    public static function ids( $term, $limit = 50 ) {
        $norm = function_exists( 'mb_strtolower' ) ? mb_strtolower( trim( (string) $term ) ) : strtolower( trim( (string) $term ) );
        if ( $norm === '' ) {
            return [];
        }
        return Cache::remember( 's:' . md5( $norm ) . ':' . (int) $limit, static function () use ( $term, $limit ) {
            return self::ids_uncached( $term, $limit );
        } );
    }

    private static function ids_uncached( $term, $limit = 50 ) {
        global $wpdb;
        $term  = trim( (string) $term );
        $limit = max( 1, min( 200, (int) $limit ) );
        if ( $term === '' ) {
            return [];
        }
        $p     = Schema::table_name( 'cat_products' );
        $b     = Schema::table_name( 'cat_brands' );
        $found = [];
        $add   = static function ( array $ids ) use ( &$found, $limit ) {
            foreach ( $ids as $id ) {
                $id = (int) $id;
                if ( ! isset( $found[ $id ] ) && count( $found ) < $limit ) {
                    $found[ $id ] = true;
                }
            }
        };

        // 1. keyword: all words in the title.
        $words = array_values( array_filter( preg_split( '/\s+/u', $term ) ?: [], 'strlen' ) );
        if ( $words ) {
            $where = [];
            $args  = [];
            foreach ( array_slice( $words, 0, 8 ) as $w ) {
                $where[] = 'title LIKE %s';
                $args[]  = '%' . $wpdb->esc_like( $w ) . '%';
            }
            $args[] = $limit;
            $add( (array) Db::col( $wpdb->prepare( "SELECT id FROM {$p} WHERE status = 'publish' AND " . implode( ' AND ', $where ) . ' ORDER BY id DESC LIMIT %d', $args ) ) );
        }

        // 2. exact part number.
        $add( (array) Db::col( $wpdb->prepare( "SELECT id FROM {$p} WHERE sku = %s AND status = 'publish' LIMIT 1", $term ) ) );

        // 3. partial part number.
        $like = '%' . $wpdb->esc_like( $term ) . '%';
        $add( (array) Db::col( $wpdb->prepare( "SELECT id FROM {$p} WHERE sku LIKE %s AND status = 'publish' LIMIT %d", $like, $limit ) ) );

        // 4. brand: supplier make code, then brand name (up to 20 brands).
        $add( (array) Db::col( $wpdb->prepare( "SELECT id FROM {$p} WHERE make LIKE %s AND status = 'publish' LIMIT %d", $like, $limit ) ) );
        $brand_ids = array_map( 'intval', (array) Db::col( $wpdb->prepare( "SELECT id FROM {$b} WHERE name LIKE %s LIMIT 20", $like ) ) );
        if ( $brand_ids ) {
            $add( (array) Db::col( $wpdb->prepare( "SELECT id FROM {$p} WHERE brand_id IN (" . implode( ',', $brand_ids ) . ") AND status = 'publish' ORDER BY id DESC LIMIT %d", $limit ) ) );
        }

        return array_keys( $found );
    }

    /**
     * Rows for the given ids, in the same order.
     *
     * @param int[] $ids
     * @return array<int,array<string,mixed>>
     */
    public static function rows( array $ids ) {
        global $wpdb;
        $ids = array_values( array_unique( array_map( 'intval', $ids ) ) );
        if ( ! $ids ) {
            return [];
        }
        $in = implode( ',', $ids );
        $by = [];
        foreach ( (array) $wpdb->get_results(
            'SELECT p.id, p.sku, p.slug, p.title, p.make, p.regular_price, p.onhand, p.stock_status, p.image_url, b.name AS brand_name FROM '
            . Schema::table_name( 'cat_products' ) . ' p LEFT JOIN ' . Schema::table_name( 'cat_brands' ) . " b ON b.id = p.brand_id WHERE p.id IN ({$in})",
            ARRAY_A
        ) as $r ) {
            $by[ (int) $r['id'] ] = $r;
        }
        foreach ( (array) $wpdb->get_results( 'SELECT id, alternate_part FROM ' . Schema::table_name( 'parts' ) . " WHERE id IN ({$in})", ARRAY_A ) as $a ) {
            if ( isset( $by[ (int) $a['id'] ] ) ) {
                $by[ (int) $a['id'] ]['alternate_part'] = (string) ( $a['alternate_part'] ?? '' );
            }
        }
        $out = [];
        foreach ( $ids as $id ) {
            if ( isset( $by[ $id ] ) ) {
                $by[ $id ] += [ 'alternate_part' => '' ];
                $out[]      = $by[ $id ];
            }
        }
        return $out;
    }
}
