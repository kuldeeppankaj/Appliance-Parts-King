<?php

declare( strict_types=1 );

namespace SupplierHub\Suppliers;

use MSCE\Inventory\InventoryCache;
use SupplierHub\Contracts\Dto\InventoryResult;
use SupplierHub\Contracts\Dto\OrderResult;
use SupplierHub\Contracts\Dto\OrderStatus;
use SupplierHub\Contracts\Dto\PriceQuote;
use SupplierHub\Contracts\Dto\ProductRef;
use SupplierHub\Contracts\Dto\SupplierOrder;
use SupplierHub\Contracts\Dto\UnifiedProduct;
use SupplierHub\Contracts\Dto\Warehouse;
use SupplierHub\Contracts\SupplierInterface;
use SupplierHub\Contracts\SupplierKey;
use SupplierHub\SearchIndex\IdFinder;
use SupplierHub\SearchIndex\IndexMode;
use SupplierHub\Support\Logger;

/**
 * Adapter over the mSupply Commerce Engine (`MSCE\`).
 *
 * mSupply products are native WooCommerce products (SKU = part number, brand
 * in `_msce_make`); inventory comes from MSCE\Inventory\InventoryCache with a
 * warehouse breakdown. This adapter only READS from mSupply's public services
 * — it never modifies the plugin.
 *
 * Phase 0 scope: search() + getInventory(). Remaining methods are wired in
 * their respective phases (marked below).
 */
final class MSupplyAdapter implements SupplierInterface {

	private const MAKE_META  = '_msce_make';
	private const BASEPN_META = '_msce_base_pn';

	public function __construct( private readonly Logger $logger ) {}

	public function key(): SupplierKey {
		return SupplierKey::MSUPPLY;
	}

	/**
	 * Available when the mSupply plugin is loaded (its inventory cache class
	 * exists) and WooCommerce is present.
	 */
	public function isAvailable(): bool {
		return class_exists( InventoryCache::class ) && function_exists( 'wc_get_products' );
	}

	/**
	 * Search native WooCommerce products (mSupply catalog).
	 *
	 * Which products are FOUND depends on APK_PERF_MSUPPLY_INDEX (default 'off' =
	 * the original lookups, unchanged). Everything after that — loading the
	 * products, building the cards, prices, de-dupe, ranking — is the same code in
	 * every mode, so the cards a customer sees are built identically.
	 *
	 *   off     original lookups.
	 *   shadow  original lookups serve the page; the index search runs next to it
	 *           and any difference is logged (customers never see it).
	 *   on      product ids come from the narrow index table; any problem with the
	 *           index silently falls back to the original lookups.
	 *
	 * @return UnifiedProduct[]
	 */
	public function search( string $term ): array {
		if ( ! $this->isAvailable() ) {
			return array();
		}

		$term = trim( $term );
		if ( '' === $term ) {
			return array();
		}

		$limit = (int) apply_filters( 'supplier_hub_msupply_search_limit', 50 );

		// Catalogue storefront: parts come from the catalogue tables, not WooCommerce products.
		if ( $this->useCatalogue() ) {
			$out = array();
			foreach ( \MSCE\Storefront\CatalogSearch::search( $term, $limit ) as $row ) {
				$out[] = $this->fromCatalogRow( $row );
			}

			return $out;
		}

		// 'off' until the index has finished its first build, whatever the constant says.
		$mode  = IndexMode::effective();
		$found = null;

		if ( IndexMode::ON === $mode ) {
			try {
				$found = $this->gather( $term, $limit, true );
			} catch ( \Throwable $e ) {
				$this->logger->warning( 'mSupply index search failed; using the original search', array( 'err' => $e->getMessage() ) );
				$found = null;
			}
		}

		if ( null === $found ) {
			$t0    = microtime( true );
			$found = $this->gather( $term, $limit, false );
			if ( IndexMode::SHADOW === $mode ) {
				$this->shadowCompare( $term, $limit, $found, ( microtime( true ) - $t0 ) * 1000 );
			}
		}

		$out = array();
		foreach ( array_slice( $found, 0, $limit, true ) as $product ) {
			$out[] = $this->toUnifiedProduct( $product );
		}

		return $out;
	}

	/**
	 * Find the matching WooCommerce products, keyed by product id, in lookup order.
	 *
	 * $useIndex = false is the ORIGINAL logic, line for line. $useIndex = true only
	 * swaps how the ids of lookups 1, 3 and 4 are found (narrow indexed table instead
	 * of scans over posts / postmeta); the exact-SKU and brand-taxonomy lookups and
	 * the "published?" checks are the same in both.
	 *
	 * @return array<int,\WC_Product>
	 */
	private function gather( string $term, int $limit, bool $useIndex ): array {
		// mSupply products store the BRAND in _msce_make / the product_brand
		// taxonomy and the PART NUMBER in the SKU — NOT in the post title (which
		// is the part description). A plain WC `s` search therefore misses
		// brand/part-number queries. We union three matches, keyed by product id:
		//   1. WC keyword search (title / description)
		//   2. SKU match (exact + partial part number)
		//   3. brand match (_msce_make meta OR product_brand term)
		/** @var array<int,\WC_Product> $found keyed by product id */
		$found  = array();
		$finder = $useIndex ? IdFinder::forWpdb() : null;

		// 1. Keyword (title/content).
		if ( null !== $finder ) {
			// Over-fetch, then keep only PUBLISHED products (the original query filtered on
			// status = publish), preserving the newest-first order, up to $limit.
			foreach ( $this->publishedIds( $finder->keyword( $term, min( $limit * 3, 150 ) ) ) as $pid ) {
				if ( count( $found ) >= $limit ) {
					break;
				}
				$p = wc_get_product( $pid );
				if ( $p ) {
					$found[ $p->get_id() ] = $p;
				}
			}
		} else {
			foreach ( wc_get_products( array( 'status' => 'publish', 'limit' => $limit, 's' => $term, 'return' => 'objects' ) ) as $p ) {
				$found[ $p->get_id() ] = $p;
			}
		}

		// 2. SKU (exact, then partial via a direct meta LIKE for part numbers).
		$exact_id = (int) wc_get_product_id_by_sku( $term );
		if ( $exact_id > 0 && ! isset( $found[ $exact_id ] ) ) {
			$p = wc_get_product( $exact_id );
			if ( $p ) {
				$found[ $exact_id ] = $p;
			}
		}
		$skuIds = null !== $finder ? $finder->skuLike( $term, $limit ) : $this->idsByMetaLike( '_sku', $term, $limit );
		foreach ( $skuIds as $pid ) {
			if ( ! isset( $found[ $pid ] ) ) {
				$p = wc_get_product( $pid );
				if ( $p && 'publish' === $p->get_status() ) {
					$found[ $pid ] = $p;
				}
			}
		}

		// 3. Brand: _msce_make meta LIKE, plus product_brand taxonomy term.
		$makeIds = null !== $finder ? $finder->makeLike( $term, $limit ) : $this->idsByMetaLike( self::MAKE_META, $term, $limit );
		foreach ( $makeIds as $pid ) {
			if ( ! isset( $found[ $pid ] ) ) {
				$p = wc_get_product( $pid );
				if ( $p && 'publish' === $p->get_status() ) {
					$found[ $pid ] = $p;
				}
			}
		}
		foreach ( $this->idsByBrandTerm( $term, $limit ) as $pid ) {
			if ( ! isset( $found[ $pid ] ) ) {
				$p = wc_get_product( $pid );
				if ( $p && 'publish' === $p->get_status() ) {
					$found[ $pid ] = $p;
				}
			}
		}

		return $found;
	}

	/**
	 * Keep only ids that are published products, in the given order (primary-key lookups).
	 *
	 * @param int[] $ids
	 * @return int[]
	 */
	private function publishedIds( array $ids ): array {
		if ( ! $ids ) {
			return array();
		}
		global $wpdb;
		$list = implode( ',', array_map( 'intval', $ids ) );
		$ok   = array_flip( array_map( 'intval', (array) $wpdb->get_col( "SELECT ID FROM {$wpdb->posts} WHERE ID IN ({$list}) AND post_status = 'publish' AND post_type = 'product'" ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( '' !== (string) $wpdb->last_error ) {
			throw new \RuntimeException( 'status check failed: ' . $wpdb->last_error );
		}

		return array_values( array_filter( array_map( 'intval', $ids ), static fn ( int $id ): bool => isset( $ok[ $id ] ) ) );
	}

	/**
	 * Shadow mode: compare the index result with what the original search found
	 * (already used for the page). Logs differences; counts totals for monitoring.
	 *
	 * @param array<int,\WC_Product> $legacy
	 */
	private function shadowCompare( string $term, int $limit, array $legacy, float $legacyMs ): void {
		try {
			$t0  = microtime( true );
			$new = $this->gather( $term, $limit, true );
		} catch ( \Throwable $e ) {
			$this->logger->warning( 'mSupply index shadow search failed', array( 'term' => $term, 'err' => $e->getMessage() ) );

			return;
		}
		$newMs = ( microtime( true ) - $t0 ) * 1000;

		$old = array_slice( array_keys( $legacy ), 0, $limit );
		$nw  = array_slice( array_keys( $new ), 0, $limit );
		$so  = $old;
		$sn  = $nw;
		sort( $so );
		sort( $sn );
		$setEqual   = $so === $sn;
		$orderEqual = $old === $nw;

		foreach ( array( 'total' => true, 'set_equal' => $setEqual, 'order_equal' => $orderEqual ) as $k => $hit ) {
			if ( $hit ) {
				wp_cache_add( 'shadow_' . $k, 0, 'shub_msidx' );
				wp_cache_incr( 'shadow_' . $k, 1, 'shub_msidx' );
			}
		}

		if ( ! $setEqual && wp_cache_add( 'shadow_log', 1, 'shub_msidx', 5 ) ) {
			$this->logger->warning(
				'mSupply index shadow: different products',
				array(
					'term'     => $term,
					'old'      => count( $old ),
					'new'      => count( $nw ),
					'only_old' => array_slice( array_values( array_diff( $old, $nw ) ), 0, 8 ),
					'only_new' => array_slice( array_values( array_diff( $nw, $old ) ), 0, 8 ),
					'old_ms'   => (int) $legacyMs,
					'new_ms'   => (int) $newMs,
				)
			);
		}
	}

	/**
	 * For `wp shub search-index compare`: run the original and the index lookups for
	 * one term and return both id lists (final order, after the limit) and timings.
	 *
	 * @return array{old:int[],new:int[],old_ms:float,new_ms:float,error:?string}
	 */
	public function compareIds( string $term, int $limit = 50 ): array {
		$term = trim( $term );
		$t0   = microtime( true );
		$old  = array_slice( array_keys( $this->gather( $term, $limit, false ) ), 0, $limit );
		$oms  = ( microtime( true ) - $t0 ) * 1000;

		try {
			$t1  = microtime( true );
			$new = array_slice( array_keys( $this->gather( $term, $limit, true ) ), 0, $limit );
			$nms = ( microtime( true ) - $t1 ) * 1000;
		} catch ( \Throwable $e ) {
			return array( 'old' => $old, 'new' => array(), 'old_ms' => $oms, 'new_ms' => 0.0, 'error' => $e->getMessage() );
		}

		return array( 'old' => $old, 'new' => $new, 'old_ms' => $oms, 'new_ms' => $nms, 'error' => null );
	}

	/**
	 * Product IDs whose postmeta value matches the term (partial, case-insensitive).
	 *
	 * @return int[]
	 */
	private function idsByMetaLike( string $meta_key, string $term, int $limit ): array {
		global $wpdb;
		$like = '%' . $wpdb->esc_like( $term ) . '%';
		$sql  = $wpdb->prepare(
			"SELECT DISTINCT post_id FROM {$wpdb->postmeta}
			 WHERE meta_key = %s AND meta_value LIKE %s
			 LIMIT %d",
			$meta_key,
			$like,
			$limit
		);

		return array_map( 'intval', (array) $wpdb->get_col( $sql ) );
	}

	/**
	 * Product IDs assigned to a product_brand term whose name matches the term.
	 *
	 * @return int[]
	 */
	private function idsByBrandTerm( string $term, int $limit ): array {
		if ( ! taxonomy_exists( 'product_brand' ) ) {
			return array();
		}

		$terms = get_terms(
			array(
				'taxonomy'   => 'product_brand',
				'name__like' => $term,
				'hide_empty' => false,
				'fields'     => 'ids',
				'number'     => 20,
			)
		);
		if ( is_wp_error( $terms ) || empty( $terms ) ) {
			return array();
		}

		$q = new \WP_Query(
			array(
				'post_type'      => 'product',
				'post_status'    => 'publish',
				'posts_per_page' => $limit,
				'fields'         => 'ids',
				'tax_query'      => array(
					array(
						'taxonomy' => 'product_brand',
						'field'    => 'term_id',
						'terms'    => $terms,
					),
				),
			)
		);

		return array_map( 'intval', $q->posts );
	}

	public function getProduct( ProductRef $ref ): ?UnifiedProduct {
		if ( ! $this->isAvailable() ) {
			return null;
		}

		if ( $this->useCatalogue() ) {
			$row = ( null !== $ref->sku && '' !== $ref->sku ) ? \MSCE\Storefront\ProductData::by_sku( (string) $ref->sku ) : null;

			return $row ? $this->fromCatalogRow( $row ) : null;
		}

		$product_id = 0;
		if ( null !== $ref->sku && '' !== $ref->sku ) {
			$product_id = (int) wc_get_product_id_by_sku( $ref->sku );
		}

		if ( 0 === $product_id ) {
			return null;
		}

		$product = wc_get_product( $product_id );

		return $product ? $this->toUnifiedProduct( $product ) : null;
	}

	/** True when mSupply parts are served from the catalogue tables (the storefront switch is on). */
	private function useCatalogue(): bool {
		return class_exists( '\MSCE\Storefront\StorefrontModule' ) && \MSCE\Storefront\StorefrontModule::enabled();
	}

	/**
	 * Map a catalogue row to the unified shape (same fields as toUnifiedProduct()).
	 *
	 * @param array<string,mixed> $r row from MSCE\Storefront\CatalogSearch / ProductData
	 */
	private function fromCatalogRow( array $r ): UnifiedProduct {
		$sku  = (string) ( $r['sku'] ?? '' );
		$make = (string) ( $r['make'] ?? '' );
		$mpn  = $sku;
		$alt  = array_values( array_unique( array_filter( array( (string) ( $r['alternate_part'] ?? '' ) ) ) ) );
		$ref  = ProductRef::forMSupply( $sku, $make, $mpn, $alt );

		// Raw LIST price (pre-markup): the Hub marks up downstream, once.
		$price = (float) ( $r['regular_price'] ?? 0 );
		$img   = trim( (string) ( $r['image_url'] ?? '' ) );

		return new UnifiedProduct(
			supplier: $this->key(),
			ref: $ref,
			name: (string) ( $r['title'] ?? '' ),
			partNumber: $sku,
			brand: '' !== $make ? $make : null,
			mpn: $mpn,
			description: '',
			imageUrl: '' !== $img ? $img : null,
			price: $price > 0 ? $price : null,
			availability: isset( $r['onhand'] ) && null !== $r['onhand'] ? (int) $r['onhand'] : null,
			sources: array( $ref ),
			raw: array(
				'product_id' => (int) ( $r['id'] ?? 0 ),
				'slug'       => (string) ( $r['slug'] ?? '' ),
			),
		);
	}

	/**
	 * Real-time inventory with warehouse breakdown via mSupply's cache/API.
	 */
	public function getInventory( ProductRef $ref ): InventoryResult {
		if ( ! $this->isAvailable() ) {
			return InventoryResult::failed( $this->key(), 'mSupply plugin unavailable.' );
		}

		$part = (string) ( $ref->sku ?? $ref->partNumber ?? '' );
		if ( '' === $part ) {
			return InventoryResult::failed( $this->key(), 'Missing part number.' );
		}
		$make = (string) ( $ref->make ?? $ref->brand ?? '' );

		try {
			$cache = new InventoryCache();
			$row   = $cache->get_or_fetch( $part, $make );
		} catch ( \Throwable $e ) {
			$this->logger->warning( 'mSupply inventory lookup failed', array( 'part' => $part, 'err' => $e->getMessage() ) );

			return InventoryResult::failed( $this->key(), $e->getMessage() );
		}

		if ( ! is_array( $row ) ) {
			return InventoryResult::failed( $this->key(), 'No inventory row returned.' );
		}

		$warehouses = array();
		foreach ( (array) ( $row['warehouses'] ?? array() ) as $wh ) {
			if ( ! is_array( $wh ) ) {
				continue;
			}
			$warehouses[] = new Warehouse(
				available: (int) ( $wh['quantityAvailable'] ?? 0 ),
				number: isset( $wh['warehouseNumber'] ) ? (string) $wh['warehouseNumber'] : null,
				name: isset( $wh['warehouseName'] ) ? (string) $wh['warehouseName'] : null,
				transitDays: isset( $wh['timeInTransitDays'] ) ? (int) $wh['timeInTransitDays'] : null,
			);
		}

		$total = (int) ( $row['total_warehouse_qty'] ?? 0 );

		return new InventoryResult(
			supplier: $this->key(),
			ok: true,
			totalAvailable: $total,
			inStock: $total > 0 && empty( $row['is_discontinued'] ),
			warehouses: $warehouses,
			raw: $row,
		);
	}

	/**
	 * Raw (pre-markup) price for an mSupply product.
	 *
	 * Uses the WC product price (regular list price) as the customer-side base,
	 * and the mSupply cost meta as the cost, per the Phase 0 analysis.
	 */
	public function getPrice( ProductRef $ref, int $qty = 1 ): ?PriceQuote {
		if ( ! $this->isAvailable() ) {
			return null;
		}

		$sku = (string) ( $ref->sku ?? $ref->partNumber ?? '' );
		if ( '' === $sku ) {
			return null;
		}

		if ( $this->useCatalogue() ) {
			$row   = \MSCE\Storefront\ProductData::by_sku( $sku );
			$price = $row ? (float) ( $row['regular_price'] ?? 0 ) : 0.0;
			if ( $price <= 0 ) {
				return null;
			}
			$cost = $row['cost_price'] ?? null;

			return new PriceQuote(
				supplier: $this->key(),
				price: $price,
				quantity: max( 1, $qty ),
				cost: ( null !== $cost && '' !== (string) $cost ) ? (float) $cost : null,
			);
		}

		$product_id = (int) wc_get_product_id_by_sku( $sku );
		if ( 0 === $product_id ) {
			return null;
		}

		$product = wc_get_product( $product_id );
		if ( ! $product ) {
			return null;
		}

		$price = self::rawRegularPrice( $product );
		if ( $price <= 0 ) {
			return null;
		}

		$cost = $product->get_meta( '_msce_cost_price', true );

		return new PriceQuote(
			supplier: $this->key(),
			price: (float) $price,
			quantity: max( 1, $qty ),
			cost: '' !== (string) $cost ? (float) $cost : null,
		);
	}

	/* placeOrder(): Phase 6. */
	public function placeOrder( SupplierOrder $order ): OrderResult {
		return OrderResult::failed( $this->key(), 'placeOrder not implemented until Phase 6.' );
	}

	/* getOrderStatus(): Phase 6. */
	public function getOrderStatus( string $supplierRef ): OrderStatus {
		return OrderStatus::failed( $this->key(), 'getOrderStatus not implemented until Phase 6.' );
	}

	/**
	 * Map a WC product to the unified shape.
	 */
	/**
	 * The RAW regular price (pre-markup) for an mSupply WC product.
	 *
	 * Reads the stored post meta directly — NOT get_price()/get_regular_price() —
	 * because the "WooCommerce Product Markup Rules" plugin filters those getters
	 * to mark up the displayed price. The Hub applies markup downstream (once), so
	 * it must base off the unfiltered regular price to avoid double markup on
	 * search cards. This is the single source of truth used by BOTH getPrice() and
	 * toUnifiedProduct(). Returns 0.0 when no usable price exists.
	 */
	private static function rawRegularPrice( \WC_Product $product ): float {
		// The base for markup must be the RAW regular price stored in the
		// WordPress database, WITHOUT the markup plugin's display filter (else we
		// double-mark-up on cards). The mSupply sync writes the supplier `list`
		// value into BOTH `_regular_price` and `_price` (see FastWooSync
		// build_meta_rows), and the cost into `_msce_cost_price` — so the DB
		// `_regular_price` meta is the authoritative, unfiltered regular price and
		// is what the PDP ultimately reflects.
		//
		// PRIMARY: get_post_meta('_regular_price') — a direct DB read. It cannot be
		// altered by the markup plugin's getter filters and cannot drift from an
		// in-memory WC_Product property another plugin may have mutated during
		// load. This is the single value the customer regular price is based on.
		$reg_meta  = function_exists( 'get_post_meta' ) ? get_post_meta( $product->get_id(), '_regular_price', true ) : '';
		$price_meta = function_exists( 'get_post_meta' ) ? get_post_meta( $product->get_id(), '_price', true ) : '';
		// Object reads kept ONLY as a fallback (and for debug comparison). 'edit'
		// context is WC's convention for the raw stored value (no display filter).
		$reg_edit  = method_exists( $product, 'get_regular_price' ) ? $product->get_regular_price( 'edit' ) : '';
		$price_edit = method_exists( $product, 'get_price' ) ? $product->get_price( 'edit' ) : '';

		if ( defined( 'SUPPLIER_HUB_DEBUG_MARKUP' ) && SUPPLIER_HUB_DEBUG_MARKUP && function_exists( 'error_log' ) ) {
			error_log( sprintf(
				'[shub-price] mSupply id=%d sku=%s | _regular_price meta=%s _price meta=%s get_regular_price(edit)=%s get_price(edit)=%s',
				$product->get_id(),
				$product->get_sku(),
				(string) $reg_meta,
				(string) $price_meta,
				(string) $reg_edit,
				(string) $price_edit
			) );
		}

		// PRIMARY: raw DB regular price.
		if ( '' !== (string) $reg_meta && (float) $reg_meta > 0 ) {
			return (float) $reg_meta;
		}
		// Fallbacks, in order: raw DB _price, then the object's edit-context reads.
		if ( '' !== (string) $price_meta && (float) $price_meta > 0 ) {
			return (float) $price_meta;
		}
		if ( '' !== (string) $reg_edit && (float) $reg_edit > 0 ) {
			return (float) $reg_edit;
		}
		if ( '' !== (string) $price_edit && (float) $price_edit > 0 ) {
			return (float) $price_edit;
		}

		return 0.0;
	}

	private function toUnifiedProduct( \WC_Product $product ): UnifiedProduct {
		$sku  = (string) $product->get_sku();
		$make = (string) $product->get_meta( self::MAKE_META, true );
		$mpn  = (string) $product->get_meta( self::BASEPN_META, true );
		$mpn  = '' !== $mpn ? $mpn : $sku;

		// RAW regular price (meta read) — NOT get_price(), which the markup plugin
		// filters. The Hub marks up downstream; carrying a filtered price here
		// would double it on the search card.
		$price = self::rawRegularPrice( $product );

		// Alternate identifiers for cross-supplier dedup: the alternate part
		// number and the base part number (deduped, non-empty).
		$alt = array_values( array_unique( array_filter( array(
			(string) $product->get_meta( '_msce_alternate_part', true ),
			(string) $product->get_meta( self::BASEPN_META, true ),
		) ) ) );

		$ref = ProductRef::forMSupply( $sku, $make, $mpn, $alt );

		return new UnifiedProduct(
			supplier: $this->key(),
			ref: $ref,
			name: (string) $product->get_name(),
			partNumber: $sku,
			brand: '' !== $make ? $make : null,
			mpn: $mpn,
			description: (string) $product->get_short_description(),
			imageUrl: $this->imageUrl( $product ),
			price: $price > 0 ? (float) $price : null,
			availability: $product->get_stock_quantity(),
			sources: array( $ref ),
			raw: array( 'product_id' => $product->get_id() ),
		);
	}

	private function imageUrl( \WC_Product $product ): ?string {
		// The real photo is the supplier CDN URL in `_msce_image_url`. Every mSupply
		// product's WC featured image is just one shared placeholder attachment — the
		// MSCE plugin only swaps it for the CDN URL inside a product loop, which a
		// search card is not. So prefer the CDN URL; fall back to the WC image.
		$cdn = trim( (string) get_post_meta( $product->get_id(), '_msce_image_url', true ) );
		if ( '' !== $cdn ) {
			return $cdn;
		}

		$id = $product->get_image_id();
		if ( ! $id ) {
			return null;
		}
		$src = wp_get_attachment_image_url( (int) $id, 'woocommerce_thumbnail' );

		return $src ?: null;
	}
}
