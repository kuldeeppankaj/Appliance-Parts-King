<?php

declare( strict_types=1 );

namespace SupplierHub\Contracts\Dto;

use SupplierHub\Contracts\SupplierKey;

/**
 * Result of submitting a SupplierOrder to a supplier.
 *
 * `reference` is the supplier's own order/reference number, stored back onto
 * the WC order under `_shub_supplier_orders` for status sync and CRM.
 */
final class OrderResult {

	public function __construct(
		public readonly SupplierKey $supplier,
		public readonly bool $success,
		public readonly ?string $reference = null,
		/** @var string[] */
		public readonly array $orderNumbers = array(),
		public readonly ?string $transactionId = null,
		public readonly ?string $error = null,
		public readonly array $raw = array(),
	) {}

	public static function failed( SupplierKey $supplier, string $error ): self {
		return new self( supplier: $supplier, success: false, error: $error );
	}
}
