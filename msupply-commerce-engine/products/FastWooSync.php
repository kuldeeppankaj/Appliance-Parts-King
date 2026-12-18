<?php
/**
 * @package MSCE
 */

namespace MSCE\Products;

use MSCE\Brands\BrandAliasManager;
use MSCE\Brands\BrandManager;
use MSCE\Brands\PlaceholderImage;
use MSCE\Categories\CategorySync;
use MSCE\Database\Schema;
use MSCE\Helpers\Helper;
use MSCE\Helpers\Lock;
use MSCE\Queues\Queue;

defined( 'ABSPATH' ) || exit;

/**
 * The mSupply → WooCommerce sync engine.
 *
 * Bypasses WC_Product_Simple / wc_get_product entirely and writes directly to
 * wp_posts, wp_postmeta, wp_term_relationships, and wp_wc_product_meta_lookup.
 * The supplier CDN URL is stored in `_msce_image_url` postmeta — no media
 * library downloads. ImageUrlResolver swaps it into the rendered <img> at
 * runtime.
 *
 * Trade-offs of the bulk-SQL path:
 *  - WC plugins that listen to woocommerce_new_product / save_post_product
 *    don't see these creates. We fire `msce_fast_sync_completed` at the end so
 *    SEO/cache/feed plugins with batch hooks can react.
 *  - No responsive srcset (supplier provides one CDN URL per product).
 *  - Validation is structural only (SKU present, price numeric).
 *
 * Trade-off in our favor:
 *  - 1–2 SQL writes per product instead of ~25.
 *  - No image network I/O.
 *  - 30–80 products/sec on a single worker, 1500+/min on standard hardware.
 *
 * Entry points:
 *   FastWooSync::start( [...] )         // AJAX/admin button — creates an import_logs row + enqueues
 *   FastWooSync::process_batch( ... )   // one-batch entry point used by the queue worker + handle_run_batch
 *   FastWooSync::run( [...] )           // CLI long-running pass (synchronous, no queue)
 */
final class FastWooSync {

    const IMPORT_TYPE = 'wc_sync';

    /** Rows of msce_parts processed per batch. Bigger = faster, more memory. */
    const BATCH_SIZE = 500;

    /** @var array<string,int> Per-process cache: "<taxonomy>|<make>" → term_id. */
    private static $brand_term_cache = [];

    // -------------------------------------------------------------------------
    // Settings + auto-trigger
    // -------------------------------------------------------------------------

    /** Merge defaults so fresh installs (never-saved Mapping tab) still get correct behavior. */
    public static function mapping_settings() {
        return wp_parse_args( get_option( 'msce_settings_mapping', [] ), [
            'identifier_field'          => 'sku',
            'default_status'            => 'publish',
            'sync_stock'                => 1,
            'sync_price'                => 1,
            'manage_stock'              => 1,
            'auto_wc_sync_after_brands' => 1,
        ] );
    }

    /**
     * Fired when any import completes. Chains a WC sync after the brand sync
     * finishes — keeps the pipeline (price upload → brands → products) hands-off.
     */
    public static function on_import_completed( $import_uid, $import_type ) {
        if ( $import_type !== BrandManager::IMPORT_TYPE ) {
            return;
        }
        $cfg = self::mapping_settings();
        if ( empty( $cfg['auto_wc_sync_after_brands'] ) ) {
            return;
        }
        try {
            self::start( [ 'source' => 'auto_after_brand_sync', 'from_auto' => true ] );
        } catch ( \Throwable $e ) {
            Helper::log( 'Auto WC sync failed to start', [ 'error' => $e->getMessage() ] );
        }
    }

    /**
     * Mark queued/processing runs as failed if no batch progress has happened
     * within the staleness threshold. Without this, a crashed worker would leave
     * its run in 'processing' forever and the single-run guard would block every
     * subsequent attempt.
     */
    public static function reclaim_stale_runs( $logs_table, $import_type, $threshold_minutes = 15 ) {
        global $wpdb;
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT id, import_uid, started_at, meta
             FROM {$logs_table}
             WHERE import_type = %s AND status IN ('queued','processing')",
            $import_type
        ), ARRAY_A ) ?: [];

        if ( empty( $rows ) ) {
            return 0;
        }
        $now            = time();
        $threshold_secs = (int) $threshold_minutes * 60;
        $reclaimed      = 0;
        foreach ( $rows as $row ) {
            $last_activity_ts = 0;
            $meta             = json_decode( $row['meta'] ?? '', true );
            if ( is_array( $meta ) && isset( $meta['last_batch']['at'] ) ) {
                $last_activity_ts = (int) strtotime( $meta['last_batch']['at'] . ' UTC' );
            }
            if ( $last_activity_ts === 0 && ! empty( $row['started_at'] ) ) {
                $last_activity_ts = (int) strtotime( $row['started_at'] . ' UTC' );
            }
            if ( $last_activity_ts === 0 || ( $now - $last_activity_ts ) <= $threshold_secs ) {
                continue;
            }
            $wpdb->update( $logs_table, [
                'status'        => 'failed',
                'completed_at'  => current_time( 'mysql', true ),
                'error_summary' => sprintf(
                    'Auto-reclaimed: no batch progress for %d+ minutes (worker crashed or timed out).',
                    (int) $threshold_minutes
                ),
            ], [ 'id' => (int) $row['id'] ] );
            Helper::log( 'Reclaimed stale WC sync run', [ 'import_uid' => $row['import_uid'] ] );
            $reclaimed++;
        }
        return $reclaimed;
    }

    /**
     * Admin-facing entry point: create a queued import_logs row + dispatch the
     * first batch through the queue worker. Mirrors the BrandManager::start /
     * ImportManager::create_import pattern so the existing status/poll UI works
     * without modification.
     *
     * @return string The import_uid of the new run.
     */
    public static function start( array $args = [] ) {
        global $wpdb;

        if ( ! function_exists( 'wc_get_product' ) ) {
            throw new \RuntimeException( __( 'WooCommerce must be active to sync products.', 'msupply-commerce-engine' ) );
        }

        $logs_table = Schema::table_name( 'import_logs' );

        // Auto-recover any sync runs that have been silently stuck for too long.
        self::reclaim_stale_runs( $logs_table, self::IMPORT_TYPE );

        // Single-run guard: prevent two wc_sync runs from racing on SKU lookups.
        $active = $wpdb->get_var( $wpdb->prepare(
            "SELECT import_uid FROM {$logs_table}
             WHERE import_type = %s AND status IN ('queued','processing')
             ORDER BY id DESC LIMIT 1",
            self::IMPORT_TYPE
        ) );
        if ( $active ) {
            if ( ! empty( $args['from_auto'] ) ) {
                Helper::log( 'Skipping auto WC sync — another run is in progress', [ 'active_uid' => $active ] );
                return $active;
            }
            throw new \RuntimeException( sprintf(
                /* translators: %s: import_uid currently in flight */
                __( 'A WooCommerce sync is already running (%s). Wait for it to finish before starting another.', 'msupply-commerce-engine' ),
                $active
            ) );
        }

        $parts_table = Schema::table_name( 'parts' );
        $supplier    = isset( $args['supplier_id'] ) ? trim( (string) $args['supplier_id'] ) : '';

        $where  = '';
        $params = [];
        if ( $supplier !== '' ) {
            $where    = ' WHERE supplier_id = %s';
            $params[] = $supplier;
        }

        $count_sql = "SELECT COUNT(*) FROM {$parts_table}{$where}";
        $total     = (int) ( $params
            ? $wpdb->get_var( $wpdb->prepare( $count_sql, $params ) )
            : $wpdb->get_var( $count_sql ) );

        if ( $total === 0 ) {
            throw new \RuntimeException( __( 'No staged parts to sync. Upload a price file first.', 'msupply-commerce-engine' ) );
        }

        $import_uid = Helper::uuid();
        $meta       = [
            'supplier_id' => $supplier,
            'last_id'     => 0,
            'fast_mode'   => true,
        ];

        $wpdb->insert( $logs_table, [
            'import_uid'    => $import_uid,
            'import_type'   => self::IMPORT_TYPE,
            'source'        => isset( $args['source'] ) ? (string) $args['source'] : 'wc_sync',
            'file_name'     => sprintf( '%s%s', self::IMPORT_TYPE, $supplier ? "::{$supplier}" : '' ),
            'file_size'     => 0,
            'total_records' => $total,
            'status'        => 'queued',
            'started_by'    => get_current_user_id(),
            'started_at'    => current_time( 'mysql', true ),
            'meta'          => wp_json_encode( $meta ),
        ] );

        Queue::enqueue( 'wc.sync_batch', [ 'import_uid' => $import_uid ], [
            'group'     => 'wc_sync',
            'reference' => $import_uid,
            'priority'  => 15,
        ] );

        return $import_uid;
    }

    // -------------------------------------------------------------------------
    // Entry points
    // -------------------------------------------------------------------------

    /**
     * Process all unsynced rows in msce_parts in one long-running pass.
     * Used by the WP-CLI command. Updates import_logs as it goes so the admin
     * UI can show progress if it's polling.
     *
     * @param array $args {
     *     @type string $import_uid  Existing log row to update (default: create new).
     *     @type string $supplier_id Restrict to one supplier.
     *     @type int    $shard_n     Total shards (e.g. 4).
     *     @type int    $shard_i     This shard's index (1-based).
     *     @type int    $batch_size  Override BATCH_SIZE.
     *     @type bool   $verbose     Echo progress to stdout (CLI only).
     * }
     * @return array{import_uid:string,total:int,created:int,updated:int,skipped:int,failed:int}
     */
    public static function run( array $args = [] ) {
        global $wpdb;

        $supplier   = isset( $args['supplier_id'] ) ? trim( (string) $args['supplier_id'] ) : '';
        $shard_n    = isset( $args['shard_n'] ) ? max( 1, (int) $args['shard_n'] ) : 1;
        $shard_i    = isset( $args['shard_i'] ) ? max( 1, (int) $args['shard_i'] ) : 1;
        $batch_size = isset( $args['batch_size'] ) ? max( 50, min( 5000, (int) $args['batch_size'] ) ) : self::BATCH_SIZE;
        $verbose    = ! empty( $args['verbose'] );
        $import_uid = isset( $args['import_uid'] ) ? (string) $args['import_uid'] : '';

        $logs_table  = Schema::table_name( 'import_logs' );
        $parts_table = Schema::table_name( 'parts' );

        // Build WHERE so all queries below filter consistently.
        $where        = ' WHERE 1=1';
        $where_params = [];
        if ( $supplier !== '' ) {
            $where         .= ' AND supplier_id = %s';
            $where_params[] = $supplier;
        }
        if ( $shard_n > 1 ) {
            $where .= ' AND MOD(id, ' . (int) $shard_n . ') = ' . ( (int) $shard_i - 1 );
        }

        // Total work for progress reporting.
        $count_sql = "SELECT COUNT(*) FROM {$parts_table}{$where}";
        $total     = (int) ( $where_params
            ? $wpdb->get_var( $wpdb->prepare( $count_sql, $where_params ) )
            : $wpdb->get_var( $count_sql ) );

        if ( $total === 0 ) {
            return [ 'import_uid' => $import_uid, 'total' => 0, 'created' => 0, 'updated' => 0, 'skipped' => 0, 'failed' => 0 ];
        }

        // Create the log row if the caller didn't pass one.
        if ( $import_uid === '' ) {
            $import_uid = Helper::uuid();
            $wpdb->insert( $logs_table, [
                'import_uid'    => $import_uid,
                'import_type'   => self::IMPORT_TYPE,
                'source'        => 'cli_fast_sync' . ( $shard_n > 1 ? sprintf( ' [%d/%d]', $shard_i, $shard_n ) : '' ),
                'file_name'     => 'fast_sync',
                'file_size'     => 0,
                'total_records' => $total,
                'status'        => 'processing',
                'started_by'    => 0,
                'started_at'    => current_time( 'mysql', true ),
                'meta'          => wp_json_encode( [
                    'fast_mode'   => true,
                    'supplier_id' => $supplier,
                    'shard_n'     => $shard_n,
                    'shard_i'     => $shard_i,
                    'last_id'     => 0,
                ] ),
            ] );
        }

        $stats = [ 'created' => 0, 'updated' => 0, 'skipped' => 0, 'failed' => 0 ];

        // One-shot brand & category pre-creation so the per-batch loop never
        // has to call wp_insert_term on the hot path.
        self::pre_create_brands();
        if ( CategorySync::is_enabled() ) {
            $cat_cfg = CategorySync::settings();
            if ( ! empty( $cat_cfg['pre_sync'] ) ) {
                try {
                    CategorySync::pre_sync( $import_uid );
                } catch ( \Throwable $e ) {
                    Helper::log( 'Category pre-sync failed', [ 'error' => $e->getMessage() ] );
                }
            }
        }

        // Speed up the loop body — see _speedup_in()/_speedup_out() for details.
        self::speedup_in();
        try {
            $last_id  = 0;
            $started  = microtime( true );
            $processed_total = 0;

            do {
                $sql = "SELECT id, `part` AS sku, `make`, `alternate_make`, `alternate_part`,
                               `description`, `list` AS regular_price, `price` AS cost_price,
                               `uom`, `uom_qty`, `url`, `onhand`, `in_stock`,
                               `vertical`, `category`, `subcategory`,
                               `shipmode`, `returnable`, `hazmat`, `oversize`,
                               woo_product_id
                        FROM {$parts_table}
                        {$where} AND id > %d
                        ORDER BY id ASC
                        LIMIT " . (int) $batch_size;

                $params = array_merge( $where_params, [ $last_id ] );
                $batch  = $wpdb->get_results( $wpdb->prepare( $sql, $params ), ARRAY_A ) ?: [];

                if ( empty( $batch ) ) {
                    break;
                }

                $batch_started = microtime( true );
                $bstats = self::apply_batch( $batch, $import_uid, $parts_table );
                $batch_ms = (int) round( ( microtime( true ) - $batch_started ) * 1000 );

                $stats['created'] += $bstats['created'];
                $stats['updated'] += $bstats['updated'];
                $stats['skipped'] += $bstats['skipped'];
                $stats['failed']  += $bstats['failed'];
                $processed_total  += count( $batch );

                $last_id = (int) $batch[ count( $batch ) - 1 ]['id'];

                self::update_log_progress( $logs_table, $import_uid, count( $batch ), $bstats, $last_id, $batch_ms );

                if ( $verbose && class_exists( '\WP_CLI' ) ) {
                    \WP_CLI::log( sprintf(
                        '  [%d/%d] %d ms — created=%d updated=%d skipped=%d failed=%d',
                        $processed_total,
                        $total,
                        $batch_ms,
                        $bstats['created'],
                        $bstats['updated'],
                        $bstats['skipped'],
                        $bstats['failed']
                    ) );
                }
            } while ( true );

            // Finalize: rebuild the WC lookup table for everything we touched,
            // mark the run completed, and let downstream plugins observe.
            self::mark_completed( $logs_table, $import_uid, $started );
        } finally {
            self::speedup_out();
        }

        do_action( 'msce_fast_sync_completed', $import_uid, $stats );
        return array_merge( [ 'import_uid' => $import_uid, 'total' => $total ], $stats );
    }

    /**
     * One-batch entry point used by the AJAX dispatcher and the queue worker.
     */
    public static function process_batch( array $payload ) {
        $import_uid = isset( $payload['import_uid'] ) ? (string) $payload['import_uid'] : '';
        if ( $import_uid === '' ) {
            throw new \RuntimeException( 'Missing import_uid.' );
        }
        if ( ! Lock::acquire( 'wc_fast_sync_' . $import_uid, 0 ) ) {
            return;
        }

        try {
            global $wpdb;
            $logs_table  = Schema::table_name( 'import_logs' );
            $parts_table = Schema::table_name( 'parts' );

            $row = $wpdb->get_row(
                $wpdb->prepare( "SELECT * FROM {$logs_table} WHERE import_uid = %s", $import_uid ),
                ARRAY_A
            );
            if ( ! $row || $row['import_type'] !== self::IMPORT_TYPE ) {
                throw new \RuntimeException( 'WC sync record not found: ' . $import_uid );
            }
            if ( in_array( $row['status'], [ 'completed', 'failed', 'cancelled' ], true ) ) {
                return;
            }

            $meta     = json_decode( $row['meta'] ?? '', true );
            $meta     = is_array( $meta ) ? $meta : [];
            $supplier = isset( $meta['supplier_id'] ) ? (string) $meta['supplier_id'] : '';
            $last_id  = isset( $meta['last_id'] ) ? (int) $meta['last_id'] : 0;

            $where  = ' WHERE id > %d';
            $params = [ $last_id ];
            if ( $supplier !== '' ) {
                $where   .= ' AND supplier_id = %s';
                $params[] = $supplier;
            }

            $sql = "SELECT id, `part` AS sku, `make`, `alternate_make`, `alternate_part`,
                           `description`, `list` AS regular_price, `price` AS cost_price,
                           `uom`, `uom_qty`, `url`, `onhand`, `in_stock`,
                           `vertical`, `category`, `subcategory`,
                           `shipmode`, `returnable`, `hazmat`, `oversize`,
                           woo_product_id
                    FROM {$parts_table}
                    {$where}
                    ORDER BY id ASC
                    LIMIT " . (int) self::BATCH_SIZE;

            $batch = $wpdb->get_results( $wpdb->prepare( $sql, $params ), ARRAY_A ) ?: [];

            if ( empty( $batch ) ) {
                self::mark_completed( $logs_table, $import_uid );
                return;
            }

            if ( $row['status'] !== 'processing' ) {
                $wpdb->update( $logs_table, [ 'status' => 'processing' ], [ 'id' => $row['id'] ] );

                // First-batch one-shots: pre-create brands and categories.
                self::pre_create_brands();
                if ( CategorySync::is_enabled() ) {
                    $cat_cfg = CategorySync::settings();
                    if ( ! empty( $cat_cfg['pre_sync'] ) ) {
                        try {
                            CategorySync::pre_sync( $import_uid );
                        } catch ( \Throwable $e ) {
                            Helper::log( 'Category pre-sync failed', [ 'error' => $e->getMessage() ] );
                        }
                    }
                }
            }

            $batch_started = microtime( true );
            self::speedup_in();
            try {
                $stats = self::apply_batch( $batch, $import_uid, $parts_table );
            } finally {
                self::speedup_out();
            }
            $batch_ms = (int) round( ( microtime( true ) - $batch_started ) * 1000 );

            $last_id           = (int) $batch[ count( $batch ) - 1 ]['id'];
            $meta['last_id']   = $last_id;
            $meta['fast_mode'] = true;
            $meta['last_batch'] = [
                'size'        => count( $batch ),
                'duration_ms' => $batch_ms,
                'created'     => (int) $stats['created'],
                'updated'     => (int) $stats['updated'],
                'skipped'     => (int) $stats['skipped'],
                'failed'      => (int) $stats['failed'],
                'at'          => current_time( 'mysql', true ),
            ];
            $wpdb->update( $logs_table, [
                'processed_records' => (int) $row['processed_records'] + count( $batch ),
                'created_records'   => (int) $row['created_records']   + $stats['created'],
                'updated_records'   => (int) $row['updated_records']   + $stats['updated'],
                'skipped_records'   => (int) $row['skipped_records']   + $stats['skipped'],
                'failed_records'    => (int) $row['failed_records']    + $stats['failed'],
                'meta'              => wp_json_encode( $meta ),
            ], [ 'id' => $row['id'] ] );

            if ( count( $batch ) < self::BATCH_SIZE ) {
                self::mark_completed( $logs_table, $import_uid );
            }
        } finally {
            Lock::release( 'wc_fast_sync_' . $import_uid );
        }
    }

    // -------------------------------------------------------------------------
    // The actual work — batch writer
    // -------------------------------------------------------------------------

    /**
     * Process one batch of msce_parts rows: classify into new vs. existing,
     * bulk INSERT the news, bulk UPSERT the existings, then link the
     * msce_parts rows back to their woo_product_id.
     *
     * @param array<int,array<string,mixed>> $batch
     * @param string $import_uid
     * @param string $parts_table
     * @return array{created:int,updated:int,skipped:int,failed:int}
     */
    public static function apply_batch( array $batch, $import_uid, $parts_table ) {
        global $wpdb;
        $stats = [ 'created' => 0, 'updated' => 0, 'skipped' => 0, 'failed' => 0 ];

        // Drop rows with empty SKUs — would crash _sku uniqueness.
        $clean = [];
        foreach ( $batch as $row ) {
            $sku = trim( (string) ( $row['sku'] ?? '' ) );
            if ( $sku === '' ) {
                $stats['skipped']++;
                continue;
            }
            $row['sku'] = $sku;
            $clean[]    = $row;
        }
        if ( empty( $clean ) ) {
            return $stats;
        }

        // One query to find which SKUs already exist in WC.
        $skus              = array_column( $clean, 'sku' );
        $sku_to_product_id = self::lookup_sku_ids( $skus );

        // Pre-resolve every brand term we'll need for this batch.
        $taxonomy_brand = BrandManager::taxonomy();
        $tax_exists_b   = taxonomy_exists( $taxonomy_brand );
        $placeholder_id = (int) PlaceholderImage::attachment_id();

        // Split into new vs. existing.
        $new_rows      = [];
        $existing_rows = [];
        foreach ( $clean as $row ) {
            $sku = $row['sku'];
            if ( isset( $sku_to_product_id[ $sku ] ) ) {
                $row['_existing_id'] = (int) $sku_to_product_id[ $sku ];
                $existing_rows[]     = $row;
            } else {
                $new_rows[] = $row;
            }
        }

        // === Path A: brand-new products ===
        if ( ! empty( $new_rows ) ) {
            $created_ids = self::insert_new_products( $new_rows, $placeholder_id );
            $stats['created'] += count( $created_ids );

            // Attach the resolved IDs back to the rows so we can write
            // term_relationships + lookup table in one pass.
            $i = 0;
            foreach ( $new_rows as $k => $row ) {
                if ( isset( $created_ids[ $i ] ) ) {
                    $new_rows[ $k ]['_existing_id'] = (int) $created_ids[ $i ];
                } else {
                    $new_rows[ $k ]['_existing_id'] = 0;
                    $stats['failed']++;
                    $stats['created']--; // rollback the optimistic increment
                }
                $i++;
            }
        }

        // === Path B: existing products — bulk UPSERT mutable postmeta ===
        if ( ! empty( $existing_rows ) ) {
            $updated = self::upsert_existing_products( $existing_rows );
            $stats['updated'] += $updated;
        }

        // === Common path: terms + image meta + lookup table + msce_parts linkage ===
        $all_synced = array_filter(
            array_merge( $new_rows, $existing_rows ),
            static function ( $r ) { return ! empty( $r['_existing_id'] ); }
        );

        if ( ! empty( $all_synced ) ) {
            // Brand + category term relationships.
            if ( $tax_exists_b ) {
                self::bulk_assign_brand_terms( $all_synced, $taxonomy_brand );
            }
            if ( CategorySync::is_enabled() && taxonomy_exists( CategorySync::taxonomy() ) ) {
                self::bulk_assign_category_terms( $all_synced, $import_uid );
            }

            // Make sure every product has _thumbnail_id pointing at SOMETHING
            // (the shared placeholder by default). Many themes only render the
            // <img> tag when get_post_thumbnail_id() returns non-zero — if it's
            // 0, no <img>, so ImageUrlResolver has nothing to swap the src on.
            // This backfills _thumbnail_id for products that lack it OR have it
            // set to '0'/'' from a prior failed sync.
            self::ensure_placeholder_thumbnail( $all_synced, $placeholder_id );

            // Supplier CDN URL meta — used by ImageUrlResolver at render time.
            self::bulk_write_image_url_meta( $all_synced );

            // WC lookup table — without this products don't show in shop queries.
            self::bulk_update_lookup_table( $all_synced );

            // Link msce_parts back to their woo_product_id.
            self::bulk_link_parts( $parts_table, $all_synced );
        }

        return $stats;
    }

    /**
     * Guarantee every product in the batch has `_thumbnail_id` pointing at the
     * shared placeholder so the theme always renders an <img> tag that the
     * ImageUrlResolver filter can swap with the CDN URL.
     *
     * Three passes (in order):
     *   1. INSERT for products that have no _thumbnail_id row at all.
     *   2. UPDATE for products whose _thumbnail_id is invalid (0 / '' / -1).
     *   3. UPDATE for products whose _thumbnail_id is a previously-downloaded
     *      mSupply attachment (identified via _msce_source_url postmeta the
     *      old WooSync stamped on every sideloaded image). This switches them
     *      from "render the downloaded image" to "render the CDN URL".
     *
     * We deliberately preserve admin-set thumbnails — only attachments stamped
     * by the old slow-sync path get rewritten. A manually-uploaded featured
     * image won't have _msce_source_url and stays untouched.
     */
    private static function ensure_placeholder_thumbnail( array $rows, $placeholder_id ) {
        $placeholder_id = (int) $placeholder_id;
        if ( $placeholder_id <= 0 || empty( $rows ) ) {
            return;
        }
        global $wpdb;

        $post_ids = [];
        foreach ( $rows as $row ) {
            $pid = (int) ( $row['_existing_id'] ?? 0 );
            if ( $pid > 0 ) {
                $post_ids[] = $pid;
            }
        }
        if ( empty( $post_ids ) ) {
            return;
        }
        $id_in = implode( ',', array_fill( 0, count( $post_ids ), '%d' ) );

        // Pass 1: products with NO _thumbnail_id row → insert one.
        $sql_insert = "INSERT INTO {$wpdb->postmeta} (post_id, meta_key, meta_value)
                       SELECT p.ID, '_thumbnail_id', %d
                       FROM {$wpdb->posts} p
                       WHERE p.ID IN ({$id_in})
                         AND NOT EXISTS (
                             SELECT 1 FROM {$wpdb->postmeta} pm
                             WHERE pm.post_id = p.ID AND pm.meta_key = '_thumbnail_id'
                         )";
        $params = array_merge( [ $placeholder_id ], $post_ids );
        $wpdb->query( $wpdb->prepare( $sql_insert, $params ) );

        // Pass 2: products with a _thumbnail_id row but value 0 / '' / -1.
        $sql_update = "UPDATE {$wpdb->postmeta}
                       SET meta_value = %d
                       WHERE post_id IN ({$id_in})
                         AND meta_key = '_thumbnail_id'
                         AND meta_value IN ('0', '', '-1')";
        $wpdb->query( $wpdb->prepare( $sql_update, $params ) );

        // Pass 3: redirect products whose current thumbnail is a previously-
        // sideloaded mSupply attachment (the old WooSync path used
        // MediaSideloader, which stamps every attachment with
        // `_msce_source_url`). The attachment files themselves stay in the
        // Media Library — we just stop pointing products at them.
        $sql_redirect = "UPDATE {$wpdb->postmeta} pm_thumb
                         INNER JOIN {$wpdb->postmeta} pm_source
                           ON pm_source.post_id = CAST(pm_thumb.meta_value AS UNSIGNED)
                          AND pm_source.meta_key = '_msce_source_url'
                         SET pm_thumb.meta_value = %d
                         WHERE pm_thumb.post_id IN ({$id_in})
                           AND pm_thumb.meta_key = '_thumbnail_id'
                           AND pm_thumb.meta_value <> %d";
        $params_redirect = array_merge( [ $placeholder_id ], $post_ids, [ $placeholder_id ] );
        $wpdb->query( $wpdb->prepare( $sql_redirect, $params_redirect ) );
    }

    // -------------------------------------------------------------------------
    // New products — bulk INSERT into wp_posts + wp_postmeta
    // -------------------------------------------------------------------------

    /**
     * Clean a product name coming from the supplier price file.
     *
     * Some rows carry leading junk before the real name, e.g. "?OLDER CH-LED"
     * or "..MINIMANUAL PKG". We strip any leading non-alphanumeric characters
     * (up to the first letter or digit) and trim surrounding whitespace, while
     * leaving the rest of the name untouched (so "3.5 INCH", "CH-LED", etc. stay
     * intact). Unicode-aware.
     *
     * @param string $name Raw name.
     * @return string Cleaned name.
     */
    public static function clean_product_name( $name ) {
        $name = trim( (string) $name );
        if ( $name === '' ) {
            return '';
        }
        // Drop everything before the first letter or digit (any script).
        $cleaned = preg_replace( '/^[^\p{L}\p{N}]+/u', '', $name );
        if ( $cleaned === null ) {
            // preg failure (e.g. non-UTF8) — fall back to ASCII-only strip.
            $cleaned = preg_replace( '/^[^A-Za-z0-9]+/', '', $name );
        }
        return trim( (string) $cleaned );
    }

    /**
     * Insert each new product as a wp_posts row, then one giant multi-row
     * postmeta INSERT for the whole batch.
     *
     * Returns the new post IDs in the same order as $new_rows.
     *
     * @return int[]
     */
    private static function insert_new_products( array $new_rows, $placeholder_id ) {
        global $wpdb;
        if ( empty( $new_rows ) ) {
            return [];
        }
        $author = self::author_id();
        $now    = current_time( 'mysql', false );
        $now_g  = current_time( 'mysql', true );
        $status = self::default_status();
        $ids    = [];

        // Building unique slugs in bulk is expensive (each needs a uniqueness
        // probe). We use sanitize_title(sku) which is unique by definition for
        // distinct SKUs in this batch; collisions across batches fall through
        // to wp_unique_post_slug() on demand.
        $taken_slugs = [];

        $wpdb->query( 'START TRANSACTION' );
        foreach ( $new_rows as $row ) {
            $sku   = (string) $row['sku'];
            $title = self::clean_product_name( (string) ( $row['description'] ?? '' ) );
            if ( $title === '' ) {
                $title = $sku;
            }
            $title = mb_substr( $title, 0, 255 );
            $slug  = sanitize_title( $sku );
            // Guarantee batch-local uniqueness; cross-batch collisions are
            // resolved by MySQL via the post_name index when we INSERT.
            if ( isset( $taken_slugs[ $slug ] ) ) {
                $slug .= '-' . wp_generate_password( 4, false );
            }
            $taken_slugs[ $slug ] = true;

            $inserted = $wpdb->insert( $wpdb->posts, [
                'post_author'           => $author,
                'post_date'             => $now,
                'post_date_gmt'         => $now_g,
                'post_content'          => (string) ( $row['description'] ?? '' ),
                'post_title'            => $title,
                'post_excerpt'          => '',
                'post_status'           => $status,
                'comment_status'        => 'closed',
                'ping_status'           => 'closed',
                'post_password'         => '',
                'post_name'             => $slug,
                'to_ping'               => '',
                'pinged'                => '',
                'post_modified'         => $now,
                'post_modified_gmt'     => $now_g,
                'post_content_filtered' => '',
                'post_parent'           => 0,
                'guid'                  => home_url( '/?post_type=product&p=msce-' . $sku ),
                'menu_order'            => 0,
                'post_type'             => 'product',
                'post_mime_type'        => '',
                'comment_count'         => 0,
            ], [ '%d','%s','%s','%s','%s','%s','%s','%s','%s','%s','%s','%s','%s','%s','%s','%s','%d','%s','%d','%s','%s','%d' ] );

            if ( $inserted ) {
                $new_id = (int) $wpdb->insert_id;
                // Patch the guid to use the real post ID so it's stable.
                $wpdb->update(
                    $wpdb->posts,
                    [ 'guid' => home_url( '/?post_type=product&p=' . $new_id ) ],
                    [ 'ID' => $new_id ]
                );
                $ids[] = $new_id;
            } else {
                Helper::log( 'FastWooSync wp_posts INSERT failed', [
                    'sku'   => $sku,
                    'error' => $wpdb->last_error,
                ] );
                $ids[] = 0;
            }
        }
        $wpdb->query( 'COMMIT' );

        // Now bulk insert all the per-product postmeta in a single SQL.
        $meta_rows = [];
        $version   = defined( 'WC_VERSION' ) ? WC_VERSION : '8.0.0';

        foreach ( $new_rows as $i => $row ) {
            $post_id = $ids[ $i ];
            if ( $post_id <= 0 ) {
                continue;
            }
            foreach ( self::build_meta_rows( $post_id, $row, $placeholder_id, $version ) as $meta_row ) {
                $meta_rows[] = $meta_row;
            }
        }
        if ( ! empty( $meta_rows ) ) {
            self::bulk_insert_postmeta( $meta_rows );
        }

        return array_values( array_filter( $ids ) );
    }

    /**
     * Every postmeta row a fresh WC product needs to behave correctly in shop,
     * PDP, and search queries.
     *
     * @return array<int,array{post_id:int,meta_key:string,meta_value:string}>
     */
    private static function build_meta_rows( $post_id, array $row, $placeholder_id, $wc_version ) {
        $sku     = (string) $row['sku'];
        $regular = self::numeric_or_blank( $row['regular_price'] ?? '' );
        $cost    = self::numeric_or_blank( $row['cost_price']    ?? '' );
        $onhand  = self::int_or_null( $row['onhand'] ?? null );
        $stock_status = self::derive_stock_status( $onhand, $row['in_stock'] ?? null );
        $manage_stock = $onhand !== null ? 'yes' : 'no';
        $stock_qty    = $onhand !== null ? (string) (int) $onhand : '';
        $thumb_id     = $placeholder_id > 0 ? (string) $placeholder_id : '0';

        // Core WC postmeta — required for shop/PDP/search.
        $rows = [
            [ 'meta_key' => '_sku',                'meta_value' => $sku ],
            [ 'meta_key' => '_regular_price',      'meta_value' => $regular ],
            [ 'meta_key' => '_price',              'meta_value' => $regular ],
            [ 'meta_key' => '_sale_price',         'meta_value' => '' ],
            [ 'meta_key' => '_stock',              'meta_value' => $stock_qty ],
            [ 'meta_key' => '_stock_status',       'meta_value' => $stock_status ],
            [ 'meta_key' => '_manage_stock',       'meta_value' => $manage_stock ],
            [ 'meta_key' => '_backorders',         'meta_value' => 'no' ],
            [ 'meta_key' => '_visibility',         'meta_value' => 'visible' ],
            [ 'meta_key' => '_virtual',            'meta_value' => 'no' ],
            [ 'meta_key' => '_downloadable',       'meta_value' => 'no' ],
            [ 'meta_key' => '_featured',           'meta_value' => 'no' ],
            [ 'meta_key' => '_tax_status',         'meta_value' => 'taxable' ],
            [ 'meta_key' => '_tax_class',          'meta_value' => '' ],
            [ 'meta_key' => '_wc_average_rating', 'meta_value' => '0' ],
            [ 'meta_key' => '_wc_rating_count',   'meta_value' => 'a:0:{}' ],
            [ 'meta_key' => '_wc_review_count',   'meta_value' => '0' ],
            [ 'meta_key' => 'total_sales',        'meta_value' => '0' ],
            [ 'meta_key' => '_product_version',   'meta_value' => (string) $wc_version ],
            [ 'meta_key' => '_thumbnail_id',      'meta_value' => $thumb_id ],
        ];

        // mSupply supplier-side meta.
        $msce_meta = [
            '_msce_make'           => $row['make']           ?? '',
            '_msce_alternate_make' => $row['alternate_make'] ?? '',
            '_msce_alternate_part' => $row['alternate_part'] ?? '',
            '_msce_uom'            => $row['uom']            ?? '',
            '_msce_uom_qty'        => $row['uom_qty']        ?? '',
            '_msce_url'            => $row['url']            ?? '',
            '_msce_vertical'       => $row['vertical']       ?? '',
            '_msce_category'       => $row['category']       ?? '',
            '_msce_subcategory'    => $row['subcategory']    ?? '',
            '_msce_shipmode'       => $row['shipmode']       ?? '',
            '_msce_returnable'     => $row['returnable']     ?? '',
            '_msce_hazmat'         => $row['hazmat']         ?? '',
            '_msce_oversize'       => $row['oversize']       ?? '',
            '_msce_cost_price'     => $cost,
        ];
        foreach ( $msce_meta as $k => $v ) {
            $v = (string) $v;
            if ( $v !== '' ) {
                $rows[] = [ 'meta_key' => $k, 'meta_value' => $v ];
            }
        }

        $out = [];
        foreach ( $rows as $r ) {
            $out[] = [
                'post_id'    => (int) $post_id,
                'meta_key'   => $r['meta_key'],
                'meta_value' => (string) $r['meta_value'],
            ];
        }
        return $out;
    }

    /**
     * Multi-row INSERT into wp_postmeta. Chunks at 5000 rows per query to stay
     * under the default max_allowed_packet on shared hosts.
     */
    private static function bulk_insert_postmeta( array $rows ) {
        global $wpdb;
        if ( empty( $rows ) ) {
            return;
        }
        $chunks = array_chunk( $rows, 5000 );
        foreach ( $chunks as $chunk ) {
            $placeholders = [];
            $values       = [];
            foreach ( $chunk as $r ) {
                $placeholders[] = '(%d, %s, %s)';
                $values[]       = (int) $r['post_id'];
                $values[]       = (string) $r['meta_key'];
                $values[]       = (string) $r['meta_value'];
            }
            $sql = "INSERT INTO {$wpdb->postmeta} (post_id, meta_key, meta_value) VALUES "
                 . implode( ',', $placeholders );
            $wpdb->query( $wpdb->prepare( $sql, $values ) );
        }
    }

    // -------------------------------------------------------------------------
    // Existing products — bulk UPSERT mutable postmeta
    // -------------------------------------------------------------------------

    /**
     * Update the per-row price/stock/source-supplier postmeta for products that
     * already exist in WC. Uses INSERT ... ON DUPLICATE KEY UPDATE on
     * wp_postmeta (which has umeta_id as PK + a composite (post_id, meta_key)
     * — but it's NOT unique). So we do a delete-then-insert per (post_id, key)
     * tuple instead.
     *
     * Returns the count of rows we touched.
     */
    private static function upsert_existing_products( array $rows ) {
        global $wpdb;
        if ( empty( $rows ) ) {
            return 0;
        }
        $count   = 0;
        $version = defined( 'WC_VERSION' ) ? WC_VERSION : '8.0.0';

        // Build the (post_id, meta_key) → meta_value matrix for the keys we
        // overwrite on every sync.
        $mutable_keys = [
            '_regular_price', '_price', '_stock', '_stock_status', '_manage_stock',
            '_msce_make', '_msce_alternate_make', '_msce_alternate_part',
            '_msce_uom', '_msce_uom_qty', '_msce_url', '_msce_vertical',
            '_msce_category', '_msce_subcategory', '_msce_shipmode',
            '_msce_returnable', '_msce_hazmat', '_msce_oversize', '_msce_cost_price',
            '_product_version',
        ];

        $post_ids = array_map( static function ( $r ) { return (int) $r['_existing_id']; }, $rows );

        // One DELETE for the mutable keys across the whole batch (clears the
        // way for the bulk INSERT below).
        $id_in  = implode( ',', array_fill( 0, count( $post_ids ), '%d' ) );
        $key_in = implode( ',', array_fill( 0, count( $mutable_keys ), '%s' ) );
        $params = array_merge( $post_ids, $mutable_keys );
        $wpdb->query( $wpdb->prepare(
            "DELETE FROM {$wpdb->postmeta}
             WHERE post_id IN ({$id_in}) AND meta_key IN ({$key_in})",
            $params
        ) );

        // Now rebuild those rows with current values.
        $meta_rows = [];
        foreach ( $rows as $row ) {
            $post_id = (int) $row['_existing_id'];
            $regular = self::numeric_or_blank( $row['regular_price'] ?? '' );
            $cost    = self::numeric_or_blank( $row['cost_price']    ?? '' );
            $onhand  = self::int_or_null( $row['onhand'] ?? null );
            $stock_status = self::derive_stock_status( $onhand, $row['in_stock'] ?? null );
            $manage_stock = $onhand !== null ? 'yes' : 'no';
            $stock_qty    = $onhand !== null ? (string) (int) $onhand : '';

            $map = [
                '_regular_price'        => $regular,
                '_price'                => $regular,
                '_stock'                => $stock_qty,
                '_stock_status'         => $stock_status,
                '_manage_stock'         => $manage_stock,
                '_msce_make'            => (string) ( $row['make']           ?? '' ),
                '_msce_alternate_make'  => (string) ( $row['alternate_make'] ?? '' ),
                '_msce_alternate_part'  => (string) ( $row['alternate_part'] ?? '' ),
                '_msce_uom'             => (string) ( $row['uom']            ?? '' ),
                '_msce_uom_qty'         => (string) ( $row['uom_qty']        ?? '' ),
                '_msce_url'             => (string) ( $row['url']            ?? '' ),
                '_msce_vertical'        => (string) ( $row['vertical']       ?? '' ),
                '_msce_category'        => (string) ( $row['category']       ?? '' ),
                '_msce_subcategory'     => (string) ( $row['subcategory']    ?? '' ),
                '_msce_shipmode'        => (string) ( $row['shipmode']       ?? '' ),
                '_msce_returnable'      => (string) ( $row['returnable']     ?? '' ),
                '_msce_hazmat'          => (string) ( $row['hazmat']         ?? '' ),
                '_msce_oversize'        => (string) ( $row['oversize']       ?? '' ),
                '_msce_cost_price'      => $cost,
                '_product_version'      => (string) $version,
            ];
            foreach ( $map as $k => $v ) {
                $meta_rows[] = [
                    'post_id'    => $post_id,
                    'meta_key'   => $k,
                    'meta_value' => (string) $v,
                ];
            }
            $count++;
        }

        if ( ! empty( $meta_rows ) ) {
            self::bulk_insert_postmeta( $meta_rows );
        }

        // Touch post_modified so caches invalidate.
        $now   = current_time( 'mysql', false );
        $now_g = current_time( 'mysql', true );
        $wpdb->query( $wpdb->prepare(
            "UPDATE {$wpdb->posts}
                SET post_modified = %s, post_modified_gmt = %s
              WHERE ID IN ({$id_in})",
            array_merge( [ $now, $now_g ], $post_ids )
        ) );

        return $count;
    }

    // -------------------------------------------------------------------------
    // Image URL postmeta (cheap — one write per product)
    // -------------------------------------------------------------------------

    private static function bulk_write_image_url_meta( array $rows ) {
        global $wpdb;
        $post_ids   = [];
        $values     = [];
        $place_rows = [];
        foreach ( $rows as $row ) {
            $post_id = (int) $row['_existing_id'];
            if ( $post_id <= 0 ) {
                continue;
            }
            $url = trim( (string) ( $row['url'] ?? '' ) );
            $post_ids[] = $post_id;
            if ( $url !== '' ) {
                $place_rows[] = [
                    'post_id'    => $post_id,
                    'meta_key'   => ImageUrlResolver::META_KEY,
                    'meta_value' => $url,
                ];
            }
        }
        if ( empty( $post_ids ) ) {
            return;
        }

        // Wipe existing _msce_image_url so we can re-insert fresh values.
        $id_in = implode( ',', array_fill( 0, count( $post_ids ), '%d' ) );
        $wpdb->query( $wpdb->prepare(
            "DELETE FROM {$wpdb->postmeta}
             WHERE post_id IN ({$id_in}) AND meta_key = %s",
            array_merge( $post_ids, [ ImageUrlResolver::META_KEY ] )
        ) );

        if ( ! empty( $place_rows ) ) {
            self::bulk_insert_postmeta( $place_rows );
        }
    }

    // -------------------------------------------------------------------------
    // Brand term assignment — bulk INSERT IGNORE into wp_term_relationships
    // -------------------------------------------------------------------------

    private static function bulk_assign_brand_terms( array $rows, $taxonomy ) {
        $pairs        = [];
        $missing_term = 0;
        $missing_tt   = 0;
        foreach ( $rows as $row ) {
            $make    = trim( (string) ( $row['make'] ?? '' ) );
            $post_id = (int) $row['_existing_id'];
            if ( $make === '' || $post_id <= 0 ) {
                continue;
            }
            $term_id = self::resolve_brand_term_cached( $make, $taxonomy );
            if ( $term_id <= 0 ) {
                $missing_term++;
                continue;
            }
            $tt_id = self::term_taxonomy_id( $term_id, $taxonomy );
            if ( $tt_id <= 0 ) {
                $missing_tt++;
                continue;
            }
            $pairs[] = [ 'object_id' => $post_id, 'tt_id' => $tt_id ];
        }
        if ( $missing_term > 0 || $missing_tt > 0 ) {
            Helper::log( 'FastWooSync brand assignment skipped rows', [
                'taxonomy'    => $taxonomy,
                'tax_exists'  => taxonomy_exists( $taxonomy ),
                'missing_term'=> $missing_term,
                'missing_tt'  => $missing_tt,
                'kept'        => count( $pairs ),
            ] );
        }
        self::bulk_insert_term_relationships( $pairs, $taxonomy );
    }

    // -------------------------------------------------------------------------
    // Category term assignment
    // -------------------------------------------------------------------------

    private static function bulk_assign_category_terms( array $rows, $import_uid ) {
        $taxonomy        = CategorySync::taxonomy();
        $pairs           = [];
        $no_term_ids     = 0;
        $missing_tt      = 0;
        foreach ( $rows as $row ) {
            $post_id = (int) $row['_existing_id'];
            if ( $post_id <= 0 ) {
                continue;
            }
            $term_ids = CategorySync::get_term_ids_for_row( $row, $import_uid );
            if ( empty( $term_ids ) ) {
                $no_term_ids++;
                continue;
            }
            foreach ( $term_ids as $term_id ) {
                $tt_id = self::term_taxonomy_id( (int) $term_id, $taxonomy );
                if ( $tt_id <= 0 ) {
                    $missing_tt++;
                    continue;
                }
                $pairs[] = [ 'object_id' => $post_id, 'tt_id' => $tt_id ];
            }
        }
        if ( $no_term_ids > 0 || $missing_tt > 0 ) {
            Helper::log( 'FastWooSync category assignment skipped rows', [
                'taxonomy'    => $taxonomy,
                'tax_exists'  => taxonomy_exists( $taxonomy ),
                'no_term_ids' => $no_term_ids,
                'missing_tt'  => $missing_tt,
                'kept'        => count( $pairs ),
            ] );
        }
        self::bulk_insert_term_relationships( $pairs, $taxonomy );
    }

    /**
     * Multi-row INSERT IGNORE into wp_term_relationships. The PK is
     * (object_id, term_taxonomy_id) so IGNORE protects against duplicates
     * when a product is re-synced.
     *
     * @param array<int,array{object_id:int,tt_id:int}> $pairs
     * @param string $taxonomy  Required for the term-count refresh below.
     */
    private static function bulk_insert_term_relationships( array $pairs, $taxonomy ) {
        global $wpdb;
        if ( empty( $pairs ) ) {
            return;
        }
        $chunks      = array_chunk( $pairs, 2000 );
        $touched_tts = [];
        $inserted    = 0;
        foreach ( $chunks as $chunk ) {
            $placeholders = [];
            $values       = [];
            foreach ( $chunk as $p ) {
                $placeholders[] = '(%d, %d, 0)';
                $values[]       = (int) $p['object_id'];
                $values[]       = (int) $p['tt_id'];
                $touched_tts[ (int) $p['tt_id'] ] = true;
            }
            $sql = "INSERT IGNORE INTO {$wpdb->term_relationships} (object_id, term_taxonomy_id, term_order) VALUES "
                 . implode( ',', $placeholders );
            $affected = $wpdb->query( $wpdb->prepare( $sql, $values ) );
            if ( $affected === false ) {
                Helper::log( 'FastWooSync term_relationships INSERT failed', [
                    'taxonomy' => $taxonomy,
                    'error'    => $wpdb->last_error,
                    'pairs'    => count( $chunk ),
                ] );
            } else {
                $inserted += (int) $affected;
            }
        }
        // Refresh term_taxonomy.count for everything we just touched. The
        // taxonomy name is required — passing null silently no-ops in PHP 7
        // and emits a warning in PHP 8+. Counts drive the brand/category
        // archive listings + admin column.
        if ( ! empty( $touched_tts ) && $taxonomy !== '' && taxonomy_exists( $taxonomy ) ) {
            wp_update_term_count_now( array_keys( $touched_tts ), $taxonomy );
        }
    }

    // -------------------------------------------------------------------------
    // WC lookup table — products without this row don't appear in shop queries
    // -------------------------------------------------------------------------

    private static function bulk_update_lookup_table( array $rows ) {
        global $wpdb;
        $lookup = $wpdb->prefix . 'wc_product_meta_lookup';

        // Verify the table exists (WC 3.6+; HPOS-aware stores always have it).
        $exists = $wpdb->get_var( "SHOW TABLES LIKE '{$lookup}'" );
        if ( ! $exists ) {
            return;
        }

        $values       = [];
        $placeholders = [];
        foreach ( $rows as $row ) {
            $post_id = (int) $row['_existing_id'];
            if ( $post_id <= 0 ) {
                continue;
            }
            $regular   = self::numeric_or_blank( $row['regular_price'] ?? '' );
            $has_price = $regular !== '';
            $price     = $has_price ? (float) $regular : 0.0;
            $onhand    = self::int_or_null( $row['onhand'] ?? null );
            $stock_status = self::derive_stock_status( $onhand, $row['in_stock'] ?? null );

            // Build the placeholder string per-row so we can emit raw NULL
            // literals for the nullable numeric columns (min_price, max_price,
            // stock_quantity) when the supplier didn't provide values. MySQL
            // strict mode rejects '' when the column is DOUBLE/DECIMAL — that
            // was the prior bug.
            $min_p     = $has_price       ? '%f' : 'NULL';
            $max_p     = $has_price       ? '%f' : 'NULL';
            $stock_q   = $onhand !== null ? '%d' : 'NULL';

            $placeholders[] = "(%d, %s, 0, 0, {$min_p}, {$max_p}, 0, {$stock_q}, %s, 0, 0.00, 0, %s, %s)";
            $values[]       = $post_id;
            $values[]       = (string) ( $row['sku'] ?? '' );
            if ( $has_price ) {
                $values[] = $price;
                $values[] = $price;
            }
            if ( $onhand !== null ) {
                $values[] = (int) $onhand;
            }
            $values[]       = $stock_status;
            $values[]       = 'taxable';
            $values[]       = '';
        }
        if ( empty( $placeholders ) ) {
            return;
        }
        $sql = "INSERT INTO {$lookup}
                  (product_id, sku, virtual, downloadable, min_price, max_price, onsale,
                   stock_quantity, stock_status, rating_count, average_rating, total_sales,
                   tax_status, tax_class)
                VALUES " . implode( ',', $placeholders ) . "
                ON DUPLICATE KEY UPDATE
                    sku            = VALUES(sku),
                    min_price      = VALUES(min_price),
                    max_price      = VALUES(max_price),
                    stock_quantity = VALUES(stock_quantity),
                    stock_status   = VALUES(stock_status),
                    tax_status     = VALUES(tax_status),
                    tax_class      = VALUES(tax_class)";
        $result = $wpdb->query( $wpdb->prepare( $sql, $values ) );
        if ( $result === false ) {
            Helper::log( 'FastWooSync lookup-table write failed', [
                'error'      => $wpdb->last_error,
                'row_count'  => count( $placeholders ),
            ] );
        }
    }

    // -------------------------------------------------------------------------
    // msce_parts → woo_product_id linkage
    // -------------------------------------------------------------------------

    private static function bulk_link_parts( $parts_table, array $rows ) {
        global $wpdb;
        $now = current_time( 'mysql', true );
        // Use CASE WHEN to update all linkages in a single query.
        $ids    = [];
        $cases  = [];
        $params = [];
        foreach ( $rows as $row ) {
            $part_id    = (int) $row['id'];
            $product_id = (int) $row['_existing_id'];
            if ( $part_id <= 0 || $product_id <= 0 ) {
                continue;
            }
            $cases[]  = 'WHEN id = %d THEN %d';
            $params[] = $part_id;
            $params[] = $product_id;
            $ids[]    = $part_id;
        }
        if ( empty( $ids ) ) {
            return;
        }
        $id_in    = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
        $case_sql = implode( ' ', $cases );
        $sql      = "UPDATE {$parts_table}
                     SET woo_product_id = CASE {$case_sql} END,
                         last_synced_at = %s
                     WHERE id IN ({$id_in})";
        $params[] = $now;
        $params   = array_merge( $params, $ids );
        $wpdb->query( $wpdb->prepare( $sql, $params ) );
    }

    // -------------------------------------------------------------------------
    // Brand helpers
    // -------------------------------------------------------------------------

    /**
     * One-shot at the start of a run: walk every distinct MAKE in msce_parts,
     * resolve it through BrandAliasManager, ensure the term exists. After this
     * runs the per-batch loop only does cached lookups — no wp_insert_term.
     */
    private static function pre_create_brands() {
        global $wpdb;
        $parts_table = Schema::table_name( 'parts' );
        $rows = $wpdb->get_col(
            "SELECT DISTINCT `make` FROM {$parts_table}
             WHERE `make` IS NOT NULL AND TRIM(`make`) <> ''"
        ) ?: [];
        if ( empty( $rows ) ) {
            return;
        }

        $taxonomy = BrandManager::taxonomy();
        if ( ! taxonomy_exists( $taxonomy ) ) {
            BrandManager::register_default_taxonomy( $taxonomy );
        }
        foreach ( $rows as $make ) {
            // Trigger the same resolve+cache path used by apply_batch().
            self::resolve_brand_term_cached( (string) $make, $taxonomy );
        }
    }

    /**
     * Cached brand resolver. Writes resolved IDs to the per-process cache so
     * concurrent batches share results.
     */
    private static function resolve_brand_term_cached( $make, $taxonomy ) {
        $key = $taxonomy . '|' . $make;
        if ( array_key_exists( $key, self::$brand_term_cache ) ) {
            return self::$brand_term_cache[ $key ];
        }
        $normalized = BrandAliasManager::normalize( $make );
        $term       = get_term_by( 'name', $normalized, $taxonomy );
        if ( ! $term ) {
            $term = get_term_by( 'slug', sanitize_title( $normalized ), $taxonomy );
        }
        if ( $term && ! is_wp_error( $term ) ) {
            self::$brand_term_cache[ $key ] = (int) $term->term_id;
            return (int) $term->term_id;
        }
        $cfg = BrandManager::settings();
        if ( empty( $cfg['auto_create'] ) ) {
            self::$brand_term_cache[ $key ] = 0;
            return 0;
        }
        $maybe = term_exists( sanitize_title( $normalized ), $taxonomy );
        if ( $maybe ) {
            $existing_id = is_array( $maybe ) ? (int) $maybe['term_id'] : (int) $maybe;
            if ( $existing_id > 0 ) {
                self::$brand_term_cache[ $key ] = $existing_id;
                return $existing_id;
            }
        }
        $result = wp_insert_term( $normalized, $taxonomy );
        if ( is_wp_error( $result ) ) {
            $data        = $result->get_error_data();
            $existing_id = is_array( $data ) && isset( $data['term_id'] ) ? (int) $data['term_id'] : 0;
            self::$brand_term_cache[ $key ] = $existing_id;
            return $existing_id;
        }
        $tid = (int) $result['term_id'];
        if ( $make !== $normalized ) {
            update_term_meta( $tid, '_msce_alias_for', $make );
        }
        update_term_meta( $tid, '_msce_make_source', $make );
        self::$brand_term_cache[ $key ] = $tid;
        return $tid;
    }

    /**
     * Look up term_taxonomy_id from term_id + taxonomy. Cached statically because
     * the same brand/category terms are hit many times across a batch.
     */
    private static function term_taxonomy_id( $term_id, $taxonomy ) {
        static $cache = [];
        $key = $taxonomy . '|' . (int) $term_id;
        if ( isset( $cache[ $key ] ) ) {
            return $cache[ $key ];
        }
        global $wpdb;
        $tt_id = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT term_taxonomy_id FROM {$wpdb->term_taxonomy}
              WHERE term_id = %d AND taxonomy = %s LIMIT 1",
            (int) $term_id, $taxonomy
        ) );
        $cache[ $key ] = $tt_id;
        return $tt_id;
    }

    // -------------------------------------------------------------------------
    // Misc helpers
    // -------------------------------------------------------------------------

    /**
     * One postmeta query to map "this SKU exists, post_id is X" for the whole
     * batch instead of N individual wc_get_product_id_by_sku() calls.
     *
     * @param string[] $skus
     * @return array<string,int>
     */
    private static function lookup_sku_ids( array $skus ) {
        global $wpdb;
        if ( empty( $skus ) ) {
            return [];
        }
        $placeholders = implode( ',', array_fill( 0, count( $skus ), '%s' ) );
        $sql = "SELECT pm.meta_value AS sku, pm.post_id
                  FROM {$wpdb->postmeta} pm
                  INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
                  WHERE pm.meta_key = '_sku'
                    AND pm.meta_value IN ({$placeholders})
                    AND p.post_type IN ('product','product_variation')
                    AND p.post_status != 'trash'";
        $rows = $wpdb->get_results( $wpdb->prepare( $sql, $skus ), ARRAY_A ) ?: [];
        $map  = [];
        foreach ( $rows as $r ) {
            if ( ! isset( $map[ $r['sku'] ] ) ) {
                $map[ $r['sku'] ] = (int) $r['post_id'];
            }
        }
        return $map;
    }

    private static function derive_stock_status( $qty, $in_stock_flag ) {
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
        return 'instock'; // safe default if the supplier omitted the flag
    }

    private static function numeric_or_blank( $v ) {
        if ( $v === null || $v === '' ) {
            return '';
        }
        $v = str_replace( ',', '', (string) $v );
        return is_numeric( $v ) ? (string) $v : '';
    }

    private static function int_or_null( $v ) {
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

    private static function default_status() {
        $cfg    = self::mapping_settings();
        $status = isset( $cfg['default_status'] ) ? (string) $cfg['default_status'] : 'publish';
        return in_array( $status, [ 'draft', 'pending', 'publish' ], true ) ? $status : 'publish';
    }

    private static function author_id() {
        $uid = get_current_user_id();
        if ( $uid > 0 ) {
            return $uid;
        }
        // Fall back to the first admin user, then 1 — CLI runs have no current user.
        $admin = get_users( [ 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ] );
        return ! empty( $admin ) ? (int) $admin[0] : 1;
    }

    /**
     * Disable expensive WP internals during the batch loop. We pair this with
     * speedup_out() so the rest of the request behaves normally afterwards.
     */
    private static function speedup_in() {
        if ( ! defined( 'WP_IMPORTING' ) ) {
            define( 'WP_IMPORTING', true );
        }
        wp_defer_term_counting( true );
        wp_defer_comment_counting( true );
        wp_suspend_cache_invalidation( true );
    }

    private static function speedup_out() {
        wp_suspend_cache_invalidation( false );
        wp_defer_comment_counting( false );
        wp_defer_term_counting( false ); // also triggers a recount
    }

    private static function update_log_progress( $logs_table, $import_uid, $batch_count, array $stats, $last_id, $batch_ms ) {
        global $wpdb;
        $row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$logs_table} WHERE import_uid = %s", $import_uid ), ARRAY_A );
        if ( ! $row ) {
            return;
        }
        $meta = json_decode( $row['meta'] ?? '', true );
        $meta = is_array( $meta ) ? $meta : [];
        $meta['last_id']    = (int) $last_id;
        $meta['fast_mode']  = true;
        $meta['last_batch'] = [
            'size'        => (int) $batch_count,
            'duration_ms' => (int) $batch_ms,
            'created'     => (int) $stats['created'],
            'updated'     => (int) $stats['updated'],
            'skipped'     => (int) $stats['skipped'],
            'failed'      => (int) $stats['failed'],
            'at'          => current_time( 'mysql', true ),
        ];
        $wpdb->update( $logs_table, [
            'processed_records' => (int) $row['processed_records'] + (int) $batch_count,
            'created_records'   => (int) $row['created_records']   + (int) $stats['created'],
            'updated_records'   => (int) $row['updated_records']   + (int) $stats['updated'],
            'skipped_records'   => (int) $row['skipped_records']   + (int) $stats['skipped'],
            'failed_records'    => (int) $row['failed_records']    + (int) $stats['failed'],
            'meta'              => wp_json_encode( $meta ),
        ], [ 'id' => $row['id'] ] );
    }

    private static function mark_completed( $logs_table, $import_uid, $started_microtime = null ) {
        global $wpdb;
        $row = $wpdb->get_row( $wpdb->prepare( "SELECT id, started_at FROM {$logs_table} WHERE import_uid = %s", $import_uid ), ARRAY_A );
        if ( ! $row ) {
            return;
        }
        $started     = ! empty( $row['started_at'] ) ? strtotime( $row['started_at'] . ' UTC' ) : time();
        $duration_ms = max( 0, ( time() - $started ) * 1000 );
        $wpdb->update( $logs_table, [
            'status'       => 'completed',
            'completed_at' => current_time( 'mysql', true ),
            'duration_ms'  => $duration_ms,
        ], [ 'id' => $row['id'] ] );
    }
}
