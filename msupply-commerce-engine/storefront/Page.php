<?php
/**
 * @package MSCE
 */

namespace MSCE\Storefront;

use MSCE\Catalog\CatalogBuilder;

defined( 'ABSPATH' ) || exit;

/**
 * Builds the display-ready "view" array for a shop / category / brand page.
 * The template only prints it; it never queries anything itself.
 */
final class Page {

    /** Per-page choices offered on shop / category / brand pages. */
    const PER_PAGE_OPTIONS = [ 12, 18, 21, 24 ];

    /** Requested per-page value if it is one of the offered choices, else the default (12). */
    public static function resolve_per_page( $requested, $default = 12 ) {
        $r = (int) $requested;
        if ( in_array( $r, self::PER_PAGE_OPTIONS, true ) ) {
            return $r;
        }
        $d = (int) $default;
        return in_array( $d, self::PER_PAGE_OPTIONS, true ) ? $d : 12;
    }

    /**
     * @param string        $kind    'shop' | 'category' | 'brand'
     * @param string        $key     category path ("parent/child") or brand slug; ignored for the shop
     * @param callable|null $live    fn(array $cards): array - live stock refresh (default: LiveStock::apply)
     * @return array<string,mixed>|null null = unknown category/brand or a page past the last one (404)
     */
    public static function build( $kind, $key, $page, $orderby, $per_page, $live = null ) {
        $page     = max( 1, (int) $page );
        $per_page = ListingQuery::normalize_per_page( $per_page );
        $sort     = ListingQuery::normalize_sort( $orderby );

        $title       = '';
        $description = '';
        $logo        = '';
        $crumbs      = [ [ self::t( 'Home' ), home_url( '/' ) ] ];
        $children    = [];
        $key_id      = 0;

        if ( $kind === 'category' ) {
            $found = ListingQuery::find_category( $key );
            if ( ! $found ) {
                return null;
            }
            $row      = $found['row'];
            $parent   = $found['parent'];
            $key_id   = (int) $row['id'];
            $total    = (int) $row['product_count'];
            $title    = (string) $row['name'];
            $base_url = Urls::category( $row['slug'], $parent ? $parent['slug'] : '' );
            $crumbs[] = [ self::t( 'Shop' ), Urls::shop() ];
            if ( $parent ) {
                $crumbs[] = [ (string) $parent['name'], Urls::category( $parent['slug'] ) ];
            }
            foreach ( ListingQuery::children( $key_id ) as $c ) {
                $children[] = [
                    'name'  => (string) $c['name'],
                    'url'   => Urls::category( $c['slug'], $row['slug'] ),
                    'count' => (int) $c['product_count'],
                ];
            }
        } elseif ( $kind === 'brand' ) {
            $row = ListingQuery::find_brand( $key );
            if ( ! $row ) {
                return null;
            }
            $key_id   = (int) $row['id'];
            $total    = (int) $row['product_count'];
            $title    = (string) $row['name'];
            $logo     = (string) $row['logo_url'];
            $base_url = Urls::brand( $row['slug'] );
            $crumbs[] = [ self::t( 'Shop' ), Urls::shop() ];
        } else {
            $kind     = 'shop';
            $total    = ListingQuery::shop_total();
            $title    = function_exists( 'wc_get_page_id' ) && function_exists( 'get_the_title' ) && wc_get_page_id( 'shop' ) > 0
                ? (string) get_the_title( wc_get_page_id( 'shop' ) ) : self::t( 'Shop' );
            $base_url = Urls::shop();
        }

        $pages = max( 1, (int) ceil( $total / $per_page ) );
        if ( $page > $pages ) {
            return null;
        }

        $ids   = ListingQuery::ids( $kind, $key_id, $sort, $per_page, $page );
        $cards = [];
        foreach ( ListingQuery::products( $ids ) as $p ) {
            $cards[] = self::card( $p );
        }
        if ( $live === null ) {
            $live = [ LiveStock::class, 'apply' ];
        }
        if ( $cards && is_callable( $live ) ) {
            $cards = (array) call_user_func( $live, $cards );
        }

        $first = $total > 0 ? ( $page - 1 ) * $per_page + 1 : 0;
        $last  = min( $total, $page * $per_page );

        return [
            'kind'         => $kind,
            'title'        => $title,
            'description'  => $description,
            'logo'         => $logo,
            'breadcrumbs'  => $crumbs,
            'subcategories' => $children,
            'cards'        => $cards,
            'total'        => $total,
            'first'        => $first,
            'last'         => $last,
            'page'         => $page,
            'pages'        => $pages,
            'per_page'     => $per_page,
            'per_page_options' => self::PER_PAGE_OPTIONS,
            'orderby'      => $sort,
            'sort_options' => [
                ListingQuery::SORT_DEFAULT    => self::t( 'Default Sorting' ),
                ListingQuery::SORT_PRICE_ASC  => self::t( 'Sort By Price: Low To High' ),
                ListingQuery::SORT_PRICE_DESC => self::t( 'Sort By Price: High To Low' ),
            ],
            'base_url'     => $base_url,
        ];
    }

    /**
     * Page links in WordPress / WooCommerce style: first and last pages, the pages around the
     * current one, and "..." for the gaps (same rule as paginate_links with end_size / mid_size).
     *
     * @return array<int,array{type:string,n:int}> type = page | current | dots
     */
    public static function pagination_items( $current, $total, $end_size = 2, $mid_size = 2 ) {
        $current = max( 1, (int) $current );
        $total   = max(1, (int) $total );
        $items   = [];
        $dots    = false;
        for ( $n = 1; $n <= $total; $n++ ) {
            if ( $n === $current ) {
                $items[] = [ 'type' => 'current', 'n' => $n ];
                $dots    = true;
            } elseif ( $n <= $end_size || ( $n >= $current - $mid_size && $n <= $current + $mid_size ) || $n > $total - $end_size ) {
                $items[] = [ 'type' => 'page', 'n' => $n ];
                $dots    = true;
            } elseif ( $dots ) {
                $items[] = [ 'type' => 'dots', 'n' => 0 ];
                $dots    = false;
            }
        }
        return $items;
    }

    /** One product card. */
    public static function card( array $p ) {
        $image = (string) $p['image_url'];
        if ( $image === '' && self::use_placeholder() && function_exists( 'wc_placeholder_img_src' ) ) {
            $image = (string) wc_placeholder_img_src( 'woocommerce_thumbnail' );
        }
        $price = Pricing::display( $p['regular_price'] );
        return [
            'id'         => (int) $p['id'],
            'sku'        => (string) $p['sku'],
            'make'       => (string) $p['make'],
            'title'      => (string) $p['title'],
            'url'        => Urls::product( (string) $p['slug'] ),
            'image'      => $image,
            'brand'      => (string) ( $p['brand_name'] ?? '' ),
            'price'      => $price,
            'price_html' => $price === null ? '' : Pricing::html( $price ),
            'in_stock'   => $p['stock_status'] === 'instock',
        ];
    }

    /** "Showing 1-12 of 615134 results" in WooCommerce's wording. */
    public static function result_count( array $v ) {
        if ( $v['total'] <= 0 ) {
            return '';
        }
        if ( $v['total'] === 1 ) {
            return self::t( 'Showing the single result' );
        }
        if ( $v['total'] <= $v['per_page'] || $v['pages'] === 1 ) {
            return sprintf( self::t( 'Showing all %d results' ), $v['total'] );
        }
        return sprintf( self::t( 'Showing %1$d&ndash;%2$d of %3$d results' ), $v['first'], $v['last'], $v['total'] );
    }

    private static function use_placeholder() {
        $g = get_option( 'msce_settings_general', [] );
        return ! is_array( $g ) || ! isset( $g['use_placeholder_for_products'] ) || ! empty( $g['use_placeholder_for_products'] );
    }

    private static function t( $s ) {
        return function_exists( '__' ) ? __( $s, 'woocommerce' ) : $s;
    }
}
