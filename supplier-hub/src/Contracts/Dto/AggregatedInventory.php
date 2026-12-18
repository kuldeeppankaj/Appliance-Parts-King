<?php

declare( strict_types=1 );

namespace SupplierHub\Contracts\Dto;

/**
 * Real-time inventory for one product aggregated across ALL suppliers that
 * carry it (SOW Module 2).
 *
 * `totalAvailable` is the summed quantity across every supplier's warehouses.
 * `warehouses` is the flattened, supplier-tagged per-warehouse breakdown.
 * `perSupplier` keeps each supplier's own InventoryResult for detail views and
 * fulfillment selection (Phase 5).
 */
final class AggregatedInventory {

	/**
	 * @param Warehouse[]                       $warehouses  Flattened, supplier-tagged.
	 * @param array<string, InventoryResult>    $perSupplier Keyed by supplier value.
	 * @param array<string, string>             $errors      Supplier value => error message.
	 */
	public function __construct(
		public readonly bool $inStock,
		public readonly int $totalAvailable,
		public readonly array $warehouses = array(),
		public readonly array $perSupplier = array(),
		public readonly array $errors = array(),
	) {}

	/**
	 * True when every consulted supplier failed (nothing reliable to show).
	 * Callers can then fail-open (treat as "unknown") rather than "0 stock".
	 */
	public function allFailed(): bool {
		return empty( $this->perSupplier ) || count( $this->errors ) >= count( $this->perSupplier );
	}

	/**
	 * @return array<string, mixed>
	 */
	public function toArray(): array {
		return array(
			'in_stock'        => $this->inStock,
			'total_available' => $this->totalAvailable,
			'warehouses'      => array_map(
				static fn ( Warehouse $w ): array => array(
					'supplier'     => $w->supplier ?? null,
					'available'    => $w->available,
					'number'       => $w->number,
					'name'         => $w->name,
					'city'         => $w->city,
					'state'        => $w->state,
					'transit_days' => $w->transitDays,
				),
				$this->warehouses
			),
			'errors'          => $this->errors,
		);
	}
}
