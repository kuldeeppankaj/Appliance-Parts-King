<?php

declare( strict_types=1 );

namespace SupplierHub\Location;

/**
 * Contract for resolving a location string to Coordinates.
 *
 * WarehouseLocator / WarehouseDiscovery depend on this rather than the concrete
 * GeocodingService, so the geocoder can be swapped (or stubbed in tests)
 * without touching the ranking logic.
 */
interface GeocoderInterface {

	/**
	 * Resolve a location string (city/state or ZIP) to Coordinates, or null on
	 * any failure. Implementations must not throw.
	 */
	public function geocode( string $location ): ?Coordinates;

	/**
	 * Cache-only lookup (no external call), or null when not cached.
	 */
	public function cachedCoordinates( string $location ): ?Coordinates;
}
