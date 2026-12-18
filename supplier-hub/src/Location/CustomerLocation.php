<?php

declare( strict_types=1 );

namespace SupplierHub\Location;

/**
 * The customer's resolved location, as stored for the session.
 *
 * Immutable snapshot: coordinates + a human label + the source (how we got it)
 * + the raw ZIP if the customer typed one. `null` coordinates means "we don't
 * have a usable location" — callers then fall back to the combined total.
 */
final class CustomerLocation {

	public const SOURCE_GEOLOCATION = 'geolocation'; // browser GPS
	public const SOURCE_ZIP         = 'zip';         // typed ZIP/postcode
	public const SOURCE_BILLING     = 'billing';     // checkout billing address

	public function __construct(
		public readonly ?Coordinates $coordinates,
		public readonly string $source = '',
		public readonly string $zip = '',
		public readonly string $label = '',
	) {}

	public function hasCoordinates(): bool {
		return $this->coordinates instanceof Coordinates;
	}

	/**
	 * @return array<string,mixed>
	 */
	public function toArray(): array {
		return array(
			'lat'    => $this->coordinates?->lat,
			'lng'    => $this->coordinates?->lng,
			'source' => $this->source,
			'zip'    => $this->zip,
			'label'  => $this->label,
		);
	}

	/**
	 * Rebuild from a stored array (session/cookie).
	 *
	 * @param mixed $data
	 */
	public static function fromArray( mixed $data ): self {
		if ( ! is_array( $data ) ) {
			return new self( null );
		}

		return new self(
			coordinates: Coordinates::fromPair( $data['lat'] ?? null, $data['lng'] ?? null ),
			source: (string) ( $data['source'] ?? '' ),
			zip: (string) ( $data['zip'] ?? '' ),
			label: (string) ( $data['label'] ?? '' ),
		);
	}
}
