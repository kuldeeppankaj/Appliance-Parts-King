<?php

declare( strict_types=1 );

namespace SupplierHub\Orders;

use SupplierHub\Flag\SupplierFlag;
use SupplierHub\Contracts\SupplierKey;

/**
 * Module 6.1 — scope each supplier plugin's order submission to its OWN lines.
 *
 * Problem: in a mixed cart, the mSupply plugin's submitter loops
 * `$order->get_items()` and submits EVERY line that has a product+SKU — it does
 * not filter to mSupply lines, so it would wrongly submit the Encompass
 * placeholder line to mSupply's API.
 *
 * Fix (no plugin modification): mSupply skips a line when `$item->get_product()`
 * is falsy. `WC_Order_Item_Product::get_product()` runs the core
 * `woocommerce_order_item_product` filter. So, ONLY for the duration of
 * mSupply's submit calls, we hook that filter and return false for any order
 * line NOT flagged `_shub_supplier = msupply`. mSupply then submits only its own
 * lines; outside that window the filter is removed so nothing else is affected.
 *
 * Encompass needs no scoping: its submitter reads its own cart summary and skips
 * rows without an Encompass partNumber/mfgCode (mSupply lines have none), so it
 * is already self-scoped.
 *
 * mSupply submits on BOTH `woocommerce_payment_complete` and
 * `woocommerce_order_status_processing` at priority 20 — we wrap both: add the
 * guard at 19 (before), remove it at 21 (after).
 */
final class OrderScoper {

	/** Whether our line filter is currently active (guards against nesting). */
	private bool $active = false;

	public function register(): void {
		// ORDER-level scoping: around mSupply's submitter (prio 20) on the
		// payment/processing hooks — hides Encompass ORDER lines.
		foreach ( array( 'woocommerce_payment_complete', 'woocommerce_order_status_processing' ) as $hook ) {
			add_action( $hook, array( $this, 'beginScope' ), 19 );
			add_action( $hook, array( $this, 'endScope' ), 21 );
		}

		// CART-level scoping: around mSupply's checkout pre-validation
		// (`pre_validate` on woocommerce_checkout_process, prio 10). mSupply's
		// collect_cart_items_for_msupply() grabs EVERY cart item with a SKU —
		// including the Encompass placeholder line — and tries to reserve it in
		// mSupply's system (fails). We filter the cart to hide Encompass lines
		// for the duration of that validation.
		add_action( 'woocommerce_checkout_process', array( $this, 'beginCartScope' ), 1 );
		add_action( 'woocommerce_checkout_process', array( $this, 'endCartScope' ), 11 );
	}

	/** Whether cart-level Encompass hiding is active. */
	private bool $cartActive = false;

	public function beginCartScope(): void {
		if ( $this->cartActive ) {
			return;
		}
		$this->cartActive = true;
		add_filter( 'woocommerce_cart_contents', array( $this, 'hideEncompassCartLines' ), 99 );
	}

	public function endCartScope(): void {
		if ( ! $this->cartActive ) {
			return;
		}
		remove_filter( 'woocommerce_cart_contents', array( $this, 'hideEncompassCartLines' ), 99 );
		$this->cartActive = false;
	}

	/**
	 * Remove Encompass-flagged lines from the cart contents while mSupply's
	 * pre-validation runs, so mSupply only reserves/validates its own items.
	 *
	 * @param array<string,array<string,mixed>> $contents
	 * @return array<string,array<string,mixed>>
	 */
	public function hideEncompassCartLines( $contents ) {
		if ( ! $this->cartActive || ! is_array( $contents ) ) {
			return $contents;
		}
		foreach ( $contents as $key => $item ) {
			if ( is_array( $item ) && SupplierKey::ENCOMPASS === SupplierFlag::fromCartItem( $item ) ) {
				unset( $contents[ $key ] );
			}
		}
		return $contents;
	}

	public function beginScope(): void {
		if ( $this->active ) {
			return;
		}
		$this->active = true;
		add_filter( 'woocommerce_order_item_product', array( $this, 'hideNonMsupplyLine' ), 99, 2 );
	}

	public function endScope(): void {
		if ( ! $this->active ) {
			return;
		}
		remove_filter( 'woocommerce_order_item_product', array( $this, 'hideNonMsupplyLine' ), 99 );
		$this->active = false;
	}

	/**
	 * Hide ENCOMPASS-flagged lines from mSupply's submitter (return false so
	 * mSupply skips them). mSupply lines AND unflagged lines pass through
	 * untouched — the latter is important so a pure/legacy mSupply order (placed
	 * without the Hub flag, e.g. an admin order) still submits normally.
	 *
	 * @param \WC_Product|false                     $product The line's product.
	 * @param \WC_Order_Item_Product|\WC_Order_Item $item    The order line item.
	 * @return \WC_Product|false
	 */
	public function hideNonMsupplyLine( $product, $item ) {
		if ( ! $this->active ) {
			return $product;
		}
		if ( ! $item instanceof \WC_Order_Item ) {
			return $product;
		}

		$flag = SupplierFlag::fromOrderItem( $item );

		if ( defined( 'SUPPLIER_HUB_DEBUG_ORDERS' ) && SUPPLIER_HUB_DEBUG_ORDERS && function_exists( 'error_log' ) ) {
			$name = method_exists( $item, 'get_name' ) ? $item->get_name() : '';
			$sku  = ( $product && method_exists( $product, 'get_sku' ) ) ? $product->get_sku() : '';
			error_log( sprintf(
				'[shub-order] OrderScoper: line "%s" sku=%s flag=%s -> %s',
				$name,
				$sku,
				$flag ? $flag->value : '(none)',
				SupplierKey::ENCOMPASS === $flag ? 'HIDDEN from mSupply' : 'passed to mSupply'
			) );
		}

		// Only explicitly-Encompass lines are hidden from mSupply. Everything
		// else (mSupply-flagged OR unflagged) passes through.
		if ( SupplierKey::ENCOMPASS === $flag ) {
			return false;
		}

		return $product;
	}
}
