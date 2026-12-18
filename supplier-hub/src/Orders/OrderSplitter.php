<?php

declare( strict_types=1 );

namespace SupplierHub\Orders;

use SupplierHub\Contracts\Dto\SupplierOrder;
use SupplierHub\Contracts\SupplierKey;
use SupplierHub\Flag\SupplierFlag;
use WC_Order;
use WC_Order_Item_Product;

/**
 * Splits a single WooCommerce order into per-supplier orders by the
 * `_shub_supplier` line flag (SOW Module 4 order-split; consumed in Phase 6).
 *
 * Grouping is purely flag-driven — no guessing from product type or placeholder
 * ids — because CartFlagger guarantees every line is flagged. A line with no
 * flag is collected under an 'unassigned' bucket so it is never silently
 * dropped (the caller can surface it).
 */
final class OrderSplitter {

	/**
	 * Group an order's items by supplier.
	 *
	 * @return array{
	 *   orders: array<string, SupplierOrder>,
	 *   suppliers: string[],
	 *   unassigned: array<int, array<string,mixed>>,
	 *   is_split: bool
	 * }
	 */
	public function split( WC_Order $order ): array {
		$buckets    = array();
		$unassigned = array();

		foreach ( $order->get_items() as $item ) {
			if ( ! $item instanceof WC_Order_Item_Product ) {
				continue;
			}

			$supplier = SupplierFlag::fromOrderItem( $item );
			$line     = $this->lineFrom( $item );

			if ( null === $supplier ) {
				$unassigned[] = $line;
				continue;
			}

			$buckets[ $supplier->value ][] = $line;
		}

		$shipTo = $this->shipTo( $order );
		$orders = array();
		foreach ( $buckets as $key => $lines ) {
			$supplierKey = SupplierKey::tryFromValue( $key );
			if ( null === $supplierKey ) {
				continue;
			}
			$orders[ $key ] = new SupplierOrder(
				supplier: $supplierKey,
				wcOrderId: $order->get_id(),
				items: $lines,
				shipTo: $shipTo,
				meta: array( 'wc_order_number' => $order->get_order_number() ),
			);
		}

		return array(
			'orders'     => $orders,
			'suppliers'  => array_keys( $orders ),
			'unassigned' => $unassigned,
			'is_split'   => count( $orders ) > 1,
		);
	}

	/**
	 * @return array<string,mixed>
	 */
	private function lineFrom( WC_Order_Item_Product $item ): array {
		return array(
			'order_item_id' => $item->get_id(),
			'name'          => $item->get_name(),
			'quantity'      => (int) $item->get_quantity(),
			'sku'           => (string) ( $item->get_meta( '_shub_supplier_sku', true ) ?: $this->sku( $item ) ),
			'basePN'        => (string) $item->get_meta( '_shub_base_pn', true ),
			'mfgCode'       => (string) $item->get_meta( '_shub_mfg_code', true ),
			'make'          => (string) $item->get_meta( '_msce_make', true ),
			'warehouse'     => (string) $item->get_meta( '_msce_warehouse_number', true ),
			'total'         => (float) $item->get_total(),
		);
	}

	private function sku( WC_Order_Item_Product $item ): string {
		$product = $item->get_product();

		return $product ? (string) $product->get_sku() : '';
	}

	/**
	 * @return array<string,mixed>
	 */
	private function shipTo( WC_Order $order ): array {
		return array(
			'name'     => trim( $order->get_shipping_first_name() . ' ' . $order->get_shipping_last_name() )
				?: trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() ),
			'address1' => $order->get_shipping_address_1() ?: $order->get_billing_address_1(),
			'address2' => $order->get_shipping_address_2() ?: $order->get_billing_address_2(),
			'city'     => $order->get_shipping_city() ?: $order->get_billing_city(),
			'state'    => $order->get_shipping_state() ?: $order->get_billing_state(),
			'zip'      => $order->get_shipping_postcode() ?: $order->get_billing_postcode(),
			'country'  => $order->get_shipping_country() ?: $order->get_billing_country(),
			'phone'    => $order->get_billing_phone(),
			'email'    => $order->get_billing_email(),
		);
	}
}
