<?php
/**
 * @package MSCE
 */

namespace MSCE\Brands;

use MSCE\Database\Schema;
use MSCE\Helpers\Helper;
use MSCE\Helpers\Lock;
use MSCE\Queues\Queue;

defined( 'ABSPATH' ) || exit;

/**
 * Orchestrates brand extraction → taxonomy creation → image assignment.
 *
 * Uses msce_import_logs (import_type = 'brand_sync') for progress tracking
 * so the same status-poll + console-log UI used for price imports and WC
 * sync also works for brand syncs.
 */
final class BrandManager {

    const IMPORT_TYPE  = 'brand_sync';
    // Per-batch brand count. Lower than the price-file batch because each brand
    // now does: HTTP fetch of the supplier logo, write to plugin cache, copy
    // into uploads/, wp_insert_attachment, and wp_generate_attachment_metadata
    // (which may run GD/Imagick). 10 fits comfortably inside the 30s PHP limit
    // on most shared hosts; admins can raise it in Settings → Brands.
    const DEFAULT_BATCH = 10;

    public static function start( array $args = [] ) {
        global $wpdb;
        $logs_table = Schema::table_name( 'import_logs' );

        // Auto-recover crashed/stuck runs so the single-run guard doesn't block
        // every subsequent sync after a worker death or PHP timeout.
        self::reclaim_stale_runs( $logs_table, self::IMPORT_TYPE );

        // Single-run guard — avoid two brand_sync runs racing on wp_insert_term.
        $active = $wpdb->get_var( $wpdb->prepare(
            "SELECT import_uid FROM {$logs_table}
             WHERE import_type = %s AND status IN ('queued','processing')
             ORDER BY id DESC LIMIT 1",
            self::IMPORT_TYPE
        ) );
        if ( $active ) {
            if ( ! empty( $args['from_auto'] ) ) {
                Helper::log( 'Skipping auto brand sync — another run is in progress', [ 'active_uid' => $active ] );
                return $active;
            }
            throw new \RuntimeException( sprintf(
                /* translators: %s: import_uid currently in flight */
                __( 'A brand sync is already running (%s).', 'msupply-commerce-engine' ),
                $active
            ) );
        }

        $total = BrandImporter::count_unique_makes();
        if ( $total === 0 ) {
            throw new \RuntimeException( __( 'No brands found in msce_parts. Import a supplier price file first.', 'msupply-commerce-engine' ) );
        }

        $taxonomy   = self::taxonomy();
        $import_uid = Helper::uuid();
        $meta       = [
            'taxonomy'   => $taxonomy,
            'after_make' => '',
        ];

        $wpdb->insert( $logs_table, [
            'import_uid'    => $import_uid,
            'import_type'   => self::IMPORT_TYPE,
            'source'        => isset( $args['source'] ) ? (string) $args['source'] : 'manual',
            'file_name'     => 'brand_sync',
            'file_size'     => 0,
            'total_records' => $total,
            'status'        => 'queued',
            'started_by'    => get_current_user_id(),
            'started_at'    => current_time( 'mysql', true ),
            'meta'          => wp_json_encode( $meta ),
        ] );

        Queue::enqueue( 'brands.sync_batch', [ 'import_uid' => $import_uid ], [
            'group'     => 'brand_sync',
            'reference' => $import_uid,
            'priority'  => 15,
        ] );

        return $import_uid;
    }

    public static function process_batch( array $payload ) {
        $import_uid = isset( $payload['import_uid'] ) ? (string) $payload['import_uid'] : '';
        if ( $import_uid === '' ) {
            throw new \RuntimeException( 'Missing import_uid.' );
        }

        if ( ! Lock::acquire( 'brand_sync_' . $import_uid, 0 ) ) {
            return;
        }

        try {
            global $wpdb;
            $logs_table = Schema::table_name( 'import_logs' );
            $row        = $wpdb->get_row(
                $wpdb->prepare( "SELECT * FROM {$logs_table} WHERE import_uid = %s", $import_uid ),
                ARRAY_A
            );
            if ( ! $row || $row['import_type'] !== self::IMPORT_TYPE ) {
                throw new \RuntimeException( 'Brand sync record not found: ' . $import_uid );
            }
            if ( in_array( $row['status'], [ 'completed', 'failed', 'cancelled' ], true ) ) {
                return;
            }

            $meta       = json_decode( $row['meta'] ?? '', true );
            $meta       = is_array( $meta ) ? $meta : [];
            $after_make = isset( $meta['after_make'] ) ? (string) $meta['after_make'] : '';

            $makes = BrandImporter::unique_makes_after( $after_make, self::batch_size() );
            if ( empty( $makes ) ) {
                self::mark_completed( $import_uid );
                return;
            }

            if ( $row['status'] !== 'processing' ) {
                $wpdb->update( $logs_table, [ 'status' => 'processing' ], [ 'id' => $row['id'] ] );
            }

            $stats = self::process_makes( $makes, $import_uid );

            $meta['after_make'] = end( $makes );
            $wpdb->update( $logs_table, [
                'processed_records' => (int) $row['processed_records'] + count( $makes ),
                'created_records'   => (int) $row['created_records']   + $stats['created'],
                'updated_records'   => (int) $row['updated_records']   + $stats['updated'],
                'skipped_records'   => (int) $row['skipped_records']   + $stats['skipped'],
                'failed_records'    => (int) $row['failed_records']    + $stats['failed'],
                'meta'              => wp_json_encode( $meta ),
            ], [ 'id' => $row['id'] ] );

            if ( count( $makes ) < self::batch_size() ) {
                self::mark_completed( $import_uid );
            } else {
                Queue::enqueue( 'brands.sync_batch', [ 'import_uid' => $import_uid ], [
                    'group'     => 'brand_sync',
                    'reference' => $import_uid,
                    'priority'  => 15,
                ] );
            }
        } finally {
            Lock::release( 'brand_sync_' . $import_uid );
        }
    }

    /**
     * Optionally fired when a price import completes. Honors the
     * `auto_sync_on_import` setting; otherwise no-op.
     */
    /**
     * Mark queued/processing brand_sync runs as failed if no batch progress has
     * happened within the staleness threshold. Same recovery pattern as
     * FastWooSync::reclaim_stale_runs so behaviour is consistent across modules.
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
                    'Auto-reclaimed: no batch progress for %d+ minutes.',
                    (int) $threshold_minutes
                ),
            ], [ 'id' => (int) $row['id'] ] );
            Helper::log( 'Reclaimed stale brand sync run', [
                'import_uid' => $row['import_uid'],
            ] );
            $reclaimed++;
        }
        return $reclaimed;
    }

    public static function on_import_completed( $import_uid, $import_type ) {
        if ( $import_type !== 'price' ) {
            return;
        }
        $cfg = self::settings();
        if ( empty( $cfg['auto_sync_on_import'] ) ) {
            return;
        }
        try {
            self::start( [ 'source' => 'auto_after_import', 'from_auto' => true ] );
        } catch ( \Throwable $e ) {
            Helper::log( 'Auto brand sync failed to start', [ 'error' => $e->getMessage() ] );
        }
    }

    /** Merge with defaults so fresh installs don't silently disable auto-sync. */
    public static function settings() {
        return wp_parse_args( get_option( 'msce_settings_brands', [] ), self::default_settings() );
    }

    public static function default_settings() {
        // Defaults align with the new brand-image flow: brand TERMS get
        // auto-created on import so admin can attach a logo via the upload
        // UI. Supplier IMAGE fetch is OFF — the legacy keys (sync_images /
        // template_path / use_placeholder) survive as zero-valued defaults
        // only so back-compat reads don't break; they're no longer in the
        // BrandsTab UI.
        return [
            'taxonomy'            => 'product_brand',
            'auto_create'         => 1,
            'sync_images'         => 0,
            'use_placeholder'     => 0,
            'auto_sync_on_import' => 1,
            'template_path'       => '',
            'aliases'             => '',
            'batch_size'          => self::DEFAULT_BATCH,
        ];
    }

    /**
     * @return array{created:int,updated:int,skipped:int,failed:int}
     */
    private static function process_makes( array $makes, $import_uid ) {
        $stats       = [ 'created' => 0, 'updated' => 0, 'skipped' => 0, 'failed' => 0 ];
        $cfg         = self::settings();
        $auto_create = ! empty( $cfg['auto_create'] );
        $taxonomy    = self::taxonomy();

        if ( $auto_create && ! taxonomy_exists( $taxonomy ) ) {
            self::register_default_taxonomy( $taxonomy );
        }

        // No supplier image fetch and no plugin upload UI — brand images are
        // managed via WP's native brand-edit screen (Products → Brands →
        // upload Brand Logo / Banner / Thumbnail). Terms without an admin
        // upload render an auto-generated placeholder, served by
        // MSCE\Products\ImageUrlResolver::filter_term_thumbnail_meta. This
        // loop only creates / counts brand terms.
        foreach ( $makes as $make ) {
            $original   = trim( (string) $make );
            $normalized = BrandAliasManager::normalize( $original );

            try {
                $term_info = self::get_or_create_term( $normalized, $taxonomy, $auto_create, $original, $import_uid );
                if ( ! $term_info ) {
                    $stats['skipped']++;
                    continue;
                }
                $created = ! empty( $term_info['created'] );
                if ( $created ) {
                    $stats['created']++;
                } else {
                    $stats['skipped']++;
                }
            } catch ( \Throwable $e ) {
                $stats['failed']++;
                BrandLogger::log( $original, BrandLogger::STATUS_FAILED, [
                    'import_uid'      => $import_uid,
                    'normalized_name' => $normalized,
                    'taxonomy'        => $taxonomy,
                    'error_message'   => $e->getMessage(),
                ] );
            }
        }

        return $stats;
    }

    /**
     * @return array{term_id:int,created:bool}|null
     */
    /**
     * Find an existing brand term or create one.
     *
     * Duplicate-prevention layers (each is a strict superset of the next):
     *   1. `get_term_by( 'name' )` — case-insensitive under the default MySQL collation.
     *   2. `get_term_by( 'slug' )` — catches case variants since slug = sanitize_title(name).
     *   3. `term_exists()` immediately before insert — catches the case where another
     *      worker created the term between our find and our insert.
     *   4. Race recovery on `wp_insert_term`'s `term_exists` WP_Error — WP attaches the
     *      existing term_id to error_data.
     */
    private static function get_or_create_term( $name, $taxonomy, $auto_create, $original_make, $import_uid ) {
        if ( $name === '' || ! taxonomy_exists( $taxonomy ) ) {
            return null;
        }

        // (1) + (2) Look up existing term by name or slug.
        $term = get_term_by( 'name', $name, $taxonomy );
        if ( ! $term ) {
            $term = get_term_by( 'slug', sanitize_title( $name ), $taxonomy );
        }
        if ( $term && ! is_wp_error( $term ) ) {
            BrandLogger::log( $name, BrandLogger::STATUS_EXISTING, [
                'import_uid'      => $import_uid,
                'normalized_name' => $name,
                'taxonomy'        => $taxonomy,
                'term_id'         => $term->term_id,
            ] );
            return [ 'term_id' => (int) $term->term_id, 'created' => false ];
        }

        if ( ! $auto_create ) {
            return null;
        }

        // (3) Final-instant check via term_exists — another worker may have just inserted
        // the same term between our get_term_by call and now.
        $maybe = term_exists( sanitize_title( $name ), $taxonomy );
        if ( $maybe ) {
            $existing_id = is_array( $maybe ) ? (int) $maybe['term_id'] : (int) $maybe;
            if ( $existing_id > 0 ) {
                BrandLogger::log( $name, BrandLogger::STATUS_EXISTING, [
                    'import_uid'      => $import_uid,
                    'normalized_name' => $name,
                    'taxonomy'        => $taxonomy,
                    'term_id'         => $existing_id,
                    'error_message'   => 'Resolved via term_exists right before insert',
                ] );
                return [ 'term_id' => $existing_id, 'created' => false ];
            }
        }

        $result = wp_insert_term( $name, $taxonomy );
        if ( is_wp_error( $result ) ) {
            // (4) Race recovery — WP returns the existing term_id in error_data.
            $data        = $result->get_error_data();
            $existing_id = 0;
            if ( is_array( $data ) && isset( $data['term_id'] ) ) {
                $existing_id = (int) $data['term_id'];
            } elseif ( is_numeric( $data ) ) {
                $existing_id = (int) $data;
            }
            if ( $existing_id > 0 ) {
                BrandLogger::log( $name, BrandLogger::STATUS_EXISTING, [
                    'import_uid'      => $import_uid,
                    'normalized_name' => $name,
                    'taxonomy'        => $taxonomy,
                    'term_id'         => $existing_id,
                    'error_message'   => 'Term existed at insert time (race resolved)',
                ] );
                return [ 'term_id' => $existing_id, 'created' => false ];
            }
            throw new \RuntimeException( $result->get_error_message() );
        }

        if ( $original_make !== '' && $original_make !== $name ) {
            update_term_meta( (int) $result['term_id'], '_msce_alias_for', $original_make );
        }
        update_term_meta( (int) $result['term_id'], '_msce_make_source', $original_make );

        BrandLogger::log( $name, BrandLogger::STATUS_CREATED, [
            'import_uid'      => $import_uid,
            'normalized_name' => $name,
            'taxonomy'        => $taxonomy,
            'term_id'         => (int) $result['term_id'],
        ] );

        return [ 'term_id' => (int) $result['term_id'], 'created' => true ];
    }

    // Brand-image fetching, placeholder assignment, and plugin upload flow
    // were all removed. Brand images are now managed via WP's native
    // brand-edit screen; un-uploaded brand terms render a placeholder
    // dynamically through MSCE\Products\ImageUrlResolver.

    public static function taxonomy() {
        $cfg = self::settings();
        $tax = sanitize_key( (string) $cfg['taxonomy'] );
        return $tax !== '' ? $tax : 'product_brand';
    }

    public static function batch_size() {
        $cfg = self::settings();
        return max( 5, min( 500, (int) $cfg['batch_size'] ) );
    }

    /**
     * Register a sensible fallback product_brand taxonomy if none exists yet.
     * WooCommerce 9.0+ ships a native brands taxonomy; older sites + custom
     * setups need us to create one so wp_insert_term() can land it.
     */
    public static function register_default_taxonomy( $taxonomy ) {
        if ( taxonomy_exists( $taxonomy ) ) {
            return;
        }
        register_taxonomy( $taxonomy, [ 'product' ], [
            'label'             => __( 'Brands', 'msupply-commerce-engine' ),
            'public'            => true,
            'show_ui'           => true,
            'show_in_menu'      => true,
            'show_admin_column' => true,
            'hierarchical'      => false,
            'rewrite'           => [ 'slug' => 'brand' ],
            'show_in_rest'      => true,
        ] );
    }

    private static function mark_completed( $import_uid ) {
        global $wpdb;
        $table = Schema::table_name( 'import_logs' );
        $row   = $wpdb->get_row( $wpdb->prepare( "SELECT id, started_at FROM {$table} WHERE import_uid = %s", $import_uid ), ARRAY_A );
        if ( ! $row ) {
            return;
        }
        $started     = ! empty( $row['started_at'] ) ? strtotime( $row['started_at'] . ' UTC' ) : time();
        $duration_ms = max( 0, ( time() - $started ) * 1000 );
        $wpdb->update( $table, [
            'status'       => 'completed',
            'completed_at' => current_time( 'mysql', true ),
            'duration_ms'  => $duration_ms,
        ], [ 'id' => $row['id'] ] );
    }
}
