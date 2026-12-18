<?php

declare( strict_types=1 );

namespace SupplierHub\Contracts\Dto;

/**
 * The single customer-facing price for a product (SOW Module 3).
 *
 * `rawBase` is the pre-markup base (the HIGHEST supplier price by the confirmed
 * rule); `price` is that base after markup. `perSupplier` records each
 * supplier's raw quote for transparency/auditing.
 */
final class UnifiedPrice {

	/**
	 * @param array<string, float> $perSupplier supplier value => raw price.
	 */
	public function __construct(
		public readonly float $price,
		public readonly float $rawBase,
		public readonly array $perSupplier = array(),
		public readonly bool $ok = true,
	) {}

	public static function unavailable(): self {
		return new self( price: 0.0, rawBase: 0.0, perSupplier: array(), ok: false );
	}

	/**
	 * @return array<string, mixed>
	 */
	public function toArray(): array {
		return array(
			'price'        => $this->price,
			'raw_base'     => $this->rawBase,
			'per_supplier' => $this->perSupplier,
			'ok'           => $this->ok,
		);
	}
}
