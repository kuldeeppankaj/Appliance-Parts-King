<?php

declare( strict_types=1 );

namespace SupplierHub\Flag;

use SupplierHub\Contracts\SupplierKey;
use WC_Order;
use WC_Order_Item;

/**
 * The supplier flag: the single, uniform marker of "which supplier owns this?".
 *
 * Neither supplier plugin stores an explicit supplier field today (mSupply
 * lines are WC products; Encompass lines ride a placeholder product), so once
 * both live in one cart/order the signal is ambiguous. This helper makes
 * ownership explicit and queryable at every level, all under the `_shub_*`
 * namespace so it coexists with `_msce_*` / Encompass `custom_meta`.
 *
 * Levels (see implementation approach doc §3a):
 *  - cart item   → META_LINE          (single supplier)
 *  - order line  → META_LINE          (single supplier)
 *  - order-wide  → META_ORDER_SET     (array of suppliers involved)
 *  - split refs  → META_ORDER_REFS    (per-supplier ref + status)
 *
 * Read/write here is centralized so cart, splitting, CRM, status sync, admin
 * columns, and returns all key off one implementation.
 */
final class SupplierFlag {

	/** Line-level flag (cart item data key AND order-item meta key). */
	public const META_LINE = '_shub_supplier';

	/** Order-level set of suppliers involved, e.g. ['msupply','encompass']. */
	public const META_ORDER_SET = '_shub_suppliers';

	/** Order-level per-supplier order references + status. */
	public const META_ORDER_REFS = '_shub_supplier_orders';

	/*
	|----------------------------------------------------------------------
	| Line level (cart items & order items)
	|----------------------------------------------------------------------
	*/

	/**
	 * Read the flag from a WooCommerce cart item array.
	 *
	 * @param array<string, mixed> $cart_item
	 */
	public static function fromCartItem( array $cart_item ): ?SupplierKey {
		$value = $cart_item[ self::META_LINE ] ?? null;

		return SupplierKey::tryFromValue( is_string( $value ) ? $value : null );
	}

	/**
	 * Stamp the flag onto cart item data (call inside add-to-cart handling).
	 *
	 * @param array<string, mixed> $cart_item_data
	 * @return array<string, mixed>
	 */
	public static function stampCartItem( array $cart_item_data, SupplierKey $supplier ): array {
		$cart_item_data[ self::META_LINE ] = $supplier->value;

		return $cart_item_data;
	}

	/**
	 * Read the flag from a saved order line item.
	 */
	public static function fromOrderItem( WC_Order_Item $item ): ?SupplierKey {
		$value = $item->get_meta( self::META_LINE, true );

		return SupplierKey::tryFromValue( is_string( $value ) && '' !== $value ? $value : null );
	}

	/**
	 * Persist the flag onto an order line item (does not save the item itself).
	 */
	public static function stampOrderItem( WC_Order_Item $item, SupplierKey $supplier ): void {
		$item->update_meta_data( self::META_LINE, $supplier->value );
	}

	/*
	|----------------------------------------------------------------------
	| Order level
	|----------------------------------------------------------------------
	*/

	/**
	 * The set of suppliers involved in an order.
	 *
	 * @return SupplierKey[]
	 */
	public static function orderSuppliers( WC_Order $order ): array {
		$stored = $order->get_meta( self::META_ORDER_SET, true );
		$values = is_array( $stored ) ? $stored : array();

		$keys = array();
		foreach ( $values as $value ) {
			$key = SupplierKey::tryFromValue( is_string( $value ) ? $value : null );
			if ( null !== $key ) {
				$keys[] = $key;
			}
		}

		return $keys;
	}

	/**
	 * Compute and persist the order-level supplier set from its line items.
	 * Returns the distinct suppliers found.
	 *
	 * @return SupplierKey[]
	 */
	public static function syncOrderSet( WC_Order $order ): array {
		$found = array();
		foreach ( $order->get_items() as $item ) {
			if ( ! $item instanceof WC_Order_Item ) {
				continue;
			}
			$key = self::fromOrderItem( $item );
			if ( null !== $key ) {
				$found[ $key->value ] = $key;
			}
		}

		$order->update_meta_data( self::META_ORDER_SET, array_keys( $found ) );

		return array_values( $found );
	}

	public static function isMixed( WC_Order $order ): bool {
		return count( self::orderSuppliers( $order ) ) > 1;
	}

	/**
	 * Record a supplier's order reference + status on the WC order.
	 *
	 * @param array<string, mixed> $extra Optional extra fields to store.
	 */
	public static function recordSupplierOrder(
		WC_Order $order,
		SupplierKey $supplier,
		?string $reference,
		string $status,
		array $extra = array()
	): void {
		$refs = $order->get_meta( self::META_ORDER_REFS, true );
		$refs = is_array( $refs ) ? $refs : array();

		$refs[ $supplier->value ] = array_merge(
			array(
				'reference' => $reference,
				'status'    => $status,
			),
			$extra
		);

		$order->update_meta_data( self::META_ORDER_REFS, $refs );
	}

	/**
	 * Read the recorded per-supplier order references.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function supplierOrders( WC_Order $order ): array {
		$refs = $order->get_meta( self::META_ORDER_REFS, true );

		return is_array( $refs ) ? $refs : array();
	}
}
