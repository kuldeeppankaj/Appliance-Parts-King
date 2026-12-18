<?php

declare( strict_types=1 );

namespace SupplierHub\Cart;

use SupplierHub\Flag\SupplierFlag;
use SupplierHub\Contracts\SupplierKey;
use WC_Order;

/**
 * Wires the unified cart layer (SOW Module 4): the cart flagger plus admin
 * visibility of the supplier flag on the WooCommerce Orders list.
 */
final class CartModule {

	public function __construct(
		private readonly CartFlagger $flagger,
		private readonly UnifiedCartHandler $addToCart,
		private readonly CartLineRenderer $lineRenderer,
	) {}

	public function register(): void {
		$this->flagger->register();
		$this->addToCart->register();
		// mSupply parts served from the MSCE catalogue (product object, order line, product-page form).
		$this->addToCart->catalog()->register();
		$this->lineRenderer->register();
		// Cart page: classic cart (real part names, images, Part #) instead of the Cart block.
		( new ClassicCartPage() )->register();

		if ( is_admin() ) {
			$this->registerAdminColumn();
			// Per-line supplier flag on the order-detail admin screen only.
			// woocommerce_after_order_itemmeta fires exclusively in wp-admin, so
			// this is never shown to customers.
			add_action( 'woocommerce_after_order_itemmeta', array( $this, 'renderLineSupplier' ), 10, 3 );
		}
	}

	/**
	 * Add a "Supplier(s)" column to the WooCommerce Orders list (HPOS + legacy).
	 */
	private function registerAdminColumn(): void {
		// HPOS orders screen.
		add_filter( 'woocommerce_shop_order_list_table_columns', array( $this, 'addColumn' ), 20 );
		add_action( 'woocommerce_shop_order_list_table_custom_column', array( $this, 'renderColumnHpos' ), 20, 2 );

		// Legacy post-based orders screen.
		add_filter( 'manage_edit-shop_order_columns', array( $this, 'addColumn' ), 20 );
		add_action( 'manage_shop_order_posts_custom_column', array( $this, 'renderColumnLegacy' ), 20, 2 );
	}

	/**
	 * @param array<string,string> $columns
	 * @return array<string,string>
	 */
	public function addColumn( array $columns ): array {
		$new = array();
		foreach ( $columns as $key => $label ) {
			$new[ $key ] = $label;
			if ( 'order_status' === $key ) {
				$new['shub_supplier'] = __( 'Supplier(s)', 'supplier-hub' );
			}
		}
		if ( ! isset( $new['shub_supplier'] ) ) {
			$new['shub_supplier'] = __( 'Supplier(s)', 'supplier-hub' );
		}

		return $new;
	}

	/**
	 * HPOS render: second arg is the WC_Order.
	 *
	 * @param string        $column
	 * @param WC_Order|mixed $order
	 */
	public function renderColumnHpos( $column, $order ): void {
		if ( 'shub_supplier' === $column && $order instanceof WC_Order ) {
			echo esc_html( $this->badge( $order ) );
		}
	}

	/**
	 * Legacy render: second arg is the post ID.
	 *
	 * @param string $column
	 * @param int    $post_id
	 */
	public function renderColumnLegacy( $column, $post_id ): void {
		if ( 'shub_supplier' !== $column ) {
			return;
		}
		$order = wc_get_order( $post_id );
		if ( $order instanceof WC_Order ) {
			echo esc_html( $this->badge( $order ) );
		}
	}

	/**
	 * Render the supplier flag under a line item on the ADMIN order-detail
	 * screen. Admin-only (this hook does not fire on the customer order view).
	 *
	 * @param int          $item_id
	 * @param \WC_Order_Item $item
	 * @param \WC_Product|mixed $product
	 */
	public function renderLineSupplier( $item_id, $item, $product = null ): void {
		if ( ! $item instanceof \WC_Order_Item ) {
			return;
		}

		$supplier = SupplierFlag::fromOrderItem( $item );
		if ( null === $supplier ) {
			return;
		}

		$sku = (string) $item->get_meta( '_shub_supplier_sku', true );

		echo '<div class="shub-line-supplier" style="margin-top:6px;font-size:12px;color:#555;">';
		echo '<strong>' . esc_html__( 'Supplier:', 'supplier-hub' ) . '</strong> ';
		echo '<span style="display:inline-block;padding:1px 8px;border-radius:3px;background:#eef;color:#334;">'
			. esc_html( $supplier->label() ) . '</span>';
		if ( '' !== $sku ) {
			echo ' <span style="color:#888;">(' . esc_html( $sku ) . ')</span>';
		}
		echo '</div>';
	}

	private function badge( WC_Order $order ): string {
		$suppliers = SupplierFlag::orderSuppliers( $order );
		if ( empty( $suppliers ) ) {
			return '—';
		}

		$labels = array_map( static fn ( SupplierKey $k ): string => $k->label(), $suppliers );

		return count( $labels ) > 1
			? implode( ' + ', $labels ) . ' (split)'
			: $labels[0];
	}
}
