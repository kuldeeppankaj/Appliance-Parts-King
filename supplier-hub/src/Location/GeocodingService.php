<?php

declare( strict_types=1 );

namespace SupplierHub\Location;

use SupplierHub\Support\Logger;
use SupplierHub\Support\Settings;

/**
 * Turns a human location string (a warehouse city/state, or a customer ZIP)
 * into Coordinates via the Google Geocoding API, with a persistent cache.
 *
 * Design notes:
 *  - Results are cached in a single non-autoloaded option keyed by a normalized
 *    location string, so a warehouse/ZIP is geocoded at most once (the set is
 *    small — dozens of cities + repeat customer ZIPs). No per-request API cost.
 *  - Never throws. On any failure (no key, transport error, ZERO_RESULTS) it
 *    returns null and logs; callers degrade to the combined-total inventory.
 *  - Region-biased to the US (components=country:US) since the storefront is US.
 */
final class GeocodingService implements GeocoderInterface {

	private const ENDPOINT = 'https://maps.googleapis.com/maps/api/geocode/json';

	/** @var array<string, array{lat:float,lng:float}>|null */
	private ?array $cache = null;

	public function __construct(
		private readonly Settings $settings,
		private readonly Logger $logger,
	) {}

	/**
	 * Geocode a location string to Coordinates, using the cache first.
	 *
	 * @param string $location e.g. "Reno, NV" or "33435".
	 */
	public function geocode( string $location ): ?Coordinates {
		$result = $this->geocodeDetailed( $location );

		return $result?->coordinates;
	}

	/**
	 * Geocode a location string to a full result (coordinates + place label),
	 * using the cache first. Used when the caller needs the readable place name
	 * (e.g. show "Boynton Beach, Florida" for ZIP 33435).
	 */
	public function geocodeDetailed( string $location ): ?GeocodeResult {
		$key = self::normalize( $location );
		if ( '' === $key ) {
			return null;
		}

		// 1. Cache hit (may include label/city/state from a prior detailed fetch).
		$cache = $this->loadCache();
		if ( isset( $cache[ $key ] ) ) {
			$coords = Coordinates::fromPair( $cache[ $key ]['lat'] ?? null, $cache[ $key ]['lng'] ?? null );
			if ( null !== $coords ) {
				return new GeocodeResult(
					coordinates: $coords,
					label: (string) ( $cache[ $key ]['label'] ?? '' ),
					city: (string) ( $cache[ $key ]['city'] ?? '' ),
					state: (string) ( $cache[ $key ]['state'] ?? '' ),
				);
			}
		}

		// 2. Live lookup (requires a configured key).
		$apiKey = $this->settings->google_geocoding_api_key();
		if ( '' === $apiKey ) {
			return null;
		}

		$result = $this->fetch( $location, $apiKey );
		if ( null === $result ) {
			return null;
		}

		// 3. Persist (coords + label) for next time.
		$this->store( $key, $result );

		return $result;
	}

	/**
	 * Reverse-geocode coordinates to a place label ("Boynton Beach, Florida").
	 * Best-effort: returns '' when no key or the lookup fails. Cached by a
	 * rounded lat/lng key so repeat lookups near the same point are free.
	 */
	public function reverseLabel( Coordinates $coords ): string {
		$apiKey = $this->settings->google_geocoding_api_key();
		if ( '' === $apiKey ) {
			return '';
		}

		// Cache key: round to ~1km so nearby points share a cache entry.
		$key   = 'rev:' . round( $coords->lat, 2 ) . ',' . round( $coords->lng, 2 );
		$cache = $this->loadCache();
		if ( isset( $cache[ $key ]['label'] ) ) {
			return (string) $cache[ $key ]['label'];
		}

		$url = add_query_arg(
			array(
				'latlng' => $coords->lat . ',' . $coords->lng,
				'result_type' => 'locality|postal_code|administrative_area_level_1',
				'key'    => $apiKey,
			),
			self::ENDPOINT
		);

		$response = wp_remote_get( $url, array( 'timeout' => 15 ) );
		if ( is_wp_error( $response ) ) {
			return '';
		}
		$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $body ) || 'OK' !== (string) ( $body['status'] ?? '' ) ) {
			return '';
		}

		$city  = '';
		$state = '';
		foreach ( (array) ( $body['results'][0]['address_components'] ?? array() ) as $comp ) {
			$types = (array) ( $comp['types'] ?? array() );
			if ( in_array( 'locality', $types, true ) && '' === $city ) {
				$city = (string) ( $comp['long_name'] ?? '' );
			}
			if ( in_array( 'administrative_area_level_1', $types, true ) ) {
				$state = (string) ( $comp['long_name'] ?? '' );
			}
		}
		$label = trim( $city . ( ( '' !== $city && '' !== $state ) ? ', ' : '' ) . $state );

		if ( '' !== $label ) {
			$cache[ $key ] = array( 'label' => $label );
			$this->cache   = $cache;
			update_option( Settings::GEOCODE_CACHE_KEY, $cache, false );
		}

		return $label;
	}

	/**
	 * Look up a location in the cache only (no API call). Handy for callers that
	 * must stay synchronous/cheap (e.g. per-request PDP rendering).
	 */
	public function cachedCoordinates( string $location ): ?Coordinates {
		$key = self::normalize( $location );
		if ( '' === $key ) {
			return null;
		}

		$cache = $this->loadCache();
		if ( ! isset( $cache[ $key ] ) ) {
			return null;
		}

		return Coordinates::fromPair( $cache[ $key ]['lat'] ?? null, $cache[ $key ]['lng'] ?? null );
	}

	/**
	 * Perform the HTTP geocode. Returns null on any failure.
	 */
	private function fetch( string $location, string $apiKey ): ?GeocodeResult {
		// NOTE: add_query_arg() already URL-encodes values, so pass $location raw
		// (double-encoding here breaks multi-word "City, State" lookups).
		$url = add_query_arg(
			array(
				'address'    => $location,
				'components'  => 'country:US',
				'key'        => $apiKey,
			),
			self::ENDPOINT
		);

		$response = wp_remote_get( $url, array( 'timeout' => 15 ) );
		if ( is_wp_error( $response ) ) {
			$this->logger->warning( 'Geocode transport error', array( 'location' => $location, 'err' => $response->get_error_message() ) );
			return null;
		}

		$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $body ) ) {
			$this->logger->warning( 'Geocode: unparseable body', array( 'location' => $location ) );
			return null;
		}

		$status = (string) ( $body['status'] ?? '' );
		if ( 'OK' !== $status ) {
			// ZERO_RESULTS / OVER_QUERY_LIMIT / REQUEST_DENIED / INVALID_REQUEST.
			// Log Google's error_message verbatim — it names the exact problem
			// (e.g. "This API project is not authorized to use this API",
			// "You must enable Billing", "API key not valid").
			$this->logger->warning(
				'Geocode non-OK status: ' . $status . ' — ' . (string) ( $body['error_message'] ?? '' ),
				array( 'location' => $location, 'status' => $status )
			);
			return null;
		}

		$result = $body['results'][0] ?? null;
		if ( ! is_array( $result ) ) {
			return null;
		}

		$loc = $result['geometry']['location'] ?? null;
		if ( ! is_array( $loc ) ) {
			return null;
		}
		$coords = Coordinates::fromPair( $loc['lat'] ?? null, $loc['lng'] ?? null );
		if ( null === $coords ) {
			return null;
		}

		// Extract city + full state name from address_components for a friendly
		// label like "Boynton Beach, Florida".
		$city  = '';
		$state = '';
		foreach ( (array) ( $result['address_components'] ?? array() ) as $comp ) {
			$types = (array) ( $comp['types'] ?? array() );
			if ( in_array( 'locality', $types, true ) && '' === $city ) {
				$city = (string) ( $comp['long_name'] ?? '' );
			}
			// Fall back to a smaller subdivision when there's no locality (rural ZIPs).
			if ( '' === $city && in_array( 'sublocality', $types, true ) ) {
				$city = (string) ( $comp['long_name'] ?? '' );
			}
			if ( in_array( 'administrative_area_level_1', $types, true ) ) {
				$state = (string) ( $comp['long_name'] ?? '' ); // full state name.
			}
		}

		$label = trim( $city . ( ( '' !== $city && '' !== $state ) ? ', ' : '' ) . $state );
		if ( '' === $label ) {
			$label = (string) ( $result['formatted_address'] ?? '' );
		}

		return new GeocodeResult( coordinates: $coords, label: $label, city: $city, state: $state );
	}

	/**
	 * Normalize a location string into a stable cache key.
	 * Lowercased, collapsed whitespace, trimmed punctuation noise.
	 */
	public static function normalize( string $location ): string {
		$location = strtolower( trim( $location ) );
		$location = (string) preg_replace( '/\s+/', ' ', $location );
		$location = (string) preg_replace( '/\s*,\s*/', ', ', $location );

		return $location;
	}

	/**
	 * @return array<string, array{lat:float,lng:float}>
	 */
	private function loadCache(): array {
		if ( null === $this->cache ) {
			$stored      = get_option( Settings::GEOCODE_CACHE_KEY, array() );
			$this->cache = is_array( $stored ) ? $stored : array();
		}

		return $this->cache;
	}

	private function store( string $key, GeocodeResult $result ): void {
		$cache         = $this->loadCache();
		$cache[ $key ] = $result->toArray();
		$this->cache   = $cache;
		update_option( Settings::GEOCODE_CACHE_KEY, $cache, false );
	}
}
