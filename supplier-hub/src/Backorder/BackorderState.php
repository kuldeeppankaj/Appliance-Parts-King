<?php

declare( strict_types=1 );

namespace SupplierHub\Backorder;

/**
 * Backorder state helpers: meta keys + the per-supplier "is this order
 * backordered at supplier X" flag.
 *
 *   mSupply   — derived from the stored /orders/orderstatus response
 *               (`_msce_msupply_status_response`): any `"backordered": 1`.
 *               Deriving (not copying) means the flag clears automatically as
 *               soon as a later poll no longer reports it.
 *   Encompass — `_shub_encompass_backorder`, written by BackorderStatus from the
 *               status records (parts[].status === BACKORDER); Encompass does not
 *               persist its raw response.
 */
final class BackorderState {

	/** Order-line meta: this line was bought on backorder. */
	public const LINE_META = '_shub_backorder';

	/** Order meta: the order contains at least one backorder line. */
	public const ORDER_META = '_shub_has_backorder';

	/** Order meta: supplier keys that have backorder lines. */
	public const ORDER_SUPPLIERS = '_shub_backorder_suppliers';

	public const ENC_FLAG = '_shub_encompass_backorder';
	public const ENC_ETA  = '_shub_encompass_backorder_eta';

	private const MS_RESPONSE = '_msce_msupply_status_response';

	/** Loose truthiness for supplier flags (1, "1", true, "true"). */
	public static function truthy( $v ): bool {
		return true === $v || 1 === $v || '1' === $v || ( is_string( $v ) && 'true' === strtolower( trim( $v ) ) );
	}

	/**
	 * True when a decoded status response carries `backordered` = 1 ANYWHERE
	 * (header or per order/line) — the exact nesting is supplier-defined, so we
	 * look at every level rather than guess one.
	 *
	 * @param mixed $data
	 */
	public static function containsBackordered( $data ): bool {
		if ( ! is_array( $data ) ) {
			return false;
		}
		foreach ( $data as $k => $v ) {
			if ( 'backordered' === strtolower( (string) $k ) && self::truthy( $v ) ) {
				return true;
			}
			if ( is_array( $v ) && self::containsBackordered( $v ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Is this order currently backordered at the given supplier?
	 * Always false when the supplier's backorder switch is off.
	 *
	 * Until the supplier's status API has answered even once, an order that was
	 * PLACED with backorder lines for that supplier counts as backordered (so the WC
	 * status is "Backordered" from the moment of purchase). From the first status
	 * response on, the supplier's own answer is authoritative and clears/sets it.
	 *
	 * @param string $supplier 'msupply' | 'encompass'
	 */
	public static function supplierFlag( \WC_Order $order, string $supplier ): bool {
		if ( ! BackorderConfig::enabledFor( $supplier ) ) {
			return false;
		}

		if ( 'msupply' === $supplier ) {
			$json = (string) $order->get_meta( self::MS_RESPONSE );
			if ( '' !== $json ) {
				return self::containsBackordered( json_decode( $json, true ) );
			}

			return self::placedWith( $order, 'msupply' );
		}

		$flag = (string) $order->get_meta( self::ENC_FLAG );
		if ( '' === $flag ) {
			return self::placedWith( $order, 'encompass' );
		}

		return '1' === $flag;
	}

	/** Was this order placed with backorder lines for the given supplier? */
	public static function placedWith( \WC_Order $order, string $supplier ): bool {
		$placed = $order->get_meta( self::ORDER_SUPPLIERS );

		return is_array( $placed ) && in_array( $supplier, $placed, true );
	}

	public static function anyFlag( \WC_Order $order ): bool {
		return self::supplierFlag( $order, 'msupply' ) || self::supplierFlag( $order, 'encompass' );
	}
}
