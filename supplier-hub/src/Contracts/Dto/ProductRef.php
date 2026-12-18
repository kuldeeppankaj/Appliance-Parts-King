<?php

declare( strict_types=1 );

namespace SupplierHub\Contracts\Dto;

use SupplierHub\Contracts\SupplierKey;

/**
 * A supplier-agnostic reference to a single part.
 *
 * Carries BOTH identity schemes so either adapter can resolve it:
 *  - mSupply: `sku` (= part number) + `make` (brand/MAKE).
 *  - Encompass: the triple (`basePN`, `mfgCode`, `partNumber`).
 * Cross-supplier matching keys (`mpn`, `oem`, `brand`) are also carried for
 * the deduplicator. `altNumbers` holds additional identifiers (alternate/sub
 * part numbers) used as extra MPN-class match keys — Encompass exposes no true
 * OEM number, so alternates are the practical substitute (see MatchKey).
 */
final class ProductRef {

	/**
	 * @param string[] $altNumbers Alternate/sub part numbers for matching.
	 */
	public function __construct(
		public readonly ?SupplierKey $supplier = null,
		// mSupply identity.
		public readonly ?string $sku = null,
		public readonly ?string $make = null,
		// Encompass identity.
		public readonly ?string $basePN = null,
		public readonly ?string $mfgCode = null,
		public readonly ?string $partNumber = null,
		// Cross-supplier match keys.
		public readonly ?string $mpn = null,
		public readonly ?string $oem = null,
		public readonly ?string $brand = null,
		public readonly array $altNumbers = array(),
	) {}

	/**
	 * Build an mSupply-flavoured reference.
	 *
	 * @param string[] $altNumbers
	 */
	public static function forMSupply( string $sku, string $make = '', ?string $mpn = null, array $altNumbers = array() ): self {
		return new self(
			supplier: SupplierKey::MSUPPLY,
			sku: $sku,
			make: $make !== '' ? $make : null,
			mpn: $mpn ?? $sku,
			brand: $make !== '' ? $make : null,
			altNumbers: $altNumbers,
		);
	}

	/**
	 * Build an Encompass-flavoured reference from its identity triple.
	 *
	 * @param string[] $altNumbers
	 */
	public static function forEncompass( string $basePN, string $mfgCode, string $partNumber, array $altNumbers = array() ): self {
		return new self(
			supplier: SupplierKey::ENCOMPASS,
			basePN: $basePN,
			mfgCode: $mfgCode,
			partNumber: $partNumber,
			mpn: $partNumber,
			brand: $mfgCode,
			altNumbers: $altNumbers,
		);
	}
}
