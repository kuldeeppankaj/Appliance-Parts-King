<?php

declare( strict_types=1 );

namespace SupplierHub\Inventory;

use SupplierHub\Contracts\Dto\ProductRef;
use SupplierHub\Contracts\Dto\ValidationResult;
use SupplierHub\Support\Settings;

/**
 * Real-time inventory validation before checkout (SOW Module 2).
 *
 * The reusable core: given line items (a ProductRef + requested qty each), it
 * fetches live aggregated inventory and returns a per-line verdict. WooCommerce
 * checkout-hook wiring (blocking the order, cart notices) is layered on in
 * Phase 4/5 — this class stays framework-light so it can be unit-tested and
 * reused.
 *
 * Fail mode for "all suppliers errored" is configurable:
 *   fail_open   (default) — verdict UNKNOWN counts as passing (don't block a
 *                           sale on a transient supplier outage).
 *   fail_closed           — verdict UNKNOWN blocks.
 */
final class CheckoutInventoryValidator {

	public const FAIL_OPEN   = 'fail_open';
	public const FAIL_CLOSED = 'fail_closed';

	public function __construct(
		private readonly InventoryAggregator $aggregator,
		private readonly Settings $settings,
	) {}

	/**
	 * Validate a single line.
	 *
	 * @param ProductRef[] $sources All supplier refs for this product.
	 */
	public function validateLine( string $sku, array $sources, int $requested ): ValidationResult {
		$requested = max( 1, $requested );

		$inv = $this->aggregator->forRefs( $sources );

		if ( $inv->allFailed() ) {
			return new ValidationResult(
				sku: $sku,
				requested: $requested,
				available: 0,
				verdict: ValidationResult::UNKNOWN,
				message: 'Live availability could not be confirmed.',
			);
		}

		$available = $inv->totalAvailable;

		if ( $available <= 0 ) {
			return new ValidationResult( $sku, $requested, 0, ValidationResult::UNAVAILABLE, 'Out of stock.' );
		}

		if ( $available < $requested ) {
			return new ValidationResult(
				$sku,
				$requested,
				$available,
				ValidationResult::INSUFFICIENT,
				sprintf( 'Only %d in stock.', $available )
			);
		}

		return new ValidationResult( $sku, $requested, $available, ValidationResult::OK );
	}

	/**
	 * Validate a batch of lines.
	 *
	 * @param array<int, array{sku:string, sources:ProductRef[], qty:int}> $lines
	 * @return array{ok: bool, results: ValidationResult[], blocking: ValidationResult[]}
	 */
	public function validate( array $lines ): array {
		$results  = array();
		$blocking = array();
		$failMode = $this->failMode();

		foreach ( $lines as $line ) {
			$sku      = (string) ( $line['sku'] ?? '' );
			$sources  = $line['sources'] ?? array();
			$qty      = (int) ( $line['qty'] ?? 1 );
			$result   = $this->validateLine( $sku, $sources, $qty );
			$results[] = $result;

			if ( ! $this->lineAcceptable( $result, $failMode ) ) {
				$blocking[] = $result;
			}
		}

		return array(
			'ok'       => empty( $blocking ),
			'results'  => $results,
			'blocking' => $blocking,
		);
	}

	private function lineAcceptable( ValidationResult $r, string $failMode ): bool {
		if ( $r->passed() ) {
			return true;
		}
		if ( ValidationResult::UNKNOWN === $r->verdict ) {
			return self::FAIL_OPEN === $failMode;
		}

		return false; // insufficient / unavailable always block.
	}

	private function failMode(): string {
		$mode = (string) $this->settings->get( 'inventory_fail_mode', self::FAIL_OPEN );

		return self::FAIL_CLOSED === $mode ? self::FAIL_CLOSED : self::FAIL_OPEN;
	}
}
