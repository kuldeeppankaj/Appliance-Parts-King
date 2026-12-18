<?php

declare( strict_types=1 );

namespace SupplierHub\Backorder;

/**
 * Customer-facing backorder notices (cart, mini-cart, checkout, thank-you, PDP).
 *
 * No emails are sent from here — all WooCommerce order emails are disabled by the
 * theme and customer comms are handled by Zoho (see BackorderZoho).
 */
final class BackorderNotices {

	public function register(): void {
		// One filter covers the cart table, the mini-cart AND the checkout review:
		// all three print wc_get_formatted_cart_item_data().
		add_filter( 'woocommerce_get_item_data', array( $this, 'itemData' ), 20, 2 );

		add_action( 'woocommerce_before_cart', array( $this, 'cartBanner' ), 6 );
		add_action( 'woocommerce_before_checkout_form', array( $this, 'cartBanner' ), 6 );
		add_action( 'woocommerce_thankyou', array( $this, 'thankYou' ), 5 );

		// mSupply native PDP note (own slot, away from MSCE render() / Notify Me at 15).
		add_action( 'woocommerce_single_product_summary', array( $this, 'msupplyPdpNote' ), 16 );

		// Offer consumed by the theme's Encompass PDP (templates/supplier-hub/product-detail.php).
		add_filter( 'shub_backorder_offer', array( $this, 'encompassOffer' ), 10, 2 );
	}

	/**
	 * @param array<int,array<string,mixed>> $item_data
	 * @param array<string,mixed>            $cart_item
	 * @return array<int,array<string,mixed>>
	 */
	public function itemData( $item_data, $cart_item = array() ) {
		// Live stock is evaluated only on cart / checkout (not the mini-cart on every
		// page), so unflagged out-of-stock mSupply lines get the notice where it matters.
		if ( ! is_array( $item_data ) || ! is_array( $cart_item ) || ! BackorderCart::isBackorderLine( $cart_item, BackorderCart::inCartContext() ) ) {
			return $item_data;
		}

		$value = __( 'Ships once item is in stock', 'supplier-hub' );
		$eta   = (string) ( $cart_item[ BackorderCart::KEY_ETA ] ?? '' );
		if ( '' !== $eta ) {
			/* translators: %s: estimated ship date */
			$value .= ' ' . sprintf( __( '(est. %s)', 'supplier-hub' ), $eta );
		}

		$item_data[] = array(
			'key'   => __( 'Backorder', 'supplier-hub' ),
			'value' => $value,
		);

		return $item_data;
	}

	/** Cart / checkout banner when the cart holds at least one backorder line. */
	public function cartBanner(): void {
		if ( ! function_exists( 'WC' ) || null === WC()->cart || ! function_exists( 'wc_print_notice' ) ) {
			return;
		}
		foreach ( WC()->cart->get_cart() as $line ) {
			if ( is_array( $line ) && BackorderCart::isBackorderLine( $line, true ) ) {
				wc_print_notice( esc_html( BackorderConfig::message() ), 'notice' );

				return;
			}
		}
	}

	/**
	 * @param int $order_id
	 */
	public function thankYou( $order_id ): void {
		$order = function_exists( 'wc_get_order' ) ? wc_get_order( (int) $order_id ) : null;
		if ( $order instanceof \WC_Order && '1' === (string) $order->get_meta( BackorderState::ORDER_META ) && function_exists( 'wc_print_notice' ) ) {
			wc_print_notice( esc_html( BackorderConfig::message() ), 'notice' );
		}
	}

	/** mSupply native single-product page: tell the customer it can be backordered. */
	public function msupplyPdpNote(): void {
		global $product;
		if ( ! $product instanceof \WC_Product || ! BackorderPolicy::msupplyBackorderable( $product ) ) {
			return;
		}
		echo '<div class="shub-oos-banner"><span class="shub-oos-text">' . esc_html( BackorderConfig::message() ) . '</span></div>';
	}

	/**
	 * Encompass PDP offer. Null = no backorder offer (theme keeps the plain
	 * out-of-stock banner).
	 *
	 * @param mixed               $offer
	 * @param array<string,mixed> $hub_data
	 * @return array<string,string>|null
	 */
	public function encompassOffer( $offer, $hub_data = array() ) {
		if ( ! BackorderConfig::encompassEnabled() || ! is_array( $hub_data ) ) {
			return $offer;
		}

		$product = is_array( $hub_data['product'] ?? null ) ? $hub_data['product'] : array();
		$fields  = is_array( $hub_data['cart_fields'] ?? null ) ? $hub_data['cart_fields'] : array();

		// Encompass runtime part only (identity present), genuinely out of stock,
		// priced. The add-to-cart handler re-verifies live stock server-side.
		if ( empty( $fields['basePN'] ) || empty( $fields['mfgCode'] ) || ! empty( $product['availability'] ) || empty( $product['price'] ) ) {
			return $offer;
		}

		return array(
			'message' => BackorderConfig::message(),
			'eta'     => (string) ( $product['eta'] ?? '' ),
			'eta_txt' => (string) ( $product['eta_display'] ?? '' ),
		);
	}
}
