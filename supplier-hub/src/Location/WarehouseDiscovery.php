<?php

declare( strict_types=1 );

namespace SupplierHub\Location;

use SupplierHub\Contracts\Dto\Warehouse;
use SupplierHub\Support\Logger;

/**
 * Discovers the set of warehouse locations that appear in live supplier data
 * and warms the geocode cache for them (geocoding each unique location once).
 *
 * We don't maintain a hand-written warehouse list. Instead, as inventory is
 * looked up (PDP, checkout, or an admin "warm cache" action), the flattened
 * Warehouse[] passes through here; every new location string is geocoded and
 * cached. Over normal traffic the full warehouse set gets discovered and the
 * cache stabilizes — after which nearest-warehouse ranking is a pure in-memory
 * distance calc with zero API calls.
 */
final class WarehouseDiscovery {

	public function __construct(
		private readonly GeocoderInterface $geocoder,
		private readonly Logger $logger,
	) {}

	/**
	 * Collect the unique, geocodable location strings from a batch of
	 * warehouses.
	 *
	 * @param Warehouse[] $warehouses
	 * @return string[] Unique location strings (e.g. ["Reno, NV", "Dallas"]).
	 */
	public function locationsFrom( array $warehouses ): array {
		$seen = array();
		foreach ( $warehouses as $wh ) {
			if ( ! $wh instanceof Warehouse ) {
				continue;
			}
			$loc = WarehouseLocator::locationString( $wh );
			if ( '' === $loc ) {
				continue;
			}
			$seen[ GeocodingService::normalize( $loc ) ] = $loc;
		}

		return array_values( $seen );
	}

	/**
	 * Ensure every location in the batch is geocoded + cached. Locations already
	 * cached cost nothing; new ones are fetched once.
	 *
	 * @param Warehouse[] $warehouses
	 * @return array{discovered:int, geocoded:int, failed:int} Summary counts.
	 */
	public function warm( array $warehouses ): array {
		$locations = $this->locationsFrom( $warehouses );
		$geocoded  = 0;
		$failed    = 0;

		foreach ( $locations as $loc ) {
			// geocode() is cache-first, so already-known locations don't hit the
			// API. A null result means either no key or a lookup miss.
			$coords = $this->geocoder->geocode( $loc );
			if ( null === $coords ) {
				++$failed;
				continue;
			}
			++$geocoded;
		}

		$summary = array(
			'discovered' => count( $locations ),
			'geocoded'   => $geocoded,
			'failed'     => $failed,
		);

		if ( $failed > 0 ) {
			$this->logger->info( 'Warehouse geocode warm completed with misses', $summary );
		}

		return $summary;
	}
}
