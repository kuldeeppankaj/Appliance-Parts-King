<?php

declare( strict_types=1 );

namespace SupplierHub\Search;

use SupplierHub\Contracts\Dto\UnifiedProduct;
use SupplierHub\Contracts\SupplierInterface;
use SupplierHub\Support\Logger;
use SupplierHub\Support\Settings;
use SupplierHub\Suppliers\SupplierRegistry;
use Throwable;

/**
 * Unified product search across all enabled suppliers (SOW Module 1).
 *
 * Fans out the query to each enabled adapter, merges the results into one list,
 * and de-duplicates products carried by more than one supplier. Fail-open: if a
 * supplier throws or times out, its results are skipped and the others still
 * return (a degraded but usable result set), with the error surfaced in the
 * response meta.
 *
 * This is the Phase 1 public entry point. Routing/UI that consumes it lives in
 * the theme + Hub Presentation module (Theme Phase C).
 */
final class UnifiedSearchService {

	public function __construct(
		private readonly SupplierRegistry $registry,
		private readonly Deduplicator $deduplicator,
		private readonly Logger $logger,
		private readonly ?Settings $settings = null,
	) {}

	/**
	 * Search all enabled suppliers.
	 *
	 * @return array{
	 *   query: string,
	 *   products: UnifiedProduct[],
	 *   total: int,
	 *   per_supplier: array<string,int>,
	 *   errors: array<string,string>,
	 *   ok: bool
	 * }
	 */
	public function search( string $term ): array {
		$term = trim( $term );

		$result = array(
			'query'        => $term,
			'products'     => array(),
			'total'        => 0,
			'per_supplier' => array(),
			'errors'       => array(),
			'ok'           => true,
		);

		if ( '' === $term ) {
			return $result;
		}

		$collected = array();

		foreach ( $this->registry->enabled() as $supplier ) {
			$key = $supplier->key()->value;

			try {
				$found = $supplier->search( $term );
			} catch ( Throwable $e ) {
				$this->logger->warning(
					'Supplier search failed',
					array( 'supplier' => $key, 'term' => $term, 'err' => $e->getMessage() )
				);
				$result['errors'][ $key ] = $e->getMessage();
				$result['ok']             = false; // degraded — at least one supplier errored.
				$result['per_supplier'][ $key ] = 0;
				continue;
			}

			$found = array_values( array_filter( $found, static fn ( $p ): bool => $p instanceof UnifiedProduct ) );

			$result['per_supplier'][ $key ] = count( $found );
			$collected                      = array_merge( $collected, $found );
		}

		/**
		 * Filter the merged (pre-dedupe) product list.
		 *
		 * @param UnifiedProduct[] $collected
		 * @param string           $term
		 */
		$collected = apply_filters( 'supplier_hub_search_results', $collected, $term );

		// Honour the alt-number-dedup setting (default on).
		if ( null !== $this->settings ) {
			$this->deduplicator->setAltNumberMatching( (bool) $this->settings->get( 'alt_number_dedup', true ) );
		}

		$deduped = $this->deduplicator->dedupe( $collected );

		// In-stock products first (client feedback). Stable: keep the existing
		// relative order within each stock bucket. Availability is already on each
		// UnifiedProduct (no extra lookup). null availability = treated as unknown,
		// ranked below in-stock but above known out-of-stock.
		$rank = static function ( $p ): int {
			$a = $p->availability ?? null;
			if ( null === $a ) {
				return 1; // unknown
			}
			return $a >= 1 ? 0 : 2; // in-stock : out-of-stock
		};
		$indexed = array();
		foreach ( $deduped as $i => $p ) {
			$indexed[] = array( $i, $p );
		}
		usort(
			$indexed,
			static function ( $x, $y ) use ( $rank ): int {
				$r = $rank( $x[1] ) <=> $rank( $y[1] );
				return 0 !== $r ? $r : ( $x[0] <=> $y[0] ); // stable within bucket
			}
		);
		$deduped = array_map( static fn ( $pair ) => $pair[1], $indexed );

		$result['products'] = $deduped;
		$result['total']    = count( $deduped );

		return $result;
	}
}
