<?php

declare( strict_types=1 );

namespace SupplierHub\Contracts\Dto;

/**
 * Outcome of validating one line's requested quantity against real-time
 * aggregated inventory (SOW Module 2 — pre-checkout validation).
 *
 * verdict:
 *   'ok'          — enough stock across suppliers.
 *   'insufficient'— some stock, but less than requested (`available` < `requested`).
 *   'unavailable' — zero stock across all suppliers.
 *   'unknown'     — all suppliers errored; caller decides (fail-open/closed).
 */
final class ValidationResult {

	public const OK           = 'ok';
	public const INSUFFICIENT = 'insufficient';
	public const UNAVAILABLE  = 'unavailable';
	public const UNKNOWN      = 'unknown';

	public function __construct(
		public readonly string $sku,
		public readonly int $requested,
		public readonly int $available,
		public readonly string $verdict,
		public readonly string $message = '',
	) {}

	public function passed(): bool {
		return self::OK === $this->verdict;
	}
}
