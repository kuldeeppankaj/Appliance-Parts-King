<?php

declare( strict_types=1 );

namespace SupplierHub\Location;

/**
 * A geographic point (WGS-84 decimal degrees).
 *
 * Immutable value object used for warehouse locations and the customer's
 * resolved location. Distance is computed with the haversine formula in miles
 * (the storefront is US-based).
 */
final class Coordinates {

	/** Mean Earth radius in miles (haversine). */
	private const EARTH_RADIUS_MILES = 3958.7613;

	public function __construct(
		public readonly float $lat,
		public readonly float $lng,
	) {}

	/**
	 * Build from a loosely-typed [lat,lng] pair, or null when either is missing
	 * or out of range. Guards against the 0,0 "null island" that a failed
	 * geocode can produce.
	 *
	 * @param mixed $lat
	 * @param mixed $lng
	 */
	public static function fromPair( mixed $lat, mixed $lng ): ?self {
		if ( ! is_numeric( $lat ) || ! is_numeric( $lng ) ) {
			return null;
		}
		$lat = (float) $lat;
		$lng = (float) $lng;

		if ( $lat < -90.0 || $lat > 90.0 || $lng < -180.0 || $lng > 180.0 ) {
			return null;
		}
		// Treat exact 0,0 as "no location" — it's the classic failed-geocode value
		// and is in the ocean, never a real US warehouse or customer.
		if ( 0.0 === $lat && 0.0 === $lng ) {
			return null;
		}

		return new self( $lat, $lng );
	}

	/**
	 * Great-circle distance to another point, in miles (haversine).
	 */
	public function distanceToMiles( self $other ): float {
		$lat1 = deg2rad( $this->lat );
		$lat2 = deg2rad( $other->lat );
		$dLat = deg2rad( $other->lat - $this->lat );
		$dLng = deg2rad( $other->lng - $this->lng );

		$a = sin( $dLat / 2 ) ** 2
			+ cos( $lat1 ) * cos( $lat2 ) * ( sin( $dLng / 2 ) ** 2 );
		$c = 2 * atan2( sqrt( $a ), sqrt( 1 - $a ) );

		return self::EARTH_RADIUS_MILES * $c;
	}

	/**
	 * @return array{lat:float,lng:float}
	 */
	public function toArray(): array {
		return array( 'lat' => $this->lat, 'lng' => $this->lng );
	}
}
