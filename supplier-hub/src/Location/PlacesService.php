<?php

declare( strict_types=1 );

namespace SupplierHub\Location;

use SupplierHub\Support\Logger;
use SupplierHub\Support\Settings;

/**
 * Server-side proxy for Google Places Autocomplete + Place Details.
 *
 * The storefront's address-search box (type "33435" -> list of matching places)
 * calls our AJAX, which calls Google here. Doing it server-side keeps the API
 * key secret (never shipped to the browser) and lets us reuse the same key that
 * powers geocoding.
 *
 * Requires the "Places API" enabled on the Google key (in addition to
 * Geocoding). Never throws; returns empty results on any failure.
 */
final class PlacesService {

	private const AUTOCOMPLETE = 'https://maps.googleapis.com/maps/api/place/autocomplete/json';
	private const DETAILS      = 'https://maps.googleapis.com/maps/api/place/details/json';

	public function __construct(
		private readonly Settings $settings,
		private readonly Logger $logger,
	) {}

	/**
	 * Address predictions for a typed query (US, address+region biased).
	 *
	 * @param string $input   The text the customer typed.
	 * @param string $session A session token to group keystrokes for billing.
	 * @return array<int, array{place_id:string, description:string, main:string, secondary:string}>
	 */
	public function autocomplete( string $input, string $session = '' ): array {
		$input = trim( $input );
		$apiKey = $this->settings->google_geocoding_api_key();
		if ( '' === $input || '' === $apiKey ) {
			return array();
		}

		$args = array(
			'input'      => $input,
			'components'  => 'country:us',
			// "geocode" matches full geographic results — street ADDRESSES, cities,
			// ZIP codes, and regions — while still excluding businesses/people
			// (which "establishment" would include). This lets a customer search a
			// specific street address ("2103 Bayshore Blvd, Tampa, FL 33606") OR a
			// city/ZIP.
			'types'      => 'geocode',
			'key'        => $apiKey,
		);
		if ( '' !== $session ) {
			$args['sessiontoken'] = $session;
		}

		$body = $this->call( self::AUTOCOMPLETE, $args );
		if ( null === $body ) {
			return array();
		}

		$status = (string) ( $body['status'] ?? '' );
		if ( 'OK' !== $status && 'ZERO_RESULTS' !== $status ) {
			$this->logger->warning(
				'Places autocomplete non-OK: ' . $status . ' — ' . (string) ( $body['error_message'] ?? '' ),
				array( 'input' => $input )
			);
			return array();
		}

		$out = array();
		foreach ( (array) ( $body['predictions'] ?? array() ) as $p ) {
			if ( ! is_array( $p ) ) {
				continue;
			}
			$out[] = array(
				'place_id'    => (string) ( $p['place_id'] ?? '' ),
				'description' => (string) ( $p['description'] ?? '' ),
				'main'        => (string) ( $p['structured_formatting']['main_text'] ?? '' ),
				'secondary'   => (string) ( $p['structured_formatting']['secondary_text'] ?? '' ),
			);
		}

		return $out;
	}

	/**
	 * Resolve a chosen place_id to coordinates + a friendly label.
	 *
	 * @param string $placeId Google place_id from a prediction.
	 * @param string $session The same session token used for autocomplete.
	 */
	public function details( string $placeId, string $session = '' ): ?GeocodeResult {
		$placeId = trim( $placeId );
		$apiKey  = $this->settings->google_geocoding_api_key();
		if ( '' === $placeId || '' === $apiKey ) {
			return null;
		}

		$args = array(
			'place_id' => $placeId,
			'fields'   => 'geometry,address_component,formatted_address',
			'key'      => $apiKey,
		);
		if ( '' !== $session ) {
			$args['sessiontoken'] = $session;
		}

		$body = $this->call( self::DETAILS, $args );
		if ( null === $body || 'OK' !== (string) ( $body['status'] ?? '' ) ) {
			$this->logger->warning(
				'Places details non-OK: ' . ( is_array( $body ) ? (string) ( $body['status'] ?? '' ) : 'no body' ),
				array( 'place_id' => $placeId )
			);
			return null;
		}

		$result = $body['result'] ?? null;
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

		$city  = '';
		$state = '';
		foreach ( (array) ( $result['address_components'] ?? array() ) as $comp ) {
			$types = (array) ( $comp['types'] ?? array() );
			if ( in_array( 'locality', $types, true ) && '' === $city ) {
				$city = (string) ( $comp['long_name'] ?? '' );
			}
			if ( '' === $city && in_array( 'postal_town', $types, true ) ) {
				$city = (string) ( $comp['long_name'] ?? '' );
			}
			if ( in_array( 'administrative_area_level_1', $types, true ) ) {
				$state = (string) ( $comp['long_name'] ?? '' );
			}
		}
		$label = trim( $city . ( ( '' !== $city && '' !== $state ) ? ', ' : '' ) . $state );
		if ( '' === $label ) {
			$label = (string) ( $result['formatted_address'] ?? '' );
		}

		return new GeocodeResult( coordinates: $coords, label: $label, city: $city, state: $state );
	}

	/**
	 * Resolve a place_id to the full set of address components needed to fill
	 * WooCommerce checkout fields (address_1, city, state code, postcode,
	 * country). Returns null on failure.
	 *
	 * @return array{address_1:string, city:string, state:string, state_code:string, postcode:string, country:string, formatted:string}|null
	 */
	public function detailsAddress( string $placeId, string $session = '' ): ?array {
		$placeId = trim( $placeId );
		$apiKey  = $this->settings->google_geocoding_api_key();
		if ( '' === $placeId || '' === $apiKey ) {
			return null;
		}

		$args = array(
			'place_id' => $placeId,
			'fields'   => 'address_component,formatted_address',
			'key'      => $apiKey,
		);
		if ( '' !== $session ) {
			$args['sessiontoken'] = $session;
		}

		$body = $this->call( self::DETAILS, $args );
		if ( null === $body || 'OK' !== (string) ( $body['status'] ?? '' ) ) {
			return null;
		}
		$result = $body['result'] ?? null;
		if ( ! is_array( $result ) ) {
			return null;
		}

		$c = array(
			'street_number' => '',
			'route'         => '',
			'city'          => '',
			'state'         => '',
			'state_code'    => '',
			'postcode'      => '',
			'country'       => '',
		);

		foreach ( (array) ( $result['address_components'] ?? array() ) as $comp ) {
			$types = (array) ( $comp['types'] ?? array() );
			$long  = (string) ( $comp['long_name'] ?? '' );
			$short = (string) ( $comp['short_name'] ?? '' );

			if ( in_array( 'street_number', $types, true ) ) {
				$c['street_number'] = $long;
			} elseif ( in_array( 'route', $types, true ) ) {
				$c['route'] = $long;
			} elseif ( in_array( 'locality', $types, true ) && '' === $c['city'] ) {
				$c['city'] = $long;
			} elseif ( in_array( 'postal_town', $types, true ) && '' === $c['city'] ) {
				$c['city'] = $long;
			} elseif ( in_array( 'sublocality', $types, true ) && '' === $c['city'] ) {
				$c['city'] = $long;
			} elseif ( in_array( 'administrative_area_level_1', $types, true ) ) {
				$c['state']      = $long;
				$c['state_code'] = $short; // WC uses the 2-letter state code (e.g. FL).
			} elseif ( in_array( 'postal_code', $types, true ) ) {
				$c['postcode'] = $long;
			} elseif ( in_array( 'country', $types, true ) ) {
				$c['country'] = $short; // WC uses the 2-letter country code (e.g. US).
			}
		}

		$address_1 = trim( $c['street_number'] . ' ' . $c['route'] );

		return array(
			'address_1'  => $address_1,
			'city'       => $c['city'],
			'state'      => $c['state'],
			'state_code' => $c['state_code'],
			'postcode'   => $c['postcode'],
			'country'    => $c['country'],
			'formatted'  => (string) ( $result['formatted_address'] ?? '' ),
		);
	}

	/**
	 * HTTP GET + JSON decode. Returns null on transport/parse failure.
	 *
	 * @param array<string,string> $args
	 * @return array<string,mixed>|null
	 */
	private function call( string $endpoint, array $args ): ?array {
		$url      = add_query_arg( $args, $endpoint );
		$response = wp_remote_get( $url, array( 'timeout' => 15 ) );
		if ( is_wp_error( $response ) ) {
			$this->logger->warning( 'Places transport error', array( 'err' => $response->get_error_message() ) );
			return null;
		}
		$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );

		return is_array( $body ) ? $body : null;
	}
}
