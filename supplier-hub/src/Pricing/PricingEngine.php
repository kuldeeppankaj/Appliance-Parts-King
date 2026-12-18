<?php

declare( strict_types=1 );

namespace SupplierHub\Pricing;

use SupplierHub\Contracts\Dto\ProductRef;
use SupplierHub\Contracts\Dto\UnifiedPrice;
use SupplierHub\Contracts\Dto\UnifiedProduct;
use SupplierHub\Support\Logger;
use SupplierHub\Suppliers\SupplierRegistry;
use Throwable;

/**
 * Unified customer pricing across suppliers (SOW Module 3).
 *
 * Confirmed business rule: take the HIGHEST supplier price, then apply markup.
 * Collects each supplier's raw price via its adapter getPrice(), selects the
 * max as the base, and runs it through the shared MarkupEngine.
 *
 * Fail-open: a supplier that errors is skipped; pricing uses the remaining
 * suppliers. If none return a price, the result is marked unavailable.
 */
final class PricingEngine {

	public function __construct(
		private readonly SupplierRegistry $registry,
		private readonly MarkupEngine $markup,
		private readonly Logger $logger,
	) {}

	/**
	 * Price a unified product.
	 *
	 * Prices from the product's PRIMARY supplier source (its own `ref` /
	 * `supplier`) so the search card and the PDP — which share this method — show
	 * the identical price. For a part carried by both suppliers the primary is
	 * mSupply (see Deduplicator::merge), whose DB regular price is exactly what
	 * the mSupply PDP reflects; the other supplier rides along as a stock source
	 * only, not a pricing input, avoiding a card/PDP mismatch.
	 *
	 * Falls back to the full set of sources (highest-supplier-price rule) only
	 * when the primary source yields no live price, then to the product's already
	 * captured price, so a price still displays.
	 */
	public function priceForProduct( UnifiedProduct $product, int $qty = 1 ): UnifiedPrice {
		// PRIMARY source first: the product's own ref (its display supplier).
		$primaryRef = $product->ref;
		$priced     = ( $primaryRef instanceof ProductRef && null !== $primaryRef->supplier )
			? $this->priceForRefs( array( $primaryRef ), $qty )
			: UnifiedPrice::unavailable();

		// Fallback A: any source (highest-price rule) when the primary had none.
		if ( ! $priced->ok ) {
			$refs   = $product->sources ?: array( $product->ref );
			$priced = $this->priceForRefs( $refs, $qty );
		}

		if ( ! $priced->ok && null !== $product->price && $product->price > 0 ) {
			$base  = (float) apply_filters( 'supplier_hub_price_base', (float) $product->price, array() );
			$final = $this->markup->applyFloat( $base );

			return new UnifiedPrice(
				price: $final,
				rawBase: $base,
				perSupplier: array( ( $product->supplier->value ?? 'unknown' ) => (float) $product->price ),
				ok: true,
			);
		}

		return $priced;
	}

	/**
	 * @param ProductRef[] $refs One ref per supplier.
	 */
	public function priceForRefs( array $refs, int $qty = 1 ): UnifiedPrice {
		$qty         = max( 1, $qty );
		$perSupplier = array();

		foreach ( $refs as $ref ) {
			if ( ! $ref instanceof ProductRef || null === $ref->supplier ) {
				continue;
			}
			$supplier = $this->registry->get( $ref->supplier );
			if ( null === $supplier ) {
				continue;
			}

			try {
				$quote = $supplier->getPrice( $ref, $qty );
			} catch ( Throwable $e ) {
				$this->logger->warning(
					'PricingEngine: getPrice threw',
					array( 'supplier' => $ref->supplier->value, 'err' => $e->getMessage() )
				);
				continue;
			}

			if ( null !== $quote && $quote->price > 0 ) {
				$perSupplier[ $ref->supplier->value ] = $quote->price;
			}
		}

		if ( ! $perSupplier ) {
			return UnifiedPrice::unavailable();
		}

		// Confirmed rule: HIGHEST supplier price is the base.
		$base = max( $perSupplier );

		/**
		 * Filter the pre-markup base price.
		 *
		 * @param float               $base
		 * @param array<string,float> $perSupplier
		 */
		$base = (float) apply_filters( 'supplier_hub_price_base', $base, $perSupplier );

		$final = $this->markup->applyFloat( $base );

		return new UnifiedPrice(
			price: $final,
			rawBase: $base,
			perSupplier: $perSupplier,
			ok: true,
		);
	}

	/**
	 * Re-validate a previously shown price at checkout against a live re-price.
	 *
	 * Returns the fresh UnifiedPrice plus whether it still matches what the
	 * customer was shown (within a cent). Callers (Phase 4/5 checkout) decide
	 * how to handle a mismatch.
	 *
	 * @param ProductRef[] $refs
	 * @return array{price: UnifiedPrice, changed: bool, shown: float}
	 */
	public function revalidate( array $refs, float $shownPrice, int $qty = 1 ): array {
		$fresh = $this->priceForRefs( $refs, $qty );

		$changed = ! $fresh->ok || abs( $fresh->price - $shownPrice ) >= 0.01;

		return array(
			'price'   => $fresh,
			'changed' => $changed,
			'shown'   => $shownPrice,
		);
	}
}
