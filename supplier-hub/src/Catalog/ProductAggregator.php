<?php

declare( strict_types=1 );

namespace SupplierHub\Catalog;

use SupplierHub\Contracts\Dto\ProductRef;
use SupplierHub\Contracts\Dto\UnifiedProduct;
use SupplierHub\Contracts\Dto\UnifiedProductDetail;
use SupplierHub\Inventory\InventoryAggregator;
use SupplierHub\Support\Logger;
use SupplierHub\Suppliers\SupplierRegistry;
use Throwable;

/**
 * Builds the unified product-detail payload (SOW Module 2).
 *
 * Given a product reference, resolves the product from each supplier that
 * carries it, merges the display info (name, description, image, brand, specs)
 * into one UnifiedProduct, and attaches real-time aggregated inventory.
 *
 * Merge policy: the first supplier that returns a non-empty value for a field
 * wins; later suppliers fill gaps only. Supplier order follows the registry's
 * enabled order (so the site's preferred supplier's copy leads).
 */
final class ProductAggregator {

	public function __construct(
		private readonly SupplierRegistry $registry,
		private readonly InventoryAggregator $inventory,
		private readonly Logger $logger,
	) {}

	/**
	 * Build the PDP payload from a product reference.
	 *
	 * @param ProductRef[] $extraRefs Additional supplier refs for the same product
	 *                                (e.g. the `sources` from a deduped search hit).
	 */
	public function detail( ProductRef $ref, array $extraRefs = array() ): ?UnifiedProductDetail {
		$refs = array_merge( array( $ref ), $extraRefs );

		/** @var UnifiedProduct[] $resolved */
		$resolved = array();
		foreach ( $refs as $r ) {
			if ( ! $r instanceof ProductRef || null === $r->supplier ) {
				continue;
			}
			$supplier = $this->registry->get( $r->supplier );
			if ( null === $supplier ) {
				continue;
			}
			try {
				$product = $supplier->getProduct( $r );
			} catch ( Throwable $e ) {
				$this->logger->warning(
					'ProductAggregator: getProduct threw',
					array( 'supplier' => $r->supplier->value, 'err' => $e->getMessage() )
				);
				continue;
			}
			if ( $product instanceof UnifiedProduct ) {
				$resolved[] = $product;
			}
		}

		if ( ! $resolved ) {
			return null;
		}

		$merged = $this->mergeProducts( $resolved );

		$inventory = $this->inventory->forProduct( $merged );

		return new UnifiedProductDetail(
			product: $merged,
			inventory: $inventory,
			specs: $this->mergeSpecs( $resolved ),
		);
	}

	/**
	 * Merge several supplier copies of the same product into one.
	 * First non-empty value per field wins; all source refs are collected.
	 *
	 * @param UnifiedProduct[] $products
	 */
	private function mergeProducts( array $products ): UnifiedProduct {
		$primary = $products[0];

		$name        = $primary->name;
		$brand       = $primary->brand;
		$mpn         = $primary->mpn;
		$description = $primary->description;
		$imageUrl    = $primary->imageUrl;
		$price       = $primary->price;
		$availability = $primary->availability;

		/** @var ProductRef[] $sources */
		$sources  = array();
		$haveKeys = array();
		foreach ( $products as $p ) {
			foreach ( ( $p->sources ?: array( $p->ref ) ) as $s ) {
				$k = $s->supplier?->value ?? '';
				if ( ! isset( $haveKeys[ $k ] ) ) {
					$sources[]      = $s;
					$haveKeys[ $k ] = true;
				}
			}

			// Fill gaps from later suppliers.
			$brand        = $brand ?: $p->brand;
			$mpn          = $mpn ?: $p->mpn;
			$description  = ( null !== $description && '' !== $description ) ? $description : $p->description;
			$imageUrl     = $imageUrl ?: $p->imageUrl;
			$price        = $price ?? $p->price;
			$availability = $availability ?? $p->availability;
			if ( '' === $name ) {
				$name = $p->name;
			}
		}

		return new UnifiedProduct(
			supplier: $primary->supplier,
			ref: $primary->ref,
			name: $name,
			partNumber: $primary->partNumber,
			brand: $brand,
			mpn: $mpn,
			description: $description,
			imageUrl: $imageUrl,
			price: $price,
			availability: $availability,
			sources: $sources,
			raw: $primary->raw,
		);
	}

	/**
	 * Merge specification maps from each supplier's raw payload.
	 * Later suppliers only add keys the earlier ones lacked.
	 *
	 * @param UnifiedProduct[] $products
	 * @return array<string,mixed>
	 */
	private function mergeSpecs( array $products ): array {
		$specs = array();
		foreach ( $products as $p ) {
			$raw = is_array( $p->raw ) ? $p->raw : array();
			$candidate = $raw['specs'] ?? $raw['specifications'] ?? array();
			if ( is_array( $candidate ) ) {
				foreach ( $candidate as $k => $v ) {
					if ( ! array_key_exists( $k, $specs ) ) {
						$specs[ $k ] = $v;
					}
				}
			}
		}

		return $specs;
	}
}
