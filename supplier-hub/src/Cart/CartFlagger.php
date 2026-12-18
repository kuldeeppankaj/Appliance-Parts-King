<?php

declare( strict_types=1 );

namespace SupplierHub\Cart;

use SupplierHub\Contracts\SupplierKey;
use SupplierHub\Flag\SupplierFlag;
use WC_Order;
use WC_Order_Item_Product;

/**
 * Stamps the supplier flag on EVERY cart line and carries it through to the
 * order (SOW Module 4).
 *
 * Neither supplier plugin records an explicit supplier today (mSupply lines are
 * WC products; Encompass lines ride a placeholder product with custom_meta).
 * This flagger hooks the standard WooCommerce cart/checkout filters — without
 * modifying either plugin — to guarantee one uniform, queryable marker:
 *
 *   cart item          -> _shub_supplier   (single supplier)
 *   order line item    -> _shub_supplier   (single supplier)
 *   order (whole)      -> _shub_suppliers  (set of suppliers involved)
 *
 * Supplier detection:
 *   - Encompass: the added cart-item data carries custom_meta (basePN/mfgCode)
 *     and rides the Encompass placeholder product id.
 *   - mSupply:   a native WC product whose SKU maps to an mSupply part
 *     (identified by the _msce_make meta on the product).
 */
final class CartFlagger {

	public function register(): void {
		add_filter( 'woocommerce_add_cart_item_data', array( $this, 'stampOnAdd' ), 20, 3 );
		add_filter( 'woocommerce_get_cart_item_from_session', array( $this, 'restoreFromSession' ), 20, 2 );
		add_action( 'woocommerce_checkout_create_order_line_item', array( $this, 'carryToOrderLine' ), 20, 4 );
		add_action( 'woocommerce_checkout_create_order', array( $this, 'stampOrderSet' ), 25, 2 );

		// Display the REAL Encompass part name on the order (thank-you page,
		// order-edit screen, emails) instead of the shared "Encompass Placeholder
		// product". Safety net that also fixes orders placed before the name was
		// stored on the line; reads the stored name / SKU meta.
		add_filter( 'woocommerce_order_item_name', array( $this, 'orderItemName' ), 10, 2 );
	}

	/**
	 * Replace the placeholder product name with the real Encompass part name on
	 * order-item display. mSupply lines (real WC products) are left untouched.
	 *
	 * @param string        $name The (possibly linked) item name HTML.
	 * @param \WC_Order_Item $item
	 * @return string
	 */
	public function orderItemName( $name, $item ) {
		if ( ! $item instanceof \WC_Order_Item ) {
			return $name;
		}
		// Only touch Encompass lines.
		if ( SupplierKey::ENCOMPASS !== SupplierFlag::fromOrderItem( $item ) ) {
			return $name;
		}

		// Prefer the stored display name; else fall back to the item's own name if
		// it isn't the placeholder; else the supplier SKU.
		$real = (string) $item->get_meta( '_shub_line_name', true );
		if ( '' === $real ) {
			$current = method_exists( $item, 'get_name' ) ? (string) $item->get_name() : '';
			if ( '' !== $current && false === stripos( $current, 'placeholder' ) ) {
				return $name; // already a real name.
			}
			$real = (string) $item->get_meta( '_shub_supplier_sku', true );
		}

		return '' !== $real ? esc_html( $real ) : $name;
	}

	/**
	 * Stamp the flag when an item is added to the cart.
	 *
	 * @param array<string,mixed> $cart_item_data
	 * @param int                 $product_id
	 * @param int                 $variation_id
	 * @return array<string,mixed>
	 */
	public function stampOnAdd( array $cart_item_data, int $product_id, int $variation_id = 0 ): array {
		// Already flagged (e.g. our own PDP set it) — leave as-is.
		if ( isset( $cart_item_data[ SupplierFlag::META_LINE ] ) ) {
			return $cart_item_data;
		}

		$supplier = $this->detect( $cart_item_data, $product_id );
		if ( null !== $supplier ) {
			$cart_item_data = SupplierFlag::stampCartItem( $cart_item_data, $supplier );
		}

		return $cart_item_data;
	}

	/**
	 * Restore the supplier flag AND all runtime-line meta on cart reload from
	 * session. WooCommerce only re-populates the built-in cart-item keys on
	 * load; any custom keys (our flag + the runtime display/identity data) must
	 * be copied back here, or runtime (Encompass) lines lose their name/price/
	 * image and can no longer be told apart — which makes a second runtime part
	 * appear to "not add" (its distinguishing data is gone on reload).
	 *
	 * @param array<string,mixed> $cart_item
	 * @param array<string,mixed> $values
	 * @return array<string,mixed>
	 */
	public function restoreFromSession( array $cart_item, array $values ): array {
		$keys = array(
			SupplierFlag::META_LINE,
			'shub_name',
			'shub_price',
			'shub_image',
			'shub_description',
			'shub_symptom',
			'shub_symptom_id',
			'shub_unique',
			'unique_key',
			'custom_meta',
			// mSupply part served from the MSCE catalogue (snapshot of the part).
			CatalogLine::KEY,
			// Legacy Encompass-plugin keys (in case such items exist).
			'custom_name',
			'custom_price',
			'custom_image',
			'custom_description',
			'custom_symptom',
			'custom_symptom_id',
		);

		foreach ( $keys as $k ) {
			if ( array_key_exists( $k, $values ) ) {
				$cart_item[ $k ] = $values[ $k ];
			}
		}

		return $cart_item;
	}

	/**
	 * Copy the flag (and key identity meta) from the cart line onto the order line.
	 *
	 * @param WC_Order_Item_Product $item
	 * @param string                $cart_item_key
	 * @param array<string,mixed>   $values
	 * @param WC_Order              $order
	 */
	public function carryToOrderLine( $item, $cart_item_key, $values, $order ): void {
		$supplier = SupplierFlag::fromCartItem( $values );
		if ( null === $supplier ) {
			$supplier = $this->detect( $values, (int) ( $values['product_id'] ?? 0 ) );
		}
		if ( null === $supplier ) {
			return;
		}

		SupplierFlag::stampOrderItem( $item, $supplier );

		// Persist identity meta so order splitting (Phase 6) and CRM have it,
		// regardless of which supplier the line came from.
		if ( SupplierKey::ENCOMPASS === $supplier ) {
			// Encompass: identity lives in the cart line's custom_meta.
			$meta = is_array( $values['custom_meta'] ?? null ) ? $values['custom_meta'] : array();
			if ( ! empty( $meta['basePN'] ) ) {
				$item->update_meta_data( '_shub_base_pn', (string) $meta['basePN'] );
			}
			if ( ! empty( $meta['mfgCode'] ) ) {
				$item->update_meta_data( '_shub_mfg_code', (string) $meta['mfgCode'] );
			}
			if ( ! empty( $meta['product_id'] ) ) {
				$item->update_meta_data( '_shub_supplier_sku', (string) $meta['product_id'] );
			}

			// Encompass parts ride the shared placeholder WC product, so the order
			// line's name defaults to "Encompass Placeholder product". Set the REAL
			// part name on the order line (and keep it in meta) so the thank-you
			// page, order-edit screen, and emails/CRM show the actual product.
			$line_name = (string) ( $values['shub_name'] ?? ( $values['custom_name'] ?? ( $meta['title'] ?? '' ) ) );
			$line_name = trim( $line_name );
			if ( '' !== $line_name && is_callable( array( $item, 'set_name' ) ) ) {
				$item->set_name( $line_name );
				$item->update_meta_data( '_shub_line_name', $line_name );
			}
			// Symptom id feeds the Encompass createOrder payload (symptomID).
			$symptom_id = $meta['symptom_id'] ?? ( $values['shub_symptom_id'] ?? '' );
			if ( '' !== (string) $symptom_id ) {
				$item->update_meta_data( '_shub_symptom_id', (string) $symptom_id );
			}
		} elseif ( CatalogLine::isCatalogLine( $values ) ) {
			// mSupply part from the MSCE catalogue (no WC product): identity, name and the
			// part snapshot come from the cart line.
			CatalogLine::stampOrderItem( $item, $values );
		} else {
			// mSupply: a native WC product — capture its SKU + MAKE so order
			// splitting/CRM can identify the supplier part without custom_meta.
			$this->stampMSupplyIdentity( $item, $values );
		}
	}

	/**
	 * Capture mSupply line identity (SKU + MAKE) from its WC product.
	 *
	 * @param WC_Order_Item_Product $item
	 * @param array<string,mixed>   $values Cart item values.
	 */
	private function stampMSupplyIdentity( $item, array $values ): void {
		$product = null;
		if ( is_callable( array( $item, 'get_product' ) ) ) {
			$product = $item->get_product();
		}

		$sku  = '';
		$make = '';
		if ( $product ) {
			$sku  = (string) $product->get_sku();
			$make = (string) $product->get_meta( '_msce_make', true );
		}

		// Fallbacks from the WC product id on the cart line.
		if ( ( '' === $sku || '' === $make ) && ! empty( $values['product_id'] ) && function_exists( 'get_post_meta' ) ) {
			$pid = (int) $values['product_id'];
			if ( '' === $make ) {
				$make = (string) get_post_meta( $pid, '_msce_make', true );
			}
			if ( '' === $sku && function_exists( 'wc_get_product' ) ) {
				$p = wc_get_product( $pid );
				$sku = $p ? (string) $p->get_sku() : '';
			}
		}

		if ( '' !== $sku ) {
			$item->update_meta_data( '_shub_supplier_sku', $sku );
		}
		if ( '' !== $make ) {
			$item->update_meta_data( '_shub_mfg_code', $make );
		}
	}

	/**
	 * Compute and stamp the order-level supplier set from its line items.
	 *
	 * @param WC_Order            $order
	 * @param array<string,mixed> $data
	 */
	public function stampOrderSet( $order, $data = array() ): void {
		if ( $order instanceof WC_Order ) {
			SupplierFlag::syncOrderSet( $order );
		}
	}

	/**
	 * Detect which supplier a cart line belongs to.
	 *
	 * @param array<string,mixed> $cart_item_data
	 */
	private function detect( array $cart_item_data, int $product_id ): ?SupplierKey {
		// mSupply FIRST: a real WooCommerce product carrying the _msce_make meta is
		// authoritatively an mSupply line, and mSupply is the primary supplier for a
		// part carried by both (matches the unified-search merge rule). This MUST be
		// checked before the Encompass custom_meta test, because a merged product's
		// cart line can carry Encompass basePN/mfgCode in custom_meta even though the
		// clicked product is the native mSupply WC product — detecting it as
		// Encompass here would mis-route the whole line (wrong flag, mSupply never
		// submits, no order number). A concrete WC product id with _msce_make wins.
		if ( $product_id > 0 && function_exists( 'get_post_meta' ) ) {
			$make = get_post_meta( $product_id, '_msce_make', true );
			if ( '' !== (string) $make ) {
				return SupplierKey::MSUPPLY;
			}
		}

		// Encompass: a RUNTIME line (no real WC product of its own) carrying
		// custom_meta with basePN/mfgCode, or the legacy custom_name/custom_price.
		$meta = $cart_item_data['custom_meta'] ?? null;
		if ( is_array( $meta ) && ( ! empty( $meta['basePN'] ) || ! empty( $meta['mfgCode'] ) ) ) {
			return SupplierKey::ENCOMPASS;
		}
		if ( isset( $cart_item_data['custom_name'] ) || isset( $cart_item_data['custom_price'] ) ) {
			return SupplierKey::ENCOMPASS;
		}

		/**
		 * Let integrations override supplier detection for edge cases.
		 *
		 * @param SupplierKey|null    $supplier
		 * @param array<string,mixed> $cart_item_data
		 * @param int                 $product_id
		 */
		return apply_filters( 'supplier_hub_detect_cart_supplier', null, $cart_item_data, $product_id );
	}
}
