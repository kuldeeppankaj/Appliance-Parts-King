<?php

declare( strict_types=1 );

namespace SupplierHub\Location;

/**
 * A geocode lookup result: coordinates plus a human place label
 * (e.g. "Boynton Beach, Florida") derived from the geocoder's response.
 */
final class GeocodeResult {

	public function __construct(
		public readonly Coordinates $coordinates,
		public readonly string $label = '',
		public readonly string $city = '',
		public readonly string $state = '',
	) {}

	/**
	 * @return array{lat:float,lng:float,label:string,city:string,state:string}
	 */
	public function toArray(): array {
		return array(
			'lat'   => $this->coordinates->lat,
			'lng'   => $this->coordinates->lng,
			'label' => $this->label,
			'city'  => $this->city,
			'state' => $this->state,
		);
	}
}
