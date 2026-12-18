<?php

declare( strict_types=1 );

namespace SupplierHub\Location;

use SupplierHub\Contracts\Dto\Warehouse;

/**
 * A warehouse paired with its resolved coordinates and its distance from the
 * customer. Produced by WarehouseLocator; consumed by the PDP display and
 * checkout enforcement (Phases 5C / 5D).
 */
final class RankedWarehouse {

	public function __construct(
		public readonly Warehouse $warehouse,
		public readonly Coordinates $coordinates,
		public readonly float $distanceMiles,
	) {}

	public function available(): int {
		return $this->warehouse->available;
	}

	public function supplier(): string {
		return (string) ( $this->warehouse->supplier ?? '' );
	}

	/**
	 * Human label for the warehouse location (e.g. "Reno, NV").
	 */
	public function label(): string {
		return WarehouseLocator::locationString( $this->warehouse );
	}

	/**
	 * Distance rounded for display (e.g. 42.7).
	 */
	public function distanceRounded( int $precision = 1 ): float {
		return round( $this->distanceMiles, $precision );
	}
}
