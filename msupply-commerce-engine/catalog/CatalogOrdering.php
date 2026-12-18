<?php
/**
 * Shop / category / search listing order: IN-STOCK products first.
 *
 * WooCommerce has no built-in "in-stock first" catalog order. We add it two ways:
 *
 *   1. SQL sort — a `posts_clauses` filter LEFT JOINs the `_stock_status` postmeta
 *      and prepends `stock_status ASC` to the ORDER BY. 'instock' sorts before
 *      'outofstock' alphabetically, so in-stock rows come first; the store's
 *      existing order is kept as the secondary sort. Applied ONLY to the main
 *      shop/category/search product query and ONLY when the shopper hasn't chosen
 *      an explicit sort (Default ordering).
 *
 *   2. Live refresh of the VISIBLE page — right before the loop renders, refresh
 *      the current page's products from the mSupply bulk stock API and re-sort
 *      them in place, so the handful of products actually on screen reflect live
 *      stock (the SQL sort uses the cached postmeta value, which is good enough
 *      for the whole 601k catalog but can lag for the few on screen).
 *
 * @package MSCE
 */

namespace MSCE\Catalog;

use MSCE\Inventory\InventoryApi;
use MSCE\Inventory\InventoryCache;

defined( 'ABSPATH' ) || exit;

final class CatalogOrdering {

    /** Max products we live-refresh per page (guard against huge per_page). */
    const MAX_LIVE_REFRESH = 48;

    public function register() {
        // SQL: in-stock first on the main catalog query (default ordering only).
        add_filter( 'posts_clauses', array( $this, 'stock_first_clauses' ), 20, 2 );

        // Live refresh the visible page's stock just before the loop renders.
        add_action( 'woocommerce_before_shop_loop', array( $this, 'refresh_visible_page' ), 5 );
    }

    /**
     * Should we apply the in-stock-first order to this query?
     * Only the main front-end product listing (shop / product category / product
     * tag / WC search), and only when no explicit orderby was chosen by the user.
     */
    private function applies( \WP_Query $q ) {
        if ( is_admin() || ! $q->is_main_query() ) {
            return false;
        }
        $is_listing = ( function_exists( 'is_shop' ) && is_shop() )
            || ( function_exists( 'is_product_taxonomy' ) && is_product_taxonomy() )
            || ( $q->is_search() && 'product' === $q->get( 'post_type' ) );
        if ( ! $is_listing ) {
            return false;
        }
        // Respect an explicit user sort (?orderby=price, popularity, etc.). WC sets
        // 'orderby' on the query from the dropdown; 'menu_order'/'' = Default.
        $orderby = $q->get( 'orderby' );
        $default = ( '' === $orderby || 'menu_order' === $orderby || 'menu_order title' === $orderby );
        return $default;
    }

    /**
     * Prepend an in-stock-first ordering to the catalog query.
     *
     * @param array<string,string> $clauses
     * @param \WP_Query             $q
     * @return array<string,string>
     */
    public function stock_first_clauses( $clauses, $q ) {
        if ( ! $q instanceof \WP_Query || ! $this->applies( $q ) ) {
            return $clauses;
        }
        global $wpdb;

        // LEFT JOIN the stock-status meta (LEFT so products without the meta still
        // appear — they sort last as NULL).
        $clauses['join'] .= " LEFT JOIN {$wpdb->postmeta} msce_ss ON ( {$wpdb->posts}.ID = msce_ss.post_id AND msce_ss.meta_key = '_stock_status' ) ";

        // 'instock' < 'outofstock' ascending → in-stock first; NULLs (no meta) last.
        $stock_order = " CASE WHEN msce_ss.meta_value = 'instock' THEN 0 ELSE 1 END ASC ";

        $clauses['orderby'] = trim( $stock_order . ( ! empty( $clauses['orderby'] ) ? ', ' . $clauses['orderby'] : '' ), ', ' );

        // The JOIN can multiply rows if a product had duplicate meta; keep distinct.
        if ( false === strpos( (string) $clauses['groupby'], "{$wpdb->posts}.ID" ) ) {
            $clauses['groupby'] = "{$wpdb->posts}.ID";
        }

        return $clauses;
    }

    /**
     * Live-refresh the CURRENT PAGE's products from the mSupply bulk stock API,
     * then reorder the loop so freshly in-stock items lead. Only the products on
     * this page (capped) are touched — never the whole catalog.
     */
    public function refresh_visible_page() {
        if ( is_admin() ) {
            return;
        }
        // Optional (OFF by default): don't call the supplier API while rendering a
        // listing. The SQL sort above already orders by the stored _stock_status,
        // and PDP / cart / checkout stay live. Enable with
        // define( 'APK_PERF_SHOP_NO_LIVE', true ); in wp-config.php.
        if ( defined( 'APK_PERF_SHOP_NO_LIVE' ) && APK_PERF_SHOP_NO_LIVE ) {
            return;
        }
        global $wp_query;
        if ( ! $wp_query instanceof \WP_Query || empty( $wp_query->posts ) ) {
            return;
        }
        if ( ! class_exists( InventoryApi::class ) ) {
            return;
        }

        // Collect this page's product SKUs (+ make) for a single bulk lookup.
        $posts   = $wp_query->posts;
        $lookups = array();   // index => [sku, make]
        $count   = 0;
        foreach ( $posts as $i => $post ) {
            if ( $count >= self::MAX_LIVE_REFRESH ) {
                break;
            }
            $pid = is_object( $post ) ? (int) $post->ID : (int) $post;
            $sku = (string) get_post_meta( $pid, '_sku', true );
            if ( '' === $sku ) {
                continue;
            }
            $lookups[ $i ] = array( 'pid' => $pid, 'sku' => $sku, 'make' => $this->resolve_make( $pid ) );
            $count++;
        }
        if ( empty( $lookups ) ) {
            return;
        }

        // Refresh each via the inventory cache (which hits the API on miss and
        // writes fresh _stock/_stock_status). Bounded to this page only.
        $cache = class_exists( InventoryCache::class ) ? new InventoryCache() : null;
        if ( null === $cache ) {
            return;
        }
        foreach ( $lookups as $lk ) {
            try {
                $cache->get_or_fetch( $lk['sku'], $lk['make'], false );
            } catch ( \Throwable $e ) {
                // Ignore — keep the cached/DB value for this product.
            }
        }

        // (helper defined below.)

        // Re-sort the current page's posts: in-stock (fresh _stock_status) first,
        // preserving the existing relative order within each group.
        $in  = array();
        $out = array();
        foreach ( $posts as $post ) {
            $pid    = is_object( $post ) ? (int) $post->ID : (int) $post;
            $status = get_post_meta( $pid, '_stock_status', true );
            if ( 'outofstock' === $status ) {
                $out[] = $post;
            } else {
                $in[] = $post;
            }
        }
        $wp_query->posts = array_merge( $in, $out );
    }

    /** Supplier brand code for a product (mirrors ProductPageDisplay::resolve_make). */
    private function resolve_make( $product_id ) {
        $make = get_post_meta( $product_id, '_msce_make', true );
        if ( is_string( $make ) && '' !== $make ) {
            return $make;
        }
        if ( function_exists( 'taxonomy_exists' ) && taxonomy_exists( 'product_brand' ) ) {
            $terms = get_the_terms( $product_id, 'product_brand' );
            if ( is_array( $terms ) && ! empty( $terms ) ) {
                return (string) $terms[0]->name;
            }
        }
        return '';
    }
}
