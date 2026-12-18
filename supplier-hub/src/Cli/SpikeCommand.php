<?php

declare( strict_types=1 );

namespace SupplierHub\Cli;

use SupplierHub\Plugin;
use SupplierHub\Spike\SpikeRunner;
use WP_CLI;

/**
 * WP-CLI: Supplier Hub Phase 0 data-reconciliation spike.
 *
 * Usage:
 *   wp supplier-hub spike --terms="ice maker,W10190965,dryer belt"
 *   wp supplier-hub spike --terms-file=terms.txt --format=json
 *   wp supplier-hub status
 */
final class SpikeCommand {

	/**
	 * Report which supplier adapters are available and enabled.
	 *
	 * ## EXAMPLES
	 *   wp supplier-hub status
	 *
	 * @when after_wp_load
	 */
	public function status( array $args, array $assoc ): void {
		$registry = Plugin::instance()->service( \SupplierHub\Suppliers\SupplierRegistry::class );

		$rows = array();
		foreach ( $registry->status() as $key => $info ) {
			$rows[] = array(
				'supplier'  => $key,
				'label'     => $info['label'],
				'available' => $info['available'] ? 'yes' : 'no',
				'enabled'   => $info['enabled'] ? 'yes' : 'no',
			);
		}

		WP_CLI\Utils\format_items( 'table', $rows, array( 'supplier', 'label', 'available', 'enabled' ) );
	}

	/**
	 * Run a unified search and show the per-supplier breakdown (diagnostic).
	 *
	 * ## OPTIONS
	 *
	 * <term>
	 * : The search term.
	 *
	 * ## EXAMPLES
	 *   wp supplier-hub search "samsung"
	 *   wp supplier-hub search "W10190965"
	 *
	 * @when after_wp_load
	 */
	public function search( array $args, array $assoc ): void {
		$term = (string) ( $args[0] ?? '' );
		if ( '' === $term ) {
			WP_CLI::error( 'Provide a search term: wp supplier-hub search "samsung"' );
		}

		/** @var \SupplierHub\Suppliers\SupplierRegistry $registry */
		$registry = Plugin::instance()->service( \SupplierHub\Suppliers\SupplierRegistry::class );

		// Per-supplier raw counts (before merge/dedup) — this isolates which
		// supplier is returning nothing.
		WP_CLI::log( "Per-supplier raw results for: \"{$term}\"" );
		foreach ( $registry->all() as $supplier ) {
			$key       = $supplier->key()->value;
			$available = $supplier->isAvailable() ? 'yes' : 'NO';
			$enabled   = $registry->status()[ $key ]['enabled'] ? 'yes' : 'NO';
			try {
				$count = count( $supplier->search( $term ) );
			} catch ( \Throwable $e ) {
				WP_CLI::log( sprintf( '  %-10s available=%s enabled=%s  ERROR: %s', $key, $available, $enabled, $e->getMessage() ) );
				continue;
			}
			WP_CLI::log( sprintf( '  %-10s available=%s enabled=%s  results=%d', $key, $available, $enabled, $count ) );
		}

		/** @var \SupplierHub\Search\UnifiedSearchService $svc */
		$svc    = Plugin::instance()->service( \SupplierHub\Search\UnifiedSearchService::class );
		$result = $svc->search( $term );

		WP_CLI::log( '' );
		WP_CLI::log( 'Unified (after merge + dedup):' );
		WP_CLI::log( '  per_supplier: ' . wp_json_encode( $result['per_supplier'] ) );
		WP_CLI::log( '  total (deduped): ' . $result['total'] );
		if ( ! empty( $result['errors'] ) ) {
			WP_CLI::log( '  errors: ' . wp_json_encode( $result['errors'] ) );
		}
		WP_CLI::success( 'Done.' );
	}

	/**
	 * Diagnose the Frequently Bought Together (JSON.FBT) endpoint for a basePN.
	 *
	 * Shows the RAW Encompass response and the parsed rows, so we can confirm
	 * the exact field/wrapper names the live API uses.
	 *
	 * ## OPTIONS
	 *
	 * <basePN>
	 * : The base part number (e.g. 11677796).
	 *
	 * ## EXAMPLES
	 *   wp supplier-hub fbt 11677796
	 *
	 * @when after_wp_load
	 */
	public function fbt( array $args, array $assoc ): void {
		$basePN = (string) ( $args[0] ?? '' );
		if ( '' === $basePN ) {
			WP_CLI::error( 'Provide a basePN: wp supplier-hub fbt 11677796' );
		}

		if ( ! function_exists( 'encompass_engine' ) ) {
			WP_CLI::error( 'Encompass Engine plugin is not active.' );
		}

		// Raw API response (bypass our parsing) to reveal the true shape.
		$client = encompass_engine()->service( \EncompassEngine\Api\Client::class );
		$resp   = $client->call( \EncompassEngine\Api\Endpoints::FREQUENTLY_PURCHASED, array( 'basePN' => $basePN ) );

		WP_CLI::log( '--- RAW response ---' );
		WP_CLI::log( 'success: ' . ( method_exists( $resp, 'is_success' ) && $resp->is_success() ? 'yes' : 'no' ) );
		if ( method_exists( $resp, 'error_code' ) ) {
			WP_CLI::log( 'errorCode: ' . $resp->error_code() );
		}
		WP_CLI::log( 'data (truncated 2000 chars):' );
		WP_CLI::log( substr( (string) wp_json_encode( method_exists( $resp, 'data' ) ? $resp->data() : array() ), 0, 2000 ) );

		WP_CLI::log( '' );
		WP_CLI::log( '--- Parsed rows (repo) ---' );
		$rows = encompass_frequently_purchased( $basePN );
		WP_CLI::log( 'row count: ' . count( $rows ) );
		if ( ! empty( $rows[0] ) ) {
			WP_CLI::log( 'first row keys: ' . wp_json_encode( array_keys( (array) $rows[0] ) ) );
			WP_CLI::log( 'first row: ' . substr( (string) wp_json_encode( $rows[0] ), 0, 800 ) );
		}

		WP_CLI::log( '' );
		WP_CLI::log( '--- Hub cards (adapter) ---' );
		$adapter = Plugin::instance()->service( \SupplierHub\Suppliers\EncompassAdapter::class );
		$cards   = $adapter->frequentlyPurchased( $basePN );
		WP_CLI::log( 'adapter card count: ' . count( $cards ) );
		WP_CLI::log( 'adapter available: ' . ( $adapter->isAvailable() ? 'yes' : 'NO' ) );

		WP_CLI::log( '' );
		WP_CLI::log( '--- DataProvider (what the PDP view actually receives) ---' );
		$dp  = Plugin::instance()->service( \SupplierHub\Presentation\DataProvider::class );
		// Simulate the PDP request for this basePN. mfgCode/partNumber are not
		// needed for FBT (basePN drives it) but we pass placeholders.
		$ref = new \SupplierHub\Contracts\Dto\ProductRef(
			supplier: \SupplierHub\Contracts\SupplierKey::ENCOMPASS,
			basePN: $basePN,
			mfgCode: (string) ( $assoc['mfg'] ?? '' ),
			partNumber: (string) ( $assoc['part'] ?? '' ),
		);
		$data = $dp->productData( $ref );
		WP_CLI::log( 'productData state: ' . ( $data['state'] ?? '?' ) );
		$fbt = $data['product']['frequently_bought'] ?? array();
		WP_CLI::log( 'frequently_bought count: ' . count( $fbt ) );
		if ( ! empty( $fbt[0] ) ) {
			WP_CLI::log( 'first card: ' . substr( (string) wp_json_encode( $fbt[0] ), 0, 500 ) );
		}
		WP_CLI::success( 'Done.' );
	}

	/**
	 * Run the cross-supplier match spike.
	 *
	 * ## OPTIONS
	 *
	 * [--terms=<csv>]
	 * : Comma-separated search terms.
	 *
	 * [--terms-file=<path>]
	 * : Path to a newline-separated terms file (overrides --terms).
	 *
	 * [--format=<format>]
	 * : summary (default) | json
	 *
	 * ## EXAMPLES
	 *   wp supplier-hub spike --terms="ice maker,W10190965"
	 *
	 * @when after_wp_load
	 */
	public function spike( array $args, array $assoc ): void {
		$terms = $this->resolveTerms( $assoc );
		if ( ! $terms ) {
			WP_CLI::error( 'Provide --terms="a,b,c" or --terms-file=path.txt' );
		}

		/** @var SpikeRunner $runner */
		$runner = Plugin::instance()->service( SpikeRunner::class );

		WP_CLI::log( sprintf( 'Running spike across %d term(s)…', count( $terms ) ) );
		$report = $runner->run( $terms );

		$format = $assoc['format'] ?? 'summary';
		if ( 'json' === $format ) {
			WP_CLI::log( (string) wp_json_encode( $report, JSON_PRETTY_PRINT ) );

			return;
		}

		$this->printSummary( $report );
	}

	/**
	 * @return string[]
	 */
	private function resolveTerms( array $assoc ): array {
		if ( ! empty( $assoc['terms-file'] ) ) {
			$path = (string) $assoc['terms-file'];
			if ( ! is_readable( $path ) ) {
				WP_CLI::error( "Cannot read terms file: {$path}" );
			}
			$lines = file( $path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES );

			return array_map( 'trim', $lines ?: array() );
		}

		if ( ! empty( $assoc['terms'] ) ) {
			return array_filter( array_map( 'trim', explode( ',', (string) $assoc['terms'] ) ) );
		}

		return array();
	}

	private function printSummary( array $report ): void {
		WP_CLI::log( '' );
		WP_CLI::log( '=== Supplier Hub — Phase 0 Spike Report ===' );
		WP_CLI::log( 'Generated: ' . ( $report['generated_at'] ?? '' ) );
		WP_CLI::log( '' );

		WP_CLI::log( 'Suppliers:' );
		foreach ( (array) $report['suppliers'] as $key => $info ) {
			WP_CLI::log(
				sprintf(
					'  - %-10s available=%s enabled=%s',
					$key,
					! empty( $info['available'] ) ? 'yes' : 'no',
					! empty( $info['enabled'] ) ? 'yes' : 'no'
				)
			);
		}

		WP_CLI::log( '' );
		WP_CLI::log( sprintf( 'Terms run:       %d', $report['terms_run'] ?? 0 ) );
		WP_CLI::log( sprintf( 'Total products:  %d', $report['total_products'] ?? 0 ) );
		WP_CLI::log( sprintf( 'Cross-matched:   %d', $report['cross_matched'] ?? 0 ) );
		WP_CLI::log( '' );
		WP_CLI::log( 'Matches by strategy:' );
		foreach ( (array) $report['strategy_hits'] as $strategy => $count ) {
			WP_CLI::log( sprintf( '  - %-12s %d', $strategy, $count ) );
		}

		WP_CLI::log( '' );
		WP_CLI::success( (string) ( $report['recommendation'] ?? 'Done.' ) );
	}
}
