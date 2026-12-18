<?php

declare( strict_types=1 );

namespace SupplierHub\Pricing;

use SupplierHub\Support\Settings;

/**
 * Markup application for BOTH suppliers.
 *
 * The dedicated "WooCommerce Product Markup Rules" plugin is the SINGLE source
 * of markup (admin-managed, via its public wc_pmr_get_markup_price() helper).
 * The Hub delegates to it and applies NO markup of its own — so disabling
 * markup in that plugin's admin removes it everywhere (cards, PDP, both
 * suppliers). When the plugin isn't installed, prices pass through unmarked.
 *
 * (The $settings dependency is retained for constructor compatibility; the Hub
 * no longer applies its own band rules here.)
 */
final class MarkupEngine {

	public function __construct( private readonly Settings $settings ) {}

	/**
	 * Apply markup to a raw price. Returns a 2-decimal string (matches the
	 * legacy function's return type so downstream formatting is unchanged).
	 */
	public function apply( float $price ): string {
		if ( $price <= 0 ) {
			return number_format( 0, 2, '.', '' );
		}

		// Markup is owned SOLELY by the "WooCommerce Product Markup Rules" plugin.
		// The Hub delegates to it and NEVER applies its own markup — so when the
		// plugin is disabled (or a band is off), the raw price passes through and
		// disabling in the plugin admin truly removes markup everywhere.
		$debug = static function ( string $src, float $base, float $final ): void {
			if ( defined( 'SUPPLIER_HUB_DEBUG_MARKUP' ) && SUPPLIER_HUB_DEBUG_MARKUP && function_exists( 'error_log' ) ) {
				error_log( sprintf( '[shub-markup] src=%s base=%.2f final=%.2f', $src, $base, $final ) );
			}
		};

		if ( function_exists( 'wc_pmr_get_markup_price' ) ) {
			$final = (float) wc_pmr_get_markup_price( $price );
			$final = $final > 0 ? $final : $price;
			$debug( 'plugin', $price, $final );
			return number_format( $final, 2, '.', '' );
		}
		if ( function_exists( 'get_markup_price' ) ) {
			$final = (float) get_markup_price( $price );
			$final = $final > 0 ? $final : $price;
			$debug( 'legacy-fn', $price, $final );
			return number_format( $final, 2, '.', '' );
		}

		// Plugin not installed -> NO markup (raw price). The Hub deliberately does
		// NOT apply its own bands anymore; the markup plugin is the single source.
		$debug( 'none', $price, $price );
		return number_format( $price, 2, '.', '' );
	}

	/**
	 * Marked-up price as a float (convenience for comparisons/calculations).
	 */
	public function applyFloat( float $price ): float {
		return (float) $this->apply( $price );
	}
}
