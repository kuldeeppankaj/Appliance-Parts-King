<?php

declare( strict_types=1 );

namespace SupplierHub\Presentation;

use SupplierHub\Contracts\Dto\ProductRef;
use SupplierHub\Contracts\Dto\UnifiedProduct;
use SupplierHub\Contracts\SupplierKey;
use SupplierHub\Catalog\ProductAggregator;
use SupplierHub\Location\LocationStore;
use SupplierHub\Location\WarehouseLocator;
use SupplierHub\Pricing\PricingEngine;
use SupplierHub\Search\UnifiedSearchService;
use SupplierHub\Suppliers\EncompassAdapter;
use SupplierHub\Suppliers\SupplierRegistry;
use SupplierHub\Support\Settings;

/**
 * Builds the display-ready $hub_data arrays that the runtime views consume
 * (Theme Phase C).
 *
 * This is the ONLY place that turns Hub service output (search / product /
 * inventory / pricing DTOs) into the exact array shape each view expects. The
 * views stay dumb; the mapping lives here.
 *
 * Contracts mirror templates/supplier-hub/README.md.
 */
final class DataProvider {

	/** admin-post action the Hub's own UnifiedCartHandler listens on. */
	private const CART_ACTION = \SupplierHub\Cart\UnifiedCartHandler::ACTION;

	public function __construct(
		private readonly UnifiedSearchService $search,
		private readonly ProductAggregator $products,
		private readonly PricingEngine $pricing,
		private readonly SupplierRegistry $registry,
		private readonly \SupplierHub\Pricing\MarkupEngine $markup,
		private readonly LocationStore $location,
		private readonly WarehouseLocator $locator,
		private readonly Settings $settings,
	) {}

	/**
	 * $hub_data for search-results.php.
	 *
	 * @return array<string,mixed>
	 */
	public function searchData( string $term ): array {
		// Optional short-lived result cache (APK_PERF_SEARCH_CACHE, OFF by default).
		// Per-request fields (nonce, the term as typed) are always rebuilt fresh.
		if ( '' !== trim( $term ) && SearchCache::enabled() ) {
			$data                     = SearchCache::remember( $term, fn (): array => $this->buildSearchData( $term ) );
			$data['cart_nonce_field'] = $this->cartNonceField();
			$data['query']            = $term;

			return $data;
		}

		$data = $this->buildSearchData( $term );
		unset( $data['_degraded'] );

		return $data;
	}

	/**
	 * @return array<string,mixed>
	 */
	private function buildSearchData( string $term ): array {
		EncompassAdapter::takeEnrichFailures(); // reset: count only this search.
		$result = $this->search->search( $term );

		$parts  = array();
		$models = $this->modelRows( $term );

		foreach ( $result['products'] as $product ) {
			if ( ! $product instanceof UnifiedProduct ) {
				continue;
			}
			$parts[] = $this->partRow( $product );
		}

		$state = 'success';
		if ( '' === $term ) {
			$state = 'empty';
		} elseif ( empty( $parts ) && empty( $models ) ) {
			// Distinguish a genuine no-results from an all-suppliers-errored case.
			$state = ! empty( $result['errors'] ) && ! $result['ok'] ? 'error' : 'empty';
		}

		return array(
			'state'            => $state,
			'parts'            => $parts,
			'models'           => $models,
			'counts'           => array( 'parts' => count( $parts ), 'models' => count( $models ) ),
			'cart_action'      => self::CART_ACTION,
			'cart_nonce_field' => $this->cartNonceField(),
			'home_url'         => home_url( '/' ),
			'query'            => $term,
			// Internal: true when a supplier errored OR some Encompass rows could not get their
			// stock/price/image (SearchCache keeps such a result only briefly, so the next
			// look-up fills the gaps instead of showing the gaps for the whole cache lifetime).
			'_degraded'        => ! $result['ok'] || EncompassAdapter::takeEnrichFailures() > 0,
		);
	}

	/**
	 * $hub_data for product-detail.php.
	 *
	 * @param ProductRef[] $extraRefs
	 * @return array<string,mixed>
	 */
	public function productData( ProductRef $ref, array $extraRefs = array() ): array {
		// Only while building the PDP may a short-lived live-stock value be reused
		// (APK_PERF_PDP_STOCK_TTL, OFF by default); the scope always closes.
		EncompassAdapter::enterPdpScope();
		try {
			$detail = $this->products->detail( $ref, $extraRefs );
		} finally {
			EncompassAdapter::leavePdpScope();
		}

		if ( null === $detail ) {
			return array( 'state' => 'error', 'product' => array(), 'cart_action' => self::CART_ACTION );
		}

		$product = $detail->product;
		$inv     = $detail->inventory;
		$price   = $this->pricing->priceForProduct( $product );

		$availability = $inv->totalAvailable;

		$warehouseLocations = array();
		foreach ( $inv->warehouses as $w ) {
			$warehouseLocations[] = array(
				'city'      => $w->city ?? $w->name ?? '',
				'state'     => $w->state ?? ( $w->number ? ( '#' . $w->number ) : '' ),
				'available' => $w->available,
				'supplier'  => $w->supplier,
			);
		}

		$priceStr = $price->ok ? number_format( $price->price, 2, '.', '' ) : '';

		// Encompass-specific detail (compatible models, symptoms, dimensions,
		// brand logo) is not carried on the UnifiedProduct — pull it from the
		// Encompass Part directly when this product has an Encompass source.
		$enrich = $this->encompassDetail( $product );

		// Frequently-bought-together parts (Encompass JSON.FBT), enriched cards.
		// Prefer the basePN from the ORIGINAL request ref (authoritative, from the
		// URL) over the resolved part's basePN, which can drift via subPart
		// resolution or be absent in the API row.
		$fbtBasePN = (string) ( $ref->basePN ?: '' );
		$fbt       = $this->frequentlyBought( $product, $fbtBasePN );

		return array(
			'state'            => $inv->allFailed() ? 'error' : 'success',
			'product'          => array(
				'partNum'                => $product->partNumber,
				'title'                  => $product->name,
				'brand'                  => $product->brand ?? '',
				'price'                  => $priceStr,
				'image'                  => $product->imageUrl ?: ( $enrich['image'] ?? '' ),
				'brand_img'              => $enrich['brand_img'] ?? '',
				// PDP shows the DETAILED description (Encompass detailedPartDescription)
				// when available, falling back to the short/aggregated one.
				'description'            => ( $enrich['description'] ?? '' ) ?: ( $product->description ?? '' ),
				'weight'                 => $enrich['weight'] ?? '',
				'dimensions'             => $enrich['dimensions'] ?? '',
				// Estimated ship date (Encompass ETA), formatted "MM/DD/YYYY or N days".
				'eta'                    => $enrich['eta'] ?? '',
				'eta_display'            => $enrich['eta_display'] ?? '',
				'availability'           => $availability,
				'availability_locations' => $warehouseLocations ?: ( $enrich['availability_locations'] ?? array() ),
				// Module 5C: nearest-warehouse stock + delivery for the customer's
				// stored location. Empty array when location unknown / feature off
				// (the view then shows the combined total as before).
				'nearest'                => $this->nearestWarehouseData( $inv->warehouses, (int) $inv->totalAvailable ),
				'symptoms'               => $enrich['symptoms'] ?? array(),
				'compatible_models'      => $enrich['compatible_models'] ?? array(),
				'frequently_bought'      => $fbt,
			),
			'cart_action'      => self::CART_ACTION,
			'cart_nonce_field' => $this->cartNonceField(),
			'cart_nonce'       => $this->cartNonce(),
			'ajax_url'         => function_exists( 'admin_url' ) ? admin_url( 'admin-ajax.php' ) : '',
			'cart_fields'      => $this->cartFields( $product, $priceStr ),
			'home_url'         => home_url( '/' ),
		);
	}

	/**
	 * Just the nearest-warehouse block for a product ref (Module 5C live PDP
	 * refresh). Called by the AJAX endpoint after the customer changes location.
	 *
	 * @param ProductRef[] $extraRefs
	 * @return array<string,mixed> Empty when location unknown / feature off.
	 */
	public function nearestForRef( ProductRef $ref, array $extraRefs = array() ): array {
		$detail = $this->products->detail( $ref, $extraRefs );
		if ( null === $detail ) {
			return array();
		}

		return $this->nearestWarehouseData( $detail->inventory->warehouses, (int) $detail->inventory->totalAvailable );
	}

	/**
	 * Nearest-warehouse availability + delivery estimate for the customer's
	 * stored location (Module 5C).
	 *
	 * Returns an empty array when the feature is off or no location is known —
	 * the PDP then shows the existing combined total, so there is no regression.
	 *
	 * @param \SupplierHub\Contracts\Dto\Warehouse[] $warehouses
	 * @return array<string,mixed>
	 */
	private function nearestWarehouseData( array $warehouses, int $totalAvailable = 0 ): array {
		if ( ! $this->settings->location_inventory_enabled() ) {
			return array();
		}

		$loc = $this->location->get();
		if ( ! $loc->hasCoordinates() ) {
			return array();
		}
		$coords = $loc->coordinates;

		// Customer-facing location label (e.g. "Boynton Beach, Florida"), falling
		// back to the ZIP. Availability is phrased around the CUSTOMER's area.
		$customerLabel = '' !== $loc->label ? $loc->label : $loc->zip;

		// Prefer the nearest warehouse that actually has stock; else the plain
		// nearest (for an "out of stock near you" message).
		$nearestInStock = $this->locator->nearestInStock( $warehouses, $coords );
		$nearest        = $nearestInStock ?? $this->locator->nearest( $warehouses, $coords );

		// When NO warehouse could be geo-ranked (e.g. warehouse cities not yet
		// geocoded), still return a result keyed to the customer's location so the
		// panel updates instead of showing a stale value. Fall back to the
		// product's total availability + a generic delivery estimate.
		if ( null === $nearest ) {
			return array(
				'customer_label' => $customerLabel,
				'in_stock'       => $totalAvailable > 0,
				'available'      => $totalAvailable,
				'delivery'       => $totalAvailable > 0 ? '3-5 business days' : '',
				'warehouse'      => '',
				'supplier'       => '',
				'distance'       => null,
				'customer_zip'   => $loc->zip,
			);
		}

		$available = $nearest->available();

		return array(
			'customer_label' => $customerLabel,
			'in_stock'       => $available > 0,
			'available'      => $available,
			'delivery'       => $this->deliveryEstimate( $nearest ),
			// Warehouse detail kept for internal use; the PDP phrasing uses customer_label.
			'warehouse'      => $nearest->label(),
			'supplier'       => $nearest->supplier(),
			'distance'       => $nearest->distanceRounded(),
			'customer_zip'   => $loc->zip,
		);
	}

	/**
	 * A human delivery estimate for a ranked warehouse. Uses the warehouse's
	 * transit days when the supplier provides them, otherwise a simple
	 * distance-band estimate. (Shipping COST is flat-rate and handled by
	 * WooCommerce, not here.)
	 */
	private function deliveryEstimate( \SupplierHub\Location\RankedWarehouse $rw ): string {
		$transit = $rw->warehouse->transitDays;
		if ( null !== $transit && $transit > 0 ) {
			return sprintf( '%d-%d business days', $transit, $transit + 1 );
		}

		$miles = $rw->distanceMiles;
		if ( $miles <= 150 ) {
			return '1-2 business days';
		}
		if ( $miles <= 600 ) {
			return '2-3 business days';
		}
		if ( $miles <= 1500 ) {
			return '3-5 business days';
		}
		return '5-7 business days';
	}

	/**
	 * Frequently-bought-together cards for the PDP (Encompass only).
	 *
	 * @return array<int, array<string,mixed>>
	 */
	private function frequentlyBought( UnifiedProduct $product, string $preferredBasePN = '' ): array {
		$adapter = $this->registry->get( SupplierKey::ENCOMPASS );
		if ( ! $adapter instanceof EncompassAdapter ) {
			return array();
		}

		// Authoritative basePN from the request URL wins; fall back to the
		// resolved product's Encompass source, then its mpn/partNumber.
		$enc    = $this->encompassRef( $product );
		$basePN = (string) ( $preferredBasePN ?: ( $enc?->basePN ?? '' ) ?: $product->mpn ?: $product->partNumber );

		if ( '' === $basePN ) {
			return array();
		}

		$cards = array();
		foreach ( $adapter->frequentlyPurchased( $basePN ) as $p ) {
			if ( ! $p instanceof UnifiedProduct ) {
				continue;
			}
			// FBT rows already carry the raw supplier price — apply markup directly
			// (no per-card re-fetch). Fall back to unpriced if none.
			$priceStr = ( null !== $p->price && $p->price > 0 )
				? $this->markup->apply( (float) $p->price )
				: '';
			$avail    = $p->availability;

			$cards[] = array(
				'partNumber'   => $p->partNumber,
				'title'        => $p->name,
				'image'        => $p->imageUrl ?: 'https://encompass-11307.kxcdn.com/sharedImages/no_picture_t.jpg',
				'price'        => $priceStr,
				'availability' => $avail,
				'in_stock'     => ( null === $avail ) ? true : ( $avail > 0 ),
				'product_url'  => $this->productUrl( $p ),
				'cart_fields'  => $this->cartFields( $p, $priceStr ),
			);
		}

		return $cards;
	}

	/**
	 * Encompass-specific PDP detail (compatible models, symptoms, dimensions,
	 * brand logo, availability-by-location) pulled from the Encompass Part.
	 * Returns an empty array when the product has no Encompass source.
	 *
	 * @return array<string,mixed>
	 */
	private function encompassDetail( UnifiedProduct $product ): array {
		$enc = $this->encompassRef( $product );
		if ( null === $enc || ! function_exists( 'encompass_final_part' ) ) {
			return array();
		}

		try {
			$part = encompass_final_part( (string) $enc->basePN, (string) $enc->mfgCode, (string) $enc->partNumber );
		} catch ( \Throwable $e ) {
			return array();
		}
		if ( null === $part ) {
			return array();
		}

		$raw = method_exists( $part, 'raw' ) ? (array) $part->raw() : array();

		// Dimensions: stored in thousandths of an inch (match old PDP formatting).
		$fmt = static function ( $v ): string {
			if ( '' === (string) $v || null === $v ) {
				return '';
			}
			$in = (float) $v / 1000;
			return rtrim( rtrim( number_format( $in, 2 ), '0' ), '.' ) . '"';
		};
		$dims = implode(
			' x ',
			array_filter( array( $fmt( $raw['length'] ?? '' ), $fmt( $raw['width'] ?? '' ), $fmt( $raw['height'] ?? '' ) ) )
		);

		// Compatible models -> [{ id, model }].
		$models = array();
		foreach ( (array) ( $raw['compatibleModels'] ?? array() ) as $m ) {
			if ( is_array( $m ) ) {
				$models[] = array(
					'id'    => (string) ( $m['id'] ?? $m['modelID'] ?? '' ),
					'model' => (string) ( $m['model'] ?? $m['modelNumber'] ?? '' ),
				);
			}
		}

		// Symptoms -> [{ id, description }].
		$symptoms = array();
		foreach ( (array) ( $raw['symptoms'] ?? array() ) as $s ) {
			if ( is_array( $s ) ) {
				$symptoms[] = array(
					'id'          => (string) ( $s['id'] ?? '' ),
					'description' => (string) ( $s['description'] ?? '' ),
				);
			}
		}

		// Availability by location -> [{ city, state, available }].
		$locs = array();
		foreach ( (array) ( $raw['availabilityByLocation'] ?? array() ) as $l ) {
			if ( is_array( $l ) ) {
				$locs[] = array(
					'city'      => (string) ( $l['city'] ?? '' ),
					'state'     => (string) ( $l['state'] ?? '' ),
					'available' => (int) ( $l['available'] ?? 0 ),
				);
			}
		}

		$mfgCode  = (string) $enc->mfgCode;
		$imageUrl = (string) ( $raw['smallImageURL'] ?? '' );

		// Estimated ship date (ETA) — partsInformation returns `eta` as ISO Y-m-d.
		$eta      = trim( (string) ( $raw['eta'] ?? '' ) );
		$eta_info = $this->etaInfo( $eta );

		if ( defined( 'SUPPLIER_HUB_DEBUG_SEARCH' ) && SUPPLIER_HUB_DEBUG_SEARCH && function_exists( 'error_log' ) ) {
			error_log( sprintf(
				'[shub-pdp] encompassDetail part=%s eta=%s symptoms=%d raw_keys=%s',
				(string) $enc->partNumber,
				$eta !== '' ? $eta : '(none)',
				count( (array) ( $raw['symptoms'] ?? array() ) ),
				implode( ',', array_keys( $raw ) )
			) );
		}

		return array(
			'image'                  => '' !== $imageUrl ? $imageUrl : 'https://encompass-11307.kxcdn.com/sharedImages/no_picture_t.jpg',
			'brand_img'              => 'https://encompass-11307.kxcdn.com/sharedImages/manufacturerLogos/' . strtolower( $mfgCode ) . '.png',
			'description'            => (string) ( $raw['detailedPartDescription'] ?? '' ),
			'weight'                 => (string) ( $raw['weight'] ?? '' ),
			'dimensions'             => $dims,
			'symptoms'               => $symptoms,
			'compatible_models'      => $models,
			'availability_locations' => $locs,
			// ETA: 'eta' raw ISO date, 'eta_display' formatted "MM/DD/YYYY or N days".
			'eta'                    => $eta,
			'eta_display'            => $eta_info,
		);
	}

	/**
	 * Format an ISO (Y-m-d) ETA date as "MM/DD/YYYY or N days" (matching the
	 * Encompass PDP style). Returns '' when the date is missing or unparseable, or
	 * when it's already in the past (N would be <= 0).
	 */
	private function etaInfo( string $iso ): string {
		if ( '' === $iso ) {
			return '';
		}
		$ts = strtotime( $iso );
		if ( false === $ts ) {
			return '';
		}
		$days = (int) ceil( ( $ts - time() ) / DAY_IN_SECONDS );
		$date = gmdate( 'm/d/Y', $ts );
		if ( $days <= 0 ) {
			return $date; // past/today — show the date without a day count.
		}
		/* translators: 1: date, 2: number of days */
		return sprintf( '%1$s or %2$d days', $date, $days );
	}

	/**
	 * $hub_data for model-details.php (Encompass model + its parts list).
	 *
	 * @return array<string,mixed>
	 */
	public function modelData( string $modelId, string $variation = '' ): array {
		$empty = array( 'state' => 'empty', 'model' => array(), 'parts' => array(), 'variations' => array(), 'back_url' => home_url( '/' ) );

		if ( '' === $modelId || ! function_exists( 'encompass_model' ) ) {
			return $empty;
		}

		try {
			$model = encompass_model( $modelId, $variation );
		} catch ( \Throwable $e ) {
			$this->logModelFailure( $modelId, $variation, $e->getMessage() );
			return array( 'state' => 'error' ) + $empty;
		}

		if ( null === $model ) {
			return array( 'state' => 'notfound', 'model_id' => $modelId ) + $empty;
		}

		$data = method_exists( $model, 'data' ) ? (array) $model->data() : array();

		// Variations chooser state. IMPORTANT: check this BEFORE is_success(),
		// because a model with multiple variations returns errorCode -206 (NOT
		// the success code 100), so is_success() is false for it. If we bailed on
		// !is_success() first, variation models would wrongly show "not found".
		if ( method_exists( $model, 'has_variations' ) && $model->has_variations() ) {
			// The model number shown to the user is the model ID without its
			// 3-char mfg prefix (e.g. "SMGUN55C6500VFXZA" -> "UN55C6500VFXZA"),
			// matching the original storefront.
			$modelNumber = (string) ( $data['modelNumber'] ?? substr( $modelId, 3 ) );

			$variations = array();
			foreach ( (array) $model->variations() as $v ) {
				// data.variations is a list of variation-code STRINGS (e.g.
				// "SK03"), not objects. Some builds may return {code/variation}
				// arrays, so accept both.
				if ( is_array( $v ) ) {
					$vid = (string) ( $v['variation'] ?? $v['code'] ?? $v['modelID'] ?? $v['id'] ?? '' );
				} else {
					$vid = (string) $v;
				}
				$vid = trim( $vid );
				if ( '' === $vid ) {
					continue;
				}

				$variations[] = array(
					// Route captures model_id from the PATH and variation from the
					// query string; keep the parent model_id in the path.
					'url'   => home_url( '/model-detail/' . SlugCodec::encode( $modelId ) . '?variation=' . rawurlencode( $vid ) ),
					'label' => $modelNumber . ' - ' . $vid,
				);
			}

			return array(
				'state'      => 'variations',
				'model'      => $this->modelHeader( $data, $model, $modelId ),
				'parts'      => array(),
				'variations' => $variations,
				'back_url'   => home_url( '/' ),
			);
		}

		// Not a variation model and not a successful parts response — the lookup
		// failed (bad/expired model id or a transient API error). Surface the
		// clearer "not found" state rather than an empty parts table.
		$isSuccess = method_exists( $model, 'is_success' ) && $model->is_success();
		$hasParts  = method_exists( $model, 'parts' ) && ! empty( (array) $model->parts() );
		if ( ! $isSuccess && ! $hasParts ) {
			return array( 'state' => 'notfound', 'model_id' => $modelId ) + $empty;
		}

		// Parts list.
		$parts        = array();
		$firstMfgCode = ''; // brandCode for the exploded view comes from the parts.
		foreach ( ( method_exists( $model, 'parts' ) ? (array) $model->parts() : array() ) as $p ) {
			if ( ! is_array( $p ) ) {
				continue;
			}
			$partNumber = (string) ( $p['partNumber'] ?? '' );
			$basePN     = (string) ( $p['basePN'] ?? '' );
			$mfgCode    = (string) ( $p['mfgCode'] ?? '' );
			$brand      = (string) ( $p['mfgName'] ?? $mfgCode );
			if ( '' === $partNumber ) {
				continue;
			}
			if ( '' === $firstMfgCode && '' !== $mfgCode ) {
				$firstMfgCode = $mfgCode;
			}
			$parts[] = array(
				'partNumber'  => $partNumber,
				'brand'       => $brand,
				// Identity for the lazy price/stock AJAX (ModelPartsStatus).
				'basePN'      => $basePN,
				'mfgCode'     => $mfgCode,
				'image'       => (string) ( $p['partImage'] ?? $p['smallImageURL'] ?? '' ),
				'description' => (string) ( $p['description'] ?? $p['partDescription'] ?? '' ),
				'product_url' => home_url(
					'/product/' . SlugCodec::encode( $brand )
					. '/' . SlugCodec::encode( $partNumber )
					. '/' . SlugCodec::encode( $basePN )
					. '/' . SlugCodec::encode( $mfgCode )
				),
			);
		}

		// Exploded-view link, if this model has an exploded view.
		$explodedUrl = '';
		$viewId      = method_exists( $model, 'exploded_view_id' ) ? (string) $model->exploded_view_id() : '';
		$modelNumber = (string) ( $data['modelNumber'] ?? $modelId );
		// brandCode for the exploded view: first part's mfgCode (as the live site
		// does), then the data-level mfgCode, then the model_id's 3-char prefix.
		$brandCode   = $firstMfgCode
			?: (string) ( $data['mfgCode'] ?? substr( $modelId, 0, 3 ) );
		if ( '' !== $viewId ) {
			// SlugCodec keeps a slash inside a model number (e.g. "RF263BEAEBC/CL") a
			// single path segment; a raw %2F would 404 at the web server.
			$explodedUrl = home_url(
				'/exploded/' . SlugCodec::encode( $modelNumber ) . '/' . SlugCodec::encode( $brandCode ) . '/' . rawurlencode( $viewId )
			);
		}

		return array(
			'state'         => 'success',
			'model'         => $this->modelHeader( $data, $model, $modelId ),
			'parts'         => $parts,
			'variations'    => array(),
			'exploded_url'  => $explodedUrl,
			'back_url'      => home_url( '/' ),
			// Lazy price/stock AJAX (ModelPartsStatus): the model parts-list API has
			// no price/stock, so the view fetches them per visible card.
			'ajax_url'      => function_exists( 'admin_url' ) ? admin_url( 'admin-ajax.php' ) : '',
			'status_action' => ModelPartsStatus::ACTION,
			'status_nonce'  => function_exists( 'wp_create_nonce' ) ? wp_create_nonce( ModelPartsStatus::NONCE ) : '',
		);
	}

	/**
	 * $hub_data for exploded-view-assembly.php (Encompass assemblies + hotspots).
	 *
	 * The page shell + assembly slider are rendered here; per-assembly hotspot
	 * clicks are served by the existing Encompass REST route (encompass/v1/
	 * assembly-parts), which is registered independently of front-end routing.
	 *
	 * @return array<string,mixed>
	 */
	public function explodedData( string $modelNumber, string $brandCode, string $viewId ): array {
		$empty = array(
			'state'      => 'empty',
			'assemblies' => array(),
			'rest_url'   => $this->restUrl(),
			'nonce'      => $this->restNonce(),
			'brand'      => $brandCode,
			'view_id'    => $viewId,
			'model'      => $modelNumber,
			'back_url'   => home_url( '/' ),
		);

		if ( '' === $brandCode || '' === $viewId || ! function_exists( 'encompass_assemblies' ) ) {
			return $empty;
		}

		try {
			$list = (array) encompass_assemblies( $brandCode, $viewId );
		} catch ( \Throwable $e ) {
			return array( 'state' => 'error' ) + $empty;
		}

		$rows = $this->assemblyRows( $list );

		if ( ! $rows ) {
			if ( defined( 'SUPPLIER_HUB_DEBUG_SEARCH' ) && SUPPLIER_HUB_DEBUG_SEARCH && function_exists( 'error_log' ) ) {
				$json = (string) wp_json_encode( $list );
				error_log( sprintf(
					'[shub-exploded] no assemblies brand=%s view=%s list_keys=%s list=%s',
					$brandCode,
					$viewId,
					implode( ',', array_keys( $list ) ),
					strlen( $json ) > 1500 ? substr( $json, 0, 1500 ) . '…' : $json
				) );
			}

			return $empty;
		}

		return array(
			'state'      => 'success',
			'assemblies' => $rows,
			'rest_url'   => $this->restUrl(),
			'nonce'      => $this->restNonce(),
			'brand'      => $brandCode,
			'view_id'    => $viewId,
			'model'      => $modelNumber,
			'back_url'   => home_url( '/' ),
		);
	}

	/**
	 * Normalise the listAssemblies `data` block into slider rows
	 * [ Id, ParentName, ImageUrl, Name ].
	 *
	 * Tolerant of the exact shape: rows may sit under `assemblies` (the documented
	 * shape), under a few aliases, as a flat list, or nested deeper; row keys are
	 * matched case-insensitively.
	 *
	 * @param array<mixed> $list
	 * @return array<int,array<string,string>>
	 */
	private function assemblyRows( array $list ): array {
		$assemblies = array();
		foreach ( array( 'assemblies', 'Assemblies', 'items', 'results' ) as $key ) {
			if ( ! empty( $list[ $key ] ) && is_array( $list[ $key ] ) ) {
				$assemblies = $list[ $key ];
				break;
			}
		}
		if ( ! $assemblies && $list && array_keys( $list ) === range( 0, count( $list ) - 1 ) ) {
			$assemblies = $list; // already a flat list of rows.
		}
		if ( ! $assemblies ) {
			$assemblies = $this->findAssemblyList( $list );
		}

		$pick = static function ( array $row, array $names ): string {
			$lower = array_change_key_case( $row, CASE_LOWER );
			foreach ( $names as $n ) {
				if ( isset( $lower[ $n ] ) && is_scalar( $lower[ $n ] ) && '' !== (string) $lower[ $n ] ) {
					return (string) $lower[ $n ];
				}
			}

			return '';
		};

		$rows = array();
		foreach ( $assemblies as $a ) {
			if ( ! is_array( $a ) ) {
				continue;
			}
			$id = $pick( $a, array( 'id', 'assemblyid', 'assembly_id' ) );
			if ( '' === $id ) {
				continue; // the slider needs an id to load the assembly.
			}
			$rows[] = array(
				'Id'         => $id,
				'ParentName' => $pick( $a, array( 'parentname', 'parent_name' ) ),
				'ImageUrl'   => $pick( $a, array( 'imageurl', 'image_url', 'image', 'thumbnailurl', 'smallimageurl' ) ),
				'Name'       => $pick( $a, array( 'name', 'assemblyname', 'title', 'description' ) ),
			);
		}

		return $rows;
	}

	/**
	 * Depth-first search for the first list of arrays whose rows carry an id.
	 *
	 * @param array<mixed> $node
	 * @return array<int,mixed>
	 */
	private function findAssemblyList( array $node, int $depth = 0 ): array {
		if ( $depth > 4 ) {
			return array();
		}
		$first = reset( $node );
		if ( is_array( $first ) && array_keys( $node ) === range( 0, count( $node ) - 1 ) ) {
			$keys = array_keys( array_change_key_case( $first, CASE_LOWER ) );
			if ( in_array( 'id', $keys, true ) || in_array( 'assemblyid', $keys, true ) ) {
				return $node;
			}
		}
		foreach ( $node as $child ) {
			if ( is_array( $child ) ) {
				$found = $this->findAssemblyList( $child, $depth + 1 );
				if ( $found ) {
					return $found;
				}
			}
		}

		return array();
	}

	/** REST base for the Encompass assembly-parts endpoint (hotspot clicks). */
	private function restUrl(): string {
		return function_exists( 'rest_url' ) ? rest_url( 'encompass/v1/' ) : '/wp-json/encompass/v1/';
	}

	private function restNonce(): string {
		return function_exists( 'wp_create_nonce' ) ? wp_create_nonce( 'wp_rest' ) : '';
	}

	/**
	 * @param array<string,mixed> $data
	 * @return array<string,mixed>
	 */
	private function modelHeader( array $data, object $model, string $modelId = '' ): array {
		// The model-info response doesn't always carry modelNumber/description at
		// the data root. Fall back to the model id minus its 3-char mfg prefix
		// (e.g. "SMGLS24C770TS" -> "LS24C770TS"), matching the original storefront,
		// so the header never renders blank.
		$modelNumber = (string) ( $data['modelNumber'] ?? '' );
		if ( '' === trim( $modelNumber ) && '' !== $modelId ) {
			$modelNumber = strlen( $modelId ) > 3 ? substr( $modelId, 3 ) : $modelId;
		}

		$description = (string) ( $data['description'] ?? $data['modelDescription'] ?? '' );

		// Manufacturer name: prefer explicit fields, else the mfg code (prefix).
		$manufacturer = (string) ( $data['mfgName'] ?? $data['manufacturer'] ?? '' );
		if ( '' === trim( $manufacturer ) && '' !== $modelId ) {
			$manufacturer = substr( $modelId, 0, 3 );
		}

		return array(
			'modelNumber'     => $modelNumber,
			'manufacturer'    => $manufacturer,
			'description'     => $description,
			'image'           => method_exists( $model, 'small_image_url' ) ? (string) $model->small_image_url() : (string) ( $data['smallImageURL'] ?? '' ),
			'brand_img'       => '',
			'variation_image' => method_exists( $model, 'variation_image' ) ? (string) $model->variation_image() : '',
		);
	}

	/**
	 * Log a model lookup failure (kept lightweight; no PII).
	 */
	private function logModelFailure( string $modelId, string $variation, string $err ): void {
		if ( function_exists( 'error_log' ) ) {
			error_log( sprintf( '[supplier-hub] model lookup failed: id=%s variation=%s err=%s', $modelId, $variation, $err ) );
		}
	}

	/**
	 * Map a UnifiedProduct search hit to the search view's part-row shape.
	 *
	 * @return array<string,mixed>
	 */
	private function partRow( UnifiedProduct $product ): array {
		$priceStr = $this->fastListPrice( $product );
		if ( null === $priceStr ) {
			$price    = $this->pricing->priceForProduct( $product );
			$priceStr = $price->ok ? number_format( $price->price, 2, '.', '' ) : '';
		}

		// Products are enriched with real availability by the adapters, so a
		// concrete quantity > 0 means in stock. (Null = unknown -> treat as
		// available so we never hide a purchasable item on a transient miss.)
		$avail   = $product->availability;
		$inStock = ( null === $avail ) ? true : ( $avail > 0 );

		// Show the real product image; fall back to the Encompass no-picture
		// image (not the theme's generic icon) when a row has none.
		$image = $product->imageUrl ?: 'https://encompass-11307.kxcdn.com/sharedImages/no_picture_t.jpg';

		// Description column: use the product name/title (e.g. "Handle Whi") as
		// the description when the short description is empty — mSupply products
		// carry the descriptive text in the name, not a separate description.
		$desc = (string) ( $product->description ?? '' );
		if ( '' === trim( $desc ) ) {
			$desc = (string) $product->name;
		}

		return array(
			'partNumber'           => $product->partNumber,
			'partImage'            => $image,
			'description'          => $desc,
			'brand'                => $product->brand ?? '',
			'product_url'          => $this->productUrl( $product ),
			'in_stock'             => $inStock,
			'availability'         => $avail,
			'price'                => $priceStr,
			'image'                => $image,
			'title'                => $product->name,
			'detailed_description' => $product->description ?? '',
			'cart_fields'          => $this->cartFields( $product, $priceStr ),
		);
	}

	/**
	 * Listing price WITHOUT a second supplier lookup (APK_PERF_FAST_LIST_PRICING,
	 * OFF by default). The adapters already put the raw base price on the
	 * UnifiedProduct while building the search row, and PricingEngine would re-derive
	 * the very same number through the adapter again (extra cache reads / product
	 * loads per row). It is used ONLY where the result is provably identical:
	 *   - mSupply-primary rows (price = the product's raw regular price either way);
	 *   - Encompass-primary, single-source rows that are in stock (the "final part"
	 *     is the part itself, so no out-of-stock sub-part substitution can apply).
	 * Everything else (out-of-stock Encompass rows, merged rows, no price) falls back
	 * to PricingEngine unchanged. Markup and the supplier_hub_price_base filter are
	 * applied exactly as PricingEngine does.
	 *
	 * @return string|null "12.34", or null to use the normal PricingEngine path.
	 */
	private function fastListPrice( UnifiedProduct $product ): ?string {
		if ( ! defined( 'APK_PERF_FAST_LIST_PRICING' ) || ! APK_PERF_FAST_LIST_PRICING ) {
			return null;
		}
		if ( null === $product->price || (float) $product->price <= 0 ) {
			return null;
		}
		if ( SupplierKey::MSUPPLY !== $product->supplier ) {
			if ( count( (array) $product->sources ) > 1 || null === $product->availability || (int) $product->availability <= 0 ) {
				return null;
			}
		}

		$raw  = (float) $product->price;
		$base = (float) apply_filters( 'supplier_hub_price_base', $raw, array( $product->supplier->value => $raw ) );

		return number_format( $this->markup->applyFloat( $base ), 2, '.', '' );
	}

	/**
	 * Model rows for the search view (Encompass supplies models; SOW Module 1).
	 *
	 * @return array<int, array<string,mixed>>
	 */
	private function modelRows( string $term ): array {
		$encompass = $this->registry->get( SupplierKey::ENCOMPASS );
		if ( ! $encompass instanceof EncompassAdapter || ! $encompass->isAvailable() ) {
			return array();
		}

		$rows = array();
		foreach ( $encompass->searchModels( $term ) as $m ) {
			$id = (string) ( $m['modelID'] ?? '' );
			if ( '' === $id ) {
				continue;
			}
			$rows[] = array(
				'model_url'   => home_url( '/model-detail/' . SlugCodec::encode( $id ) ),
				'modelNumber' => (string) ( $m['modelNumber'] ?? '' ),
				'modelImage'  => (string) ( $m['modelImage'] ?? '' ),
				'description' => (string) ( $m['description'] ?? '' ),
				'num_parts'   => (int) ( $m['numberOfParts'] ?? 0 ),
			);
		}

		return $rows;
	}

	/**
	 * Hidden cart fields for the add-to-cart form. Kept in the Encompass
	 * CartEndpoint's expected shape for runtime products.
	 *
	 * @return array<string,string>
	 */
	private function cartFields( UnifiedProduct $product, string $priceStr ): array {
		// Cart identity MUST follow the card's PRIMARY supplier, so add-to-cart
		// routes to the same supplier the customer saw and clicked. Only use the
		// Encompass ref (basePN/mfgCode) when Encompass is the primary; for an
		// mSupply-primary card use the mSupply ref, leaving basePN/mfgCode blank so
		// the cart treats it as an mSupply (native WC) line, not an Encompass one.
		$ref = ( SupplierKey::MSUPPLY !== $product->supplier )
			? ( $this->encompassRef( $product ) ?? $product->ref )
			: $product->ref;

		return array(
			'product_id'  => $product->partNumber,
			'title'       => $product->name,
			'price'       => $priceStr,
			'image'       => $product->imageUrl ?? '',
			'basePN'      => (string) ( $ref->basePN ?? '' ),
			'mfgCode'     => (string) ( $ref->mfgCode ?? $ref->brand ?? '' ),
			'description' => $product->description ?? '',
			'mfgname'     => $product->brand ?? '',
		);
	}

	/**
	 * Build a PDP URL for a product.
	 *
	 * The link MUST match the card's own (primary) supplier: a card that shows an
	 * mSupply product links to the mSupply WC page; a card that shows an Encompass
	 * product links to the Encompass route. We therefore key the URL off the
	 * product's PRIMARY supplier ($product->supplier), NOT merely "does it have an
	 * mSupply source anywhere" — otherwise an Encompass-primary card could wrongly
	 * open an mSupply PDP for the same part number.
	 */
	private function productUrl( UnifiedProduct $product ): string {
		$primary = $product->supplier;

		// mSupply-primary card -> mSupply native WC permalink.
		if ( SupplierKey::MSUPPLY === $primary ) {
			$msUrl = $this->msupplyUrl( $product );
			if ( '' !== $msUrl ) {
				return $msUrl;
			}
		}

		// Encompass-primary card (or any non-mSupply primary that carries an
		// Encompass source) -> Encompass runtime route.
		if ( SupplierKey::MSUPPLY !== $primary ) {
			$enc = $this->encompassRef( $product );
			if ( null !== $enc ) {
				// Encode each segment (part numbers can contain slashes, e.g.
				// "HAF-QIN/EXP") so the 4-segment route stays intact.
				return home_url(
					'/product/' . SlugCodec::encode( (string) ( $product->brand ?? '' ) )
					. '/' . SlugCodec::encode( (string) $enc->partNumber )
					. '/' . SlugCodec::encode( (string) $enc->basePN )
					. '/' . SlugCodec::encode( (string) $enc->mfgCode )
				);
			}
		}

		// Fallbacks: whichever concrete page the product can resolve to, so the
		// link is never dead even if the primary's own route is unavailable.
		$msUrl = $this->msupplyUrl( $product );
		if ( '' !== $msUrl ) {
			return $msUrl;
		}
		$enc = $this->encompassRef( $product );
		if ( null !== $enc ) {
			return home_url(
				'/product/' . SlugCodec::encode( (string) ( $product->brand ?? '' ) )
				. '/' . SlugCodec::encode( (string) $enc->partNumber )
				. '/' . SlugCodec::encode( (string) $enc->basePN )
				. '/' . SlugCodec::encode( (string) $enc->mfgCode )
			);
		}

		return home_url( '/' );
	}

	/**
	 * Native WooCommerce permalink for a product's mSupply source, or '' if it
	 * has none / cannot be resolved.
	 *
	 * Resolution order: the WC product id captured in raw (authoritative) →
	 * the mSupply source ref's SKU → the product's partNumber.
	 */
	private function msupplyUrl( UnifiedProduct $product ): string {
		if ( ! function_exists( 'get_permalink' ) ) {
			return '';
		}

		$raw = is_array( $product->raw ) ? $product->raw : array();

		// Catalogue storefront (no WooCommerce product): the page is /product/<slug>/.
		if ( class_exists( '\MSCE\Storefront\StorefrontModule' ) && \MSCE\Storefront\StorefrontModule::enabled() ) {
			if ( ! empty( $raw['slug'] ) ) {
				return \MSCE\Storefront\Urls::product( (string) $raw['slug'] );
			}
			$sku = '';
			foreach ( ( $product->sources ?: array( $product->ref ) ) as $ref ) {
				if ( $ref instanceof ProductRef && SupplierKey::MSUPPLY === $ref->supplier && $ref->sku ) {
					$sku = (string) $ref->sku;
					break;
				}
			}
			if ( '' === $sku && SupplierKey::MSUPPLY === $product->supplier ) {
				$sku = (string) $product->partNumber;
			}
			if ( '' !== $sku ) {
				$row = \MSCE\Storefront\ProductData::by_sku( $sku );
				if ( $row ) {
					return \MSCE\Storefront\Urls::product( (string) $row['slug'] );
				}
			}

			return '';
		}

		// 1. Authoritative WC product id from the adapter's raw payload.
		$pid = 0;
		if ( ! empty( $raw['product_id'] ) ) {
			$pid = (int) $raw['product_id'];
		}

		// 2. mSupply source ref's SKU (for merged products where mSupply isn't
		//    the primary), then the product's own part number.
		if ( 0 === $pid && function_exists( 'wc_get_product_id_by_sku' ) ) {
			$sku = '';
			foreach ( ( $product->sources ?: array( $product->ref ) ) as $ref ) {
				if ( $ref instanceof ProductRef && SupplierKey::MSUPPLY === $ref->supplier && $ref->sku ) {
					$sku = (string) $ref->sku;
					break;
				}
			}
			if ( '' === $sku && SupplierKey::MSUPPLY === $product->supplier ) {
				$sku = (string) $product->partNumber;
			}
			if ( '' !== $sku ) {
				$pid = (int) wc_get_product_id_by_sku( $sku );
			}
		}

		if ( $pid > 0 ) {
			$link = get_permalink( $pid );
			if ( $link ) {
				return (string) $link;
			}
		}

		return '';
	}

	/**
	 * Find the Encompass source ref on a (possibly merged) product, if any.
	 */
	private function encompassRef( UnifiedProduct $product ): ?ProductRef {
		foreach ( ( $product->sources ?: array( $product->ref ) ) as $ref ) {
			if ( $ref instanceof ProductRef && SupplierKey::ENCOMPASS === $ref->supplier ) {
				return $ref;
			}
		}

		return null;
	}

	private function cartNonceField(): string {
		if ( function_exists( 'wp_nonce_field' ) ) {
			return wp_nonce_field( self::CART_ACTION, '_wpnonce', true, false );
		}

		return '';
	}

	private function cartNonce(): string {
		return function_exists( 'wp_create_nonce' ) ? wp_create_nonce( self::CART_ACTION ) : '';
	}
}
