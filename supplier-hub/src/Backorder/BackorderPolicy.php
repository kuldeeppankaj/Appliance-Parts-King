<?php

declare( strict_types=1 );

namespace SupplierHub\Backorder;

/**
 * "May this part be bought on backorder?" — the single rule used by the cart
 * stamp, the scoped stock filters and the PDP offer.
 *
 * A part is backorderable when ALL hold:
 *   - that supplier's backorder switch is on,
 *   - it is genuinely out of stock (mSupply: live inventory qty <= 0; Encompass:
 *     live availability <= 0),
 *   - it is not discontinued (mSupply) and has a usable price.
 *
 * Decisions are always re-derived server-side; a posted flag is never trusted.
 */
final class BackorderPolicy {

	/** @var array<string,bool> product id:sku => verdict (per request). */
	private static array $msupplyCache = array();

	/** Re-entrancy guard: InventoryCache may touch WC stock APIs we filter. */
	private static bool $busy = false;

	/** True for a WooCommerce product that came from the mSupply catalog. */
	public static function isMsupplyProduct( \WC_Product $product ): bool {
		// Product meta works for catalogue parts (no post behind them) and for native products alike.
		return '' !== (string) $product->get_meta( '_msce_make', true )
			|| '' !== (string) get_post_meta( $product->get_id(), '_msce_make', true );
	}

	public static function msupplyBackorderable( \WC_Product $product ): bool {
		if ( ! BackorderConfig::msupplyEnabled() || self::$busy ) {
			return false;
		}

		// Catalogue parts all share the placeholder product id: key them by part.
		$id = (string) $product->get_id() . ':' . (string) $product->get_sku();
		if ( isset( self::$msupplyCache[ $id ] ) ) {
			return self::$msupplyCache[ $id ];
		}

		self::$busy = true;
		try {
			$ok = self::isMsupplyProduct( $product )
				&& (float) $product->get_regular_price( 'edit' ) > 0
				&& self::msupplyOutOfStock( $product );
		} catch ( \Throwable $e ) {
			$ok = false;
		}
		self::$busy = false;

		self::$msupplyCache[ $id ] = $ok;

		return $ok;
	}

	/**
	 * Out of stock per mSupply's LIVE inventory (cached row), not the possibly
	 * stale WC `_stock_status` — a line added while in stock must still be treated
	 * as a backorder if it is out of stock by checkout. Discontinued parts are never
	 * backorderable (the supplier will not ship them).
	 */
	private static function msupplyOutOfStock( \WC_Product $product ): bool {
		$row = self::inventoryRow( $product );

		if ( is_array( $row ) && isset( $row['total_warehouse_qty'] ) ) {
			if ( ! empty( $row['is_discontinued'] ) ) {
				return false;
			}

			return (int) $row['total_warehouse_qty'] <= 0;
		}

		// No live row (cache/API unavailable): fall back to the synced WC status.
		if ( $product instanceof \MSCE\Storefront\CatalogProduct ) {
			return false; // catalogue part: no WooCommerce stock status to fall back on.
		}

		return 'outofstock' === (string) get_post_meta( $product->get_id(), '_stock_status', true );
	}

	/**
	 * @return array<string,mixed>|null
	 */
	private static function inventoryRow( \WC_Product $product ): ?array {
		if ( ! class_exists( \MSCE\Inventory\InventoryCache::class ) ) {
			return null;
		}

		$sku  = (string) $product->get_sku();
		$make = (string) $product->get_meta( '_msce_make', true );
		if ( '' === $make ) {
			$make = (string) get_post_meta( $product->get_id(), '_msce_make', true );
		}
		if ( '' === $sku ) {
			return null;
		}

		$row = ( new \MSCE\Inventory\InventoryCache() )->get_or_fetch( $sku, $make );

		return is_array( $row ) ? $row : null;
	}

	/**
	 * Encompass runtime part: backorderable when live availability is 0.
	 */
	public static function encompassBackorderable( string $basePN, string $mfgCode, string $partNumber ): bool {
		if ( ! BackorderConfig::encompassEnabled() || '' === $basePN || '' === $mfgCode || '' === $partNumber ) {
			return false;
		}
		if ( ! function_exists( 'encompass_live_stock' ) ) {
			return false;
		}

		try {
			return (int) encompass_live_stock( $basePN, $mfgCode, $partNumber ) <= 0;
		} catch ( \Throwable $e ) {
			return false;
		}
	}
}
