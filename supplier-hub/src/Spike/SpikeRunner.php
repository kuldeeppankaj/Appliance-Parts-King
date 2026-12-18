<?php

declare( strict_types=1 );

namespace SupplierHub\Spike;

use SupplierHub\Contracts\Dto\UnifiedProduct;
use SupplierHub\Contracts\SupplierKey;
use SupplierHub\Search\MatchKey;
use SupplierHub\Suppliers\SupplierRegistry;

/**
 * Phase 0 data-reconciliation spike.
 *
 * Feeds a set of search terms through BOTH suppliers, applies the candidate
 * match keys (MPN / OEM / Brand+Part), and reports how well parts actually
 * align across the two feeds on REAL data. Output locks the dedup rules
 * before the Phase 1 merge UI is built.
 *
 * Read-only: it never writes products, orders, or supplier data.
 */
final class SpikeRunner {

	public function __construct( private readonly SupplierRegistry $registry ) {}

	/**
	 * Run the spike for a list of search terms.
	 *
	 * @param string[] $terms
	 * @return array<string, mixed> Structured report.
	 */
	public function run( array $terms ): array {
		$supplier_status = $this->registry->status();

		$per_term       = array();
		$cross_matches  = 0;
		$total_products = 0;
		$strategy_hits  = array( 'mpn' => 0, 'oem' => 0, 'brand_part' => 0 );

		foreach ( $terms as $term ) {
			$term = trim( (string) $term );
			if ( '' === $term ) {
				continue;
			}

			$by_supplier = array();
			foreach ( $this->registry->enabled() as $supplier ) {
				$results = $supplier->search( $term );
				$by_supplier[ $supplier->key()->value ] = $results;
				$total_products += count( $results );
			}

			$match = $this->matchAcross( $by_supplier );
			$cross_matches += $match['cross_matched'];
			foreach ( $match['by_strategy'] as $strategy => $count ) {
				$strategy_hits[ $strategy ] = ( $strategy_hits[ $strategy ] ?? 0 ) + $count;
			}

			$per_term[ $term ] = array(
				'counts'        => array_map( 'count', $by_supplier ),
				'cross_matched' => $match['cross_matched'],
				'by_strategy'   => $match['by_strategy'],
				'unmatched'     => $match['unmatched_samples'],
			);
		}

		return array(
			'generated_at'   => gmdate( 'c' ),
			'suppliers'      => $supplier_status,
			'terms_run'      => count( $per_term ),
			'total_products' => $total_products,
			'cross_matched'  => $cross_matches,
			'strategy_hits'  => $strategy_hits,
			'per_term'       => $per_term,
			'recommendation' => $this->recommend( $strategy_hits, $cross_matches ),
		);
	}

	/**
	 * For one term's results, index each supplier's products by candidate key
	 * and count keys that appear in MORE THAN ONE supplier (a cross-match).
	 *
	 * @param array<string, UnifiedProduct[]> $by_supplier
	 * @return array{cross_matched: int, by_strategy: array<string,int>, unmatched_samples: array<int, array<string,mixed>>}
	 */
	private function matchAcross( array $by_supplier ): array {
		// key => [ strategy, suppliers => set ]
		$index = array();

		foreach ( $by_supplier as $supplier_key => $products ) {
			foreach ( $products as $product ) {
				// Use the strongest candidate key available for this product.
				$candidates = MatchKey::candidates( $product );
				if ( ! $candidates ) {
					continue;
				}
				$best = $candidates[0];

				$k = $best['key'];
				if ( ! isset( $index[ $k ] ) ) {
					$index[ $k ] = array(
						'strategy'  => $best['strategy'],
						'suppliers' => array(),
						'sample'    => $product->toArray(),
					);
				}
				$index[ $k ]['suppliers'][ $supplier_key ] = true;
			}
		}

		$cross            = 0;
		$by_strategy      = array();
		$unmatched_samples = array();

		foreach ( $index as $entry ) {
			if ( count( $entry['suppliers'] ) > 1 ) {
				++$cross;
				$s               = $entry['strategy'];
				$by_strategy[ $s ] = ( $by_strategy[ $s ] ?? 0 ) + 1;
			} elseif ( count( $unmatched_samples ) < 5 ) {
				$unmatched_samples[] = array(
					'strategy' => $entry['strategy'],
					'supplier' => array_key_first( $entry['suppliers'] ),
					'sample'   => $entry['sample'],
				);
			}
		}

		return array(
			'cross_matched'     => $cross,
			'by_strategy'       => $by_strategy,
			'unmatched_samples' => $unmatched_samples,
		);
	}

	/**
	 * @param array<string,int> $strategy_hits
	 */
	private function recommend( array $strategy_hits, int $cross_matches ): string {
		if ( 0 === $cross_matches ) {
			return 'No cross-supplier matches found in this sample. Widen the term list or verify both suppliers returned results before finalizing dedup rules.';
		}

		arsort( $strategy_hits );
		$primary = array_key_first( $strategy_hits );

		return sprintf(
			'Primary dedup strategy on this sample: "%s" (%d matches). Confirm this holds on a larger term set before Phase 1.',
			$primary,
			$strategy_hits[ $primary ]
		);
	}
}
