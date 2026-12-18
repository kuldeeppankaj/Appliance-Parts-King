<?php

declare( strict_types=1 );

namespace SupplierHub\Backorder;

/**
 * Drives the "Backordered" (`msce-backorder`) WC order status from the supplier
 * status APIs, for both suppliers, without re-implementing either poller.
 *
 * mSupply   — `/orders/orderstatus` returns `"backordered": 1`. The mSupply
 *             plugin's own sync maps the status STRING (e.g. "Processing") onto
 *             WC and knows nothing of that flag, so we (a) note the flag as the
 *             response goes by (http_api_debug) and (b) steer its status map via
 *             the existing `msce_status_map` filter: while the response says
 *             backordered, "processing"-type statuses map to msce-backorder. Its
 *             own sync then sets the status — no second writer, no flip-flop.
 *             Covers the cron, the admin metabox auto-refresh and the manual button.
 * Encompass — status records carry `parts[].status = "BACKORDER"` (type ORDER).
 *             The Encompass StatusSync (3 additive hooks) hands us the records;
 *             we store the flag and set the status ourselves, and ask StatusSync
 *             to skip its per-part mapping (which maps BACKORDER → on-hold and
 *             lets the LAST part win) while a backorder is open.
 *
 * Both suppliers feed OrderStatusManager through the `shub_supplier_state`
 * filter, so single-supplier and mixed orders resolve with the existing
 * "exception beats progress" rule: the whole order shows Backordered until the
 * flag clears, then the manager recomputes shipped / completed as before.
 */
final class BackorderStatus {

	/** Last /orders/orderstatus response seen in this request (null = none). */
	private static ?bool $msResponseBackordered = null;

	/** WC statuses a backorder must never overwrite. */
	private const SKIP_STATUSES = array( 'cancelled', 'refunded', 'failed', 'completed', 'return-initiated', 'return-rejected', BackorderConfig::STATUS );

	public function register(): void {
		if ( BackorderConfig::msupplyEnabled() ) {
			add_action( 'http_api_debug', array( $this, 'noteMsupplyResponse' ), 10, 5 );
			add_filter( 'msce_status_map', array( $this, 'steerMsupplyMap' ) );
		}

		if ( BackorderConfig::encompassEnabled() ) {
			add_action( 'encompass_engine_order_status_records', array( $this, 'onEncompassRecords' ), 10, 2 );
			add_filter( 'encompass_engine_skip_apply_order', array( $this, 'skipLegacyApply' ), 10, 2 );
			add_filter( 'encompass_engine_status_sync_statuses', array( $this, 'pollBackorderStatus' ) );
		}

		add_filter( 'shub_supplier_state', array( $this, 'supplierState' ), 10, 4 );

		// Set "Backordered" as soon as a backorder order is paid / moves to processing,
		// AFTER the supplier submissions (mSupply @20, Hub collector @50, capture @60) so
		// a failed submission (on-hold) is never masked.
		add_action( 'woocommerce_order_status_processing', array( $this, 'onPlaced' ), 70 );
		add_action( 'woocommerce_payment_complete', array( $this, 'onPlaced' ), 70 );
	}

	/**
	 * @param int $order_id
	 */
	public function onPlaced( $order_id ): void {
		$order = function_exists( 'wc_get_order' ) ? wc_get_order( (int) $order_id ) : null;
		if ( ! $order instanceof \WC_Order || 'processing' !== $order->get_status() ) {
			return; // only a paid, submitted order; on-hold / failed stay as they are.
		}
		if ( '1' !== (string) $order->get_meta( BackorderState::ORDER_META ) || ! BackorderState::anyFlag( $order ) ) {
			return;
		}

		$order->update_status(
			BackorderConfig::STATUS,
			__( 'Backorder placed — the order will ship once the item(s) are in stock.', 'supplier-hub' )
		);
		BackorderConfig::debug( sprintf( 'order #%d set to %s at placement', $order->get_id(), BackorderConfig::STATUS ) );
	}

	/* ------------------------------------------------------------------ */
	/* mSupply                                                             */
	/* ------------------------------------------------------------------ */

	/**
	 * @param array|\WP_Error $response
	 * @param string          $context
	 * @param string          $class
	 * @param array           $args
	 * @param string          $url
	 */
	public function noteMsupplyResponse( $response, $context, $class = '', $args = array(), $url = '' ): void {
		if ( 'response' !== $context || false === strpos( (string) $url, '/orders/orderstatus' ) || is_wp_error( $response ) ) {
			return;
		}

		$body = function_exists( 'wp_remote_retrieve_body' ) ? (string) wp_remote_retrieve_body( $response ) : '';
		self::$msResponseBackordered = BackorderState::containsBackordered( json_decode( $body, true ) );

		BackorderConfig::debug( 'mSupply orderstatus backordered=' . ( self::$msResponseBackordered ? '1' : '0' ) );
	}

	/**
	 * @param mixed $map status string => WC status slug
	 * @return mixed
	 */
	public function steerMsupplyMap( $map ) {
		if ( true !== self::$msResponseBackordered || ! is_array( $map ) ) {
			return $map;
		}
		foreach ( $map as $k => $v ) {
			// Only "in progress" mappings become backorder; terminal / cancelled /
			// delivered / explicit holds keep their own mapping.
			if ( 'processing' === $v ) {
				$map[ $k ] = BackorderConfig::STATUS;
			}
		}

		return $map;
	}

	/* ------------------------------------------------------------------ */
	/* Encompass                                                           */
	/* ------------------------------------------------------------------ */

	/**
	 * @param \WC_Order $order
	 * @param array     $records Encompass orderStatus `records`.
	 */
	public function onEncompassRecords( $order, $records = array() ): void {
		if ( ! $order instanceof \WC_Order || ! is_array( $records ) ) {
			return;
		}

		$scan = $this->scanEncompass( $records );
		// "Was backordered": the flag is set, or the order was placed on backorder and
		// Encompass has not answered yet (flag still unset).
		$flagMeta = (string) $order->get_meta( BackorderState::ENC_FLAG );
		$was      = '1' === $flagMeta || ( '' === $flagMeta && BackorderState::placedWith( $order, 'encompass' ) );

		if ( $scan['backordered'] ) {
			$order->update_meta_data( BackorderState::ENC_FLAG, '1' );
			$order->update_meta_data( BackorderState::ENC_ETA, $scan['eta'] );

			if ( ! in_array( $order->get_status(), self::SKIP_STATUSES, true ) ) {
				$note = __( 'Encompass reports BACKORDER — order will ship once the item is in stock.', 'supplier-hub' );
				if ( '' !== $scan['eta'] ) {
					/* translators: %s: ETA date */
					$note .= ' ' . sprintf( __( 'ETA %s.', 'supplier-hub' ), $scan['eta'] );
				}
				$order->update_status( BackorderConfig::STATUS, $note );
			} else {
				$order->save();
			}
			BackorderConfig::debug( sprintf( 'order #%d encompass BACKORDER eta=%s status=%s', $order->get_id(), $scan['eta'], $order->get_status() ) );

			return;
		}

		if ( ! $was ) {
			return; // never backordered — nothing to clear, legacy flow untouched.
		}

		// Backorder cleared at Encompass.
		$order->update_meta_data( BackorderState::ENC_FLAG, '0' );
		if ( BackorderConfig::STATUS === $order->get_status() && ! BackorderState::supplierFlag( $order, 'msupply' ) ) {
			// Neutral status: the Hub's OrderStatusManager recomputes the real one
			// (shipped / completed …) from both suppliers right after this change,
			// and StatusSync's own mapping then continues.
			$order->update_status( 'processing', __( 'Encompass backorder cleared.', 'supplier-hub' ) );
		} else {
			$order->save();
		}
		BackorderConfig::debug( sprintf( 'order #%d encompass backorder cleared', $order->get_id() ) );
	}

	/**
	 * While a backorder is open, StatusSync must not run its per-part mapping
	 * (BACKORDER → on-hold, last part wins).
	 *
	 * @param mixed     $skip
	 * @param \WC_Order $order
	 * @return mixed
	 */
	public function skipLegacyApply( $skip, $order = null ) {
		if ( $skip ) {
			return $skip;
		}

		return $order instanceof \WC_Order && '1' === (string) $order->get_meta( BackorderState::ENC_FLAG );
	}

	/**
	 * StatusSync polls a fixed status list; add Backordered so a backordered
	 * Encompass order keeps being polled and can leave the status.
	 *
	 * @param mixed $statuses
	 * @return mixed
	 */
	public function pollBackorderStatus( $statuses ) {
		if ( is_array( $statuses ) && ! in_array( BackorderConfig::STATUS, $statuses, true ) ) {
			$statuses[] = BackorderConfig::STATUS;
		}

		return $statuses;
	}

	/**
	 * @param array<int,array<string,mixed>> $records
	 * @return array{backordered:bool,eta:string}
	 */
	private function scanEncompass( array $records ): array {
		$backordered = false;
		$eta         = '';

		foreach ( $records as $record ) {
			foreach ( (array) ( is_array( $record ) ? ( $record['parts'] ?? array() ) : array() ) as $part ) {
				if ( ! is_array( $part ) || 'ORDER' !== strtoupper( (string) ( $part['type'] ?? '' ) ) ) {
					continue;
				}
				if ( 'BACKORDER' !== strtoupper( trim( (string) ( $part['status'] ?? '' ) ) ) ) {
					continue;
				}
				$backordered = true;
				$partEta     = trim( (string) ( $part['eta'] ?? '' ) );
				// Show the latest ETA across backordered parts (when it all ships).
				if ( '' !== $partEta && ( '' === $eta || strcmp( $partEta, $eta ) > 0 ) ) {
					$eta = $partEta;
				}
			}
		}

		return array( 'backordered' => $backordered, 'eta' => $eta );
	}

	/* ------------------------------------------------------------------ */
	/* OrderStatusManager seam                                             */
	/* ------------------------------------------------------------------ */

	/**
	 * Mark a supplier as being in the Backordered exception whenever its flag is
	 * set; otherwise leave the manager's own state untouched.
	 *
	 * @param mixed  $state    array{stage:?int,exception:?string}
	 * @param string $supplier 'msupply' | 'encompass'
	 * @param mixed  $order
	 * @return mixed
	 */
	public function supplierState( $state, $supplier = '', $order = null, $to = '' ) {
		if ( $order instanceof \WC_Order && BackorderState::supplierFlag( $order, (string) $supplier ) ) {
			return array( 'stage' => null, 'exception' => BackorderConfig::STATUS );
		}

		return $state;
	}
}
