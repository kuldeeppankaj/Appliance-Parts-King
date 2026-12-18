<?php

declare( strict_types=1 );

namespace SupplierHub\Presentation;

use SupplierHub\Contracts\SupplierKey;
use SupplierHub\Suppliers\EncompassAdapter;
use SupplierHub\Suppliers\SupplierRegistry;

/**
 * "Browse by Manufacturers" brands listing.
 *
 * Registers the [supplier_hub_brands] shortcode (drop it into any WP page). It
 * renders the A–Z manufacturer grid from the Encompass brand list, via the
 * theme template templates/supplier-hub/brands.php. Each brand links to the
 * Hub's unified search for that brand.
 *
 * Additive only — does not affect search/cart/PDP/exploded/pricing.
 */
final class BrandsModule {

	public const SHORTCODE           = 'supplier_hub_brands';
	public const APPLIANCES_SHORTCODE = 'supplier_hub_appliances';

	/**
	 * Home-page "Shop Appliance Parts" categories: label => image filename
	 * (from the theme's assets/images/homeappliance/ folder). Each tile links to
	 * the unified search for that keyword.
	 *
	 * @var array<string,string>
	 */
	private const APPLIANCES = array(
		'Washer'          => 'washer.png',
		'Dryer'           => 'dryer.png',
		'Refrigerators'   => 'refrigerator.png',
		'Dishwasher'      => 'dishwasher.png',
		'Microwave'       => 'microwave.png',
		'Mixer'           => 'small-applances.png',
		'Range'           => 'range.png',
		'Oven'            => 'oven.png',
		'Dehumidifier'    => 'dehumidifier.png',
		'Air Conditioner' => 'room-ac.png',
		'Freezer'         => 'freezer.png',
		'Heater'          => 'Waterheater.png',
		'Icemaker'        => 'icemaker.png',
		'Vacuum'          => 'vacuum.png',
	);

	public function __construct(
		private readonly SupplierRegistry $registry,
		private readonly TemplateLoader $loader,
	) {}

	public function register(): void {
		add_shortcode( self::SHORTCODE, array( $this, 'render' ) );
		// Back-compat alias for the old theme's brands shortcode name, if used.
		add_shortcode( 'Featured_Brands', array( $this, 'render' ) );

		add_shortcode( self::APPLIANCES_SHORTCODE, array( $this, 'renderAppliances' ) );
		// Back-compat alias for the old theme's appliances shortcode name.
		add_shortcode( 'Featured_Appliances', array( $this, 'renderAppliances' ) );
	}

	/**
	 * @param array<string,mixed>|string $atts
	 */
	public function render( $atts = array() ): string {
		return $this->loader->capture( 'brands.php', $this->data() );
	}

	/**
	 * "Shop Appliance Parts" home widget.
	 *
	 * @param array<string,mixed>|string $atts
	 */
	public function renderAppliances( $atts = array() ): string {
		return $this->loader->capture( 'appliances.php', $this->appliancesData() );
	}

	/**
	 * @return array<string,mixed>
	 */
	public function appliancesData(): array {
		$items = array();
		foreach ( self::APPLIANCES as $label => $image ) {
			$items[] = array(
				'label'      => $label,
				'image'      => $image, // resolved to a theme URL in the view.
				'search_url' => home_url( '/search/' . rawurlencode( $label ) ),
			);
		}

		return array(
			'items'      => $items,
			'brands_url' => home_url( '/by-brands/' ),
		);
	}

	/**
	 * Build the brands view data: full list + A–Z groups + search URLs.
	 *
	 * @return array<string,mixed>
	 */
	public function data(): array {
		$adapter = $this->registry->get( SupplierKey::ENCOMPASS );
		$brands  = ( $adapter instanceof EncompassAdapter ) ? $adapter->brands() : array();

		$rows    = array();
		$letters = array();
		foreach ( $brands as $b ) {
			$name = (string) ( $b['name'] ?? '' );
			if ( '' === $name ) {
				continue;
			}
			$letter = strtoupper( substr( $name, 0, 1 ) );
			if ( ! ctype_alpha( $letter ) ) {
				$letter = '#';
			}
			$letters[ $letter ] = true;

			$rows[] = array(
				'name'       => $name,
				'logo'       => (string) ( $b['logo'] ?? '' ),
				'letter'     => $letter,
				'search_url' => home_url( '/search/' . rawurlencode( $name ) ),
			);
		}

		ksort( $letters );

		return array(
			'brands'  => $rows,
			'letters' => array_keys( $letters ),
			'total'   => count( $rows ),
		);
	}
}
