<?php
/**
 * @package MSCE
 */

namespace MSCE\Cli;

use MSCE\Database\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * `wp msce cleanup` - removes what the old WooCommerce product / brand / category sync left behind.
 *
 * SAFE BY DEFAULT: without --yes it only prints what it would do. It deletes only things nothing in the
 * plugin reads any more:
 *   - the retired options `msce_category_map` and `msce_settings_mapping`,
 *   - queue rows of the retired tasks `wc.sync_batch` / `brands.sync_batch`,
 *   - import-history rows of the retired run types `wc_sync` / `brand_sync`,
 *   - (only with --drop-woo-column) the unused column `woo_product_id` of msce_parts.
 *
 * It NEVER deletes WooCommerce products, terms or media. It only REPORTS how many old mSupply products
 * and product categories / brands are still in the database, so the owner can decide separately.
 */
class CleanupCommand {

    const RETIRED_OPTIONS    = [ 'msce_category_map', 'msce_settings_mapping' ];
    const RETIRED_TASKS      = [ 'wc.sync_batch', 'brands.sync_batch' ];
    const RETIRED_RUN_TYPES  = [ 'wc_sync', 'brand_sync' ];

    /**
     * Remove leftovers of the retired WooCommerce sync.
     *
     * ## OPTIONS
     *
     * [--yes]
     * : Really do it. Without this flag nothing is changed (dry run).
     *
     * [--drop-woo-column]
     * : Also drop the unused column msce_parts.woo_product_id (rebuilds the whole parts table: slow on
     *   ~7 lakh rows - run off-peak, after a database backup).
     *
     * ## EXAMPLES
     *
     *     wp msce cleanup
     *     wp msce cleanup --yes
     */
    public function run( $args, $assoc_args ) {
        $do   = ! empty( $assoc_args['yes'] );
        $drop = ! empty( $assoc_args['drop-woo-column'] );
        $plan = self::plan();

        \WP_CLI::log( $do ? 'CLEANUP (changes will be made)' : 'DRY RUN - nothing is changed. Add --yes to do it.' );
        foreach ( self::describe( $plan, $drop ) as $line ) {
            \WP_CLI::log( '  ' . $line );
        }
        \WP_CLI::log( '' );
        \WP_CLI::log( 'Old WooCommerce data (reported only - this command never deletes it):' );
        foreach ( self::report() as $line ) {
            \WP_CLI::log( '  ' . $line );
        }

        if ( ! $do ) {
            return;
        }
        $done = self::execute( $plan, $drop );
        \WP_CLI::success( 'Done: ' . implode( ', ', $done ) );
    }

    /**
     * What there is to clean.
     *
     * @return array{options:string[],tasks:int,runs:int,woo_column:bool}
     */
    public static function plan() {
        global $wpdb;
        $options = [];
        foreach ( self::RETIRED_OPTIONS as $o ) {
            if ( get_option( $o, null ) !== null ) {
                $options[] = $o;
            }
        }
        $queue = Schema::table_name( 'sync_queue' );
        $logs  = Schema::table_name( 'import_logs' );
        $parts = Schema::table_name( 'parts' );
        return [
            'options'    => $options,
            'tasks'      => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$queue} WHERE task_type IN ('" . implode( "','", self::RETIRED_TASKS ) . "')" ),
            'runs'       => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$logs} WHERE import_type IN ('" . implode( "','", self::RETIRED_RUN_TYPES ) . "')" ),
            'woo_column' => (bool) $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$parts} LIKE %s", 'woo_product_id' ) ),
        ];
    }

    /** @return string[] */
    public static function describe( array $plan, $drop = false ) {
        $out   = [];
        $out[] = 'retired options to delete: ' . ( $plan['options'] ? implode( ', ', $plan['options'] ) : 'none' );
        $out[] = 'retired queue tasks to delete: ' . (int) $plan['tasks'];
        $out[] = 'retired import-history rows to delete: ' . (int) $plan['runs'];
        $out[] = 'column msce_parts.woo_product_id: ' . ( $plan['woo_column'] ? ( $drop ? 'will be dropped' : 'present (kept; use --drop-woo-column to remove)' ) : 'already gone' );
        return $out;
    }

    /**
     * Do it.
     *
     * @return string[] what was done
     */
    public static function execute( array $plan, $drop_woo_column = false ) {
        global $wpdb;
        $done = [];
        foreach ( $plan['options'] as $o ) {
            delete_option( $o );
        }
        $done[] = count( $plan['options'] ) . ' option(s)';

        $queue = Schema::table_name( 'sync_queue' );
        $logs  = Schema::table_name( 'import_logs' );
        $wpdb->query( "DELETE FROM {$queue} WHERE task_type IN ('" . implode( "','", self::RETIRED_TASKS ) . "')" );
        $done[] = (int) $plan['tasks'] . ' queue task(s)';
        $wpdb->query( "DELETE FROM {$logs} WHERE import_type IN ('" . implode( "','", self::RETIRED_RUN_TYPES ) . "')" );
        $done[] = (int) $plan['runs'] . ' import-history row(s)';

        if ( $drop_woo_column && $plan['woo_column'] ) {
            $parts = Schema::table_name( 'parts' );
            $wpdb->query( "ALTER TABLE {$parts} DROP INDEX idx_woo_product" );
            $wpdb->query( "ALTER TABLE {$parts} DROP COLUMN woo_product_id" );
            $done[] = 'column woo_product_id';
        }
        return $done;
    }

    /**
     * Count what the old sync left in WooCommerce (read-only).
     *
     * @return string[]
     */
    public static function report() {
        global $wpdb;
        $out = [];
        $out[] = 'products that came from the price file (have _msce_make): ' . number_format( (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = '_msce_make'"
        ) );
        foreach ( [ 'product_cat' => 'product categories', 'product_brand' => 'product brands' ] as $tax => $label ) {
            $out[] = $label . ': ' . number_format( (int) $wpdb->get_var( $wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->term_taxonomy} WHERE taxonomy = %s",
                $tax
            ) ) );
        }
        $out[] = 'They are not used by the catalogue shop. Remove them only with a database backup, in small batches, off-peak.';
        return $out;
    }
}
