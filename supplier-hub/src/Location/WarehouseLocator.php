<?php

declare( strict_types=1 );

namespace SupplierHub\Location;

use SupplierHub\Contracts\Dto\Warehouse;

/**
 * Ranks warehouses by real distance (haversine) from the customer's location.
 *
 * Input is the supplier-tagged Warehouse[] the InventoryAggregator already
 * produces, so this plugs straight into the existing inventory pipeline. Each
 * warehouse is geocoded (cached) from its location string:
 *   - Encompass warehouses carry city + state  -> "city, state"
 *   - mSupply warehouses carry name (= city)    -> "name"
 *
 * A warehouse that can't be geocoded (no location fields, or geocoding
 * disabled) is simply left unranked — the caller then falls back to the
 * combined total, so there is never a regression when location is unknown.
 */
final class WarehouseLocator {

	public function __construct(
		private readonly GeocoderInterface $geocoder,
	) {}

	/**
	 * Rank warehouses by distance from the customer.
	 *
	 * @param Warehouse[]  $warehouses
	 * @param Coordinates  $customer
	 * @return RankedWarehouse[] Sorted nearest-first. Warehouses that couldn't be
	 *                           located are omitted.
	 */
	public function rankByDistance( array $warehouses, Coordinates $customer ): array {
		$ranked = array();

		foreach ( $warehouses as $wh ) {
			if ( ! $wh instanceof Warehouse ) {
				continue;
			}

			$coords = $this->warehouseCoordinates( $wh );
			if ( null === $coords ) {
				continue;
			}

			$ranked[] = new RankedWarehouse(
				warehouse: $wh,
				coordinates: $coords,
				distanceMiles: $customer->distanceToMiles( $coords ),
			);
		}

		usort(
			$ranked,
			static fn ( RankedWarehouse $a, RankedWarehouse $b ): int => $a->distanceMiles <=> $b->distanceMiles
		);

		return $ranked;
	}

	/**
	 * The single nearest warehouse to the customer, or null if none could be
	 * located.
	 *
	 * @param Warehouse[] $warehouses
	 */
	public function nearest( array $warehouses, Coordinates $customer ): ?RankedWarehouse {
		$ranked = $this->rankByDistance( $warehouses, $customer );

		return $ranked[0] ?? null;
	}

	/**
	 * The nearest warehouse *per supplier* (e.g. nearest mSupply + nearest
	 * Encompass), keyed by supplier key. Only in-range, locatable warehouses
	 * appear.
	 *
	 * @param Warehouse[] $warehouses
	 * @return array<string, RankedWarehouse>
	 */
	public function nearestPerSupplier( array $warehouses, Coordinates $customer ): array {
		$out = array();

		foreach ( $this->rankByDistance( $warehouses, $customer ) as $rw ) {
			$supplier = (string) ( $rw->warehouse->supplier ?? '' );
			if ( '' === $supplier ) {
				continue;
			}
			// rankByDistance is already nearest-first, so the first hit per
			// supplier is that supplier's nearest.
			if ( ! isset( $out[ $supplier ] ) ) {
				$out[ $supplier ] = $rw;
			}
		}

		return $out;
	}

	/**
	 * The nearest warehouse that actually has stock (available > 0). Used at
	 * checkout to answer "is it in stock near this address, and where?".
	 *
	 * @param Warehouse[] $warehouses
	 */
	public function nearestInStock( array $warehouses, Coordinates $customer ): ?RankedWarehouse {
		foreach ( $this->rankByDistance( $warehouses, $customer ) as $rw ) {
			if ( $rw->warehouse->available > 0 ) {
				return $rw;
			}
		}

		return null;
	}

	/**
	 * Resolve a warehouse's coordinates from its location string via the
	 * (cached) geocoder. Returns null when the warehouse has no usable location
	 * or geocoding is unavailable.
	 */
	private function warehouseCoordinates( Warehouse $wh ): ?Coordinates {
		$location = self::locationString( $wh );
		if ( '' === $location ) {
			return null;
		}

		return $this->geocoder->geocode( $location );
	}

	/**
	 * Build the geocodable location string for a warehouse.
	 *   Encompass: "city, state"  (falls back to whichever is present)
	 *   mSupply:   name (= city)
	 */
	public static function locationString( Warehouse $wh ): string {
		$city  = trim( (string) ( $wh->city ?? '' ) );
		$state = trim( (string) ( $wh->state ?? '' ) );

		if ( '' !== $city && '' !== $state ) {
			return $city . ', ' . $state;
		}
		if ( '' !== $city ) {
			return $city;
		}
		if ( '' !== $state ) {
			return $state;
		}

		// mSupply carries the city in `name` (e.g. "Dallas"); ignore obviously
		// non-geographic labels like bare numbers.
		$name = trim( (string) ( $wh->name ?? '' ) );
		if ( '' !== $name && ! ctype_digit( $name ) ) {
			return $name;
		}

		return '';
	}
}
