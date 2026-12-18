<?php

declare( strict_types=1 );

namespace SupplierHub\Support;

/**
 * Plugin settings, stored as a single non-autoloaded option array.
 *
 * Phase 0 exposes only the knobs the foundation needs; pricing markup and
 * fulfillment strategy detail are extended in later phases.
 */
final class Settings {

	public const OPTION_KEY = 'supplier_hub_settings';

	/**
	 * Geocode cache option: a map of normalized location string => [lat,lng].
	 * Stored separately from settings so a settings save never clobbers the
	 * cached warehouse coordinates. Non-autoloaded.
	 */
	public const GEOCODE_CACHE_KEY = 'supplier_hub_geocode_cache';

	/** Fulfillment strategies (see the implementation approach doc, §4 Phase 5). */
	public const STRATEGY_NEAREST_WAREHOUSE = 'nearest_warehouse';
	public const STRATEGY_PREFER_MSUPPLY    = 'prefer_msupply';
	public const STRATEGY_CHEAPEST          = 'cheapest';
	public const STRATEGY_HIGHEST_MARGIN    = 'highest_margin';

	/** @var array<string, mixed> */
	private array $data;

	public function __construct() {
		$stored     = get_option( self::OPTION_KEY, array() );
		$this->data = is_array( $stored ) ? $stored : array();
	}

	/**
	 * Default settings. Aligned with the business rules confirmed for this project.
	 *
	 * @return array<string, mixed>
	 */
	public static function defaults(): array {
		return array(
			'msupply_enabled'      => true,
			'encompass_enabled'    => true,
			'fulfillment_strategy' => self::STRATEGY_NEAREST_WAREHOUSE,
			'pricing_rule'         => 'highest_then_markup',
			'inventory_fail_mode'  => 'fail_open',
			// Dedup: also match on alternate/sub part numbers (practical OEM
			// substitute). Flip off if it over-merges distinct parts on search.
			'alt_number_dedup'     => true,
			// WooCommerce placeholder product that runtime (Encompass) cart lines
			// attach to. 0 = auto-detect from the Encompass plugin, else 1831730.
			'placeholder_product_id' => 0,
			// Markup rules — migrated from the theme's get_default_markup_rules(),
			// values preserved. Shared by BOTH suppliers.
			'markup_rules'         => self::defaultMarkupRules(),
			// --- Module 5: location-based nearest-warehouse inventory ---
			// Google Geocoding API key (server-side; restrict to Geocoding API).
			// Empty = geocoding disabled; the storefront falls back to today's
			// combined-total inventory (no location narrowing).
			'google_geocoding_api_key' => '',
			// Master switch for the location feature. Off by default so nothing
			// changes until an admin enables it (and provides a key).
			'location_inventory_enabled' => false,
			// --- Module 6: order submission ---
			// Temporary kill-switch for mSupply order submission. Set false during
			// the Encompass-first rollout to perfect Encompass in isolation, then
			// true to re-enable mSupply. Default true (normal operation).
			'msupply_orders_enabled' => true,
			// Default mSupply shipping-method ID chosen at code level (mSupply
			// supports UPS/FedEx only). 15 = "UPS" (UPS Ground). The Hub injects
			// this into mSupply's checkout so no customer-facing carrier dropdown
			// is needed. 0 = let the Hub auto-pick the first enabled UPS/FedEx.
			'msupply_default_shipping_id' => 15,
		);
	}

	/**
	 * Default mSupply shipping-method id injected at checkout (0 = auto-pick).
	 */
	public function msupply_default_shipping_id(): int {
		return (int) $this->get( 'msupply_default_shipping_id', 15 );
	}

	/**
	 * Whether mSupply order submission is enabled (Module 6 rollout switch).
	 *
	 * Constant override wins (deployment-level control, like Encompass's
	 * ENCOMPASS_ENGINE_ORDERS): define SUPPLIER_HUB_MSUPPLY_ORDERS in wp-config
	 * to force on/off regardless of the stored setting. Otherwise use the
	 * setting (default true = normal operation).
	 *
	 *   define( 'SUPPLIER_HUB_MSUPPLY_ORDERS', false ); // Encompass-first phase
	 */
	public function msupply_orders_enabled(): bool {
		if ( defined( 'SUPPLIER_HUB_MSUPPLY_ORDERS' ) ) {
			return (bool) SUPPLIER_HUB_MSUPPLY_ORDERS;
		}

		return (bool) $this->get( 'msupply_orders_enabled', true );
	}

	/**
	 * Google Geocoding API key (Module 5). Empty when not configured.
	 */
	public function google_geocoding_api_key(): string {
		return trim( (string) $this->get( 'google_geocoding_api_key', '' ) );
	}

	/**
	 * Whether the location feature is turned on by the admin.
	 *
	 * This alone is enough to run the arrival popup + browser geolocation, since
	 * browser GPS returns coordinates directly (no Google call needed). The
	 * Google key is only required for the ZIP -> coordinates path; see
	 * geocoding_available().
	 */
	public function location_inventory_enabled(): bool {
		return (bool) $this->get( 'location_inventory_enabled', false );
	}

	/**
	 * Whether ZIP/warehouse geocoding is usable (feature on AND key present).
	 */
	public function geocoding_available(): bool {
		return $this->location_inventory_enabled() && '' !== $this->google_geocoding_api_key();
	}

	/**
	 * Default markup rules (price-band cost-plus). Ported verbatim from the
	 * theme's get_default_markup_rules() so migration preserves current pricing.
	 *
	 * @return array{enabled:int, rules:array<string,array{value:int,active:int}>}
	 */
	public static function defaultMarkupRules(): array {
		return array(
			'enabled' => 1,
			'rules'   => array(
				'upto_5'    => array( 'value' => 300, 'active' => 1 ),
				'upto_10'   => array( 'value' => 200, 'active' => 1 ),
				'upto_20'   => array( 'value' => 75, 'active' => 1 ),
				'upto_50'   => array( 'value' => 50, 'active' => 1 ),
				'upto_100'  => array( 'value' => 35, 'active' => 1 ),
				'upto_200'  => array( 'value' => 30, 'active' => 1 ),
				'above_200' => array( 'value' => 25, 'active' => 1 ),
			),
		);
	}

	/**
	 * The active markup-rules config.
	 *
	 * Migration bridge: if the Hub hasn't got its own rules yet but the legacy
	 * theme option `markup_rules` exists, adopt those so pricing is unchanged on
	 * cutover. Otherwise fall back to the packaged defaults.
	 *
	 * @return array{enabled:int, rules:array<string,array{value:int,active:int}>}
	 */
	public function markupRules(): array {
		if ( array_key_exists( 'markup_rules', $this->data ) && is_array( $this->data['markup_rules'] ) ) {
			return $this->data['markup_rules'];
		}

		$legacy = get_option( 'markup_rules', null );
		if ( is_array( $legacy ) && ! empty( $legacy['rules'] ) ) {
			return $legacy;
		}

		return self::defaultMarkupRules();
	}

	/**
	 * @param string $key     Setting key.
	 * @param mixed  $default Fallback when unset in both stored data and defaults.
	 * @return mixed
	 */
	public function get( string $key, mixed $default = null ): mixed {
		if ( array_key_exists( $key, $this->data ) ) {
			return $this->data[ $key ];
		}

		$defaults = self::defaults();

		return $defaults[ $key ] ?? $default;
	}

	public function is_supplier_enabled( string $supplier_key ): bool {
		return (bool) $this->get( $supplier_key . '_enabled', true );
	}

	public function fulfillment_strategy(): string {
		return (string) $this->get( 'fulfillment_strategy', self::STRATEGY_NEAREST_WAREHOUSE );
	}

	/**
	 * @return array<string, mixed>
	 */
	public function all(): array {
		return array_merge( self::defaults(), $this->data );
	}

	/**
	 * @param array<string, mixed> $values Full or partial settings to persist.
	 */
	public function save( array $values ): void {
		$this->data = array_merge( $this->data, $values );
		update_option( self::OPTION_KEY, $this->data, false );
	}
}
