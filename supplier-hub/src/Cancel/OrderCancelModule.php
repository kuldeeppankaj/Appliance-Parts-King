<?php

declare( strict_types=1 );

namespace SupplierHub\Cancel;

use SupplierHub\Contracts\SupplierKey;
use SupplierHub\Flag\SupplierFlag;
use SupplierHub\Support\Logger;
use SupplierHub\Support\Settings;

/**
 * Order Cancel module (Hub-owned) — separate from the order-sync / status modules.
 *
 * When a WC order moves to "cancelled", cancel it with each supplier via their
 * cancel API, then confirm/revert the WC status based on the API results:
 *
 *   - mSupply lines → mSupply /orders/cancel      (this module)
 *   - Encompass lines → Encompass Canceller        (the Encompass plugin's own
 *     Canceller is already wired to woocommerce_order_status_cancelled; we do NOT
 *     re-call it here — we only read its guard/result for status orchestration)
 *
 * Fail handling: the WC order is confirmed "cancelled" only when the supplier
 * cancel succeeds. If it fails, the order is reverted to its previous status so
 * a false "cancelled" is never shown.
 */
final class OrderCancelModule {

	/** Order meta: overall cancel outcome + per-supplier detail (JSON). */
	private const META_CANCEL_RESULT = '_shub_cancel_result';
	/** Guard so we don't re-run within one request. */
	private array $ran = array();

	// mSupply meta.
	private const MS_ORDER_NUMBER = '_msce_msupply_order_number';
	// Encompass plugin's cancel guard meta.
	private const ENC_CANCEL_GUARD = 'encompass_cancelled';

	public function __construct(
		private readonly Settings $settings,
		private readonly Logger $logger,
	) {}

	public function register(): void {
		// Listen on status_changed (not just _cancelled) so we know the PREVIOUS
		// status ($from) — needed to revert if a supplier cancel fails. Late
		// priority so the supplier plugins' own cancel hooks (e.g. Encompass
		// Canceller at prio 5 on _cancelled) have already run.
		add_action( 'woocommerce_order_status_changed', array( $this, 'onStatusChanged' ), 99, 4 );
	}

	/** Gated debug logger. */
	private function dbg( string $msg ): void {
		if ( defined( 'SUPPLIER_HUB_DEBUG_ORDERS' ) && SUPPLIER_HUB_DEBUG_ORDERS && function_exists( 'error_log' ) ) {
			error_log( '[shub-cancel] ' . $msg );
		}
	}

	/**
	 * @param int    $order_id
	 * @param string $from previous status
	 * @param string $to   new status
	 */
	public function onStatusChanged( $order_id, $from = '', $to = '', $order = null ): void {
		if ( 'cancelled' !== (string) $to ) {
			return;
		}
		$this->cancelOrder( (int) $order_id, (string) $from );
	}

	/**
	 * Cancel the order with each supplier and confirm/revert the WC status.
	 *
	 * @return array<string,mixed> per-supplier results (for debug/introspection).
	 */
	public function cancelOrder( int $order_id, string $previous_status = '' ): array {
		if ( $order_id <= 0 || isset( $this->ran[ $order_id ] ) ) {
			return array( 'skipped' => true, 'reason' => 'bad id or already run this request' );
		}
		$order = function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : null;
		if ( ! $order instanceof \WC_Order ) {
			return array( 'skipped' => true, 'reason' => 'order not found' );
		}
		$this->ran[ $order_id ] = true;

		$suppliers = $this->suppliersOnOrder( $order );
		if ( empty( $suppliers ) ) {
			return array( 'skipped' => true, 'reason' => 'no suppliers on order' );
		}

		$results = array();

		if ( in_array( SupplierKey::MSUPPLY->value, $suppliers, true ) ) {
			$results['msupply'] = $this->cancelMsupply( $order );
		}
		if ( in_array( SupplierKey::ENCOMPASS->value, $suppliers, true ) ) {
			// Encompass plugin's own Canceller already ran on _cancelled; we read
			// its guard to know whether it succeeded.
			$results['encompass'] = array(
				'ok'     => 'yes' === (string) $order->get_meta( self::ENC_CANCEL_GUARD ),
				'source' => 'encompass-plugin-canceller',
			);
		}

		// Overall success = EVERY involved supplier cancelled OK.
		$all_ok = ! empty( $results );
		foreach ( $results as $r ) {
			if ( empty( $r['ok'] ) ) {
				$all_ok = false;
			}
		}

		$order->update_meta_data( self::META_CANCEL_RESULT, wp_json_encode( $results ) );

		if ( $all_ok ) {
			$order->add_order_note( __( 'Order cancelled with all suppliers.', 'supplier-hub' ) );
			$order->save();
			$this->dbg( '#' . $order_id . ' cancelled OK with all suppliers' );
		} else {
			// Revert so a false "cancelled" isn't shown — only when we have a
			// sensible previous status to go back to.
			$revert_to = '' !== $previous_status && 'cancelled' !== $previous_status ? $previous_status : 'processing';
			$order->add_order_note( sprintf(
				/* translators: 1: results json */
				__( 'Supplier cancellation failed — reverting status. Detail: %s', 'supplier-hub' ),
				wp_json_encode( $results )
			) );
			$order->save();
			$order->update_status( $revert_to, __( 'Reverted: supplier cancel did not fully succeed.', 'supplier-hub' ) );
			$this->dbg( '#' . $order_id . ' cancel FAILED — reverted to ' . $revert_to . ' | ' . wp_json_encode( $results ) );
		}

		return $results;
	}

	/**
	 * Cancel all mSupply lines on the order via the mSupply /orders/cancel API.
	 * Full-order cancel: every mSupply line, full quantity.
	 *
	 * @return array<string,mixed>
	 */
	private function cancelMsupply( \WC_Order $order ): array {
		$ms_order_number = (string) $order->get_meta( self::MS_ORDER_NUMBER );
		$po_number       = (string) $order->get_order_number();

		if ( '' === $ms_order_number ) {
			return array( 'ok' => false, 'error' => 'no mSupply order number on order' );
		}
		if ( ! class_exists( '\MSCE\Orders\OrderSubmissionApi' ) ) {
			return array( 'ok' => false, 'error' => 'mSupply OrderSubmissionApi not available' );
		}

		// Full-order cancel = a SINGLE call with lineNumber 0 (mSupply cancels the
		// whole order for that lineNumber). Not per-line.
		$api  = new \MSCE\Orders\OrderSubmissionApi();
		$resp = $api->cancel_order( $ms_order_number, $po_number, 0, 'CustomerCancelled' );

		// Success is signalled by the response body's `result` == "Cancelled"
		// (mSupply's cancel endpoint returns { result, orderNumbers[], lineNumber,
		// transactionId } rather than the usual success flag).
		$body   = is_array( $resp['data'] ?? null ) ? $resp['data'] : array();
		$result = strtolower( trim( (string) ( $body['result'] ?? '' ) ) );
		$ok     = ( 'cancelled' === $result );

		$this->dbg( 'mSupply cancel #' . $order->get_id() . ' order=' . $ms_order_number
			. ' http=' . (int) ( $resp['code'] ?? 0 )
			. ' result=' . ( '' !== $result ? $result : '(none)' )
			. ' ok=' . ( $ok ? 'yes' : 'no' ) );

		return array(
			'ok'       => $ok,
			'http'     => (int) ( $resp['code'] ?? 0 ),
			'result'   => (string) ( $body['result'] ?? '' ),
			'error'    => (string) ( $resp['error'] ?? '' ),
			'response' => $body,
		);
	}

	/**
	 * Suppliers involved on the order (Hub order-set meta, else scan line flags).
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
			if ( $item instanceof \WC_Order_Item ) {
				$key = SupplierFlag::fromOrderItem( $item );
				if ( null !== $key ) {
					$found[ $key->value ] = true;
				}
			}
		}
		return array_keys( $found );
	}
}
