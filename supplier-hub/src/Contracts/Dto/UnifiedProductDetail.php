<?php

declare( strict_types=1 );

namespace SupplierHub\Contracts\Dto;

/**
 * The full unified product-detail payload (SOW Module 2): merged product info
 * from one or both suppliers plus real-time aggregated inventory.
 *
 * This is what the PDP route/loader (Theme Phase C) turns into the view's
 * $hub_data. Kept supplier-agnostic.
 */
final class UnifiedProductDetail {

	/**
	 * @param array<string,mixed> $specs Merged specification key => value.
	 */
	public function __construct(
		public readonly UnifiedProduct $product,
		public readonly AggregatedInventory $inventory,
		public readonly array $specs = array(),
	) {}

	/**
	 * @return array<string, mixed>
	 */
	public function toArray(): array {
		return array(
			'product'   => $this->product->toArray(),
			'inventory' => $this->inventory->toArray(),
			'specs'     => $this->specs,
		);
	}
}
