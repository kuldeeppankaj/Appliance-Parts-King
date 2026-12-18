<?php

declare( strict_types=1 );

namespace SupplierHub\Cart;

/**
 * Shows the CLASSIC cart and checkout (the theme's woocommerce/cart/cart.php and checkout form) on the Cart and
 * Checkout pages, even when the page content holds the WooCommerce Cart / Checkout BLOCK.
 *
 * Why: the unified cart is designed for the classic templates and hooks.
 *  - Runtime parts (Encompass and the catalogue mSupply parts) ride one shared placeholder product, and their real
 *    name, image, part number and price live on the cart line. The classic templates (and CartLineRenderer) show
 *    those; the blocks read the product object only, so they show "Encompass Placeholder product", a blank image
 *    and a different layout.
 *  - The checkout hooks (mSupply shipping-method selector, inventory validation, location / backorder checks, the
 *    supplier flag on order lines) are classic-checkout hooks; the Checkout block does not run them, which is why
 *    the shipping-method selector was missing.
 *
 * Only the Cart page / Checkout page (the checkout also covers the pay and order-received endpoints, which the
 * classic shortcode renders), only the matching block. Switch off with
 *   add_filter( 'supplier_hub_force_classic_cart', '__return_false' );
 *   add_filter( 'supplier_hub_force_classic_checkout', '__return_false' );
 */
final class ClassicCartPage {

	public function register(): void {
		add_filter( 'render_block', array( $this, 'replaceBlock' ), 20, 2 );
	}

	/**
	 * @param string              $content Rendered block HTML.
	 * @param array<string,mixed> $block   Parsed block.
	 * @return string
	 */
	public function replaceBlock( $content, $block = array() ) {
		if ( ! is_array( $block ) ) {
			return $content;
		}
		$name = (string) ( $block['blockName'] ?? '' );

		if ( 'woocommerce/cart' === $name ) {
			return $this->classic( $content, 'is_cart', 'supplier_hub_force_classic_cart', 'woocommerce_cart' );
		}
		if ( 'woocommerce/checkout' === $name ) {
			return $this->classic( $content, 'is_checkout', 'supplier_hub_force_classic_checkout', 'woocommerce_checkout' );
		}

		return $content;
	}

	/** Kept for the cart-only callers / tests. */
	public function replaceCartBlock( $content, $block = array() ) {
		return $this->replaceBlock( $content, $block );
	}

	private function classic( $content, string $pageFn, string $filter, string $shortcode ) {
		if ( ! function_exists( $pageFn ) || ! $pageFn() ) {
			return $content;
		}
		if ( ! apply_filters( $filter, true ) ) {
			return $content;
		}
		if ( ! shortcode_exists( $shortcode ) ) {
			return $content;
		}

		return (string) do_shortcode( '[' . $shortcode . ']' );
	}
}
