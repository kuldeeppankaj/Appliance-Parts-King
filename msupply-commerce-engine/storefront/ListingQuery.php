<?php
/**
 * @package MSCE
 */

namespace MSCE\Storefront;

use MSCE\Catalog\CatalogBuilder;
use MSCE\Database\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * Reads one page of a listing (shop, category, brand) from the catalogue tables.
 *
 * Every query is a single index range scan on a pre-sorted index and returns ONLY the
 * ids of the requested page (LIMIT / OFFSET); the 12 rows are then loaded by id.
 * Totals come from stored counts, never from COUNT(*) over the listing.
 *
 *   default order : stock bucket (in stock first), title key, id      (same order the WooCommerce shop had)
 *   price orders  : regular price, id
 */
final class ListingQuery {

    const SORT_DEFAULT    = 'menu_order';
    const SORT_PRICE_ASC  = 'price';
    const SORT_PRICE_DESC = 'price-desc';
    const MAX_PER_PAGE    = 96;

    public static function normalize_sort( $sort ) {
        $sort = is_string( $sort ) ? strtolower( trim( $sort ) ) : '';
        return in_array( $sort, [ self::SORT_PRICE_ASC, self::SORT_PRICE_DESC ], true ) ? $sort : self::SORT_DEFAULT;
    }

    public static function normalize_per_page( $per ) {
        $per = (int) $per;
        if ( $per < 1 ) {
            $per = self::MAX_PER_PAGE; // "show all" is capped, never unbounded.
        }
        return min( $per, self::MAX_PER_PAGE );
    }

    // ----------------------------------------------------------------- lookups

    /** @return array{row:array,parent:?array}|null */
    public static function find_category( $path ) {
        return Cache::remember( 'fcat:' . (string) $path, static function () use ( $path ) {
            return self::find_category_uncached( $path );
        } );
    }

    private static function find_category_uncached( $path ) {
        global $wpdb;
        $segments = array_values( array_filter( explode( '/', trim( (string) $path, '/' ) ), 'strlen' ) );
        if ( ! $segments || count( $segments ) > 2 ) {
            return null;
        }
        $table = Schema::table_name( 'cat_categories' );
        $row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE slug = %s", end( $segments ) ), ARRAY_A );
        if ( ! $row ) {
            return null;
        }
        $parent = null;
        if ( (int) $row['parent_id'] > 0 ) {
            $parent = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", (int) $row['parent_id'] ), ARRAY_A );
        }
        if ( count( $segments ) === 2 && ( ! $parent || strcasecmp( $parent['slug'], $segments[0] ) !== 0 ) ) {
            return null;
        }
        return [ 'row' => $row, 'parent' => $parent ?: null ];
    }

    /** @return array|null */
    public static function find_brand( $slug ) {
        return Cache::remember( 'fbrand:' . (string) $slug, static function () use ( $slug ) {
            return self::find_brand_uncached( $slug );
        } );
    }

    private static function find_brand_uncached( $slug ) {
        global $wpdb;
        $row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Schema::table_name( 'cat_brands' ) . ' WHERE slug = %s', (string) $slug ), ARRAY_A );
        return $row ?: null;
    }

    /** Sub-categories that have products. @return array<int,array> */
    public static function children( $category_id ) {
        return Cache::remember( 'kids:' . (int) $category_id, static function () use ( $category_id ) {
            return self::children_uncached( $category_id );
        } );
    }

    private static function children_uncached( $category_id ) {
        global $wpdb;
        $table = Schema::table_name( 'cat_categories' );
        return (array) $wpdb->get_results( $wpdb->prepare(
            "SELECT id, slug, name, product_count FROM {$table} WHERE parent_id = %d AND product_count > 0 ORDER BY name ASC",
            (int) $category_id
        ), ARRAY_A );
    }

    public static function shop_total() {
        global $wpdb;
        $t = get_option( CatalogBuilder::TOTALS_OPTION, [] );
        // A stored 0 is never trusted (it can be left over from a build that ran before any
        // part existed); an empty table makes the COUNT below instant.
        if ( is_array( $t ) && ! empty( $t['products'] ) ) {
            return (int) $t['products'];
        }
        return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Schema::table_name( 'cat_products' ) );
    }

    // ------------------------------------------------------------------- pages

    /**
     * Ids of one page, in listing order.
     *
     * @param string $kind 'shop' | 'category' | 'brand'
     * @param int    $key  category id / brand id (ignored for the shop)
     * @return int[]
     */
    public static function ids( $kind, $key, $sort, $per_page, $page ) {
        global $wpdb;
        $per    = self::normalize_per_page( $per_page );
        $offset = max( 0, ( max( 1, (int) $page ) - 1 ) * $per );
        $sort   = self::normalize_sort( $sort );
        $key    = (int) $key;
        $prod   = Schema::table_name( 'cat_products' );
        $link   = Schema::table_name( 'cat_product_category' );

        if ( $kind === 'category' ) {
            $order = $sort === self::SORT_PRICE_ASC ? 'price ASC, product_id ASC'
                : ( $sort === self::SORT_PRICE_DESC ? 'price DESC, product_id DESC' : 'stock_bucket ASC, title_key ASC, product_id ASC' );
            $sql = $wpdb->prepare( "SELECT product_id FROM {$link} WHERE category_id = %d ORDER BY {$order} LIMIT %d OFFSET %d", $key, $per, $offset );
        } elseif ( $kind === 'brand' ) {
            $order = $sort === self::SORT_PRICE_ASC ? 'regular_price ASC, id ASC'
                : ( $sort === self::SORT_PRICE_DESC ? 'regular_price DESC, id DESC' : 'stock_bucket ASC, title_key ASC, id ASC' );
            $sql = $wpdb->prepare( "SELECT id FROM {$prod} WHERE brand_id = %d ORDER BY {$order} LIMIT %d OFFSET %d", $key, $per, $offset );
        } else {
            $order = $sort === self::SORT_PRICE_ASC ? 'regular_price ASC, id ASC'
                : ( $sort === self::SORT_PRICE_DESC ? 'regular_price DESC, id DESC' : 'stock_bucket ASC, title_key ASC, id ASC' );
            $sql = $wpdb->prepare( "SELECT id FROM {$prod} ORDER BY {$order} LIMIT %d OFFSET %d", $per, $offset );
        }
        // Cached per catalogue generation (a rebuild replaces every list at once); a timed-out query is neither cached nor trusted.
        return Cache::remember( 'ids:' . $kind . ':' . $key . ':' . $sort . ':' . $per . ':' . (int) $page, static function () use ( $sql ) {
            return array_map( 'intval', Db::col( $sql ) );
        } );
    }

    /**
     * Load the products of a page by id, in the same order as $ids.
     *
     * @param int[] $ids
     * @return array<int,array<string,mixed>> rows, each with the brand name/slug added
     */
    public static function products( array $ids ) {
        global $wpdb;
        if ( ! $ids ) {
            return [];
        }
        $ids  = array_values( array_unique( array_map( 'intval', $ids ) ) );
        $in   = implode( ',', $ids );
        $prod = Schema::table_name( 'cat_products' );
        $by   = [];
        foreach ( (array) $wpdb->get_results(
            "SELECT id, sku, slug, title, make, brand_id, regular_price, onhand, stock_status, image_url FROM {$prod} WHERE id IN ({$in})",
            ARRAY_A
        ) as $r ) {
            $by[ (int) $r['id'] ] = $r;
        }
        $brand_ids = array_values( array_unique( array_filter( array_map( static function ( $r ) { return (int) $r['brand_id']; }, $by ) ) ) );
        $brands    = [];
        if ( $brand_ids ) {
            foreach ( (array) $wpdb->get_results(
                'SELECT id, slug, name FROM ' . Schema::table_name( 'cat_brands' ) . ' WHERE id IN (' . implode( ',', $brand_ids ) . ')',
                ARRAY_A
            ) as $b ) {
                $brands[ (int) $b['id'] ] = $b;
            }
        }
        $out = [];
        foreach ( $ids as $id ) {
            if ( ! isset( $by[ $id ] ) ) {
                continue;
            }
            $r               = $by[ $id ];
            $r['brand_name'] = $brands[ (int) $r['brand_id'] ]['name'] ?? '';
            $r['brand_slug'] = $brands[ (int) $r['brand_id'] ]['slug'] ?? '';
            $out[]           = $r;
        }
        return $out;
    }
}
