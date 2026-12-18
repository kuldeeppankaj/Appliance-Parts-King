<?php

declare( strict_types=1 );

namespace SupplierHub\Contracts\Dto;

/**
 * A single warehouse's stock for a part, normalized across suppliers.
 *
 * mSupply provides `number`/`name` + qty; Encompass provides `city`/`state`
 * + qty. Both are mapped here; unavailable fields are null. Location fields
 * feed the nearest-warehouse selection in Phase 5.
 *
 * `supplier` is the SupplierKey value; adapters may leave it null (their result
 * is already supplier-scoped), and the InventoryAggregator stamps it when it
 * flattens warehouses from multiple suppliers into one list.
 */
final class Warehouse {

	public function __construct(
		public readonly int $available,
		public readonly ?string $number = null,
		public readonly ?string $name = null,
		public readonly ?string $city = null,
		public readonly ?string $state = null,
		public readonly ?int $transitDays = null,
		public readonly ?string $supplier = null,
	) {}

	/**
	 * Return a copy of this warehouse tagged with a supplier key.
	 */
	public function withSupplier( string $supplier ): self {
		return new self(
			available: $this->available,
			number: $this->number,
			name: $this->name,
			city: $this->city,
			state: $this->state,
			transitDays: $this->transitDays,
			supplier: $supplier,
		);
	}
}
