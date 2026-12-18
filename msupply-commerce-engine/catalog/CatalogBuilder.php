<?php
/**
 * @package MSCE
 */

namespace MSCE\Catalog;

use MSCE\Brands\BrandAliasManager;
use MSCE\Categories\CategoryClassifier;
use MSCE\Categories\CategorySync;
use MSCE\Database\Schema;
use MSCE\Helpers\Helper;
use MSCE\Helpers\Lock;
use MSCE\Imports\Processors\PartsProcessor;
use MSCE\Queues\Queue;

defined( 'ABSPATH' ) || exit;

/**
 * Builds the catalogue read tables (cat_products, cat_categories, cat_brands,
 * cat_product_category) from msce_parts.
 *
 * Read-only on msce_parts, never touches WooCommerce. Resumable and idempotent:
 * a run walks msce_parts by id in batches, upserts each part, and at the end
 * removes catalogue rows whose part no longer exists and recounts categories and
 * brands. Existing slugs are kept, so URLs never change between runs.
 *
 * State lives in the option `msce_catalog_build`; work is spread over queue ticks
 * (admin / CLI) so no single request has to build 7 lakh rows.
 */
final class CatalogBuilder {

    const STATE_OPTION    = 'msce_catalog_build';
    const SETTINGS_OPTION = 'msce_settings_catalog';
    const TOTALS_OPTION   = 'msce_catalog_totals';
    const TASK            = 'catalog.build_tick';
    const STALE_AFTER     = 900; // seconds without progress before a "running" run may be restarted.
    const WRITE_CHUNK     = 500;

    /** @var CategoryResolver|null */
    private static $cats = null;

    /** @var BrandResolver|null */
    private static $brands = null;

    // ---------------------------------------------------------------- settings

    public static function defaults() {
        return [
            'auto_build'         => 1,
            'batch_size'         => 2000,
            // Serve shop / category / brand pages from the catalogue tables (default OFF).
            'storefront_enabled' => 0,
            'brand_base'         => 'brand',
            // Hardening (Phase 7).
            'cache_ttl'           => 600,   // seconds catalogue reads stay in the object cache (0 = off, max 3600)
            'query_timeout_ms'    => 5000,  // stop a catalogue query after this long (0 = off; MySQL 5.7.8+)
            'edge_cache'          => 0,     // send Cache-Control for Cloudflare on anonymous listing pages
            'edge_ttl'            => 900,   // seconds Cloudflare may keep them
            'edge_cache_products' => 0,     // also product pages (they carry a nonce and live stock - leave off)
        ];
    }

    public static function settings() {
        return wp_parse_args( get_option( self::SETTINGS_OPTION, [] ), self::defaults() );
    }

    public static function batch_size() {
        $s = self::settings();
        return max( 200, min( 10000, (int) $s['batch_size'] ) );
    }

    public static function auto_build_enabled() {
        $s = self::settings();
        return ! empty( $s['auto_build'] );
    }

    // ------------------------------------------------------------------- state

    public static function state() {
        $s = get_option( self::STATE_OPTION, [] );
        return wp_parse_args( is_array( $s ) ? $s : [], [
            'status'      => 'idle', // idle | running | completed | failed
            'build_id'    => 0,      // increases by 1 per run; rows from older runs are stale.
            'cursor'      => 0,
            'run_started' => '',
            'total'       => 0,
            'processed'   => 0,
            'products'    => 0,
            'source'      => '',
            'started_at'  => '',
            'finished_at' => '',
            'updated_ts'  => 0,
            'error'       => '',
        ] );
    }

    private static function save_state( array $state ) {
        $state['updated_ts'] = time();
        update_option( self::STATE_OPTION, $state, false );
    }

    // --------------------------------------------------------------- lifecycle

    /** Fired after a price import: rebuild automatically when enabled. */
    public static function on_import_completed( $import_uid, $import_type ) {
        if ( $import_type !== 'price' || ! self::auto_build_enabled() ) {
            return;
        }
        try {
            self::start( 'auto_after_import' );
        } catch ( \Throwable $e ) {
            Helper::log( 'Catalogue auto-build failed to start', [ 'error' => $e->getMessage() ] );
        }
    }

    /**
     * Begin a full rebuild. No-op (returns the current state) when one is already
     * running and still making progress.
     */
    public static function start( $source = 'manual', $force = false ) {
        global $wpdb;
        $state = self::state();
        if ( $state['status'] === 'running' && ! $force && ( time() - (int) $state['updated_ts'] ) < self::STALE_AFTER ) {
            return $state;
        }
        $parts = Schema::table_name( 'parts' );
        $state = [
            'status'      => 'running',
            'build_id'    => (int) $state['build_id'] + 1,
            'cursor'      => 0,
            'run_started' => gmdate( 'Y-m-d H:i:s' ),
            'total'       => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$parts}" ),
            'processed'   => 0,
            'products'    => 0,
            'source'      => (string) $source,
            'started_at'  => gmdate( 'Y-m-d H:i:s' ),
            'finished_at' => '',
            'updated_ts'  => time(),
            'error'       => '',
        ];
        self::save_state( $state );
        self::schedule();
        return $state;
    }

    /** Queue one tick (the worker re-queues itself while the run is still going). */
    public static function schedule() {
        Queue::enqueue( self::TASK, [], [ 'group' => 'catalog_build', 'reference' => 'catalog_build', 'priority' => 20 ] );
    }

    /** Queue-worker entry point (filter `msce_queue_dispatch`). */
    public static function handle_queue_task( $handled, $task, $payload ) {
        if ( ! is_array( $task ) || ( $task['task_type'] ?? '' ) !== self::TASK ) {
            return $handled;
        }
        $state = self::tick( 20.0 );
        if ( $state['status'] === 'running' ) {
            self::schedule();
        }
        return true;
    }

    /**
     * Process batches until the time budget is used or the run ends.
     *
     * @return array current state
     */
    public static function tick( $budget_seconds = 20.0 ) {
        if ( ! Lock::acquire( 'catalog_build', 0 ) ) {
            return self::state();
        }
        $state = self::state();
        try {
            if ( $state['status'] !== 'running' ) {
                return $state;
            }
            self::$cats   = null; // fresh resolvers per tick (the category/brand tables are small).
            self::$brands = null;
            $t0 = microtime( true );
            do {
                $n = self::process_batch( $state );
                self::save_state( $state );
                if ( $n < self::batch_size() ) {
                    self::finish( $state );
                    break;
                }
            } while ( ( microtime( true ) - $t0 ) < (float) $budget_seconds );
            // Keep the stored counts current while the build is still going, so the shop,
            // category and brand pages (and the brand list) show what is built so far
            // instead of 0 until the very end.
            if ( $state['status'] === 'running' && (int) $state['processed'] > 0 ) {
                self::recount();
            }
        } catch ( \Throwable $e ) {
            $state['status'] = 'failed';
            $state['error']  = substr( $e->getMessage(), 0, 500 );
            self::save_state( $state );
            Helper::log( 'Catalogue build failed', [ 'error' => $e->getMessage() ] );
        } finally {
            Lock::release( 'catalog_build' );
        }
        return $state;
    }

    // ------------------------------------------------------------------- batch

    /**
     * Build one batch of parts into the catalogue tables. Advances $state['cursor'].
     *
     * @return int number of msce_parts rows read (0 = nothing left)
     */
    public static function process_batch( array &$state ) {
        global $wpdb;
        $parts = Schema::table_name( 'parts' );
        $prod  = Schema::table_name( 'cat_products' );
        $map   = Schema::table_name( 'cat_product_category' );

        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT id, `part`, `make`, `description`, `list`, `price`, `onhand`, `url`, `in_stock`, `vertical`, `category`, `subcategory`
             FROM {$parts} WHERE id > %d ORDER BY id ASC LIMIT %d",
            (int) $state['cursor'],
            self::batch_size()
        ), ARRAY_A );
        if ( ! is_array( $rows ) || ! $rows ) {
            return 0;
        }

        if ( self::$cats === null ) {
            self::$cats = new CategoryResolver();
        }
        if ( self::$brands === null ) {
            self::$brands = new BrandResolver();
        }

        $ids = array_map( static function ( $r ) { return (int) $r['id']; }, $rows );
        $in  = implode( ',', $ids );

        // Existing slugs of these parts (kept as-is) and slugs already used by other parts.
        $existing = [];
        foreach ( (array) $wpdb->get_results( "SELECT id, slug FROM {$prod} WHERE id IN ({$in})", ARRAY_A ) as $e ) {
            $existing[ (int) $e['id'] ] = $e['slug'];
        }
        $candidates = [];
        foreach ( $rows as $r ) {
            if ( ! isset( $existing[ (int) $r['id'] ] ) ) {
                $candidates[] = PartMapper::base_slug( trim( (string) $r['part'] ), (int) $r['id'] );
            }
        }
        $owner = [];
        if ( $candidates ) {
            $uniq = array_values( array_unique( $candidates ) );
            $sql  = "SELECT id, slug FROM {$prod} WHERE slug IN (" . implode( ',', array_fill( 0, count( $uniq ), '%s' ) ) . ')';
            foreach ( (array) $wpdb->get_results( $wpdb->prepare( $sql, $uniq ), ARRAY_A ) as $o ) {
                $owner[ $o['slug'] ] = (int) $o['id'];
            }
        }

        $now       = gmdate( 'Y-m-d H:i:s' );
        $prod_rows = [];
        $map_rows  = [];
        $taken     = [];
        $built     = 0;

        foreach ( $rows as $r ) {
            $id  = (int) $r['id'];
            $sku = trim( (string) $r['part'] );
            if ( $sku === '' ) {
                continue;
            }

            // Slug: keep the existing one; else base slug, with "-<id>" if another part owns it.
            if ( isset( $existing[ $id ] ) ) {
                $slug = $existing[ $id ];
            } else {
                $slug = PartMapper::base_slug( $sku, $id );
                if ( ( isset( $owner[ $slug ] ) && $owner[ $slug ] !== $id ) || isset( $taken[ $slug ] ) ) {
                    $slug = substr( $slug, 0, 170 ) . '-' . $id;
                }
            }
            $taken[ $slug ] = true;

            $title = PartMapper::title( $r['description'], $sku );

            // Brand (alias-normalised MAKE; garbage values are ignored).
            $make       = trim( (string) $r['make'] );
            $brand_name = ( $make === '' || PartsProcessor::looks_like_garbage_label( $make ) ) ? '' : BrandAliasManager::normalize( $make );
            $brand_id   = self::$brands->ensure( $brand_name );

            // Categories (supplier > keywords (several) > fallback).
            $cat_in = trim( (string) $r['category'] );
            $sub_in = trim( (string) $r['subcategory'] );
            if ( $cat_in !== '' && PartsProcessor::looks_like_garbage_label( $cat_in ) ) {
                $cat_in = '';
            }
            if ( $sub_in !== '' && PartsProcessor::looks_like_garbage_label( $sub_in ) ) {
                $sub_in = '';
            }
            $items = CategoryClassifier::classify_all( [
                'category'    => $cat_in,
                'subcategory' => $sub_in,
                'description' => (string) $r['description'],
                'name'        => $title,
                'make'        => $make,
                'vertical'    => (string) $r['vertical'],
            ], CategorySync::max_categories() );

            $primary = 0;
            $linked  = [];
            foreach ( $items as $item ) {
                $res = self::$cats->ensure( $item['category'], $item['subcategory'] );
                if ( $res['leaf'] > 0 && ! isset( $linked[ $res['leaf'] ] ) ) {
                    $linked[ $res['leaf'] ] = $primary === 0 ? 1 : 0;
                    if ( $primary === 0 ) {
                        $primary = $res['leaf'];
                    }
                }
                if ( $res['parent'] > 0 && ! isset( $linked[ $res['parent'] ] ) ) {
                    $linked[ $res['parent'] ] = 0;
                }
            }
            $onhand    = PartMapper::int_or_null( $r['onhand'] );
            $status    = PartMapper::stock_status( $onhand, $r['in_stock'] );
            $bucket    = PartMapper::stock_bucket( $status );
            $title_key = PartMapper::title_key( $title );
            $regular   = PartMapper::numeric_or_null( $r['list'] );

            // Link rows carry the listing sort columns, so a category page is one
            // index range scan (category, stock bucket, title) with no join and no sort.
            foreach ( $linked as $cid => $is_primary ) {
                $map_rows[] = [ (int) $cid, $id, (int) $is_primary, $bucket, $title_key, $regular ];
            }

            $prod_rows[] = [
                'id'            => $id,
                'sku'           => substr( $sku, 0, 100 ),
                'slug'          => $slug,
                'title'         => $title,
                'title_key'     => $title_key,
                'make'          => substr( $make, 0, 150 ),
                'brand_id'      => $brand_id,
                'category_id'   => $primary,
                'regular_price' => $regular,
                'cost_price'    => PartMapper::numeric_or_null( $r['price'] ),
                'onhand'        => $onhand,
                'stock_status'  => $status,
                'stock_bucket'  => $bucket,
                'image_url'     => PartMapper::image_url( $r['url'] ),
                'status'        => 'publish',
                'built_at'      => $now,
                'build_id'      => (int) $state['build_id'],
            ];
            $built++;
        }

        $wpdb->query( 'START TRANSACTION' );
        try {
            foreach ( array_chunk( $prod_rows, self::WRITE_CHUNK ) as $chunk ) {
                // One prepared statement per chunk (same pattern the old bulk writers used);
                // NULL columns are written as literal NULL.
                $placeholders = [];
                $args         = [];
                foreach ( $chunk as $p ) {
                    $placeholders[] = '(%d,%s,%s,%s,%s,%s,%d,%d,'
                        . ( $p['regular_price'] === null ? 'NULL' : '%s' ) . ','
                        . ( $p['cost_price'] === null ? 'NULL' : '%s' ) . ','
                        . ( $p['onhand'] === null ? 'NULL' : '%d' ) . ',%s,%d,%s,%s,%s,%d)';
                    $args[] = (int) $p['id'];
                    $args[] = $p['sku'];
                    $args[] = $p['slug'];
                    $args[] = $p['title'];
                    $args[] = $p['title_key'];
                    $args[] = $p['make'];
                    $args[] = (int) $p['brand_id'];
                    $args[] = (int) $p['category_id'];
                    if ( $p['regular_price'] !== null ) {
                        $args[] = self::num_str( $p['regular_price'] );
                    }
                    if ( $p['cost_price'] !== null ) {
                        $args[] = self::num_str( $p['cost_price'] );
                    }
                    if ( $p['onhand'] !== null ) {
                        $args[] = (int) $p['onhand'];
                    }
                    $args[] = $p['stock_status'];
                    $args[] = (int) $p['stock_bucket'];
                    $args[] = $p['image_url'];
                    $args[] = $p['status'];
                    $args[] = $p['built_at'];
                    $args[] = (int) $p['build_id'];
                }
                $sql = "REPLACE INTO {$prod} (id, sku, slug, title, title_key, make, brand_id, category_id, regular_price, cost_price, onhand, stock_status, stock_bucket, image_url, status, built_at, build_id) VALUES "
                    . implode( ',', $placeholders );
                $wpdb->query( $wpdb->prepare( $sql, $args ) );
                if ( $wpdb->last_error ) {
                    throw new \RuntimeException( 'catalogue product write failed: ' . $wpdb->last_error );
                }
            }

            $written = array_map( static function ( $p ) { return (int) $p['id']; }, $prod_rows );
            foreach ( array_chunk( $written, 1000 ) as $chunk ) {
                $wpdb->query( "DELETE FROM {$map} WHERE product_id IN (" . implode( ',', $chunk ) . ')' );
            }
            foreach ( array_chunk( $map_rows, 1000 ) as $chunk ) {
                $placeholders = [];
                $args         = [];
                foreach ( $chunk as $m ) {
                    $placeholders[] = '(%d,%d,%d,%d,%s,' . ( $m[5] === null ? 'NULL' : '%s' ) . ')';
                    $args[] = (int) $m[0];
                    $args[] = (int) $m[1];
                    $args[] = (int) $m[2];
                    $args[] = (int) $m[3];
                    $args[] = (string) $m[4];
                    if ( $m[5] !== null ) {
                        $args[] = self::num_str( $m[5] );
                    }
                }
                $wpdb->query( $wpdb->prepare(
                    "INSERT INTO {$map} (category_id, product_id, is_primary, stock_bucket, title_key, price) VALUES " . implode( ',', $placeholders ),
                    $args
                ) );
                if ( $wpdb->last_error ) {
                    throw new \RuntimeException( 'catalogue category link write failed: ' . $wpdb->last_error );
                }
            }
            $wpdb->query( 'COMMIT' );
        } catch ( \Throwable $e ) {
            $wpdb->query( 'ROLLBACK' );
            throw $e;
        }

        $state['cursor']     = (int) end( $ids );
        $state['processed'] += count( $rows );
        $state['products']  += $built;
        return count( $rows );
    }

    /** Fixed-point string for a DECIMAL(15,4) column (locale independent). */
    private static function num_str( $v ) {
        return sprintf( '%.4F', (float) $v );
    }

    // ------------------------------------------------------------------ finish

    private static function finish( array &$state ) {
        global $wpdb;
        $prod = Schema::table_name( 'cat_products' );
        $map  = Schema::table_name( 'cat_product_category' );

        // Remove catalogue rows whose part is gone. Skipped when this run read no
        // parts at all, so an empty/failed import can never wipe the catalogue.
        if ( (int) $state['processed'] > 0 ) {
            $wpdb->query( $wpdb->prepare( "DELETE FROM {$prod} WHERE build_id < %d", (int) $state['build_id'] ) );
            $wpdb->query( "DELETE FROM {$map} WHERE product_id NOT IN (SELECT id FROM {$prod})" );
        }
        self::recount();

        $state['status']      = 'completed';
        $state['finished_at'] = gmdate( 'Y-m-d H:i:s' );
        $state['error']       = '';
        self::save_state( $state );

        /**
         * Fired when the catalogue tables have been rebuilt (clear page/object caches here).
         *
         * @param array $state Final build state.
         */
        do_action( 'msce_catalog_build_completed', $state );
    }

    /** Recount products per category (direct links) and per brand. */
    public static function recount() {
        global $wpdb;
        $cats   = Schema::table_name( 'cat_categories' );
        $brands = Schema::table_name( 'cat_brands' );
        $prod   = Schema::table_name( 'cat_products' );
        $map    = Schema::table_name( 'cat_product_category' );
        $wpdb->query( "UPDATE {$cats} SET product_count = (SELECT COUNT(*) FROM {$map} m WHERE m.category_id = {$cats}.id)" );
        $wpdb->query( "UPDATE {$brands} SET product_count = (SELECT COUNT(*) FROM {$prod} p WHERE p.brand_id = {$brands}.id)" );
        // Exact catalogue total, read by the shop page instead of a COUNT(*) per request.
        update_option( self::TOTALS_OPTION, [
            'products' => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$prod}" ),
            'updated'  => gmdate( 'Y-m-d H:i:s' ),
        ], false );
    }

    // ------------------------------------------------------------------ status

    /** @return array<string,int> */
    public static function counts() {
        global $wpdb;
        return [
            'products'    => (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Schema::table_name( 'cat_products' ) ),
            'in_stock'    => (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Schema::table_name( 'cat_products' ) . " WHERE stock_status = 'instock'" ),
            'categories'  => (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Schema::table_name( 'cat_categories' ) ),
            'brands'      => (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Schema::table_name( 'cat_brands' ) ),
            'no_category' => (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Schema::table_name( 'cat_products' ) . ' WHERE category_id = 0' ),
            'no_brand'    => (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Schema::table_name( 'cat_products' ) . ' WHERE brand_id = 0' ),
            'parts'       => (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Schema::table_name( 'parts' ) ),
        ];
    }
}
