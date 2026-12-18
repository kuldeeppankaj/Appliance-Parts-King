<?php

declare( strict_types=1 );

namespace SupplierHub\Backorder;

/**
 * Backorder cart handling — core WooCommerce hooks only (no edits to
 * UnifiedCartHandler / CartFlagger / the mSupply plugin).
 *
 *  1. stampCartItem      flags a line `shub_backorder` when the part is genuinely
 *                        out of stock and backorder is allowed (re-checked
 *                        server-side — a posted flag alone is never trusted).
 *  2. restoreFromSession keeps the flag across cart reloads.
 *  3. carryToOrderLine   copies it to the order line (`_shub_backorder` hidden +
 *                        a customer-visible "Backorder" line meta).
 *  4. markOrder          order-level meta + order note.
 *
 * mSupply native products are out of stock as far as WooCommerce is concerned
 * (and the mSupply plugin keeps re-asserting that), so for mSupply ONLY we
 * answer "in stock / backorders allowed" via filters that are strictly scoped to
 * the single product page, the add-to-cart request, the cart and the checkout —
 * never shop loops, search or sorting. The mSupply stock validator would still
 * reject such a line, so it is hidden from that one validator only (priority
 * window below); the order-submission steps still see and place it.
 */
final class BackorderCart {

	public const KEY          = 'shub_backorder';
	public const KEY_SUPPLIER = 'shub_backorder_supplier';
	public const KEY_ETA      = 'shub_backorder_eta';

	/** While true, backorder lines are hidden from woocommerce_get_cart_contents. */
	private bool $hideWindow = false;

	public function register(): void {
		add_filter( 'woocommerce_add_cart_item_data', array( $this, 'stampCartItem' ), 30, 3 );
		add_filter( 'woocommerce_get_cart_item_from_session', array( $this, 'restoreFromSession' ), 30, 3 );
		add_action( 'woocommerce_checkout_create_order_line_item', array( $this, 'carryToOrderLine' ), 30, 4 );
		add_action( 'woocommerce_checkout_order_processed', array( $this, 'markOrder' ), 100, 3 );

		if ( BackorderConfig::msupplyEnabled() ) {
			// Scoped stock answers for mSupply native products (priority below the
			// Hub's placeholder-only filters at 99).
			add_filter( 'woocommerce_product_is_in_stock', array( $this, 'scopedInStock' ), 98, 2 );
			add_filter( 'woocommerce_product_backorders_allowed', array( $this, 'scopedBackordersAllowed' ), 98, 3 );

			// Hide backorder lines from mSupply's CheckoutValidator ONLY: it runs at
			// priority 5 on these hooks and soft_validate_cart at 20 on before_cart.
			foreach ( array( 'woocommerce_before_checkout_process', 'woocommerce_checkout_process' ) as $hook ) {
				add_action( $hook, array( $this, 'openWindow' ), 4 );
				add_action( $hook, array( $this, 'closeWindow' ), 6 );
			}
			add_action( 'woocommerce_before_cart', array( $this, 'openWindow' ), 19 );
			add_action( 'woocommerce_before_cart', array( $this, 'closeWindow' ), 21 );
		}

		// Same trick for the Hub's own CheckoutLocationValidator ("out of stock for
		// your delivery address"), priority 20 on woocommerce_after_checkout_validation:
		// backorder lines are not subject to that stock-by-address check; every other
		// line is validated exactly as before. Harmless when that feature is off.
		add_action( 'woocommerce_after_checkout_validation', array( $this, 'openWindow' ), 19 );
		add_action( 'woocommerce_after_checkout_validation', array( $this, 'closeWindow' ), 21 );

		// NOTE: WooCommerce's filter is `woocommerce_get_cart_contents` (applied inside
		// WC_Cart::get_cart_contents(), which get_cart() uses). `woocommerce_cart_contents`
		// is not a WooCommerce filter and would never fire.
		add_filter( 'woocommerce_get_cart_contents', array( $this, 'hideBackorderLines' ), 20 );
	}

	/**
	 * Is this cart line a backorder line?
	 *
	 *  - flagged at add-to-cart (Encompass opt-in form / mSupply add), OR
	 *  - $evaluate (cart / checkout context only): an mSupply line that is out of
	 *    stock RIGHT NOW per live inventory, even if it was added while in stock —
	 *    so a stale line never blocks checkout.
	 *
	 * @param array<string,mixed> $line
	 */
	public static function isBackorderLine( array $line, bool $evaluate = false ): bool {
		if ( ! empty( $line[ self::KEY ] ) ) {
			return true;
		}
		if ( ! $evaluate || ! BackorderConfig::msupplyEnabled() ) {
			return false;
		}

		$product = $line['data'] ?? null;

		return $product instanceof \WC_Product && BackorderPolicy::msupplyBackorderable( $product );
	}

	/** True on the cart / checkout pages and their AJAX / process requests. */
	public static function inCartContext(): bool {
		return ( function_exists( 'is_cart' ) && is_cart() ) || ( function_exists( 'is_checkout' ) && is_checkout() );
	}

	/* ------------------------------------------------------------------ */
	/* Cart item                                                           */
	/* ------------------------------------------------------------------ */

	/**
	 * @param mixed $data
	 * @param mixed $product_id
	 * @param mixed $variation_id
	 * @return mixed
	 */
	public function stampCartItem( $data, $product_id = 0, $variation_id = 0 ) {
		if ( ! is_array( $data ) || ! empty( $data[ self::KEY ] ) ) {
			return $data;
		}

		// Encompass runtime line (placeholder product + custom_meta identity).
		$meta = isset( $data['custom_meta'] ) && is_array( $data['custom_meta'] ) ? $data['custom_meta'] : array();
		if ( ! empty( $meta['basePN'] ) && ! empty( $meta['mfgCode'] ) ) {
			// Customer must opt in explicitly via the PDP backorder form (the Hub
			// add-to-cart handler has already verified the nonce).
			if ( ! BackorderConfig::encompassEnabled() || empty( $_POST['shub_backorder'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
				return $data;
			}
			if ( ! BackorderPolicy::encompassBackorderable( (string) $meta['basePN'], (string) $meta['mfgCode'], (string) ( $meta['product_id'] ?? '' ) ) ) {
				return $data;
			}

			$data[ self::KEY ]          = 1;
			$data[ self::KEY_SUPPLIER ] = 'encompass';
			$data[ self::KEY_ETA ]      = isset( $_POST['shub_eta'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['shub_eta'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing

			return $data;
		}

		// mSupply part: a catalogue part (product object built from the cart-item snapshot) or a native product.
		if ( BackorderConfig::msupplyEnabled() && function_exists( 'wc_get_product' ) ) {
			$product = null;
			if ( \SupplierHub\Cart\CatalogLine::isCatalogLine( $data ) && class_exists( '\MSCE\Storefront\CatalogProduct' ) ) {
				$cp      = '\MSCE\Storefront\CatalogProduct';
				$product = $cp::from_snapshot( $data[ \SupplierHub\Cart\CatalogLine::KEY ], (int) $product_id );
			} else {
				$product = wc_get_product( (int) $product_id );
			}
			if ( $product && BackorderPolicy::msupplyBackorderable( $product ) ) {
				$data[ self::KEY ]          = 1;
				$data[ self::KEY_SUPPLIER ] = 'msupply';
			}
		}

		return $data;
	}

	/**
	 * @param array<string,mixed> $item
	 * @param array<string,mixed> $values
	 * @return array<string,mixed>
	 */
	public function restoreFromSession( $item, $values = array(), $key = '' ) {
		if ( ! is_array( $item ) || ! is_array( $values ) ) {
			return $item;
		}
		foreach ( array( self::KEY, self::KEY_SUPPLIER, self::KEY_ETA ) as $k ) {
			if ( isset( $values[ $k ] ) ) {
				$item[ $k ] = $values[ $k ];
			}
		}

		return $item;
	}

	/**
	 * @param \WC_Order_Item_Product $item
	 * @param string                 $cart_item_key
	 * @param array<string,mixed>    $values
	 * @param \WC_Order              $order
	 */
	public function carryToOrderLine( $item, $cart_item_key = '', $values = array(), $order = null ): void {
		// Runs during checkout (cart context), so unflagged lines that are out of
		// stock right now are evaluated too (mSupply) and stamped as backorder.
		if ( ! $item instanceof \WC_Order_Item || ! is_array( $values ) || ! self::isBackorderLine( $values, true ) ) {
			return;
		}

		$supplier = (string) ( $values[ self::KEY_SUPPLIER ] ?? '' );
		if ( '' === $supplier ) {
			$supplier = 'msupply'; // only mSupply lines are flagged by live evaluation.
		}
		$eta      = (string) ( $values[ self::KEY_ETA ] ?? '' );

		$item->add_meta_data( BackorderState::LINE_META, '1', true );
		$item->add_meta_data( '_shub_backorder_supplier', $supplier, true );

		// Customer-visible (no underscore): shows on the thank-you page, in My
		// Account and anywhere item meta is printed.
		$text = __( 'Ships once item is in stock', 'supplier-hub' );
		if ( '' !== $eta ) {
			/* translators: %s: estimated ship date */
			$text .= ' ' . sprintf( __( '(est. %s)', 'supplier-hub' ), $eta );
		}
		$item->add_meta_data( __( 'Backorder', 'supplier-hub' ), $text, true );
	}

	/**
	 * @param int                $order_id
	 * @param array<string,mixed>|null $posted
	 * @param \WC_Order|null     $order
	 */
	public function markOrder( $order_id, $posted = null, $order = null ): void {
		if ( ! $order instanceof \WC_Order && function_exists( 'wc_get_order' ) ) {
			$order = wc_get_order( (int) $order_id );
		}
		if ( ! $order instanceof \WC_Order ) {
			return;
		}

		$suppliers = array();
		foreach ( $order->get_items() as $line ) {
			if ( '1' === (string) $line->get_meta( BackorderState::LINE_META ) ) {
				$s                  = (string) $line->get_meta( '_shub_backorder_supplier' );
				$suppliers[ '' !== $s ? $s : 'unknown' ] = true;
			}
		}
		if ( empty( $suppliers ) ) {
			return;
		}

		$order->update_meta_data( BackorderState::ORDER_META, '1' );
		$order->update_meta_data( BackorderState::ORDER_SUPPLIERS, array_keys( $suppliers ) );
		$order->add_order_note(
			sprintf(
				/* translators: %s: comma-separated supplier names */
				__( 'Backorder placed with: %s. Item(s) will ship once in stock.', 'supplier-hub' ),
				implode( ', ', array_keys( $suppliers ) )
			)
		);
		$order->save();

		BackorderConfig::debug( sprintf( 'order #%d marked backorder suppliers=%s', $order->get_id(), implode( ',', array_keys( $suppliers ) ) ) );
	}

	/* ------------------------------------------------------------------ */
	/* mSupply scoped stock answers                                        */
	/* ------------------------------------------------------------------ */

	/**
	 * @param bool        $in_stock
	 * @param \WC_Product $product
	 */
	public function scopedInStock( $in_stock, $product = null ) {
		if ( $in_stock || ! $product instanceof \WC_Product ) {
			return $in_stock;
		}

		return ( $this->inScope( $product ) && BackorderPolicy::msupplyBackorderable( $product ) ) ? true : $in_stock;
	}

	/**
	 * @param bool        $allowed
	 * @param int         $product_id
	 * @param \WC_Product $product
	 */
	public function scopedBackordersAllowed( $allowed, $product_id = 0, $product = null ) {
		if ( $allowed || ! $product instanceof \WC_Product ) {
			return $allowed;
		}

		return ( $this->inScope( $product ) && BackorderPolicy::msupplyBackorderable( $product ) ) ? true : $allowed;
	}

	/**
	 * Only the single product page of THIS product, its add-to-cart request, or
	 * the cart/checkout that already holds it. Shop loops, search results and
	 * related-product tiles are never in scope, so their "Sold Out" state and the
	 * in-stock-first ordering are untouched.
	 */
	private function inScope( \WC_Product $product ): bool {
		$id = $product->get_id();

		// Add-to-cart request (runs before the main query exists).
		if ( isset( $_REQUEST['add-to-cart'] ) && (int) $_REQUEST['add-to-cart'] === $id ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return true;
		}
		if ( isset( $_REQUEST['wc-ajax'], $_REQUEST['product_id'] ) && 'add_to_cart' === $_REQUEST['wc-ajax'] && (int) $_REQUEST['product_id'] === $id ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return true;
		}

		if ( function_exists( 'is_product' ) && is_product() && (int) get_queried_object_id() === $id ) {
			return true;
		}

		$onCartPage = ( function_exists( 'is_cart' ) && is_cart() ) || ( function_exists( 'is_checkout' ) && is_checkout() );

		return $onCartPage && $this->cartHolds( $id );
	}

	private function cartHolds( int $product_id ): bool {
		if ( ! function_exists( 'WC' ) || null === WC()->cart ) {
			return false;
		}
		foreach ( WC()->cart->get_cart_contents() as $line ) {
			if ( is_array( $line ) && (int) ( $line['product_id'] ?? 0 ) === $product_id ) {
				return true;
			}
		}

		return false;
	}

	/* ------------------------------------------------------------------ */
	/* Validator window                                                    */
	/* ------------------------------------------------------------------ */

	public function openWindow(): void {
		$this->hideWindow = true;
	}

	public function closeWindow(): void {
		$this->hideWindow = false;
	}

	/**
	 * @param mixed $contents
	 * @return mixed
	 */
	public function hideBackorderLines( $contents ) {
		if ( ! $this->hideWindow || ! is_array( $contents ) ) {
			return $contents;
		}
		foreach ( $contents as $key => $line ) {
			// The window only ever opens on cart / checkout hooks, so evaluating
			// live stock for unflagged mSupply lines here is in scope.
			if ( is_array( $line ) && self::isBackorderLine( $line, true ) ) {
				unset( $contents[ $key ] );
			}
		}

		return $contents;
	}
}
