<?php

declare( strict_types=1 );

namespace SupplierHub\Inventory;

use SupplierHub\Contracts\Dto\AggregatedInventory;
use SupplierHub\Contracts\Dto\ProductRef;
use SupplierHub\Contracts\Dto\UnifiedProduct;
use SupplierHub\Contracts\Dto\Warehouse;
use SupplierHub\Support\Logger;
use SupplierHub\Suppliers\SupplierRegistry;
use Throwable;

/**
 * Real-time inventory aggregation across every supplier that carries a product
 * (SOW Module 2).
 *
 * For each source ref on a UnifiedProduct, calls that supplier's adapter
 * getInventory(), then:
 *   - sums total available across all suppliers,
 *   - flattens the per-warehouse breakdown, tagging each warehouse with its
 *     supplier,
 *   - keeps each supplier's raw InventoryResult (for detail views + Phase 5
 *     fulfillment selection),
 *   - fails open: a supplier that errors is recorded in `errors` and excluded
 *     from totals, never treated as zero stock.
 */
final class InventoryAggregator {

	public function __construct(
		private readonly SupplierRegistry $registry,
		private readonly Logger $logger,
	) {}

	/**
	 * Aggregate inventory for a unified product across its supplier sources.
	 */
	public function forProduct( UnifiedProduct $product ): AggregatedInventory {
		$refs = $product->sources ?: array( $product->ref );

		return $this->forRefs( $refs );
	}

	/**
	 * Aggregate inventory for a single supplier ref (e.g. a PDP for a product
	 * known to be from one supplier only).
	 */
	public function forRef( ProductRef $ref ): AggregatedInventory {
		return $this->forRefs( array( $ref ) );
	}

	/**
	 * Aggregate inventory across an explicit set of supplier refs.
	 *
	 * @param ProductRef[] $refs One ref per supplier.
	 */
	public function forRefs( array $refs ): AggregatedInventory {
		$total       = 0;
		$inStock     = false;
		$warehouses  = array();
		$perSupplier = array();
		$errors      = array();

		foreach ( $refs as $ref ) {
			$key      = $ref->supplier?->value;
			$supplier = $ref->supplier ? $this->registry->get( $ref->supplier ) : null;

			if ( null === $supplier || null === $key ) {
				continue;
			}

			try {
				$result = $supplier->getInventory( $ref );
			} catch ( Throwable $e ) {
				$this->logger->warning(
					'Inventory aggregation: supplier threw',
					array( 'supplier' => $key, 'err' => $e->getMessage() )
				);
				$errors[ $key ] = $e->getMessage();
				continue;
			}

			$perSupplier[ $key ] = $result;

			if ( ! $result->ok ) {
				$errors[ $key ] = $result->error ?? 'Inventory lookup failed.';
				continue;
			}

			$total  += $result->totalAvailable;
			$inStock = $inStock || $result->inStock;

			foreach ( $result->warehouses as $wh ) {
				if ( $wh instanceof Warehouse ) {
					$warehouses[] = $wh->supplier ? $wh : $wh->withSupplier( $key );
				}
			}
		}

		return new AggregatedInventory(
			inStock: $inStock,
			totalAvailable: $total,
			warehouses: $warehouses,
			perSupplier: $perSupplier,
			errors: $errors,
		);
	}
}
