<?php

declare( strict_types=1 );

namespace SupplierHub\Cart;

use SupplierHub\Contracts\SupplierKey;
use SupplierHub\Flag\SupplierFlag;

/**
 * mSupply parts served from the MSCE catalogue tables (no WooCommerce product behind them).
 *
 * They use the same mechanism as Encompass runtime parts: ONE shared placeholder WooCommerce
 * product, with everything that identifies the part kept on the cart line and then on the order
 * line. The difference is that the line is stamped with the REAL supplier (mSupply) and that the
 * line's product object (`$cart_item['data']` / `$order_item->get_product()`) is a
 * {@see \MSCE\Storefront\CatalogProduct} carrying the part's SKU, make, price, tax settings and
 * `_msce_*` meta, so the checkout validation, mSupply order submission, Zoho, backorder and
 * location code keep reading "a product" exactly as before.
 *
 * The part's data is a snapshot taken when the part is added to the cart; the same snapshot is
 * stored on the order line, so old orders never depend on the catalogue again.
 */
final class CatalogLine {

	/** Cart-item data key holding the snapshot. */
	public const KEY = 'msce_part';

	/** Order-item meta key holding the snapshot (JSON). */
	public const ORDER_META = '_msce_part';

	/** Posted field of the product-page form: the catalogue part id. */
	public const FORM_FIELD = 'msce_catalog_part';

	public function __construct( private readonly UnifiedCartHandler $cart ) {}

	/** Is the MSCE catalogue available (plugin active, storefront classes loaded)? */
	public static function available(): bool {
		return class_exists( '\MSCE\Storefront\CatalogProduct' ) && class_exists( '\MSCE\Storefront\ProductData' );
	}

	public function register(): void {
		if ( ! self::available() ) {
			return;
		}
		// Product object of a catalogue line: when added, after a session restore, on an order line.
		add_filter( 'woocommerce_add_cart_item', array( $this, 'swapData' ), 9, 2 );
		add_filter( 'woocommerce_get_cart_item_from_session', array( $this, 'restoreAndSwap' ), 25, 2 );
		add_filter( 'woocommerce_order_item_product', array( $this, 'orderItemProduct' ), 20, 2 );
		// One cart line per part, whatever else (price / weight in the snapshot) changed between two adds.
		add_filter( 'woocommerce_cart_id', array( $this, 'cartId' ), 20, 5 );

		// Add-to-cart form on the catalogue product page.
		add_action( 'msce_catalog_pdp_cart', array( $this, 'renderForm' ), 10, 1 );
	}

	// ------------------------------------------------------------------ lines

	/** Is this cart line a catalogue part? @param array<string,mixed> $line */
	public static function isCatalogLine( array $line ): bool {
		return isset( $line[ self::KEY ] ) && is_array( $line[ self::KEY ] ) && ! empty( $line[ self::KEY ]['sku'] );
	}

	/**
	 * The product object for a snapshot.
	 *
	 * @param array<string,mixed> $snapshot
	 */
	public function product( array $snapshot ): ?\WC_Product {
		if ( ! self::available() ) {
			return null;
		}
		$class = '\MSCE\Storefront\CatalogProduct';

		return $class::from_snapshot( $snapshot, $this->cart->placeholderId() );
	}

	/**
	 * Product object for a cart line / cart-item data array, or null when it is not a catalogue line.
	 *
	 * @param array<string,mixed> $data
	 */
	public function productForData( array $data ): ?\WC_Product {
		return self::isCatalogLine( $data ) ? $this->product( $data[ self::KEY ] ) : null;
	}

	/**
	 * Cart-item data for adding a catalogue part, built SERVER-SIDE from the catalogue (the browser
	 * only sends the part id and quantity; price and identity are never taken from the request).
	 *
	 * @return array<string,mixed>|null null = unknown part or no price (cannot be bought)
	 */
	public function cartData( int $part_id ): ?array {
		if ( ! self::available() || $part_id <= 0 ) {
			return null;
		}
		$row = \MSCE\Storefront\ProductData::by_id( $part_id );
		if ( ! $row || '' === (string) $row['sku'] ) {
			return null;
		}
		$price = \MSCE\Storefront\Pricing::display( $row['regular_price'] ?? null );
		if ( null === $price ) {
			return null;
		}

		$inv = null;
		try {
			if ( class_exists( '\MSCE\Inventory\InventoryCache' ) ) {
				$inv = ( new \MSCE\Inventory\InventoryCache() )->get_or_fetch( (string) $row['sku'], (string) $row['make'] );
			}
		} catch ( \Throwable $e ) {
			$inv = null;
		}

		$class    = '\MSCE\Storefront\CatalogProduct';
		$snapshot = $class::snapshot( $row, \MSCE\Storefront\ProductData::part( $part_id ), $inv );

		$data = array(
			self::KEY          => $snapshot,
			// Rendered by CartLineRenderer / the theme cart (name, price, image) like a runtime line.
			'shub_name'        => $snapshot['title'],
			'shub_price'       => $price,
			'shub_image'       => $snapshot['image'],
			'shub_description' => '',
			// The same part is one cart line (quantities merge); different parts never merge.
			'shub_unique'      => md5( 'msupply|' . $part_id ),
		);
		$data['unique_key'] = $data['shub_unique'];

		return SupplierFlag::stampCartItem( $data, SupplierKey::MSUPPLY );
	}

	// ------------------------------------------------------------------ filters

	/**
	 * @param string              $cart_id
	 * @param int                 $product_id
	 * @param int                 $variation_id
	 * @param mixed               $variation
	 * @param array<string,mixed> $cart_item_data
	 */
	public function cartId( $cart_id, $product_id = 0, $variation_id = 0, $variation = array(), $cart_item_data = array() ) {
		if ( is_array( $cart_item_data ) && self::isCatalogLine( $cart_item_data ) ) {
			return md5( 'msupply|' . (int) $cart_item_data[ self::KEY ]['id'] . '|' . (int) $product_id );
		}

		return $cart_id;
	}

	/**
	 * @param array<string,mixed> $item
	 * @param string              $key
	 * @return array<string,mixed>
	 */
	public function swapData( $item, $key = '' ) {
		if ( is_array( $item ) && self::isCatalogLine( $item ) ) {
			$product = $this->product( $item[ self::KEY ] );
			if ( $product ) {
				$item['data'] = $product;
			}
		}

		return $item;
	}

	/**
	 * Cart restored from the session: bring the snapshot back, refresh the displayed price from the
	 * current markup, and replace the product object.
	 *
	 * @param array<string,mixed> $cart_item
	 * @param array<string,mixed> $values
	 * @return array<string,mixed>
	 */
	public function restoreAndSwap( $cart_item, $values = array() ) {
		if ( ! is_array( $cart_item ) || ! is_array( $values ) || ! isset( $values[ self::KEY ] ) ) {
			return $cart_item;
		}
		$cart_item[ self::KEY ] = $values[ self::KEY ];
		if ( ! self::isCatalogLine( $cart_item ) ) {
			return $cart_item;
		}
		$price = \MSCE\Storefront\Pricing::display( $cart_item[ self::KEY ]['list'] ?? null );
		if ( null !== $price ) {
			$cart_item['shub_price'] = $price;
		}

		return $this->swapData( $cart_item );
	}

	/**
	 * Order line -> product object built from the stored snapshot (placeholder product has no SKU).
	 *
	 * @param \WC_Product|false $product
	 * @param mixed             $item
	 * @return \WC_Product|false
	 */
	public function orderItemProduct( $product, $item = null ) {
		if ( ! $item instanceof \WC_Order_Item_Product ) {
			return $product;
		}
		$raw = $item->get_meta( self::ORDER_META, true );
		if ( '' === $raw || null === $raw ) {
			return $product;
		}
		$snap = is_array( $raw ) ? $raw : json_decode( (string) $raw, true );
		if ( ! is_array( $snap ) || empty( $snap['sku'] ) ) {
			return $product;
		}
		$built = $this->product( $snap );

		return $built ?: $product;
	}

	/**
	 * Copy the snapshot and the identity meta onto the order line (called by CartFlagger).
	 *
	 * @param \WC_Order_Item_Product $item
	 * @param array<string,mixed>    $values cart line
	 */
	public static function stampOrderItem( $item, array $values ): void {
		if ( ! self::isCatalogLine( $values ) ) {
			return;
		}
		$class = '\MSCE\Storefront\CatalogProduct';
		$snap  = $class::clean( $values[ self::KEY ] );

		$item->update_meta_data( self::ORDER_META, wp_json_encode( $snap ) );
		$item->update_meta_data( '_shub_supplier_sku', $snap['sku'] );
		$item->update_meta_data( '_shub_mfg_code', $snap['make'] );
		$item->update_meta_data( '_msce_make', $snap['make'] );
		$item->update_meta_data( '_msce_part_id', (string) $snap['id'] );
		if ( '' !== $snap['base_pn'] ) {
			$item->update_meta_data( '_shub_base_pn', $snap['base_pn'] );
		}
		$name = '' !== $snap['title'] ? $snap['title'] : $snap['sku'];
		if ( is_callable( array( $item, 'set_name' ) ) ) {
			$item->set_name( $name );
		}
		$item->update_meta_data( '_shub_line_name', $name );
	}

	// -------------------------------------------------------------- product page

	/**
	 * Add-to-cart form on the catalogue product page (fired by the MSCE product template).
	 *
	 * @param array<string,mixed> $view product view (id, sku, make, title, in_stock, price)
	 */
	public function renderForm( $view = array() ): void {
		if ( ! is_array( $view ) || empty( $view['id'] ) ) {
			return;
		}
		if ( null === ( $view['price'] ?? null ) ) {
			return; // no price: cannot be bought.
		}

		$buyable = ! empty( $view['in_stock'] );
		if ( ! $buyable ) {
			// Out of stock: still offered when the Backorder module allows this part.
			$class = '\MSCE\Storefront\CatalogProduct';
			try {
				$product = $class::from_snapshot( array( 'id' => (int) $view['id'], 'sku' => (string) ( $view['sku'] ?? '' ), 'make' => (string) ( $view['make'] ?? '' ), 'title' => (string) ( $view['title'] ?? '' ), 'list' => (string) ( $view['product_row']['regular_price'] ?? '' ) ), $this->cart->placeholderId() );
				$buyable = class_exists( '\SupplierHub\Backorder\BackorderPolicy' )
					&& \SupplierHub\Backorder\BackorderPolicy::msupplyBackorderable( $product );
			} catch ( \Throwable $e ) {
				$buyable = false;
			}
		}

		if ( ! $buyable ) {
			echo '<p class="stock out-of-stock">' . esc_html__( 'Out of stock', 'supplier-hub' ) . '</p>';
			return;
		}

		echo '<form class="cart msce-catalog-cart" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( UnifiedCartHandler::ACTION ) . '">';
		wp_nonce_field( UnifiedCartHandler::ACTION );
		echo '<input type="hidden" name="' . esc_attr( self::FORM_FIELD ) . '" value="' . (int) $view['id'] . '">';
		echo '<div class="quantity-wrapper">';
		if ( function_exists( 'woocommerce_quantity_input' ) ) {
			woocommerce_quantity_input( array( 'min_value' => 1, 'input_value' => 1 ) );
		} else {
			echo '<input type="number" class="input-text qty text" name="quantity" value="1" min="1" step="1">';
		}
		echo '<button type="submit" class="single_add_to_cart_button button alt">' . esc_html__( 'Add to cart', 'woocommerce' ) . '</button>';
		echo '</div></form>';
	}
}
