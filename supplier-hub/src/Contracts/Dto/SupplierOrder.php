<?php

declare( strict_types=1 );

namespace SupplierHub\Contracts\Dto;

use SupplierHub\Contracts\SupplierKey;

/**
 * One supplier's slice of a split WooCommerce order, ready to submit.
 *
 * Built by the OrderSplitter (Phase 6) from WC line items grouped by the
 * `_shub_supplier` flag. `items` shape is intentionally generic; each adapter
 * maps it to its supplier's payload.
 */
final class SupplierOrder {

	/**
	 * @param array<int, array<string, mixed>> $items      Line items for this supplier.
	 * @param array<string, mixed>             $shipTo     Ship-to address.
	 * @param array<string, mixed>             $meta       Extra context (shipping method, etc.).
	 */
	public function __construct(
		public readonly SupplierKey $supplier,
		public readonly int $wcOrderId,
		public readonly array $items,
		public readonly array $shipTo = array(),
		public readonly array $meta = array(),
	) {}
}
