<?php
/**
 * @package MSCE
 */

namespace MSCE\Cli;

use MSCE\Database\Schema;
use MSCE\Imports\ImportManager;

defined( 'ABSPATH' ) || exit;

/**
 * `wp msce` WP-CLI commands.
 *
 * Registered at the bottom of msupply-commerce-engine.php when WP_CLI is
 * defined, so the same plugin file works both in the admin/web context (no
 * CLI overhead) and as a CLI binary (fast sync available).
 *
 * Designed to be the high-throughput delivery path: bypasses the AJAX/cron
 * worker and drains the price-file import in a long-lived PHP process.
 */
final class SyncCommand {

    /**
     * Removed: the WooCommerce product sync no longer exists.
     *
     * mSupply products are shown from the custom catalogue tables, not from
     * WooCommerce products. This command is kept only so old scripts fail with a
     * clear message instead of "command not found".
     *
     * @when after_wp_load
     */
    public function sync( $args, $assoc_args ) {
        \WP_CLI::error( 'The WooCommerce product sync was removed. Use `wp msce import` to load the price file into msce_parts.' );
    }

    /**
     * Ingest a supplier price file into msce_parts at CLI speed.
     *
     * Two modes:
     *  - With a file argument: copy the file into the import directory,
     *    create an import_logs row, and drain it in this process. Replaces the
     *    browser drop-zone + AJAX polling entirely.
     *  - With --continue (or --uid): pick up a queued/processing price import
     *    that was already started from the admin UI and drain it from CLI.
     *    Browser polling keeps showing live progress while CLI does the work.
     *
     * The import only fills msce_parts. WooCommerce products, brand terms and
     * category terms are no longer created.
     *
     * ## OPTIONS
     *
     * [<file>]
     * : Path to a supplier price file. If omitted, --continue or --uid must be set.
     *
     * [--continue]
     * : Drain the most recent queued/processing price import instead of starting a new one.
     *
     * [--uid=<import_uid>]
     * : Drain a specific import by uid (alternative to --continue).
     *
     * [--supplier-id=<id>]
     * : Tag staged rows with this supplier id (overrides file inference).
     *
     * [--allow-duplicate]
     * : Skip the "already imported" checksum guard (useful for re-imports).
     *
     * [--batch-size=<rows>]
     * : Per-batch row count override (default uses Settings → Imports value).
     *
     * [--no-chain]
     * : Accepted for backward compatibility; there is no chained sync any more.
     *
     * [--quiet]
     * : Suppress per-batch progress lines (the final summary still prints).
     *
     * ## EXAMPLES
     *
     *     # Browser uploaded a file → CLI drains it fast
     *     wp msce import --continue
     *
     *     # Pure-CLI workflow — point at a local file
     *     wp msce import /tmp/supplier-feed.txt --supplier-id=abc
     *
     *     # Big batches on a beefy host
     *     wp msce import --continue --batch-size=5000
     *
     * @when after_wp_load
     */
    public function import( $args, $assoc_args ) {
        $supplier   = isset( $assoc_args['supplier-id'] )   ? (string) $assoc_args['supplier-id']   : '';
        $allow_dup  = ! empty( $assoc_args['allow-duplicate'] );
        $batch_size = isset( $assoc_args['batch-size'] ) ? (int) $assoc_args['batch-size'] : 0;
        $quiet      = ! empty( $assoc_args['quiet'] );
        $continue   = ! empty( $assoc_args['continue'] );
        $explicit_uid = isset( $assoc_args['uid'] ) ? (string) $assoc_args['uid'] : '';
        $file       = isset( $args[0] ) ? (string) $args[0] : '';

        // Per-run batch-size override via the settings filter — temporarily
        // bumps ImportManager::batch_size() without writing to wp_options.
        if ( $batch_size > 0 ) {
            add_filter( 'option_msce_settings_import', static function ( $value ) use ( $batch_size ) {
                $value = is_array( $value ) ? $value : [];
                $value['batch_size'] = $batch_size;
                return $value;
            } );
        }

        // Resolve which import we're draining.
        if ( $file !== '' && ! $continue && $explicit_uid === '' ) {
            // Fresh ingest from a local file path.
            $uid = $this->ingest_file( $file, $supplier, $allow_dup );
            \WP_CLI::log( '✓ Created import: ' . $uid );
        } else {
            $uid = $explicit_uid !== '' ? $explicit_uid : $this->find_latest_active_import( 'price' );
            if ( $uid === '' ) {
                \WP_CLI::error( 'No queued/processing price imports found. Pass a file path or upload one from the admin first.' );
            }
            \WP_CLI::log( '→ Draining existing import: ' . $uid );
        }

        \WP_CLI::log( '====================================================' );
        \WP_CLI::log( ' mSupply Commerce Engine — Price Import (CLI)' );
        \WP_CLI::log( '====================================================' );
        if ( $batch_size > 0 ) {
            \WP_CLI::log( '  Batch size override: ' . $batch_size );
        }

        $started = microtime( true );

        $this->drain_price_import( $uid, $quiet );

        $elapsed = microtime( true ) - $started;
        \WP_CLI::log( sprintf( '  Import drained in %.1fs', $elapsed ) );

        \WP_CLI::success( 'Import complete.' );
    }

    /**
     * Show current sync progress — what stage is running, how many parts have
     * been processed, what's left.
     *
     * ## OPTIONS
     *
     * [--watch]
     * : Refresh every 2 seconds until the most recent run completes.
     */
    public function status( $args, $assoc_args ) {
        $watch = ! empty( $assoc_args['watch'] );
        do {
            $this->print_status_table();
            if ( $watch ) {
                sleep( 2 );
                \WP_CLI::log( '' );
            }
        } while ( $watch && ! $this->latest_run_is_terminal() );
    }

    /**
     * Reset import state — marks all active (queued / processing) import runs as
     * cancelled. Does not touch parts, the catalogue or WooCommerce.
     *
     * ## OPTIONS
     *
     * [--yes]
     * : Skip the confirmation prompt.
     */
    public function reset( $args, $assoc_args ) {
        \WP_CLI::confirm( 'This will cancel all active import runs. Parts and the catalogue are not changed. Continue?', $assoc_args );
        global $wpdb;

        $logs  = Schema::table_name( 'import_logs' );

        $wpdb->query( $wpdb->prepare(
            "UPDATE {$logs} SET status='cancelled', completed_at=%s WHERE status IN ('queued','processing')",
            current_time( 'mysql', true )
        ) );

        \WP_CLI::success( 'Active import runs cancelled.' );
    }

    // -------------------------------------------------------------------------
    // Internals — import
    // -------------------------------------------------------------------------

    /**
     * Copy a supplier file into the plugin import directory and create the
     * matching import_logs row. We copy (not move) so the user can keep the
     * original on disk; the import dir is where ImportManager::resolve_path
     * always looks.
     */
    private function ingest_file( $file, $supplier, $allow_dup ) {
        if ( ! is_readable( $file ) ) {
            \WP_CLI::error( 'File not readable: ' . $file );
        }
        $basename = wp_basename( $file );
        $dest_dir = ImportManager::import_dir();
        $dest     = $dest_dir . $basename;
        if ( realpath( $file ) !== realpath( $dest ) ) {
            if ( ! @copy( $file, $dest ) ) {
                \WP_CLI::error( 'Could not copy file to import dir: ' . $dest );
            }
        }
        try {
            return ImportManager::create_import( [
                'file_path'       => $dest,
                'file_name'       => $basename,
                'import_type'     => 'price',
                'supplier_id'     => $supplier,
                'allow_duplicate' => $allow_dup,
                'source'          => 'cli',
            ] );
        } catch ( \Throwable $e ) {
            \WP_CLI::error( 'Could not create import: ' . $e->getMessage() );
        }
    }

    /**
     * Most recent import_logs row in queued/processing state for the given
     * import_type. Used to resume a browser-uploaded import from CLI.
     */
    private function find_latest_active_import( $import_type ) {
        global $wpdb;
        $logs = Schema::table_name( 'import_logs' );
        return (string) $wpdb->get_var( $wpdb->prepare(
            "SELECT import_uid FROM {$logs}
             WHERE import_type = %s AND status IN ('queued','processing')
             ORDER BY id DESC LIMIT 1",
            $import_type
        ) );
    }

    /**
     * Loop ImportManager::process_batch until the run reaches a terminal state.
     * Each iteration acquires the per-import lock, processes one batch, and
     * releases — same path the AJAX dispatcher and queue worker use, just
     * called back-to-back in this process with zero polling overhead.
     */
    private function drain_price_import( $uid, $quiet ) {
        $rounds   = 0;
        $started  = microtime( true );
        $last_pct = -1;
        while ( $rounds++ < 100000 ) {
            $row = $this->fetch_run( $uid );
            if ( ! $row ) {
                \WP_CLI::warning( 'Import row vanished: ' . $uid );
                return;
            }
            if ( in_array( $row['status'], [ 'completed', 'failed', 'cancelled' ], true ) ) {
                break;
            }

            $before     = (int) $row['processed_records'];
            $batch_start = microtime( true );

            try {
                ImportManager::process_batch( [ 'import_uid' => $uid ] );
            } catch ( \Throwable $e ) {
                \WP_CLI::warning( 'Batch failed: ' . $e->getMessage() );
                break;
            }

            $batch_ms = (int) round( ( microtime( true ) - $batch_start ) * 1000 );
            $row      = $this->fetch_run( $uid );
            $after    = (int) ( $row['processed_records'] ?? $before );
            $delta    = $after - $before;
            $total    = (int) ( $row['total_records'] ?? 0 );

            if ( ! $quiet && $delta > 0 ) {
                $pct = $total > 0 ? (int) round( $after / $total * 100 ) : 0;
                // Throttle: print at most one line every 5% to avoid flooding.
                if ( $pct >= $last_pct + 5 || $after === $total ) {
                    \WP_CLI::log( sprintf(
                        '  [%3d%%] +%s rows in %dms — %s / %s',
                        $pct,
                        number_format( $delta ),
                        $batch_ms,
                        number_format( $after ),
                        number_format( $total )
                    ) );
                    $last_pct = $pct;
                }
            }

            if ( $delta === 0 ) {
                // Another worker holds the lock, or the run is finishing —
                // give it a tick and loop. If still no progress on next round
                // and status is still 'processing', we'll break naturally.
                if ( $row['status'] === 'processing' ) {
                    usleep( 200000 ); // 200ms
                    continue;
                }
                break;
            }
        }

        $final   = $this->fetch_run( $uid );
        $elapsed = microtime( true ) - $started;
        $rps     = $elapsed > 0 ? (int) ( ( (int) $final['processed_records'] ) / $elapsed ) : 0;
        \WP_CLI::log( sprintf(
            '  Import %s — %s of %s rows (%d created, %d updated, %d failed) at %s rows/sec.',
            strtoupper( $final['status'] ?? 'unknown' ),
            number_format( (int) ( $final['processed_records'] ?? 0 ) ),
            number_format( (int) ( $final['total_records']     ?? 0 ) ),
            (int) ( $final['created_records'] ?? 0 ),
            (int) ( $final['updated_records'] ?? 0 ),
            (int) ( $final['failed_records']  ?? 0 ),
            number_format( $rps )
        ) );
    }

    // -------------------------------------------------------------------------
    // Internals — sync / status
    // -------------------------------------------------------------------------

    private function fetch_run( $uid ) {
        global $wpdb;
        $logs = Schema::table_name( 'import_logs' );
        return $wpdb->get_row(
            $wpdb->prepare( "SELECT * FROM {$logs} WHERE import_uid = %s", $uid ),
            ARRAY_A
        );
    }

    private function latest_run_is_terminal() {
        global $wpdb;
        $logs = Schema::table_name( 'import_logs' );
        $row = $wpdb->get_row(
            "SELECT status FROM {$logs} ORDER BY id DESC LIMIT 1",
            ARRAY_A
        );
        if ( ! $row ) {
            return true;
        }
        return in_array( $row['status'], [ 'completed', 'failed', 'cancelled' ], true );
    }

    private function print_status_table() {
        global $wpdb;
        $logs = Schema::table_name( 'import_logs' );
        $rows = $wpdb->get_results(
            "SELECT import_uid, import_type, status, total_records, processed_records,
                    created_records, updated_records, failed_records, started_at, completed_at
             FROM {$logs}
             ORDER BY id DESC LIMIT 5",
            ARRAY_A
        ) ?: [];
        if ( empty( $rows ) ) {
            \WP_CLI::log( 'No sync runs yet.' );
            return;
        }
        \WP_CLI::log( str_repeat( '─', 100 ) );
        \WP_CLI::log( sprintf( '%-36s | %-10s | %-12s | %-20s | %-12s',
            'UID', 'TYPE', 'STATUS', 'PROCESSED / TOTAL', 'CREATED/UPDT'
        ) );
        \WP_CLI::log( str_repeat( '─', 100 ) );
        foreach ( $rows as $r ) {
            \WP_CLI::log( sprintf(
                '%-36s | %-10s | %-12s | %12s / %-6s | %5d / %-5d',
                $r['import_uid'],
                $r['import_type'],
                $r['status'],
                number_format( (int) $r['processed_records'] ),
                number_format( (int) $r['total_records'] ),
                (int) $r['created_records'],
                (int) $r['updated_records']
            ) );
        }
    }
}
