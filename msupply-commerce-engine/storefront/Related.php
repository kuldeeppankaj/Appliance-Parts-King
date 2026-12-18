<?php
/**
 * @package MSCE
 */

namespace MSCE\Storefront;

use MSCE\Database\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * Related products from the catalogue tables: first products of the same (primary)
 * category, then products of the same brand to fill up. In-stock first, then by title
 * (same order as the listings); the product itself is never included.
 */
final class Related {

    /**
     * @param array<string,mixed> $p catalogue product row (id, brand_id, category_id)
     * @return array<int,array<string,mixed>> display cards (see Page::card)
     */
    public static function cards( array $p, $limit = 6 ) {
        $ids = self::ids( $p, $limit );
        $cards = [];
        foreach ( ListingQuery::products( $ids ) as $row ) {
            $cards[] = Page::card( $row );
        }
        return $cards;
    }

    /** @return int[] */
    public static function ids( array $p, $limit = 6 ) {
        global $wpdb;
        $limit = max( 1, min( 24, (int) $limit ) );
        $self  = (int) $p['id'];
        $ids   = [];

        return Cache::remember( 'rel:' . $self . ':' . $limit, static function () use ( $p, $self, $limit ) {
            global $wpdb;
            $ids = [];
            if ( (int) $p['category_id'] > 0 ) {
                $ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare(
                    'SELECT product_id FROM ' . Schema::table_name( 'cat_product_category' )
                    . ' WHERE category_id = %d AND product_id <> %d ORDER BY stock_bucket ASC, title_key ASC, product_id ASC LIMIT %d',
                    (int) $p['category_id'], $self, $limit
                ) ) );
            }
            if ( count( $ids ) < $limit && (int) $p['brand_id'] > 0 ) {
                $exclude = implode( ',', array_merge( [ $self ], $ids ) );
                $more = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare(
                    'SELECT id FROM ' . Schema::table_name( 'cat_products' )
                    . " WHERE brand_id = %d AND id NOT IN ({$exclude}) ORDER BY stock_bucket ASC, title_key ASC, id ASC LIMIT %d",
                    (int) $p['brand_id'], $limit - count( $ids )
                ) ) );
                $ids = array_merge( $ids, $more );
            }
            return $ids;
        } );
    }
}
