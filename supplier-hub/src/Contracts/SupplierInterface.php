<?php

declare( strict_types=1 );

namespace SupplierHub\Contracts;

use SupplierHub\Contracts\Dto\InventoryResult;
use SupplierHub\Contracts\Dto\OrderResult;
use SupplierHub\Contracts\Dto\OrderStatus;
use SupplierHub\Contracts\Dto\PriceQuote;
use SupplierHub\Contracts\Dto\ProductRef;
use SupplierHub\Contracts\Dto\SupplierOrder;
use SupplierHub\Contracts\Dto\UnifiedProduct;

/**
 * The single seam every supplier is accessed through.
 *
 * Adapters implement this by delegating to the existing supplier plugins'
 * public services/helpers — the rest of Supplier Hub never references a
 * supplier plugin directly, so adding a supplier later means one new adapter
 * and zero core changes.
 *
 * Phase 0 implements search() + getInventory(); the remaining methods are
 * declared here (contract-first) and built in their respective phases.
 */
interface SupplierInterface {

	/** Canonical supplier key (drives the `_shub_supplier` flag). */
	public function key(): SupplierKey;

	/** Whether the underlying supplier plugin is active and configured. */
	public function isAvailable(): bool;

	/**
	 * Search this supplier.
	 *
	 * @return UnifiedProduct[]
	 */
	public function search( string $term ): array;

	/** Resolve a single product to unified shape, or null if not found. */
	public function getProduct( ProductRef $ref ): ?UnifiedProduct;

	/** Real-time inventory (with warehouse breakdown) for a part. */
	public function getInventory( ProductRef $ref ): InventoryResult;

	/** Raw (pre-markup) price for a part at a quantity, or null if unavailable. [Phase 3] */
	public function getPrice( ProductRef $ref, int $qty = 1 ): ?PriceQuote;

	/** Submit this supplier's slice of a split order. [Phase 6] */
	public function placeOrder( SupplierOrder $order ): OrderResult;

	/** Poll fulfillment status for a previously placed supplier order. [Phase 6] */
	public function getOrderStatus( string $supplierRef ): OrderStatus;
}
