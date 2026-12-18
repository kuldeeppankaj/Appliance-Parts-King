<?php

declare( strict_types=1 );

namespace SupplierHub\SearchIndex;

use SupplierHub\Support\Logger;
use SupplierHub\Suppliers\MSupplyAdapter;

/**
 * Manage the mSupply search index.
 *
 * ## EXAMPLES
 *
 *     wp shub search-index build            # create the table and run the first full build (resumable)
 *     wp shub search-index status           # coverage, mode, build state
 *     wp shub search-index compare --terms=terms.txt --max=200
 *     wp shub search-index drop --yes
 */
final class Cli {

	/**
	 * Create the index table and build (or resume) the full index.
	 *
	 * ## OPTIONS
	 *
	 * [--reset]
	 * : Start from scratch (clears the saved build position and the table contents).
	 *
	 * @param array<int,string>    $args
	 * @param array<string,mixed>  $assoc
	 */
	public function build( $args, $assoc ): void {
		IndexSchema::create();

		if ( ! empty( $assoc['reset'] ) ) {
			global $wpdb;
			$wpdb->query( 'TRUNCATE TABLE ' . IndexSchema::table() ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			IndexMode::saveState( array( 'complete' => false, 'cursor' => 0, 'started_at' => time() ) );
		} elseif ( array() === IndexMode::state() ) {
			IndexMode::saveState( array( 'complete' => false, 'cursor' => 0, 'started_at' => time() ) );
		}

		$started = microtime( true );
		$result  = IndexBuilder::backfill(
			0,
			static function ( int $cursor, int $max, array $totals ): void {
				\WP_CLI::log( sprintf( 'id %d / %d  (rows this run: %d, truncated: %d)', $cursor, $max, $totals['rows'], $totals['truncated'] ) );
			}
		);
		\WP_CLI::success( sprintf( 'Build %s in %.1fs: %d rows, %d truncated to %d chars.', $result['complete'] ? 'complete' : 'paused', microtime( true ) - $started, $result['rows'], $result['truncated'], IndexBuilder::TEXT_MAX ) );
	}

	/**
	 * Show index status and coverage.
	 *
	 * @param array<int,string>   $args
	 * @param array<string,mixed> $assoc
	 */
	public function status( $args, $assoc ): void {
		$s = IndexBuilder::status();
		\WP_CLI::log( 'configured mode : ' . $s['mode_configured'] );
		\WP_CLI::log( 'effective mode  : ' . $s['mode_effective'] . ( $s['mode_effective'] !== $s['mode_configured'] ? '  (index not ready yet -> original search is used)' : '' ) );
		\WP_CLI::log( 'table exists    : ' . ( $s['table_exists'] ? 'yes' : 'no' ) );
		if ( isset( $s['index_rows'] ) ) {
			\WP_CLI::log( sprintf( 'index rows      : %d of %d product posts (coverage %s%%)', $s['index_rows'], $s['product_posts'], $s['coverage_pct'] ) );
		}
		\WP_CLI::log( 'state           : ' . wp_json_encode( $s['state'] ) );
	}

	/**
	 * Compare the ORIGINAL mSupply search with the index search for a list of terms.
	 *
	 * ## OPTIONS
	 *
	 * --terms=<file>
	 * : Text file, one search term per line.
	 *
	 * [--max=<n>]
	 * : Maximum number of terms to test (default 200).
	 *
	 * [--limit=<n>]
	 * : Result limit per search (default 50, the storefront value).
	 *
	 * [--show=<n>]
	 * : How many differing terms to print in detail (default 20).
	 *
	 * @param array<int,string>   $args
	 * @param array<string,mixed> $assoc
	 */
	public function compare( $args, $assoc ): void {
		$file = (string) ( $assoc['terms'] ?? '' );
		if ( '' === $file || ! is_readable( $file ) ) {
			\WP_CLI::error( 'Provide a readable --terms=<file> (one term per line).' );
		}
		$max   = max( 1, (int) ( $assoc['max'] ?? 200 ) );
		$limit = max( 1, (int) ( $assoc['limit'] ?? 50 ) );
		$show  = max( 0, (int) ( $assoc['show'] ?? 20 ) );

		$terms = array_values( array_unique( array_filter( array_map( 'trim', (array) file( $file, FILE_IGNORE_NEW_LINES ) ), 'strlen' ) ) );
		$terms = array_slice( $terms, 0, $max );

		$adapter = new MSupplyAdapter( new Logger() );
		$n = 0; $setEq = 0; $orderEq = 0; $errors = 0; $oldMs = array(); $newMs = array(); $diffs = array();
		foreach ( $terms as $term ) {
			$r = $adapter->compareIds( $term, $limit );
			++$n;
			if ( null !== $r['error'] ) {
				++$errors;
				$diffs[] = array( 'term' => $term, 'why' => 'index error: ' . $r['error'] );
				continue;
			}
			$oldMs[] = $r['old_ms'];
			$newMs[] = $r['new_ms'];
			$a = $r['old'];
			$b = $r['new'];
			$sa = $a; sort( $sa );
			$sb = $b; sort( $sb );
			if ( $sa === $sb ) {
				++$setEq;
				if ( $a === $b ) {
					++$orderEq;
				} else {
					$diffs[] = array( 'term' => $term, 'why' => 'same products, different order' );
				}
			} else {
				$diffs[] = array(
					'term'     => $term,
					'why'      => 'DIFFERENT products',
					'only_old' => array_slice( array_values( array_diff( $a, $b ) ), 0, 8 ),
					'only_new' => array_slice( array_values( array_diff( $b, $a ) ), 0, 8 ),
				);
			}
		}

		$tested = $n - $errors;
		\WP_CLI::log( sprintf( 'terms tested        : %d (index errors: %d)', $n, $errors ) );
		\WP_CLI::log( sprintf( 'same product set    : %d / %d (%.1f%%)', $setEq, $tested, $tested ? 100 * $setEq / $tested : 0 ) );
		\WP_CLI::log( sprintf( 'same set AND order  : %d / %d (%.1f%%)', $orderEq, $tested, $tested ? 100 * $orderEq / $tested : 0 ) );
		\WP_CLI::log( sprintf( 'avg time original   : %.0f ms   (p95 %.0f ms)', self::avg( $oldMs ), self::pct( $oldMs, 95 ) ) );
		\WP_CLI::log( sprintf( 'avg time index      : %.0f ms   (p95 %.0f ms)', self::avg( $newMs ), self::pct( $newMs, 95 ) ) );
		foreach ( array_slice( $diffs, 0, $show ) as $d ) {
			\WP_CLI::log( '  - ' . wp_json_encode( $d ) );
		}
		if ( $tested && $setEq === $tested ) {
			\WP_CLI::success( 'Every tested term returns the same products.' );
		} else {
			\WP_CLI::warning( 'Some terms differ - review the list above before switching to "on".' );
		}
	}

	/**
	 * Drop the index table and its state (the original search is unaffected).
	 *
	 * ## OPTIONS
	 *
	 * [--yes]
	 * : Do not ask for confirmation.
	 *
	 * @param array<int,string>   $args
	 * @param array<string,mixed> $assoc
	 */
	public function drop( $args, $assoc ): void {
		\WP_CLI::confirm( 'Drop the mSupply search index table?', $assoc );
		IndexSchema::drop();
		\WP_CLI::success( 'Index dropped.' );
	}

	/** @param float[] $v */
	private static function avg( array $v ): float {
		return $v ? array_sum( $v ) / count( $v ) : 0.0;
	}

	/** @param float[] $v */
	private static function pct( array $v, int $p ): float {
		if ( ! $v ) {
			return 0.0;
		}
		sort( $v );

		return $v[ (int) min( count( $v ) - 1, floor( count( $v ) * $p / 100 ) ) ];
	}
}
