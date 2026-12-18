<?php

declare( strict_types=1 );

namespace SupplierHub\Search;

use SupplierHub\Contracts\Dto\UnifiedProduct;

/**
 * Cross-supplier duplicate-matching keys (SOW Module 1).
 *
 * A product carried by both suppliers must collapse to one displayed listing.
 * We derive keys in priority order and match on the strongest available:
 *   1. Manufacturer Part Number (MPN)
 *   2. OEM Number
 *   3. Brand + Part Number
 *
 * Normalization: uppercase, strip everything non-alphanumeric — so
 * "WPW10321304" == "wp-w10 321304".
 */
final class MatchKey {

	public static function normalize( ?string $value ): string {
		if ( null === $value ) {
			return '';
		}

		return strtoupper( (string) preg_replace( '/[^A-Za-z0-9]/', '', $value ) );
	}

	/**
	 * Ordered candidate keys for a product, strongest first. Empty components
	 * are skipped. Each key is prefixed with its strategy so an MPN match can't
	 * accidentally collide with a brand+part match.
	 *
	 * Alternate/sub part numbers are emitted as additional MPN-class keys (the
	 * practical "OEM dedup" — Encompass exposes no true OEM number). This is
	 * gated by $withAltNumbers so it can be turned off from settings.
	 *
	 * @param bool $withAltNumbers Include alternate-number keys.
	 * @return array<int, array{strategy: string, key: string}>
	 */
	public static function candidates( UnifiedProduct $product, bool $withAltNumbers = true ): array {
		$keys = array();

		$mpn = self::normalize( $product->mpn );
		if ( '' !== $mpn ) {
			$keys[] = array( 'strategy' => 'mpn', 'key' => 'MPN:' . $mpn );
		}

		// OEM is carried on the ref when available (rare — no supplier currently
		// exposes a true OEM number; kept for future data).
		$oem = self::normalize( $product->ref->oem ?? null );
		if ( '' !== $oem ) {
			$keys[] = array( 'strategy' => 'oem', 'key' => 'OEM:' . $oem );
		}

		// Alternate / sub part numbers, matched in the MPN key-space so an
		// alternate number equal to another supplier's part number collapses.
		if ( $withAltNumbers ) {
			foreach ( (array) ( $product->ref->altNumbers ?? array() ) as $altRaw ) {
				$alt = self::normalize( is_string( $altRaw ) ? $altRaw : '' );
				if ( '' !== $alt && $alt !== $mpn ) {
					$keys[] = array( 'strategy' => 'alt', 'key' => 'MPN:' . $alt );
				}
			}
		}

		$brand = self::normalize( $product->brand );
		$part  = self::normalize( $product->partNumber );
		if ( '' !== $brand && '' !== $part ) {
			$keys[] = array( 'strategy' => 'brand_part', 'key' => 'BP:' . $brand . ':' . $part );
		}

		return $keys;
	}
}
