<?php
/**
 * @package MSCE
 */

namespace MSCE\Catalog;

use MSCE\Database\Schema;
use MSCE\Storefront\Cache;
use MSCE\Storefront\Db;
use MSCE\Storefront\ListingQuery;
use MSCE\Storefront\Urls;

defined( 'ABSPATH' ) || exit;

/**
 * Health checks, query plans, timings and sample URLs for the catalogue (read-only).
 *
 *   wp msce catalog verify [--explain]   integrity + (optionally) EXPLAIN of the hot queries
 *   wp msce catalog bench  [--runs=5]    timings of the hot queries on THIS database
 *   wp msce catalog urls   [--count=200] realistic URLs for the load test
 *
 * Nothing here writes to the database.
 */
final class Verify {

    const OK   = 'ok';
    const WARN = 'warn';
    const FAIL = 'fail';
    const INFO = 'info';

    /** @return array<int,array{status:string,label:string,detail:string}> */
    public static function run( $explain = false ) {
        global $wpdb;
        $parts = Schema::table_name( 'parts' );
        $prod  = Schema::table_name( 'cat_products' );
        $cats  = Schema::table_name( 'cat_categories' );
        $brand = Schema::table_name( 'cat_brands' );
        $link  = Schema::table_name( 'cat_product_category' );
        $out   = [];
        $add   = static function ( $status, $label, $detail = '' ) use ( &$out ) {
            $out[] = [ 'status' => $status, 'label' => $label, 'detail' => (string) $detail ];
        };

        // 1. build state
        $st = CatalogBuilder::state();
        if ( $st['status'] === 'completed' ) {
            $age = $st['finished_at'] !== '' ? max( 0, time() - (int) strtotime( $st['finished_at'] . ' UTC' ) ) : 0;
            $add( self::OK, 'Last build completed', $st['finished_at'] . ' UTC (' . self::human( $age ) . ' ago)' );
        } elseif ( $st['status'] === 'running' ) {
            $add( self::WARN, 'A build is running', (int) $st['processed'] . ' / ' . (int) $st['total'] . ' parts - lists are partial until it ends' );
        } elseif ( $st['status'] === 'failed' ) {
            $add( self::FAIL, 'The last build FAILED', (string) $st['error'] );
        } else {
            $add( self::WARN, 'The catalogue was never built', 'run: wp msce catalog build' );
        }

        // 2. parts vs catalogue
        $n_parts = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$parts} WHERE TRIM(`part`) <> ''" );
        $n_prod  = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$prod}" );
        if ( $n_prod === $n_parts ) {
            $add( self::OK, 'Every part is in the catalogue', number_format( $n_prod ) . ' products' );
        } else {
            $add( $st['status'] === 'running' ? self::WARN : self::FAIL, 'Catalogue and parts differ', 'parts with a number: ' . number_format( $n_parts ) . ', catalogue products: ' . number_format( $n_prod ) . ' (rebuild: wp msce catalog build)' );
        }

        // 3. orphans
        $o1 = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$link} l LEFT JOIN {$prod} p ON p.id = l.product_id WHERE p.id IS NULL" );
        $o2 = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$link} l LEFT JOIN {$cats} c ON c.id = l.category_id WHERE c.id IS NULL" );
        $add( ( $o1 + $o2 ) === 0 ? self::OK : self::FAIL, 'Category links point to existing products and categories', ( $o1 + $o2 ) === 0 ? 'no orphans' : $o1 . ' link(s) to a missing product, ' . $o2 . ' to a missing category' );

        // 4. stored counts
        $bad_c = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$cats} c WHERE c.product_count <> (SELECT COUNT(*) FROM {$link} m WHERE m.category_id = c.id)" );
        $bad_b = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$brand} b WHERE b.product_count <> (SELECT COUNT(*) FROM {$prod} p WHERE p.brand_id = b.id)" );
        $add( ( $bad_c + $bad_b ) === 0 ? self::OK : ( $st['status'] === 'running' ? self::WARN : self::FAIL ), 'Stored category / brand counts match the data', ( $bad_c + $bad_b ) === 0 ? 'exact' : $bad_c . ' category count(s) and ' . $bad_b . ' brand count(s) are wrong (recounted at the end of every build)' );
        $tot = get_option( CatalogBuilder::TOTALS_OPTION, [] );
        $stored = is_array( $tot ) && isset( $tot['products'] ) ? (int) $tot['products'] : -1;
        $add( $stored === $n_prod || $stored === -1 ? self::OK : self::WARN, 'Shop total matches', 'stored ' . $stored . ', actual ' . $n_prod );

        // 5. stale rows from an older build
        if ( (int) $st['build_id'] > 0 && $st['status'] === 'completed' ) {
            $stale = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$prod} WHERE build_id < %d", (int) $st['build_id'] ) );
            $add( $stale === 0 ? self::OK : self::WARN, 'No rows left from an older build', $stale === 0 ? 'clean' : $stale . ' row(s) were not touched by the last build (their part may be gone)' );
        }

        // 6. coverage
        $no_cat   = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$prod} WHERE category_id = 0" );
        $no_brand = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$prod} WHERE brand_id = 0" );
        $add( self::INFO, 'Products without a category / brand', number_format( $no_cat ) . ' / ' . number_format( $no_brand ) );

        // 7. serving + protection settings
        $set = CatalogBuilder::settings();
        $add( ! empty( $set['storefront_enabled'] ) ? self::OK : self::WARN, 'Storefront switch', ! empty( $set['storefront_enabled'] ) ? 'ON (shop served from the catalogue)' : 'OFF (WooCommerce serves the shop)' );
        $ext = function_exists( 'wp_using_ext_object_cache' ) && wp_using_ext_object_cache();
        $add( ( $ext && Cache::ttl() > 0 ) ? self::OK : self::INFO, 'Object cache', $ext ? ( Cache::ttl() > 0 ? 'persistent cache active, TTL ' . Cache::ttl() . ' s' : 'persistent cache active but the catalogue cache is OFF (TTL 0)' ) : 'no persistent object cache: catalogue reads are not cached' );
        $add( Db::timeout_ms() > 0 ? self::OK : self::INFO, 'Query time limit', Db::timeout_ms() > 0 ? Db::timeout_ms() . ' ms' : 'off' );
        $add( self::INFO, 'Cloudflare cache headers', ! empty( $set['edge_cache'] ) ? 'ON, ' . (int) $set['edge_ttl'] . ' s' . ( ! empty( $set['edge_cache_products'] ) ? ', product pages too' : '' ) : 'off' );

        // 8. rollback readiness: does WooCommerce still hold the old products?
        $legacy = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = '_msce_make'" );
        $add( self::INFO, 'Rollback readiness', $legacy > 0 ? number_format( $legacy ) . ' old mSupply products still exist in WooCommerce: switching the Storefront off brings the old shop back' : 'no old WooCommerce products: the Storefront switch can NOT bring the old shop back (restore a backup instead)' );

        if ( $explain ) {
            foreach ( self::explain() as $row ) {
                $out[] = $row;
            }
        }
        return $out;
    }

    // ---------------------------------------------------------------- explain

    /** Queries the hot pages run, with real ids from this database. @return array<string,string> name => SQL */
    public static function hot_queries() {
        global $wpdb;
        $prod  = Schema::table_name( 'cat_products' );
        $link  = Schema::table_name( 'cat_product_category' );
        $cats  = Schema::table_name( 'cat_categories' );
        $brand = Schema::table_name( 'cat_brands' );
        $cat   = (int) $wpdb->get_var( "SELECT id FROM {$cats} ORDER BY product_count DESC LIMIT 1" );
        $br    = (int) $wpdb->get_var( "SELECT id FROM {$brand} ORDER BY product_count DESC LIMIT 1" );
        $slug  = (string) $wpdb->get_var( "SELECT slug FROM {$prod} ORDER BY id DESC LIMIT 1" );
        $sku   = (string) $wpdb->get_var( "SELECT sku FROM {$prod} ORDER BY id DESC LIMIT 1" );
        $q     = [];
        $q['shop page 1 (default order)']   = "SELECT id FROM {$prod} ORDER BY stock_bucket ASC, title_key ASC, id ASC LIMIT 12 OFFSET 0";
        $q['shop page 200 (deep)']          = "SELECT id FROM {$prod} ORDER BY stock_bucket ASC, title_key ASC, id ASC LIMIT 12 OFFSET 2388";
        $q['shop price low-high']           = "SELECT id FROM {$prod} ORDER BY regular_price ASC, id ASC LIMIT 12 OFFSET 0";
        if ( $cat > 0 ) {
            $q['biggest category page 1']   = "SELECT product_id FROM {$link} WHERE category_id = {$cat} ORDER BY stock_bucket ASC, title_key ASC, product_id ASC LIMIT 12 OFFSET 0";
            $q['biggest category deep']     = "SELECT product_id FROM {$link} WHERE category_id = {$cat} ORDER BY stock_bucket ASC, title_key ASC, product_id ASC LIMIT 12 OFFSET 1200";
            $q['biggest category price']    = "SELECT product_id FROM {$link} WHERE category_id = {$cat} ORDER BY price ASC, product_id ASC LIMIT 12 OFFSET 0";
        }
        if ( $br > 0 ) {
            $q['biggest brand page 1']      = "SELECT id FROM {$prod} WHERE brand_id = {$br} ORDER BY stock_bucket ASC, title_key ASC, id ASC LIMIT 12 OFFSET 0";
        }
        if ( $slug !== '' ) {
            $q['product page by slug']      = "SELECT p.* FROM {$prod} p WHERE p.slug = " . $wpdb->prepare( '%s', $slug ) . ' LIMIT 1';
        }
        if ( $sku !== '' ) {
            $q['search: exact part number'] = "SELECT id FROM {$prod} WHERE sku = " . $wpdb->prepare( '%s', $sku ) . " AND status = 'publish' LIMIT 1";
            $q['search: word in title']     = "SELECT id FROM {$prod} WHERE status = 'publish' AND title LIKE '%pump%' ORDER BY id DESC LIMIT 50";
        }
        return $q;
    }

    /** @return array<int,array{status:string,label:string,detail:string}> */
    public static function explain() {
        global $wpdb;
        $out = [];
        foreach ( self::hot_queries() as $name => $sql ) {
            $rows = (array) $wpdb->get_results( 'EXPLAIN ' . $sql, ARRAY_A );
            if ( ! $rows ) {
                $out[] = [ 'status' => self::WARN, 'label' => 'EXPLAIN ' . $name, 'detail' => 'no plan returned: ' . $wpdb->last_error ];
                continue;
            }
            $verdict = self::judge_plan( $rows );
            $out[]   = [ 'status' => $verdict['status'], 'label' => 'EXPLAIN ' . $name, 'detail' => $verdict['detail'] ];
        }
        return $out;
    }

    /**
     * Judge EXPLAIN rows: a full table scan or a sort/temporary table means the query will not scale.
     * (A '%word%' title search is a scan by nature: reported, not failed.)
     *
     * @param array<int,array<string,mixed>> $rows
     * @return array{status:string,detail:string}
     */
    public static function judge_plan( array $rows ) {
        $notes  = [];
        $status = self::OK;
        foreach ( $rows as $r ) {
            $r     = array_change_key_case( $r, CASE_LOWER );
            $type  = strtolower( (string) ( $r['type'] ?? '' ) );
            $extra = (string) ( $r['extra'] ?? '' );
            $key   = (string) ( $r['key'] ?? '' );
            $est   = (int) ( $r['rows'] ?? 0 );
            $notes[] = 'type=' . ( $type !== '' ? $type : '?' ) . ' key=' . ( $key !== '' ? $key : 'none' ) . ' rows~' . number_format( $est );
            if ( $type === 'all' ) {
                $status = self::FAIL;
            }
            if ( preg_match( '/Using (filesort|temporary)/i', $extra ) && $status !== self::FAIL ) {
                $status = self::WARN;
                $notes[] = trim( $extra );
            }
        }
        return [ 'status' => $status, 'detail' => implode( '; ', $notes ) ];
    }

    // ------------------------------------------------------------------ bench

    /**
     * Time the hot queries.
     *
     * @return array<int,array{name:string,p50:float,p95:float,max:float,runs:int}> milliseconds
     */
    public static function bench( $runs = 5 ) {
        global $wpdb;
        $runs = max( 1, min( 50, (int) $runs ) );
        $out  = [];
        foreach ( self::hot_queries() as $name => $sql ) {
            $t = [];
            for ( $i = 0; $i < $runs; $i++ ) {
                $t0 = microtime( true );
                $wpdb->get_col( $sql );
                $t[] = ( microtime( true ) - $t0 ) * 1000;
            }
            sort( $t );
            $out[] = [
                'name' => $name,
                'p50'  => round( $t[ (int) floor( ( count( $t ) - 1 ) * 0.5 ) ], 2 ),
                'p95'  => round( $t[ (int) floor( ( count( $t ) - 1 ) * 0.95 ) ], 2 ),
                'max'  => round( end( $t ), 2 ),
                'runs' => $runs,
            ];
        }
        return $out;
    }

    // ------------------------------------------------------------------- urls

    /**
     * Realistic public URLs for the load test.
     *
     * @return string[]
     */
    public static function sample_urls( $count = 200 ) {
        global $wpdb;
        $count = max( 20, min( 5000, (int) $count ) );
        $prod  = Schema::table_name( 'cat_products' );
        $cats  = Schema::table_name( 'cat_categories' );
        $brand = Schema::table_name( 'cat_brands' );
        $urls  = [];

        foreach ( [ 1, 2, 3, 5, 10, 50, 100 ] as $p ) {
            $urls[] = Urls::paged( Urls::shop(), $p );
        }
        $urls[] = Urls::paged( Urls::shop(), 1, [ 'orderby' => 'price' ] );
        $urls[] = Urls::paged( Urls::shop(), 2, [ 'product_per_page' => 24 ] );

        foreach ( (array) $wpdb->get_results( "SELECT c.slug, p.slug AS parent_slug FROM {$cats} c LEFT JOIN {$cats} p ON p.id = c.parent_id WHERE c.product_count > 0 ORDER BY c.product_count DESC LIMIT 25", ARRAY_A ) as $c ) {
            $base   = Urls::category( $c['slug'], (string) ( $c['parent_slug'] ?? '' ) );
            $urls[] = $base;
            $urls[] = Urls::paged( $base, 2 );
            $urls[] = Urls::paged( $base, 7 );
        }
        foreach ( (array) $wpdb->get_col( "SELECT slug FROM {$brand} WHERE product_count > 0 ORDER BY product_count DESC LIMIT 15" ) as $b ) {
            $urls[] = Urls::brand( $b );
            $urls[] = Urls::paged( Urls::brand( $b ), 3 );
        }

        // Product pages: spread over the whole id range.
        $max = (int) $wpdb->get_var( "SELECT MAX(id) FROM {$prod}" );
        $want = max( 10, $count - count( $urls ) - 10 );
        $seen = [];
        for ( $i = 0; $i < $want && $max > 0; $i++ ) {
            $slug = (string) $wpdb->get_var( $wpdb->prepare( "SELECT slug FROM {$prod} WHERE id >= %d ORDER BY id ASC LIMIT 1", mt_rand( 1, $max ) ) );
            if ( $slug !== '' && ! isset( $seen[ $slug ] ) ) {
                $seen[ $slug ] = true;
                $urls[]        = Urls::product( $slug );
            }
        }
        // Searches (the Hub search route) with terms taken from real part numbers.
        foreach ( (array) $wpdb->get_col( "SELECT sku FROM {$prod} ORDER BY RAND() LIMIT 10" ) as $sku ) {
            $urls[] = home_url( '/?en_search_key=' . rawurlencode( (string) $sku ) );
        }
        foreach ( [ 'pump', 'door seal', 'motor', 'belt', 'whirlpool' ] as $w ) {
            $urls[] = home_url( '/?en_search_key=' . rawurlencode( $w ) );
        }
        return array_values( array_unique( $urls ) );
    }

    private static function human( $seconds ) {
        if ( $seconds < 3600 ) {
            return floor( $seconds / 60 ) . ' min';
        }
        if ( $seconds < 86400 ) {
            return round( $seconds / 3600, 1 ) . ' h';
        }
        return round( $seconds / 86400, 1 ) . ' days';
    }
}
