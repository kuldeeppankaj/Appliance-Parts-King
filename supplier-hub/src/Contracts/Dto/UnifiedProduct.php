<?php

declare( strict_types=1 );

namespace SupplierHub\Contracts\Dto;

use SupplierHub\Contracts\SupplierKey;

/**
 * A single product normalized to one shape, regardless of source supplier.
 *
 * This is what search/catalog code works with so it never has to know whether
 * a product came from mSupply (WC DB) or Encompass (runtime API).
 *
 * `sources` holds one entry per supplier that carries this product; after the
 * deduplicator merges two supplier rows into one displayed product, both
 * appear here so inventory/pricing/fulfillment can consult each.
 */
final class UnifiedProduct {

	/**
	 * @param ProductRef[] $sources One ref per supplier carrying this product.
	 */
	public function __construct(
		public readonly SupplierKey $supplier,
		public readonly ProductRef $ref,
		public readonly string $name,
		public readonly string $partNumber,
		public readonly ?string $brand = null,
		public readonly ?string $mpn = null,
		public readonly ?string $description = null,
		public readonly ?string $imageUrl = null,
		public readonly ?float $price = null,
		public readonly ?int $availability = null,
		public readonly array $sources = array(),
		/** Raw supplier payload, for debugging / spike reporting. */
		public readonly array $raw = array(),
	) {}

	/**
	 * @return array<string, mixed>
	 */
	public function toArray(): array {
		return array(
			'supplier'     => $this->supplier->value,
			'name'         => $this->name,
			'partNumber'   => $this->partNumber,
			'brand'        => $this->brand,
			'mpn'          => $this->mpn,
			'price'        => $this->price,
			'availability' => $this->availability,
			'sources'      => array_map(
				static fn ( ProductRef $r ): ?string => $r->supplier?->value,
				$this->sources
			),
		);
	}
}
