<?php

declare( strict_types=1 );

namespace SupplierHub\Orders;

use SupplierHub\Contracts\SupplierKey;
use SupplierHub\Flag\SupplierFlag;

/**
 * Module 6.4 — UNIFIED order-status management across both suppliers.
 *
 * Problem: each supplier plugin independently maps its OWN status onto the WHOLE
 * WC order and calls update_status() directly. In a mixed order they fight —
 * mSupply may say "completed" while Encompass is still "shipping", and whichever
 * syncs last wins, giving a wrong overall status.
 *
 * Solution (Hub owns the status): both plugins keep polling their suppliers and
 * writing per-supplier status meta, but the Hub is the single authority on the
 * order's WC status. After any status change, the Hub:
 *   1. reads each involved supplier's current stage (processing / shipped /
 *      completed) from that plugin's meta,
 *   2. records them on the order,
 *   3. computes the combined status as the LEAST-advanced supplier's stage
 *      (so the order is only "completed" once BOTH suppliers are terminal),
 *   4. corrects the WC status to that combined value if it differs.
 *
 * Stage rules (from the agreed spec):
 *   mSupply:   Processing / PickingAndPacking      -> processing
 *              Invoice / Invoiced / Shipped        -> completed (terminal)
 *   Encompass: SHIPPING                            -> processing
 *              SHIPPED (no carrierActivity "D")    -> shipped
 *              SHIPPED + carrierActivity code "D"  -> completed (terminal)
 *
 * Combined -> WC:
 *   any supplier at 'processing' -> wc 'processing'
 *   all shipped, none terminal   -> wc 'shipped' (custom status)
 *   all suppliers terminal       -> wc 'completed'
 *
 * Cancelled / failed / refunded from either supplier are left to flow through
 * (terminal admin states); this manager only governs the processing→shipped→
 * completed progression.
 */
final class OrderStatusManager {

	/** Custom intermediate WC status: at least one part shipped, not all delivered. */
	public const STATUS_SHIPPED = 'shub-shipped';

	/** Per-supplier state snapshot the Hub records on the order (stage + exception). */
	private const META_STAGES = '_shub_supplier_stages';

	/** Guard so our own corrective update_status doesn't recurse. */
	private bool $correcting = false;

	// Supplier plugin meta keys we read the raw status from.
	private const MS_STATUS  = '_msce_msupply_msupply_status';
	private const MS_RESPONSE_JSON   = '_msce_msupply_status_response';
	private const MS_ORDER_NUMBER    = '_msce_msupply_order_number';
	private const MS_ORDER_NUMBERS   = '_msce_msupply_order_numbers';
	// mSupply delivery signal — OrderStatusSync stamps this when /orders/trackpackage
	// reports a "Delivered" event. Its presence means the mSupply shipment arrived.
	private const MS_DELIVERED_DATE  = '_msce_msupply_delivered_date';
	private const ENC_DELIVERED_DATE = '_encompass_delivered_date';
	private const ENC_REFERENCE      = 'encompass_reference_number';
	// Hub stores the last Encompass stage it observed (Encompass has no single
	// status meta of its own; we capture it whenever a status change occurs).
	private const ENC_STAGE_META = '_shub_encompass_stage';

	/**
	 * Per-supplier latest status response, keyed by order/reference number:
	 *   _shub_status_response = [
	 *     'msupply'   => [ '<orderNumber>'  => {…raw orderstatus response…} ],
	 *     'encompass' => [ '<referenceNum>' => {…raw records response…} ],
	 *   ]
	 */
	private const META_STATUS_RESPONSE = '_shub_status_response';

	// Progress-stage ordinals — higher = more advanced. Combined progress = MIN
	// across suppliers (least-advanced wins).
	private const STAGE_PROCESSING = 1;
	private const STAGE_SHIPPED    = 2;
	private const STAGE_COMPLETED  = 3;

	/**
	 * Exception / custom statuses that RANK BELOW normal progress: if ANY supplier
	 * is in one of these, the whole order reflects it (a blocked/held/terminal
	 * supplier is "less advanced" than a shipping one). Ordered by priority — the
	 * highest-priority exception present wins. Values are WC status slugs the Hub
	 * sets directly (they map from each plugin's own status).
	 *
	 * cancelled/refunded/failed are handled as hard pass-throughs in onStatusChanged
	 * (never recomputed); the ones here are states an order can still move OUT of,
	 * so the Hub keeps reflecting them until the supplier clears them.
	 *
	 * @var array<int,string> priority (high→low) => wc status slug
	 */
	private const EXCEPTION_PRIORITY = array(
		'return-initiated',       // a return is in progress (Encompass)
		'on-hold',                // held (Encompass ON HOLD / general hold)
		'msce-backorder',         // mSupply backordered (also Encompass BACKORDER→on-hold handled above)
		'msce-quote',             // mSupply quote pending
		'msce-pickup',            // mSupply ready for pickup
	);

	/** Hard terminal/admin states the Hub NEVER overrides. */
	private const HARD_PASSTHROUGH = array( 'cancelled', 'refunded', 'failed' );

	public function register(): void {
		// Register the custom "Shipped" WC status.
		add_action( 'init', array( $this, 'registerShippedStatus' ) );
		add_filter( 'wc_order_statuses', array( $this, 'addShippedToList' ) );
		add_filter( 'woocommerce_order_is_paid_statuses', array( $this, 'markShippedPaid' ) );

		// Re-evaluate the combined status after ANY status change (either plugin's
		// sync, or admin). Late priority so it runs after the plugin's own change.
		add_action( 'woocommerce_order_status_changed', array( $this, 'onStatusChanged' ), 99, 4 );
	}

	/**
	 * Register the custom "Shipped" order status (partially/fully shipped, not yet
	 * all delivered). Mirrors WooCommerce's native registration shape.
	 */
	public function registerShippedStatus(): void {
		if ( ! function_exists( 'register_post_status' ) ) {
			return;
		}
		register_post_status(
			'wc-' . self::STATUS_SHIPPED,
			array(
				'label'                     => _x( 'Shipped', 'Order status', 'supplier-hub' ),
				'public'                    => false,
				'exclude_from_search'       => false,
				'show_in_admin_all_list'    => true,
				'show_in_admin_status_list' => true,
				/* translators: %s: number of orders */
				'label_count'               => _n_noop( 'Shipped <span class="count">(%s)</span>', 'Shipped <span class="count">(%s)</span>', 'supplier-hub' ),
			)
		);
	}

	/**
	 * Insert "Shipped" into the WC status dropdown, right after Processing.
	 *
	 * @param array<string,string> $statuses
	 * @return array<string,string>
	 */
	public function addShippedToList( $statuses ) {
		if ( ! is_array( $statuses ) ) {
			return $statuses;
		}
		$out = array();
		foreach ( $statuses as $key => $label ) {
			$out[ $key ] = $label;
			if ( 'wc-processing' === $key ) {
				$out[ 'wc-' . self::STATUS_SHIPPED ] = _x( 'Shipped', 'Order status', 'supplier-hub' );
			}
		}
		return $out;
	}

	/**
	 * Treat "Shipped" as a paid status (it comes after payment/processing).
	 *
	 * @param string[] $statuses
	 * @return string[]
	 */
	public function markShippedPaid( $statuses ) {
		$statuses   = is_array( $statuses ) ? $statuses : array();
		$statuses[] = self::STATUS_SHIPPED;
		return $statuses;
	}

	/**
	 * After any status change, recompute the combined status and correct WC.
	 *
	 * @param int    $order_id
	 * @param string $from
	 * @param string $to
	 * @param mixed  $order
	 */
	public function onStatusChanged( $order_id, $from, $to, $order = null ): void {
		if ( $this->correcting ) {
			return; // our own corrective update — ignore.
		}
		if ( ! $order instanceof \WC_Order ) {
			$order = function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : null;
		}
		if ( ! $order instanceof \WC_Order ) {
			return;
		}

		$suppliers = $this->suppliersOnOrder( $order );
		// Only manage multi-supplier-aware orders. A plain order with no supplier
		// flag is left entirely to WooCommerce / the plugins.
		if ( empty( $suppliers ) ) {
			return;
		}

		// Hard pass-through: cancelled/refunded/failed are never recomputed — once
		// an order (or a supplier) reaches one, the Hub leaves it alone.
		if ( in_array( $to, self::HARD_PASSTHROUGH, true ) ) {
			return;
		}

		$states = $this->collectStates( $order, $suppliers, $to );
		if ( empty( $states ) ) {
			return;
		}

		$order->update_meta_data( self::META_STAGES, $states );

		// Save each supplier's latest raw API status response, keyed by order/
		// reference number, so the full response per associated order number is
		// retrievable from order meta.
		$this->captureStatusResponses( $order, $suppliers );

		$combined = $this->combinedWcStatus( $states );
		if ( '' === $combined ) {
			$order->save();
			return;
		}

		if ( $combined !== $order->get_status() ) {
			$this->correcting = true;
			$order->update_status(
				$combined,
				sprintf(
					/* translators: 1: combined status */
					__( 'Unified status: suppliers → %s.', 'supplier-hub' ),
					$combined
				)
			);
			$this->correcting = false;
		} else {
			$order->save();
		}
	}

	/**
	 * Determine each involved supplier's state: either a progress stage (int) or an
	 * exception WC-status slug. Exceptions rank below progress (they win via
	 * combinedWcStatus).
	 *
	 * @param string[] $suppliers supplier value keys on the order.
	 * @param string   $to        the WC status just applied (signal for the supplier
	 *                            that triggered this change).
	 * @return array<string,array{stage:?int,exception:?string}>
	 */
	private function collectStates( \WC_Order $order, array $suppliers, string $to ): array {
		$states = is_array( $order->get_meta( self::META_STAGES ) ) ? $order->get_meta( self::META_STAGES ) : array();

		// `shub_supplier_state` lets a Hub module (e.g. Backorder) override a
		// supplier's state; with no callback attached the state is unchanged.
		if ( in_array( SupplierKey::MSUPPLY->value, $suppliers, true ) ) {
			$states[ SupplierKey::MSUPPLY->value ] = apply_filters(
				'shub_supplier_state',
				$this->msupplyState( $order, $to ),
				SupplierKey::MSUPPLY->value,
				$order,
				$to
			);
		}
		if ( in_array( SupplierKey::ENCOMPASS->value, $suppliers, true ) ) {
			$states[ SupplierKey::ENCOMPASS->value ] = apply_filters(
				'shub_supplier_state',
				$this->encompassState( $order, $to ),
				SupplierKey::ENCOMPASS->value,
				$order,
				$to
			);
		}

		return $states;
	}

	/**
	 * mSupply state. Custom statuses (backorder/pickup/quote) are exceptions that
	 * pass through; otherwise it's a progress stage
	 * (Processing/PickingAndPacking → processing; Invoice/Shipped → completed).
	 *
	 * @return array{stage:?int,exception:?string}
	 */
	private function msupplyState( \WC_Order $order, string $to ): array {
		$raw = strtolower( trim( (string) $order->get_meta( self::MS_STATUS ) ) );

		// mSupply custom/exception states — recognise from the WC status just set
		// (mSupply maps these itself) or from its raw status string.
		$exception = '';
		if ( in_array( $to, array( 'msce-backorder', 'msce-pickup', 'msce-quote', 'on-hold' ), true ) ) {
			$exception = $to;
		} elseif ( in_array( $raw, array( 'backorder', 'backordered', 'callwhenavailable', 'shipwhenavailable', 'callwhencomplete', 'shipwhencomplete' ), true ) ) {
			$exception = 'msce-backorder';
		} elseif ( 'pickupnow' === $raw ) {
			$exception = 'msce-pickup';
		} elseif ( 'bid' === $raw ) {
			$exception = 'msce-quote';
		}
		if ( '' !== $exception ) {
			return array( 'stage' => null, 'exception' => $exception );
		}

		// COMPLETED requires the ACTUAL delivered signal. OrderStatusSync now
		// confirms delivery via /orders/trackpackage and stamps
		// MS_DELIVERED_DATE only on a "Delivered" event — that meta is the source
		// of truth for mSupply delivery.
		//
		// Invoice/Invoiced/Shipped/ShipItemComplete mean SHIPPED, NOT delivered —
		// they must NOT auto-complete the order; it stays Shipped until delivery
		// is confirmed.
		$shipped  = array( 'invoice', 'invoiced', 'shipped', 'shipitemcomplete' );
		$terminal = array( 'delivered', 'completed', 'closed' );

		if ( '' !== (string) $order->get_meta( self::MS_DELIVERED_DATE ) ) {
			$stage = self::STAGE_COMPLETED; // trackpackage confirmed delivery.
		} elseif ( in_array( $raw, $terminal, true ) ) {
			$stage = self::STAGE_COMPLETED; // mSupply itself reported delivered/closed.
		} elseif ( in_array( $raw, $shipped, true ) ) {
			$stage = self::STAGE_SHIPPED;
		} else {
			$stage = self::STAGE_PROCESSING;
		}

		return array( 'stage' => $stage, 'exception' => null );
	}

	/**
	 * Encompass state.
	 *   ON HOLD / BACKORDER        -> exception on-hold
	 *   return in progress          -> exception return-initiated
	 *   SHIPPED + carrierActivity D -> completed
	 *   SHIPPED (no delivered date) -> shipped
	 *   SHIPPING / else             -> processing
	 *
	 * Encompass has no single status meta, so we infer from the WC status it just
	 * applied ($to) plus the delivered-date meta its StatusSync sets on delivery.
	 *
	 * @return array{stage:?int,exception:?string}
	 */
	private function encompassState( \WC_Order $order, string $to ): array {
		// Exception states Encompass maps to.
		if ( 'return-initiated' === $to ) {
			return array( 'stage' => null, 'exception' => 'return-initiated' );
		}
		if ( 'on-hold' === $to ) {
			return array( 'stage' => null, 'exception' => 'on-hold' );
		}

		// Progress stages. COMPLETED requires the ACTUAL delivered signal:
		// Encompass sets _encompass_delivered_date ONLY when carrierActivity.code
		// === "D" (delivered). A part status of "SHIPPED" with carrierActivity "I"
		// or "P" (in-transit) is NOT delivered — it must map to SHIPPED, not
		// completed. We deliberately do NOT trust $to === 'completed' here, because
		// the Encompass plugin's own map can move the order to completed before the
		// carrier confirms delivery; the delivered-date meta is the source of truth.
		if ( '' !== (string) $order->get_meta( self::ENC_DELIVERED_DATE ) ) {
			$stage = self::STAGE_COMPLETED; // carrierActivity "D" — truly delivered.
		} elseif ( 'shipped' === $to || self::STATUS_SHIPPED === $to || 'completed' === $to ) {
			// 'completed' from the plugin without a delivered date = shipped-not-yet-delivered.
			$stage = self::STAGE_SHIPPED;
		} else {
			$prev  = (int) $order->get_meta( self::ENC_STAGE_META );
			$stage = $prev > 0 ? $prev : self::STAGE_PROCESSING;
		}

		$order->update_meta_data( self::ENC_STAGE_META, $stage );
		return array( 'stage' => $stage, 'exception' => null );
	}

	/**
	 * Combined WC status.
	 *
	 * Rule: an EXCEPTION on any supplier outranks normal progress (a blocked/held
	 * supplier means the whole order can't proceed). Among exceptions, the highest
	 * priority (EXCEPTION_PRIORITY order) wins. If NO supplier is in an exception,
	 * the combined status is the LEAST-advanced progress stage.
	 *
	 * @param array<string,array{stage:?int,exception:?string}> $states
	 */
	private function combinedWcStatus( array $states ): string {
		$exceptions = array();
		$stages     = array();
		foreach ( $states as $s ) {
			if ( ! empty( $s['exception'] ) ) {
				$exceptions[] = (string) $s['exception'];
			} elseif ( ! empty( $s['stage'] ) ) {
				$stages[] = (int) $s['stage'];
			}
		}

		// Any exception → highest-priority exception wins.
		if ( ! empty( $exceptions ) ) {
			foreach ( self::EXCEPTION_PRIORITY as $slug ) {
				if ( in_array( $slug, $exceptions, true ) ) {
					return $slug;
				}
			}
			// Unknown exception slug — return the first as-is.
			return $exceptions[0];
		}

		if ( empty( $stages ) ) {
			return '';
		}

		switch ( min( $stages ) ) {
			case self::STAGE_COMPLETED:
				return 'completed';
			case self::STAGE_SHIPPED:
				return self::STATUS_SHIPPED;
			default:
				return 'processing';
		}
	}

	/**
	 * Save each involved supplier's latest raw status response into order meta,
	 * keyed by that supplier's order/reference number.
	 *
	 * @param string[] $suppliers
	 */
	private function captureStatusResponses( \WC_Order $order, array $suppliers ): void {
		$store = $order->get_meta( self::META_STATUS_RESPONSE );
		if ( ! is_array( $store ) ) {
			$store = array();
		}

		// mSupply: full orderstatus response JSON (saved by its OrderStatusSync),
		// keyed by each mSupply order number on the order.
		if ( in_array( SupplierKey::MSUPPLY->value, $suppliers, true ) ) {
			$json = (string) $order->get_meta( self::MS_RESPONSE_JSON );
			if ( '' !== $json ) {
				$decoded = json_decode( $json, true );
				$numbers = array();
				$primary = (string) $order->get_meta( self::MS_ORDER_NUMBER );
				if ( '' !== $primary ) {
					$numbers[] = $primary;
				}
				$extras = $order->get_meta( self::MS_ORDER_NUMBERS );
				if ( is_array( $extras ) ) {
					foreach ( $extras as $n ) {
						$n = (string) $n;
						if ( '' !== $n && ! in_array( $n, $numbers, true ) ) {
							$numbers[] = $n;
						}
					}
				}
				if ( empty( $numbers ) ) {
					$numbers[] = 'unknown';
				}
				$store['msupply'] = is_array( $store['msupply'] ?? null ) ? $store['msupply'] : array();
				foreach ( $numbers as $n ) {
					$store['msupply'][ $n ] = $decoded;
				}
			}
		}

		// Encompass: it doesn't persist the full response, but it saves delivered
		// date + tracking. Store what we have, keyed by the reference number.
		if ( in_array( SupplierKey::ENCOMPASS->value, $suppliers, true ) ) {
			$ref = (string) $order->get_meta( self::ENC_REFERENCE );
			if ( '' === $ref ) {
				$ref = 'unknown';
			}
			$store['encompass'] = is_array( $store['encompass'] ?? null ) ? $store['encompass'] : array();
			$store['encompass'][ $ref ] = array(
				'delivered_date'  => (string) $order->get_meta( self::ENC_DELIVERED_DATE ),
				'tracking_number' => (string) $order->get_meta( '_encompass_tracking_number' ),
				'tracking_link'   => (string) $order->get_meta( '_encompass_tracking_link' ),
			);
		}

		$order->update_meta_data( self::META_STATUS_RESPONSE, $store );
	}

	/**
	 * Suppliers involved in this order (Hub order-set meta, else scan line flags).
	 *
	 * @return string[]
	 */
	private function suppliersOnOrder( \WC_Order $order ): array {
		$set = $order->get_meta( SupplierFlag::META_ORDER_SET );
		if ( is_array( $set ) && ! empty( $set ) ) {
			return array_values( array_filter( array_map( 'strval', $set ) ) );
		}

		$found = array();
		foreach ( $order->get_items() as $item ) {
			if ( ! $item instanceof \WC_Order_Item ) {
				continue;
			}
			$key = SupplierFlag::fromOrderItem( $item );
			if ( null !== $key ) {
				$found[ $key->value ] = true;
			}
		}
		return array_keys( $found );
	}
}
