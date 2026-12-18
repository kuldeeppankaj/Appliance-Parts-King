<?php

declare( strict_types=1 );

namespace SupplierHub\Contracts\Dto;

use SupplierHub\Contracts\SupplierKey;

/**
 * Normalized fulfillment status for a supplier's order slice.
 *
 * `wcStatus` is the WooCommerce status this maps to (e.g. processing,
 * completed, on-hold); the OrderStatusAggregator (Phase 6) rolls the per-
 * supplier statuses of a split order into one WC order status.
 */
final class OrderStatus {

	/**
	 * @param string[] $trackingNumbers Carrier tracking numbers, if any.
	 */
	public function __construct(
		public readonly SupplierKey $supplier,
		public readonly bool $ok,
		public readonly ?string $supplierStatus = null,
		public readonly ?string $wcStatus = null,
		public readonly array $trackingNumbers = array(),
		public readonly ?string $error = null,
		public readonly array $raw = array(),
	) {}

	public static function failed( SupplierKey $supplier, string $error ): self {
		return new self( supplier: $supplier, ok: false, error: $error );
	}
}
