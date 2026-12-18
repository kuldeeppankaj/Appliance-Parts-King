<?php

declare( strict_types=1 );

namespace SupplierHub\Suppliers;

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
use SupplierHub\Support\Logger;

/**
 * Adapter over the Encompass Engine (`EncompassEngine\`).
 *
 * Encompass products are RUNTIME only (no WC DB rows). Each part is the triple
 * (basePN, mfgCode, partNumber). This adapter delegates to the plugin's public
 * `encompass_*()` helper functions and never modifies the plugin.
 *
 * Phase 0 scope: search() + getInventory(). Remaining methods are wired in
 * their respective phases (marked below).
 */
final class EncompassAdapter implements SupplierInterface {

	/**
	 * Per-request memo of encompass_search() by term. A search page needs the same
	 * (large) payload twice — for parts and for models — and each read would
	 * otherwise fetch + unserialise it again from the cache.
	 *
	 * @var array<string,mixed>
	 */
	private static array $searchMemo = array();

	public function __construct( private readonly Logger $logger ) {}

	public function key(): SupplierKey {
		return SupplierKey::ENCOMPASS;
	}

	/** How many search rows could not be enriched (stock/price/image lookup failed) since the last take. */
	private static int $enrichFailed = 0;

	/** Return and reset the number of rows whose enrichment failed (read by the search view-data builder). */
	public static function takeEnrichFailures(): int {
		$n                = self::$enrichFailed;
		self::$enrichFailed = 0;

		return $n;
	}

	/** >0 while the Encompass PDP view-data is being built (the only place a short-lived stock value is acceptable). */
	private static int $pdpScope = 0;

	public static function enterPdpScope(): void {
		++self::$pdpScope;
	}

	public static function leavePdpScope(): void {
		self::$pdpScope = max( 0, self::$pdpScope - 1 );
	}

	/**
	 * Live stock for a part.
	 *
	 * Normally a straight live call (unchanged). OPTIONAL, OFF by default:
	 * define( 'APK_PERF_PDP_STOCK_TTL', 90 ); keeps a POSITIVE live total for that
	 * many seconds, but ONLY while the PDP page is being built (see enterPdpScope()),
	 * and only with a persistent object cache. Cart, checkout, backorder and ordering
	 * checks never use it; zero/failed lookups are never cached.
	 */
	private function liveStock( string $basePN, string $mfgCode, string $partNumber ): int {
		$ttl = defined( 'APK_PERF_PDP_STOCK_TTL' ) ? (int) APK_PERF_PDP_STOCK_TTL : 0;
		if ( $ttl <= 0 || self::$pdpScope <= 0 || ! function_exists( 'wp_using_ext_object_cache' ) || ! wp_using_ext_object_cache() ) {
			return (int) encompass_live_stock( $basePN, $mfgCode, $partNumber );
		}

		$key = 'live:' . md5( $basePN . '|' . $mfgCode . '|' . $partNumber );
		$hit = wp_cache_get( $key, 'shub_stock' );
		if ( false !== $hit ) {
			return (int) $hit;
		}

		$total = (int) encompass_live_stock( $basePN, $mfgCode, $partNumber );
		if ( $total > 0 ) {
			wp_cache_set( $key, $total, 'shub_stock', $ttl );
		}

		return $total;
	}

	/**
	 * encompass_search() once per term per request.
	 *
	 * @return mixed \EncompassEngine\Model\SearchResult|null
	 */
	private function searchResult( string $term ) {
		$k = strtolower( $term );
		if ( ! array_key_exists( $k, self::$searchMemo ) ) {
			self::$searchMemo[ $k ] = encompass_search( $term );
		}

		return self::$searchMemo[ $k ];
	}

	/**
	 * Available when the Encompass helper API is loaded.
	 */
	public function isAvailable(): bool {
		return function_exists( 'encompass_search' )
			&& function_exists( 'encompass_final_part' )
			&& function_exists( 'encompass_live_stock' );
	}

	/**
	 * Live Encompass search. Enriches each result row via a per-part lookup
	 * so the unified product carries price/description/image where available.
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

		$result = $this->searchResult( $term );
		if ( null === $result || ! method_exists( $result, 'parts' ) ) {
			return array();
		}

		$out = array();
		foreach ( $result->parts() as $part ) {
			$unified = $this->partToUnified( $part );
			if ( null !== $unified ) {
				// Search rows are lightweight (no stock/price). Enrich each row
				// with a per-part lookup so the listing shows availability + price,
				// matching the previous storefront behaviour.
				$out[] = $this->enrich( $unified );
			}
		}

		return $out;
	}

	/**
	 * Models matching a search term (Encompass-only; SOW Module 1).
	 *
	 * @return array<int, array<string,mixed>> Rows: modelID, modelNumber, description, numberOfParts, modelImage.
	 */
	public function searchModels( string $term ): array {
		if ( ! $this->isAvailable() || ! function_exists( 'encompass_search' ) ) {
			return array();
		}
		$term = trim( $term );
		if ( '' === $term ) {
			return array();
		}

		try {
			$result = $this->searchResult( $term );
		} catch ( \Throwable $e ) {
			$this->logger->warning( 'Encompass model search failed', array( 'term' => $term, 'err' => $e->getMessage() ) );
			return array();
		}

		if ( null === $result || ! method_exists( $result, 'models' ) ) {
			return array();
		}

		$models = array();
		foreach ( (array) $result->models() as $m ) {
			if ( ! is_array( $m ) ) {
				continue;
			}
			$models[] = array(
				'modelID'       => (string) ( $m['modelID'] ?? '' ),
				'modelNumber'   => (string) ( $m['modelNumber'] ?? '' ),
				'description'   => (string) ( $m['description'] ?? '' ),
				'numberOfParts' => (int) ( $m['numberOfParts'] ?? 0 ),
				'modelImage'    => (string) ( $m['modelImage'] ?? '' ),
			);
		}

		return $models;
	}

	/**
	 * Manufacturer/brand list (Encompass brandList / JSON.MFG.LIST), normalized
	 * and de-duplicated by display name.
	 *
	 * @return array<int, array{name:string, mfgCode:string, logo:string}>
	 */
	public function brands(): array {
		if ( ! $this->isAvailable() || ! function_exists( 'encompass_brands' ) ) {
			return array();
		}

		try {
			$list = (array) encompass_brands();
		} catch ( \Throwable $e ) {
			$this->logger->warning( 'Encompass brand list failed', array( 'err' => $e->getMessage() ) );
			return array();
		}

		// Whitelist: only show brands present in the curated brand-logos map
		// (the client-provided brands-template list). Live Encompass data still
		// drives the logo + search link — so it stays dynamic — but any live brand
		// NOT in the list is hidden. Match is case-insensitive on the trimmed name.
		$whitelist = $this->brandLogoMap(); // keys = lower-cased allowed brand names.

		$out  = array();
		$seen = array();
		foreach ( $list as $b ) {
			$name    = is_object( $b ) && method_exists( $b, 'name' ) ? (string) $b->name() : '';
			$mfgCode = is_object( $b ) && method_exists( $b, 'id' ) ? (string) $b->id() : '';
			$name    = trim( $name );
			if ( '' === $name ) {
				continue;
			}
			$key = strtolower( $name );

			// Show ONLY whitelisted brands.
			if ( ! isset( $whitelist[ $key ] ) ) {
				continue;
			}
			// A brand name can repeat across mfg codes — show it once.
			if ( isset( $seen[ $key ] ) ) {
				continue;
			}
			$seen[ $key ] = true;

			$out[] = array(
				'name'    => $name,
				'mfgCode' => $mfgCode,
				'logo'    => $this->brandLogo( $name, $mfgCode ),
			);
		}

		// Alphabetical by name.
		usort( $out, static fn ( $a, $b ) => strcasecmp( $a['name'], $b['name'] ) );

		return $out;
	}

	/**
	 * Brand name -> logo URL overrides.
	 *
	 * Encompass brand records share ONE mfgCode across many child brands
	 * (e.g. "WHI" -> Whirlpool, Amana, Maytag, KitchenAid). So a logo built from
	 * the mfgCode alone shows the SAME (parent) logo for every child. To show each
	 * child brand's own logo, we key the logo off the brand NAME here.
	 *
	 * Fill this map with brand-name => logo-URL pairs (the client supplies the
	 * child-brand image URLs). Keys are matched case-insensitively on the trimmed
	 * brand name. Also filterable so URLs can be managed without editing code:
	 *   add_filter( 'supplier_hub_brand_logos', fn( $map ) => $map + [ 'Amana' => 'https://…/amana.png' ] );
	 *
	 * @return array<string,string> lower-cased brand name => logo URL
	 */
	private function brandLogoMap(): array {
		static $map = null;
		if ( null === $map ) {
			// Authoritative brand name -> logo URL, extracted from Encompass's own
			// brands listing (data/brand-logos.json). Child/sub-brands use the
			// CDN's `manufacturerLogos/subBrands/{name}.png` logos; parents use
			// `manufacturerLogos/{code}.png`. Keys are lower-cased brand names.
			$defaults = array();
			$file     = dirname( __DIR__, 2 ) . '/data/brand-logos.json';
			if ( is_readable( $file ) ) {
				$decoded = json_decode( (string) file_get_contents( $file ), true );
				if ( is_array( $decoded ) ) {
					$defaults = $decoded;
				}
			}

			/**
			 * Filter the brand name -> logo URL map. Keys should be LOWER-CASE
			 * brand names; values full logo URLs. Use this to add/override logos
			 * without editing the data file.
			 *
			 * @param array<string,string> $defaults
			 */
			$filtered = function_exists( 'apply_filters' )
				? (array) apply_filters( 'supplier_hub_brand_logos', $defaults )
				: $defaults;

			// Normalise keys to lower-case for case-insensitive lookup.
			$map = array();
			foreach ( $filtered as $k => $v ) {
				$map[ strtolower( trim( (string) $k ) ) ] = (string) $v;
			}
		}
		return $map;
	}

	/**
	 * Resolve a brand's logo: prefer a name-keyed override (child brands), else
	 * fall back to the Encompass CDN logo built from the (shared) mfgCode.
	 */
	private function brandLogo( string $name, string $mfgCode ): string {
		$map = $this->brandLogoMap();
		$key = strtolower( trim( $name ) );
		if ( isset( $map[ $key ] ) && '' !== $map[ $key ] ) {
			return $map[ $key ];
		}

		// Fallback: Encompass CDN logo (lowercase mfg code). NOTE: this is the
		// PARENT logo for any child brand that isn't in the map above.
		return '' !== $mfgCode
			? 'https://encompass-11307.kxcdn.com/sharedImages/manufacturerLogos/' . strtolower( $mfgCode ) . '.png'
			: '';
	}

	/**
	 * Frequently-bought-together parts for a base part number (JSON.FBT).
	 * Each returned UnifiedProduct is enriched with live stock/price/image.
	 *
	 * @return UnifiedProduct[]
	 */
	public function frequentlyPurchased( string $basePN ): array {
		if ( ! $this->isAvailable() || ! function_exists( 'encompass_frequently_purchased' ) || '' === $basePN ) {
			return array();
		}

		try {
			$rows = (array) encompass_frequently_purchased( $basePN );
		} catch ( \Throwable $e ) {
			$this->logger->warning( 'Encompass FBT lookup failed', array( 'basePN' => $basePN, 'err' => $e->getMessage() ) );
			return array();
		}

		$out = array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			// Field names per the live JSON.FBT response. Note: mfg code is
			// lowercase `mfgcode` here (unlike other endpoints' `mfgCode`).
			$partNumber = (string) ( $row['partNumber'] ?? $row['partNo'] ?? '' );
			$mfgCode    = (string) ( $row['mfgcode'] ?? $row['mfgCode'] ?? '' );
			$rowBasePN  = (string) ( $row['basePN'] ?? $row['basePartNumber'] ?? '' );
			if ( '' === $partNumber || '' === $mfgCode ) {
				continue;
			}

			$ref  = ProductRef::forEncompass( $rowBasePN, $mfgCode, $partNumber );
			$name = (string) ( $row['partDescription'] ?? $row['description'] ?? $partNumber );
			$brand = (string) ( $row['mfgName'] ?? $mfgCode );
			$image = (string) ( $row['picturePath'] ?? $row['smallImageURL'] ?? $row['partImage'] ?? '' );
			$avail = $row['availableQuantity'] ?? $row['availability'] ?? null;

			$base = new UnifiedProduct(
				supplier: $this->key(),
				ref: $ref,
				name: '' !== $name ? $name : $partNumber,
				partNumber: $partNumber,
				brand: $brand,
				mpn: $partNumber,
				description: (string) ( $row['partDescription'] ?? $row['description'] ?? '' ),
				imageUrl: '' !== $image ? $image : null,
				// Selling-price base = listPrice (fallback partPrice), consistent
				// with the PDP/search pricing.
				price: ( ( $fbtList = (float) ( $row['listPrice'] ?? 0 ) ) > 0
					? $fbtList
					: ( isset( $row['partPrice'] ) ? (float) $row['partPrice'] : null ) ),
				availability: null !== $avail ? (int) $avail : null,
				sources: array( $ref ),
				raw: $row,
			);

			// The FBT row already carries price + stock + image, so it is
			// self-sufficient — no per-row enrichment API call needed.
			$out[] = $base;
		}

		return $out;
	}

	/**
	 * Enrich a lightweight search-row product with availability + price + image
	 * via a SINGLE per-part lookup (the data the search endpoint omits).
	 *
	 * Performance: this is called once per search result row, so it must make at
	 * most ONE cacheable Encompass API call — otherwise a repeated search re-hits
	 * the API for every row and stays slow. Two deliberate choices:
	 *
	 *  - Use encompass_part() (PartRepository::find → the persistently-cached,
	 *    12h PARTS_INFORMATION lookup) rather than encompass_final_part(). The
	 *    "final" variant follows the out-of-stock → subPart replacement chain,
	 *    which fires an EXTRA search() call + extra find() per out-of-stock row —
	 *    a hidden fan-out that made listings slow. A listing only needs the
	 *    part's own price/image/availability; the subPart chain belongs on the
	 *    PDP, not on every search row.
	 *  - Do NOT call encompass_live_stock() here — it bypasses the cache
	 *    (memo=false) and only matters on the PDP/checkout.
	 *
	 * Net effect: a repeat search becomes an all-cache read (one cached call per
	 * row, no sub-part fan-out, no uncached stock call).
	 *
	 * Note on price: we carry the LIST price base (listPrice, fallback partPrice)
	 * as the pre-markup value; the Hub's MarkupEngine applies markup downstream.
	 * The adapter must not mark up here.
	 */
	private function enrich( UnifiedProduct $p ): UnifiedProduct {
		$ref = $p->ref;

		try {
			// Lightweight cached lookup; fall back to final_part only if the
			// lighter helper isn't present in this Encompass build.
			$full = function_exists( 'encompass_part' )
				? encompass_part( (string) $ref->basePN, (string) $ref->mfgCode, (string) $ref->partNumber )
				: encompass_final_part( (string) $ref->basePN, (string) $ref->mfgCode, (string) $ref->partNumber );
		} catch ( \Throwable $e ) {
			$full = null;
		}

		$image = $p->imageUrl;
		$desc  = $p->description;
		$price = $p->price;
		$avail = $p->availability;

		if ( null === $full ) {
			// The lookup returned nothing (timeout, circuit breaker open, remembered failure).
			// The search row itself carries NO stock figure (partToUnified() turned the missing
			// value into 0), so leaving it would show a wrong "Not In Stock" with no price.
			// Mark it UNKNOWN instead and tell the caller the result is incomplete.
			$avail = null;
			++self::$enrichFailed;
		}

		if ( null !== $full ) {
			if ( ( ! $image ) && method_exists( $full, 'imageUrl' ) ) {
				$image = (string) $full->imageUrl() ?: $image;
			}
			if ( ( ! $desc ) && method_exists( $full, 'description' ) ) {
				$desc = (string) $full->description() ?: $desc;
			}
			// Selling-price base = listPrice (fallback partPrice), matching getPrice().
			$fp = self::listPriceBase( $full );
			if ( $fp > 0 ) {
				$price = $fp;
			}
			if ( method_exists( $full, 'availability' ) ) {
				$avail = (int) $full->availability();
			}
		}

		return new UnifiedProduct(
			supplier: $p->supplier,
			ref: $ref,
			name: $p->name,
			partNumber: $p->partNumber,
			brand: $p->brand,
			mpn: $p->mpn,
			description: $desc,
			imageUrl: $image,
			price: $price,
			availability: $avail,
			sources: $p->sources,
			raw: $p->raw,
		);
	}

	public function getProduct( ProductRef $ref ): ?UnifiedProduct {
		if ( ! $this->isAvailable() ) {
			return null;
		}

		$basePN     = (string) ( $ref->basePN ?? '' );
		$mfgCode    = (string) ( $ref->mfgCode ?? $ref->brand ?? '' );
		$partNumber = (string) ( $ref->partNumber ?? '' );

		if ( '' === $mfgCode || '' === $partNumber ) {
			return null;
		}

		$part = encompass_final_part( $basePN, $mfgCode, $partNumber );

		return null !== $part ? $this->partToUnified( $part ) : null;
	}

	/**
	 * Real-time inventory. Uses live_stock() for the true total and the
	 * cached part's availability-by-location for the warehouse breakdown.
	 */
	public function getInventory( ProductRef $ref ): InventoryResult {
		if ( ! $this->isAvailable() ) {
			return InventoryResult::failed( $this->key(), 'Encompass plugin unavailable.' );
		}

		$basePN     = (string) ( $ref->basePN ?? '' );
		$mfgCode    = (string) ( $ref->mfgCode ?? $ref->brand ?? '' );
		$partNumber = (string) ( $ref->partNumber ?? '' );

		if ( '' === $mfgCode || '' === $partNumber ) {
			return InventoryResult::failed( $this->key(), 'Missing mfgCode/partNumber.' );
		}

		try {
			$total = $this->liveStock( $basePN, $mfgCode, $partNumber );
			$part  = encompass_final_part( $basePN, $mfgCode, $partNumber );
		} catch ( \Throwable $e ) {
			$this->logger->warning( 'Encompass inventory lookup failed', array( 'part' => $partNumber, 'err' => $e->getMessage() ) );

			return InventoryResult::failed( $this->key(), $e->getMessage() );
		}

		$warehouses = array();
		if ( null !== $part && method_exists( $part, 'availabilityByLocation' ) ) {
			foreach ( (array) $part->availabilityByLocation() as $loc ) {
				if ( ! is_array( $loc ) ) {
					continue;
				}
				$warehouses[] = new Warehouse(
					available: (int) ( $loc['available'] ?? 0 ),
					city: isset( $loc['city'] ) ? (string) $loc['city'] : null,
					state: isset( $loc['state'] ) ? (string) $loc['state'] : null,
				);
			}
		}

		return new InventoryResult(
			supplier: $this->key(),
			ok: true,
			totalAvailable: $total,
			inStock: $total > 0,
			warehouses: $warehouses,
			raw: array( 'live_stock' => $total ),
		);
	}

	/**
	 * Raw (pre-markup) price base for an Encompass part.
	 *
	 * Business rule (confirmed): the selling-price BASE is the manufacturer
	 * LIST price (`listPrice`), NOT the wholesale cost (`partPrice`). The Hub's
	 * MarkupEngine then applies markup on top. We fall back to `partPrice` when a
	 * part has no listPrice, so nothing prices at 0.
	 */
	public function getPrice( ProductRef $ref, int $qty = 1 ): ?PriceQuote {
		if ( ! $this->isAvailable() ) {
			return null;
		}

		$basePN     = (string) ( $ref->basePN ?? '' );
		$mfgCode    = (string) ( $ref->mfgCode ?? $ref->brand ?? '' );
		$partNumber = (string) ( $ref->partNumber ?? '' );

		if ( '' === $mfgCode || '' === $partNumber ) {
			return null;
		}

		try {
			$part = encompass_final_part( $basePN, $mfgCode, $partNumber );
		} catch ( \Throwable $e ) {
			$this->logger->warning( 'Encompass price lookup failed', array( 'part' => $partNumber, 'err' => $e->getMessage() ) );
			return null;
		}

		if ( null === $part ) {
			return null;
		}

		$price = self::listPriceBase( $part );
		if ( $price <= 0 ) {
			return null;
		}

		return new PriceQuote(
			supplier: $this->key(),
			price: $price,
			quantity: max( 1, $qty ),
		);
	}

	/**
	 * The Encompass selling-price base: `listPrice` when present, else the
	 * part's `partPrice` (Part::price()). Reads listPrice from the part's raw
	 * data since the Part model exposes only partPrice via price().
	 *
	 * @param object $part An EncompassEngine\Model\Part.
	 */
	private static function listPriceBase( object $part ): float {
		$list = 0.0;
		if ( method_exists( $part, 'get' ) ) {
			$list = (float) $part->get( 'listPrice', 0 );
		} elseif ( method_exists( $part, 'raw' ) ) {
			$raw  = (array) $part->raw();
			$list = isset( $raw['listPrice'] ) ? (float) $raw['listPrice'] : 0.0;
		}

		if ( $list > 0 ) {
			return $list;
		}

		// Fallback: wholesale cost when no list price is available.
		return method_exists( $part, 'price' ) ? (float) $part->price() : 0.0;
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
	 * Map an Encompass Part DTO to the unified shape.
	 *
	 * @param object $part An EncompassEngine\Model\Part instance.
	 */
	private function partToUnified( object $part ): ?UnifiedProduct {
		if ( ! method_exists( $part, 'partNumber' ) || ! method_exists( $part, 'mfgCode' ) ) {
			return null;
		}

		$basePN     = method_exists( $part, 'basePN' ) ? (string) $part->basePN() : '';
		$mfgCode    = (string) $part->mfgCode();
		$partNumber = (string) $part->partNumber();

		if ( '' === $partNumber ) {
			return null;
		}

		// Alternate identifiers for cross-supplier dedup: the base part number
		// and the subPart replacement reference (Encompass has no OEM field).
		$subPart = method_exists( $part, 'subPart' ) ? (string) $part->subPart() : '';
		$alt     = array_values( array_unique( array_filter( array( $basePN, $subPart ) ) ) );

		$ref = ProductRef::forEncompass( $basePN, $mfgCode, $partNumber, $alt );

		$name = method_exists( $part, 'description' ) ? (string) $part->description() : $partNumber;
		$brand = method_exists( $part, 'mfgName' ) && '' !== (string) $part->mfgName()
			? (string) $part->mfgName()
			: $mfgCode;

		return new UnifiedProduct(
			supplier: $this->key(),
			ref: $ref,
			name: '' !== $name ? $name : $partNumber,
			partNumber: $partNumber,
			brand: $brand,
			mpn: $partNumber,
			description: method_exists( $part, 'detailedDescription' ) ? (string) $part->detailedDescription() : null,
			imageUrl: method_exists( $part, 'imageUrl' ) ? ( (string) $part->imageUrl() ?: null ) : null,
			// Selling-price base = listPrice (fallback partPrice), consistent with getPrice().
			price: ( ( $lp = self::listPriceBase( $part ) ) > 0 ? $lp : null ),
			availability: method_exists( $part, 'availability' ) ? (int) $part->availability() : null,
			sources: array( $ref ),
			raw: method_exists( $part, 'raw' ) ? (array) $part->raw() : array(),
		);
	}
}
