<?php

declare( strict_types=1 );

namespace SupplierHub\Search;

use SupplierHub\Contracts\Dto\ProductRef;
use SupplierHub\Contracts\Dto\UnifiedProduct;
use SupplierHub\Contracts\SupplierKey;

/**
 * Collapses duplicate products across suppliers into one displayed listing
 * (SOW Module 1).
 *
 * Two products from different suppliers that resolve to the same strongest
 * MatchKey (MPN -> OEM -> Brand+Part) are merged into a single UnifiedProduct
 * whose `sources[]` carries a ProductRef for EACH supplier that stocks it, so
 * later inventory/pricing/fulfillment can consult both.
 *
 * Grouping is stable and order-preserving: the first-seen product for a key is
 * the "primary" (its display fields win); subsequent matches only contribute
 * their source ref and fill gaps (price/availability/image) if the primary
 * lacked them.
 */
final class Deduplicator {

	private bool $withAltNumbers = true;

	public function setAltNumberMatching( bool $on ): void {
		$this->withAltNumbers = $on;
	}

	/**
	 * @param UnifiedProduct[] $products
	 * @return UnifiedProduct[] Deduplicated, order-preserving.
	 */
	public function dedupe( array $products ): array {
		/** @var UnifiedProduct[] $groups The primary product per group, in first-seen order. */
		$groups = array();
		/** @var array<string, int> $keyToGroup Any candidate key -> group index. */
		$keyToGroup = array();

		foreach ( $products as $product ) {
			if ( ! $product instanceof UnifiedProduct ) {
				continue;
			}

			$candidates = MatchKey::candidates( $product, $this->withAltNumbers );
			if ( ! $candidates ) {
				// No match key at all — its own listing (unique group).
				$groups[] = $product;
				continue;
			}

			// Match if ANY candidate key already belongs to a group.
			$groupIndex = null;
			foreach ( $candidates as $c ) {
				if ( isset( $keyToGroup[ $c['key'] ] ) ) {
					$groupIndex = $keyToGroup[ $c['key'] ];
					break;
				}
			}

			if ( null === $groupIndex ) {
				// New group.
				$groupIndex            = count( $groups );
				$groups[ $groupIndex ] = $product;
			} else {
				// Merge into the existing group's primary.
				$groups[ $groupIndex ] = $this->merge( $groups[ $groupIndex ], $product );
			}

			// Register ALL of this product's keys to the group so future
			// products matching on any of them collapse here too.
			foreach ( $candidates as $c ) {
				if ( ! isset( $keyToGroup[ $c['key'] ] ) ) {
					$keyToGroup[ $c['key'] ] = $groupIndex;
				}
			}
		}

		if ( defined( 'SUPPLIER_HUB_DEBUG_SEARCH' ) && SUPPLIER_HUB_DEBUG_SEARCH && function_exists( 'error_log' ) ) {
			$in  = array();
			foreach ( $products as $p ) {
				if ( $p instanceof UnifiedProduct ) {
					$in[] = ( $p->supplier->value ?? '?' ) . ':' . ( $p->partNumber ?? '' ) . '(p=' . var_export( $p->price, true ) . ',a=' . var_export( $p->availability, true ) . ')';
				}
			}
			$out = array();
			foreach ( $groups as $g ) {
				$out[] = ( $g->supplier->value ?? '?' ) . ':' . ( $g->partNumber ?? '' );
			}
			error_log( '[shub-dedup] IN(' . count( $in ) . ')=' . implode( ' | ', $in ) );
			error_log( '[shub-dedup] OUT(' . count( $out ) . ')=' . implode( ' | ', $out ) );
		}

		return array_values( $groups );
	}

	/**
	 * Merge a duplicate `$dup` into the established `$primary`.
	 *
	 * The DISPLAY winner's identity fields (name, part number, brand, mpn, image,
	 * raw/url basis) win; the other product contributes only its source ref and
	 * back-fills any missing scalar the winner lacked.
	 *
	 * Winner selection (independent of supplier search order): when the same part
	 * is carried by BOTH mSupply and Encompass, mSupply wins — it is a real
	 * WooCommerce product with a canonical PDP, a DB regular price and a stored
	 * image, so the card identity/image/link/price all line up with that PDP.
	 * Encompass then rides along as a secondary source (extra stock / fulfillment).
	 * When neither is mSupply, first-seen (the passed-in `$primary`) stays winner.
	 */
	private function merge( UnifiedProduct $primary, UnifiedProduct $dup ): UnifiedProduct {
		// Decide which product supplies the DISPLAY fields. Rule (client feedback):
		//   1. IN-STOCK wins over out-of-stock.
		//   2. If both in-stock (or both out-of-stock), the CHEAPER price wins.
		//   3. A supplier with a valid price (>0) is preferred over one without.
		//   4. Ties fall back to the first-seen ($primary).
		if ( $this->prefer( $dup, $primary ) ) {
			$winner = $dup;
			$other  = $primary;
		} else {
			$winner = $primary;
			$other  = $dup;
		}

		if ( defined( 'SUPPLIER_HUB_DEBUG_SEARCH' ) && SUPPLIER_HUB_DEBUG_SEARCH && function_exists( 'error_log' ) ) {
			error_log( sprintf(
				'[shub-dedup] merge part=%s | primary=%s price=%s avail=%s | dup=%s price=%s avail=%s | WINNER=%s',
				(string) ( $primary->partNumber ?? '' ),
				(string) ( $primary->supplier->value ?? '?' ),
				var_export( $primary->price, true ),
				var_export( $primary->availability, true ),
				(string) ( $dup->supplier->value ?? '?' ),
				var_export( $dup->price, true ),
				var_export( $dup->availability, true ),
				(string) ( $winner->supplier->value ?? '?' )
			) );
		}

		// Combine source refs, de-duplicating by supplier. Keep the WINNER's own
		// source(s) first so downstream (pricing/url) treats it as authoritative.
		/** @var ProductRef[] $sources */
		$sources  = $winner->sources ?: array( $winner->ref );
		$haveKeys = array();
		foreach ( $sources as $s ) {
			$haveKeys[ $s->supplier?->value ?? '' ] = true;
		}
		foreach ( ( $other->sources ?: array( $other->ref ) ) as $s ) {
			$k = $s->supplier?->value ?? '';
			if ( ! isset( $haveKeys[ $k ] ) ) {
				$sources[]      = $s;
				$haveKeys[ $k ] = true;
			}
		}

		return new UnifiedProduct(
			supplier: $winner->supplier,
			ref: $winner->ref,
			name: $winner->name,
			partNumber: $winner->partNumber,
			brand: $winner->brand ?? $other->brand,
			mpn: $winner->mpn ?? $other->mpn,
			description: $winner->description ?? $other->description,
			imageUrl: $winner->imageUrl ?? $other->imageUrl,
			// Winner's price is the display price (the cheaper/in-stock supplier).
			price: $winner->price ?? $other->price,
			// Availability: sum is misleading across suppliers; keep the max known.
			availability: $this->maxNullable( $winner->availability, $other->availability ),
			sources: $sources,
			raw: $winner->raw,
		);
	}

	/**
	 * Should $candidate win the display over the current $current?
	 *   1. in-stock beats out-of-stock,
	 *   2. else a valid price (>0) beats a missing/zero price,
	 *   3. else the cheaper price wins,
	 *   4. else keep $current (no change / tie).
	 */
	private function prefer( UnifiedProduct $candidate, UnifiedProduct $current ): bool {
		$cIn = $this->inStock( $candidate );
		$uIn = $this->inStock( $current );
		if ( $cIn !== $uIn ) {
			return $cIn; // in-stock candidate wins; out-of-stock candidate loses.
		}

		$cHasPrice = $this->hasPrice( $candidate );
		$uHasPrice = $this->hasPrice( $current );
		if ( $cHasPrice !== $uHasPrice ) {
			return $cHasPrice; // the one with a real price wins.
		}
		if ( ! $cHasPrice && ! $uHasPrice ) {
			return false; // neither priced — keep current.
		}

		// Both priced (and same stock bucket): cheaper wins. Strictly less-than so a
		// tie keeps $current (first-seen / mSupply-order-dependent, stable).
		return (float) $candidate->price < (float) $current->price;
	}

	/** A product is "in stock" when its known availability is >= 1. Null = unknown = not in stock for ranking. */
	private function inStock( UnifiedProduct $p ): bool {
		return null !== $p->availability && (int) $p->availability >= 1;
	}

	/** Has a usable price (> 0). */
	private function hasPrice( UnifiedProduct $p ): bool {
		return null !== $p->price && (float) $p->price > 0;
	}

	private function maxNullable( ?int $a, ?int $b ): ?int {
		if ( null === $a ) {
			return $b;
		}
		if ( null === $b ) {
			return $a;
		}

		return max( $a, $b );
	}
}
