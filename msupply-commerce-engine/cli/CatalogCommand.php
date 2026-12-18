<?php
/**
 * @package MSCE
 */

namespace MSCE\Cli;

use MSCE\Catalog\CatalogBuilder;

defined( 'ABSPATH' ) || exit;

/**
 * `wp msce catalog ...` - build and inspect the catalogue tables.
 */
final class CatalogCommand {

    /**
     * Build (or resume) the catalogue tables from msce_parts.
     *
     * ## OPTIONS
     *
     * [--reset]
     * : Start a fresh full rebuild even if a run is already in progress.
     *
     * [--budget=<seconds>]
     * : Seconds per tick (default 60; the loop keeps going until the run ends).
     *
     * ## EXAMPLES
     *
     *     wp msce catalog build
     *     wp msce catalog build --reset
     *
     * @when after_wp_load
     */
    public function build( $args, $assoc_args ) {
        $budget = isset( $assoc_args['budget'] ) ? max( 5, (int) $assoc_args['budget'] ) : 60;
        // CLI never runs admin_init, so make sure the catalogue tables exist (no-op when up to date).
        \MSCE\Database\Installer::maybe_upgrade();
        $state  = CatalogBuilder::state();

        if ( ! empty( $assoc_args['reset'] ) || $state['status'] !== 'running' ) {
            $state = CatalogBuilder::start( 'cli', true );
            \WP_CLI::log( sprintf( 'Started catalogue build: %s parts in msce_parts.', number_format( (int) $state['total'] ) ) );
        } else {
            \WP_CLI::log( 'Resuming running catalogue build.' );
        }

        $started = microtime( true );
        $last    = -1;
        while ( $state['status'] === 'running' ) {
            $state = CatalogBuilder::tick( (float) $budget );
            $pct   = $state['total'] > 0 ? (int) floor( $state['processed'] / $state['total'] * 100 ) : 100;
            if ( $pct !== $last ) {
                \WP_CLI::log( sprintf( '  %3d%%  %s / %s parts', $pct, number_format( (int) $state['processed'] ), number_format( (int) $state['total'] ) ) );
                $last = $pct;
            }
        }

        if ( $state['status'] === 'completed' ) {
            \WP_CLI::success( sprintf( 'Catalogue built in %.1fs.', microtime( true ) - $started ) );
            $this->print_counts();
        } else {
            \WP_CLI::error( 'Catalogue build ' . $state['status'] . ( $state['error'] !== '' ? ': ' . $state['error'] : '' ) );
        }
    }

    /**
     * Show the build state and what is currently in the catalogue tables.
     *
     * @when after_wp_load
     */
    public function status( $args, $assoc_args ) {
        \MSCE\Database\Installer::maybe_upgrade();
        $s = CatalogBuilder::state();
        \WP_CLI::log( sprintf( 'Status: %s (source: %s)', $s['status'], $s['source'] !== '' ? $s['source'] : '-' ) );
        \WP_CLI::log( sprintf( 'Progress: %s / %s parts', number_format( (int) $s['processed'] ), number_format( (int) $s['total'] ) ) );
        \WP_CLI::log( sprintf( 'Started: %s   Finished: %s', $s['started_at'] ?: '-', $s['finished_at'] ?: '-' ) );
        if ( $s['error'] !== '' ) {
            \WP_CLI::warning( $s['error'] );
        }
        $this->print_counts();
    }

    /**
     * Check the catalogue is complete and consistent (read-only). Exit code 1 when a check FAILS.
     *
     * ## OPTIONS
     *
     * [--explain]
     * : Also run EXPLAIN on the hot queries and flag full scans / filesorts (needs real MySQL data).
     *
     * @when after_wp_load
     */
    public function verify( $args, $assoc_args ) {
        \MSCE\Database\Installer::maybe_upgrade();
        $failed = 0;
        foreach ( \MSCE\Catalog\Verify::run( ! empty( $assoc_args['explain'] ) ) as $r ) {
            $tag = strtoupper( $r['status'] );
            \WP_CLI::log( sprintf( '[%-4s] %s%s', $tag, $r['label'], $r['detail'] !== '' ? ' - ' . $r['detail'] : '' ) );
            if ( $r['status'] === \MSCE\Catalog\Verify::FAIL ) {
                $failed++;
            }
        }
        if ( $failed > 0 ) {
            \WP_CLI::error( $failed . ' check(s) failed.' );
        }
        \WP_CLI::success( 'No failed checks.' );
    }

    /**
     * Time the hot catalogue queries on this database (read-only).
     *
     * ## OPTIONS
     *
     * [--runs=<n>]
     * : Repetitions per query (default 5, max 50).
     *
     * @when after_wp_load
     */
    public function bench( $args, $assoc_args ) {
        \MSCE\Database\Installer::maybe_upgrade();
        $rows = \MSCE\Catalog\Verify::bench( isset( $assoc_args['runs'] ) ? (int) $assoc_args['runs'] : 5 );
        \WP_CLI\Utils\format_items( 'table', $rows, [ 'name', 'runs', 'p50', 'p95', 'max' ] );
        \WP_CLI::log( 'Times are milliseconds on THIS server (database only, no PHP / network). A page needs about 3-4 of these.' );
    }

    /**
     * Print realistic public URLs (shop, categories, brands, products, searches) for the load test.
     *
     * ## OPTIONS
     *
     * [--count=<n>]
     * : About how many URLs (default 200).
     *
     * @when after_wp_load
     */
    public function urls( $args, $assoc_args ) {
        foreach ( \MSCE\Catalog\Verify::sample_urls( isset( $assoc_args['count'] ) ? (int) $assoc_args['count'] : 200 ) as $u ) {
            \WP_CLI::line( $u );
        }
    }

    private function print_counts() {
        $c = CatalogBuilder::counts();
        \WP_CLI::log( sprintf( 'msce_parts rows      : %s', number_format( $c['parts'] ) ) );
        \WP_CLI::log( sprintf( 'catalogue products   : %s (in stock: %s)', number_format( $c['products'] ), number_format( $c['in_stock'] ) ) );
        \WP_CLI::log( sprintf( 'categories           : %s', number_format( $c['categories'] ) ) );
        \WP_CLI::log( sprintf( 'brands               : %s', number_format( $c['brands'] ) ) );
        \WP_CLI::log( sprintf( 'products w/o category: %s   w/o brand: %s', number_format( $c['no_category'] ), number_format( $c['no_brand'] ) ) );
    }
}
