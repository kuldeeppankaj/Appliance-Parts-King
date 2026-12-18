<?php

declare( strict_types=1 );

namespace SupplierHub\Contracts\Dto;

use SupplierHub\Contracts\SupplierKey;

/**
 * Normalized inventory response for a part from one supplier.
 *
 * `ok = false` means the supplier call failed (transport/API); callers should
 * fail-open (treat as "unknown", show the other supplier) rather than as
 * zero stock.
 */
final class InventoryResult {

	/**
	 * @param Warehouse[] $warehouses Per-warehouse breakdown.
	 */
	public function __construct(
		public readonly SupplierKey $supplier,
		public readonly bool $ok,
		public readonly int $totalAvailable = 0,
		public readonly bool $inStock = false,
		public readonly array $warehouses = array(),
		public readonly ?string $error = null,
		public readonly array $raw = array(),
	) {}

	public static function failed( SupplierKey $supplier, string $error ): self {
		return new self( supplier: $supplier, ok: false, error: $error );
	}
}
