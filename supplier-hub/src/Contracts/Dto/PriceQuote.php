<?php

declare( strict_types=1 );

namespace SupplierHub\Contracts\Dto;

use SupplierHub\Contracts\SupplierKey;

/**
 * A supplier's raw (pre-markup) price for a part at a given quantity.
 *
 * The Hub's PricingEngine (Phase 3) collects one of these per supplier, takes
 * the highest, and applies markup to produce the customer-facing price.
 */
final class PriceQuote {

	public function __construct(
		public readonly SupplierKey $supplier,
		public readonly float $price,
		public readonly int $quantity = 1,
		public readonly ?float $cost = null,
		public readonly string $currency = 'USD',
	) {}
}
