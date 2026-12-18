<?php

declare( strict_types=1 );

namespace SupplierHub\Contracts;

/**
 * Canonical supplier identifiers.
 *
 * These string values are the single source of truth for the `_shub_supplier`
 * flag, adapter keys, order splitting, and CRM line tagging. A new supplier is
 * added here (and as an adapter) and flows through the whole system.
 */
enum SupplierKey: string {
	case MSUPPLY   = 'msupply';
	case ENCOMPASS = 'encompass';

	public function label(): string {
		return match ( $this ) {
			self::MSUPPLY   => 'mSupply',
			self::ENCOMPASS => 'Encompass',
		};
	}

	/**
	 * Safe parse from a stored/meta value; null when unrecognised.
	 */
	public static function tryFromValue( ?string $value ): ?self {
		if ( null === $value || '' === $value ) {
			return null;
		}

		return self::tryFrom( $value );
	}
}
