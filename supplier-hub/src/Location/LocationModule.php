<?php

declare( strict_types=1 );

namespace SupplierHub\Location;

use SupplierHub\Contracts\Dto\ProductRef;
use SupplierHub\Contracts\SupplierKey;
use SupplierHub\Presentation\DataProvider;
use SupplierHub\Support\Logger;
use SupplierHub\Support\Settings;

/**
 * Module 5B — customer location capture.
 *
 * Registers the AJAX endpoints that the storefront calls to set/read the
 * customer's location, and enqueues the small front-end script that drives the
 * landing geolocation prompt and the PDP ZIP input.
 *
 * Endpoints (admin-ajax):
 *   shub_set_location_coords  { lat, lng }      -> store browser-GPS location
 *   shub_set_location_zip     { zip }           -> geocode ZIP, store location
 *   shub_get_location         {}                -> current stored location
 *
 * All are gated by a nonce and never expose the Google key to the client.
 */
final class LocationModule {

	public const NONCE         = 'shub_location';
	public const SET_COORDS    = 'shub_set_location_coords';
	public const SET_ZIP       = 'shub_set_location_zip';
	public const GET_LOCATION  = 'shub_get_location';
	public const PDP_NEAREST   = 'shub_pdp_nearest';
	public const AUTOCOMPLETE  = 'shub_place_autocomplete';
	public const SET_PLACE     = 'shub_set_location_place';
	public const ADDRESS       = 'shub_place_address';

	public function __construct(
		private readonly LocationStore $store,
		private readonly GeocodingService $geocoder,
		private readonly Settings $settings,
		private readonly Logger $logger,
		private readonly DataProvider $data,
		private readonly PlacesService $places,
	) {}

	public function register(): void {
		// Only wire up the feature when it's enabled + configured. Otherwise the
		// storefront behaves exactly as before (combined total).
		if ( ! $this->settings->location_inventory_enabled() ) {
			return;
		}

		// Some hosts / security plugins send a restrictive Permissions-Policy that
		// disables the Geolocation API entirely (the browser then won't even
		// prompt). Emit a permissive policy for our own origin so the feature can
		// run. Sent late so it overrides earlier headers.
		add_action( 'send_headers', array( $this, 'sendPermissionsPolicy' ), 99 );

		foreach ( array( self::SET_COORDS, self::SET_ZIP, self::GET_LOCATION, self::PDP_NEAREST, self::AUTOCOMPLETE, self::SET_PLACE, self::ADDRESS ) as $action ) {
			add_action( 'wp_ajax_' . $action, array( $this, 'route' ) );
			add_action( 'wp_ajax_nopriv_' . $action, array( $this, 'route' ) );
		}

		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue' ) );

		// Inject the delivery-location box + nearest-warehouse panel into the
		// NATIVE WooCommerce single-product page, so mSupply (DB) products get the
		// same location UX as Encompass products (which use the Hub's own PDP
		// template). Priority 25: after price (10) / short description (20).
		add_action( 'woocommerce_single_product_summary', array( $this, 'renderWooPdpLocation' ), 25 );

		// Same box on the catalogue product page (mSupply parts served from the catalogue
		// tables, no WooCommerce product). Fired by the MSCE product template.
		add_action( 'msce_catalog_pdp_location', array( $this, 'renderCatalogPdpLocation' ), 10, 3 );
	}

	/**
	 * Delivery-location box on the catalogue product page. Same output as the WooCommerce
	 * PDP box, built from the part identifiers instead of a WC product.
	 */
	public function renderCatalogPdpLocation( $sku = '', $make = '', $basePN = '' ): void {
		$sku  = (string) $sku;
		$make = (string) $make;
		if ( '' === $sku ) {
			return;
		}
		$this->renderPartLocation( $sku, $make, (string) $basePN );
	}

	private function renderPartLocation( string $sku, string $make, string $basePN ): void {
		$ref     = ProductRef::forMSupply( $sku, $make );
		$nearest = $this->data->nearestForRef( $ref );

		// The shared partial reads $shub_pdp for its part identifiers + nearest.
		$shub_pdp = array(
			'basePN'     => $basePN,
			'mfgCode'    => $make,
			'partNumber' => $sku,
			'nearest'    => $nearest,
			'supplier'   => 'msupply',
		);

		$partial = get_stylesheet_directory() . '/templates/supplier-hub/delivery-location.php';
		if ( is_readable( $partial ) ) {
			include $partial;
		}
	}

	/**
	 * Send a Permissions-Policy header that allows Geolocation for our origin.
	 *
	 * Only touches the front end and only adds `geolocation=(self)` if it isn't
	 * already permitted; other directives from an existing policy are preserved
	 * where practical. This unblocks the browser geolocation prompt when a host
	 * or security plugin has otherwise disabled it.
	 */
	public function sendPermissionsPolicy(): void {
		if ( is_admin() || headers_sent() ) {
			return;
		}

		$existing = '';
		foreach ( headers_list() as $h ) {
			if ( stripos( $h, 'Permissions-Policy:' ) === 0 ) {
				$existing = trim( substr( $h, strlen( 'Permissions-Policy:' ) ) );
				break;
			}
		}

		// If a policy already grants geolocation broadly, leave it alone.
		if ( '' !== $existing && preg_match( '/geolocation=\(\s*(self|\*)/i', $existing ) ) {
			return;
		}

		if ( '' === $existing ) {
			$policy = 'geolocation=(self)';
		} else {
			// Drop any existing (restrictive) geolocation directive, then append ours.
			$cleaned = preg_replace( '/,?\s*geolocation=\([^)]*\)/i', '', $existing );
			$cleaned = trim( (string) $cleaned, ", \t" );
			$policy  = '' !== $cleaned ? $cleaned . ', geolocation=(self)' : 'geolocation=(self)';
		}

		header( 'Permissions-Policy: ' . $policy, true );
	}

	/**
	 * Dispatch the current AJAX action to its handler.
	 */
	public function route(): void {
		$action = isset( $_REQUEST['action'] ) ? sanitize_key( (string) $_REQUEST['action'] ) : '';

		if ( ! check_ajax_referer( self::NONCE, 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => 'Invalid request.' ), 403 );
		}

		switch ( $action ) {
			case self::SET_COORDS:
				$this->handleSetCoords();
				break;
			case self::SET_ZIP:
				$this->handleSetZip();
				break;
			case self::PDP_NEAREST:
				$this->handlePdpNearest();
				break;
			case self::AUTOCOMPLETE:
				$this->handleAutocomplete();
				break;
			case self::SET_PLACE:
				$this->handleSetPlace();
				break;
			case self::ADDRESS:
				$this->handlePlaceAddress();
				break;
			case self::GET_LOCATION:
			default:
				$this->respondCurrent();
				break;
		}
	}

	/**
	 * Return address predictions for the typed query (Places Autocomplete proxy).
	 */
	private function handleAutocomplete(): void {
		$input   = isset( $_POST['input'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['input'] ) ) : '';
		$session = isset( $_POST['session'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['session'] ) ) : '';

		wp_send_json_success( array( 'predictions' => $this->places->autocomplete( $input, $session ) ) );
	}

	/**
	 * Resolve a chosen place_id to a location, store it, and (if PDP context is
	 * present) return the fresh nearest-warehouse block in the same response.
	 */
	private function handleSetPlace(): void {
		if ( '' === $this->settings->google_geocoding_api_key() ) {
			wp_send_json_error( array( 'message' => 'Address lookup is not configured.', 'reason' => 'no_key' ), 422 );
		}

		$placeId = isset( $_POST['place_id'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['place_id'] ) ) : '';
		$session = isset( $_POST['session'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['session'] ) ) : '';
		if ( '' === $placeId ) {
			wp_send_json_error( array( 'message' => 'No place selected.', 'reason' => 'bad_place' ), 400 );
		}

		$geo = $this->places->details( $placeId, $session );
		if ( null === $geo ) {
			wp_send_json_error( array( 'message' => 'Could not resolve that address.', 'reason' => 'details_failed' ), 422 );
		}

		$this->store->set(
			new CustomerLocation(
				coordinates: $geo->coordinates,
				source: CustomerLocation::SOURCE_ZIP,
				zip: '',
				label: '' !== $geo->label ? $geo->label : 'your location',
			)
		);

		$this->respondCurrent();
	}

	/**
	 * Resolve a chosen place_id to full address components for autofilling the
	 * checkout billing fields (address_1, city, state code, postcode, country).
	 */
	private function handlePlaceAddress(): void {
		$placeId = isset( $_POST['place_id'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['place_id'] ) ) : '';
		$session = isset( $_POST['session'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['session'] ) ) : '';
		if ( '' === $placeId ) {
			wp_send_json_error( array( 'message' => 'No place selected.' ), 400 );
		}

		$addr = $this->places->detailsAddress( $placeId, $session );
		if ( null === $addr ) {
			wp_send_json_error( array( 'message' => 'Could not resolve that address.' ), 422 );
		}

		wp_send_json_success( array( 'address' => $addr ) );
	}

	/**
	 * Return the nearest-warehouse block for a product, for the CURRENT stored
	 * location. Drives the PDP live refresh after the customer changes location.
	 */
	private function handlePdpNearest(): void {
		$basePN     = isset( $_POST['basePN'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['basePN'] ) ) : '';
		$mfgCode    = isset( $_POST['mfgCode'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['mfgCode'] ) ) : '';
		$partNumber = isset( $_POST['partNumber'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['partNumber'] ) ) : '';

		if ( '' === $partNumber || '' === $mfgCode ) {
			wp_send_json_error( array( 'message' => 'Missing part identifiers.' ), 400 );
		}

		$ref     = ProductRef::forEncompass( $basePN, $mfgCode, $partNumber );
		$nearest = $this->data->nearestForRef( $ref );

		wp_send_json_success( array( 'nearest' => $nearest ) );
	}

	/**
	 * Store a browser-geolocation position. We keep the coordinates as-is (no
	 * Google call needed) and best-effort reverse-geocode a label later; for now
	 * the label stays empty until a ZIP is entered.
	 */
	private function handleSetCoords(): void {
		$lat = isset( $_POST['lat'] ) ? (float) $_POST['lat'] : null;
		$lng = isset( $_POST['lng'] ) ? (float) $_POST['lng'] : null;

		$coords = Coordinates::fromPair( $lat, $lng );
		if ( null === $coords ) {
			wp_send_json_error( array( 'message' => 'Invalid coordinates.' ), 400 );
		}

		// Best-effort reverse geocode for a friendly label (needs the Google key;
		// empty when unavailable — the panel then says "in your area").
		$label = $this->geocoder->reverseLabel( $coords );

		$this->store->set(
			new CustomerLocation(
				coordinates: $coords,
				source: CustomerLocation::SOURCE_GEOLOCATION,
				label: $label,
			)
		);

		$this->respondCurrent();
	}

	/**
	 * Geocode a typed ZIP and store the resulting location.
	 */
	private function handleSetZip(): void {
		$zip = isset( $_POST['zip'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['zip'] ) ) : '';
		$zip = trim( $zip );

		// ZIP -> coordinates needs the Google key. Be explicit about WHICH is
		// missing so it's diagnosable from the front end.
		if ( ! $this->settings->location_inventory_enabled() ) {
			wp_send_json_error( array( 'message' => 'Location feature is disabled.', 'reason' => 'feature_off' ), 422 );
		}
		if ( '' === $this->settings->google_geocoding_api_key() ) {
			wp_send_json_error( array( 'message' => 'ZIP lookup is not configured (missing Google Geocoding API key).', 'reason' => 'no_key' ), 422 );
		}

		// US ZIP: 5 digits (accept ZIP+4, use the 5-digit prefix).
		if ( ! preg_match( '/^\d{5}(-\d{4})?$/', $zip ) ) {
			wp_send_json_error( array( 'message' => 'Please enter a valid 5-digit ZIP code.', 'reason' => 'bad_zip' ), 400 );
		}
		$zip5 = substr( $zip, 0, 5 );

		$geo = $this->geocoder->geocodeDetailed( $zip5 );
		if ( null === $geo ) {
			wp_send_json_error(
				array(
					'message' => 'We could not locate that ZIP code. Check the Google Geocoding API key + billing in Google Cloud.',
					'reason'  => 'geocode_failed',
				),
				422
			);
		}

		// Friendly place label from the geocode (e.g. "Boynton Beach, Florida");
		// fall back to the ZIP if the response had no city/state.
		$label = '' !== $geo->label ? $geo->label : $zip5;

		$this->store->set(
			new CustomerLocation(
				coordinates: $geo->coordinates,
				source: CustomerLocation::SOURCE_ZIP,
				zip: $zip5,
				label: $label,
			)
		);

		$this->respondCurrent();
	}

	/**
	 * Send the current stored location back to the client.
	 *
	 * If the request carries PDP part identifiers (basePN/mfgCode/partNumber),
	 * the freshly-resolved nearest-warehouse block is included in the SAME
	 * response — so the PDP updates in one round-trip with no separate (and
	 * potentially stale) shub_pdp_nearest call.
	 */
	private function respondCurrent(): void {
		$loc = $this->store->get();

		$payload = array(
			'hasLocation' => $loc->hasCoordinates(),
			'zip'         => $loc->zip,
			'label'       => $loc->label,
			'source'      => $loc->source,
		);

		$partNumber = isset( $_POST['partNumber'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['partNumber'] ) ) : '';
		$supplier   = isset( $_POST['supplier'] ) ? sanitize_key( (string) $_POST['supplier'] ) : '';
		if ( '' !== $partNumber ) {
			$ref = $this->buildRef( $partNumber, $supplier );

			// Always include a nearest block (may be a customer-label-only
			// fallback) so the PDP panel re-renders to the CURRENT location
			// instead of keeping a stale value.
			$nearest = null !== $ref ? $this->data->nearestForRef( $ref ) : array();
			if ( empty( $nearest ) ) {
				$nearest = array(
					'customer_label' => '' !== $loc->label ? $loc->label : $loc->zip,
					'in_stock'       => true,
					'available'      => null,
					'delivery'       => '',
				);
			}
			$payload['nearest'] = $nearest;
		}

		wp_send_json_success( $payload );
	}

	/**
	 * Build a supplier-appropriate ProductRef from the PDP POST fields.
	 */
	private function buildRef( string $partNumber, string $supplier ): ?ProductRef {
		$basePN  = isset( $_POST['basePN'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['basePN'] ) ) : '';
		$mfgCode = isset( $_POST['mfgCode'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['mfgCode'] ) ) : '';

		if ( 'msupply' === $supplier ) {
			// mSupply is keyed by SKU (partNumber) + make (mfgCode).
			return ProductRef::forMSupply( $partNumber, $mfgCode );
		}

		// Encompass needs the mfg code to resolve.
		if ( '' === $mfgCode ) {
			return null;
		}
		return ProductRef::forEncompass( $basePN, $mfgCode, $partNumber );
	}

	/**
	 * Enqueue the location-capture script and hand it the ajax url + nonce +
	 * current state. No secrets are exposed.
	 */
	public function enqueue(): void {
		$handle = 'supplier-hub-location';
		wp_register_script(
			$handle,
			SUPPLIER_HUB_URL . 'assets/js/location.js',
			array(),
			SUPPLIER_HUB_VERSION,
			true
		);

		$loc = $this->store->get();
		wp_localize_script(
			$handle,
			'ShubLocation',
			array(
				'ajaxUrl'     => admin_url( 'admin-ajax.php' ),
				'nonce'       => wp_create_nonce( self::NONCE ),
				'actions'     => array(
					'setCoords'    => self::SET_COORDS,
					'setZip'       => self::SET_ZIP,
					'get'          => self::GET_LOCATION,
					'pdpNearest'   => self::PDP_NEAREST,
					'autocomplete' => self::AUTOCOMPLETE,
					'setPlace'     => self::SET_PLACE,
					'address'      => self::ADDRESS,
				),
				'hasLocation' => $loc->hasCoordinates(),
				'label'       => $loc->label,
				'zip'         => $loc->zip,
				// Whether to auto-prompt for geolocation on first visit.
				'promptOnLoad' => ! $loc->hasCoordinates(),
				// ZIP entry only works when a Google key is configured; the modal
				// hides the ZIP box otherwise.
				'zipEnabled'  => $this->settings->geocoding_available(),
			)
		);

		wp_enqueue_script( $handle );
	}

	/**
	 * Render the delivery-location box on the native WooCommerce PDP (mSupply
	 * products). Builds the mSupply ref from the current WC product, resolves the
	 * nearest-warehouse block for the stored location, and includes the shared
	 * theme partial. No-ops for non-product pages or unresolvable products.
	 */
	public function renderWooPdpLocation(): void {
		if ( ! function_exists( 'is_product' ) || ! is_product() ) {
			return;
		}
		global $product;
		if ( ! $product || ! is_a( $product, 'WC_Product' ) ) {
			return;
		}

		$sku = (string) $product->get_sku();
		if ( '' === $sku ) {
			return;
		}

		$make = (string) get_post_meta( $product->get_id(), '_msce_make', true );

		$this->renderPartLocation( $sku, $make, (string) get_post_meta( $product->get_id(), '_msce_base_pn', true ) );
	}
}
