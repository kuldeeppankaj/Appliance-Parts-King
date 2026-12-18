<?php
/**
 * WooCommerce price hooks and filters.
 *
 * @package WC_Product_Markup_Rules
 */

declare( strict_types=1 );

namespace WC_Product_Markup_Rules;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Hooks
 *
 * Registers the WooCommerce price filters that apply the markup to
 * simple products, variable products and variations across the shop,
 * product page, cart, mini-cart and checkout.
 */
class Hooks {

	/**
	 * Register all WooCommerce price filters.
	 *
	 * @return void
	 */
	public function register(): void {
		$price_filters = array(
			'woocommerce_product_get_price',
			'woocommerce_product_get_regular_price',
			'woocommerce_product_get_sale_price',
			'woocommerce_product_variation_get_price',
			'woocommerce_product_variation_get_regular_price',
			'woocommerce_product_variation_get_sale_price',
		);

		foreach ( $price_filters as $filter ) {
			add_filter( $filter, array( $this, 'apply_markup' ), 100, 2 );
		}

		// Ensure the variable product price range (e.g. "$10 – $50") reflects markups.
		add_filter( 'woocommerce_variation_prices_price', array( $this, 'apply_markup' ), 100, 2 );
		add_filter( 'woocommerce_variation_prices_regular_price', array( $this, 'apply_markup' ), 100, 2 );
		add_filter( 'woocommerce_variation_prices_sale_price', array( $this, 'apply_markup' ), 100, 2 );

		// Bust WooCommerce's variation price cache so changes take effect immediately.
		add_filter( 'woocommerce_get_variation_prices_hash', array( $this, 'variation_prices_hash' ), 100, 1 );

		// Invalidate the in-request settings memo when the markup option is saved.
		add_action( 'update_option_' . WC_PMR_OPTION, array( Markup_Calculator::class, 'flush_cache' ) );
		add_action( 'add_option_' . WC_PMR_OPTION, array( Markup_Calculator::class, 'flush_cache' ) );
	}

	/**
	 * Apply the configured markup to a product price.
	 *
	 * Prices are left untouched inside wp-admin (except during AJAX),
	 * and empty prices (e.g. a missing sale price) are returned as-is.
	 *
	 * @param string|float|''            $price   The price being filtered.
	 * @param \WC_Product|\WC_Product_Variation $product The product object (unused but provided by WC).
	 * @return string|float Marked-up price, or the original value when not applicable.
	 */
	public function apply_markup( $price, $product = null ) {
		// Never alter prices on admin product edit screens; allow AJAX (cart, etc.).
		if ( is_admin() && ! ( defined( 'DOING_AJAX' ) && DOING_AJAX ) ) {
			return $price;
		}

		// An empty string means "no price set" (common for sale prices) — leave it.
		if ( '' === $price || null === $price ) {
			return $price;
		}

		$base = (float) $price;

		if ( $base <= 0 ) {
			return $price;
		}

		return Markup_Calculator::get_markup_price( $base );
	}

	/**
	 * Add a marker to the variation prices cache hash.
	 *
	 * Including our settings in the hash forces WooCommerce to recalculate
	 * cached variation prices whenever the markup configuration changes.
	 *
	 * @param array<string, mixed> $hash Existing hash components.
	 * @return array<string, mixed>
	 */
	public function variation_prices_hash( array $hash ): array {
		$hash['wc_pmr'] = Markup_Calculator::get_settings();

		return $hash;
	}
}
