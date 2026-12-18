<?php

declare( strict_types=1 );

namespace SupplierHub\Orders;

use SupplierHub\Contracts\SupplierKey;
use SupplierHub\Flag\SupplierFlag;

/**
 * Module 6.3 — consolidate each supplier plugin's submission result into ONE
 * unified record on the WC order (`_shub_supplier_orders`) and surface it in
 * the admin order screen.
 *
 * Strategy A: each plugin submits + writes its OWN result meta. This reads
 * those, per supplier involved in the order, into a single Hub structure:
 *
 *   _shub_supplier_orders = [
 *     'msupply'   => [ status, reference, order_numbers, error ],
 *     'encompass' => [ status, reference, order_numbers, error ],
 *   ]
 *
 * Runs at priority 50 on the submission hooks — AFTER both plugins' submitters
 * (priority 20) have written their result meta.
 */
final class OrderStatusCollector {

	/** Unified per-supplier order record (reuses the Phase-4 reserved key). */
	public const META_UNIFIED = SupplierFlag::META_ORDER_REFS;

	// mSupply plugin meta keys.
	private const MS_STATUS        = '_msce_msupply_status';
	private const MS_ORDER_NUMBER  = '_msce_msupply_order_number';
	private const MS_ORDER_NUMBERS = '_msce_msupply_order_numbers';
	private const MS_LAST_ERROR    = '_msce_msupply_last_error';

	// Encompass plugin meta key (reference number).
	private const ENC_REFERENCE = 'encompass_reference_number';

	public function register(): void {
		foreach ( array( 'woocommerce_payment_complete', 'woocommerce_order_status_processing' ) as $hook ) {
			add_action( $hook, array( $this, 'collect' ), 50 );
		}
		// Also after Encompass's checkout-time submission (COD/manual orders).
		add_action( 'woocommerce_checkout_order_processed', array( $this, 'collect' ), 50 );

		// Admin order screen: show the per-supplier submission status.
		add_action( 'add_meta_boxes', array( $this, 'addMetabox' ) );
	}

	/**
	 * Read each plugin's result meta into the unified Hub record.
	 *
	 * @param int $order_id
	 */
	public function collect( $order_id ): void {
		$order = function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : null;
		if ( ! $order ) {
			return;
		}

		$suppliers = $this->suppliersOnOrder( $order );
		if ( empty( $suppliers ) ) {
			return;
		}

		$unified = is_array( $order->get_meta( self::META_UNIFIED ) ) ? $order->get_meta( self::META_UNIFIED ) : array();

		if ( in_array( SupplierKey::MSUPPLY->value, $suppliers, true ) ) {
			$status = (string) $order->get_meta( self::MS_STATUS );
			$unified['msupply'] = array(
				'status'        => '' !== $status ? $status : 'pending',
				'reference'     => (string) $order->get_meta( self::MS_ORDER_NUMBER ),
				'order_numbers' => (array) ( $order->get_meta( self::MS_ORDER_NUMBERS ) ?: array() ),
				'error'         => (string) $order->get_meta( self::MS_LAST_ERROR ),
			);
		}

		if ( in_array( SupplierKey::ENCOMPASS->value, $suppliers, true ) ) {
			$ref = (string) $order->get_meta( self::ENC_REFERENCE );
			$unified['encompass'] = array(
				// Encompass persists a reference on submit; treat presence as submitted.
				'status'        => '' !== $ref ? 'submitted' : 'pending',
				'reference'     => $ref,
				'order_numbers' => array(),
				'error'         => '',
			);
		}

		$order->update_meta_data( self::META_UNIFIED, $unified );
		$order->save();
	}

	/**
	 * The suppliers involved in this order (from the Hub order-set meta, falling
	 * back to scanning line flags).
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

	// --- Admin display ------------------------------------------------------

	public function addMetabox(): void {
		// Register for both the legacy post-based order screen and the HPOS
		// order screen; WP ignores screens that don't apply.
		add_meta_box(
			'shub_supplier_orders',
			__( 'Supplier Orders', 'supplier-hub' ),
			array( $this, 'renderMetabox' ),
			array( 'shop_order', 'woocommerce_page_wc-orders' ),
			'side',
			'default'
		);
	}

	/**
	 * @param mixed $post_or_order
	 */
	public function renderMetabox( $post_or_order ): void {
		$order = $post_or_order instanceof \WC_Order
			? $post_or_order
			: ( isset( $post_or_order->ID ) && function_exists( 'wc_get_order' ) ? wc_get_order( $post_or_order->ID ) : null );

		if ( ! $order ) {
			echo '<p>' . esc_html__( 'No order.', 'supplier-hub' ) . '</p>';
			return;
		}

		$unified = $order->get_meta( self::META_UNIFIED );
		if ( ! is_array( $unified ) || empty( $unified ) ) {
			echo '<p>' . esc_html__( 'No supplier submissions recorded.', 'supplier-hub' ) . '</p>';
			return;
		}

		echo '<ul style="margin:0;">';
		foreach ( $unified as $supplier => $info ) {
			$label  = 'msupply' === $supplier ? 'mSupply' : ( 'encompass' === $supplier ? 'Encompass' : $supplier );
			$status = (string) ( $info['status'] ?? 'unknown' );
			$ref    = (string) ( $info['reference'] ?? '' );
			$error  = (string) ( $info['error'] ?? '' );

			$color = 'submitted' === $status ? '#1a7f37' : ( 'failed' === $status ? '#d63638' : '#8a6d3b' );

			echo '<li style="margin-bottom:8px;">';
			echo '<strong>' . esc_html( $label ) . ':</strong> ';
			echo '<span style="color:' . esc_attr( $color ) . ';text-transform:capitalize;">' . esc_html( $status ) . '</span>';
			if ( '' !== $ref ) {
				echo '<br><small>' . esc_html__( 'Ref:', 'supplier-hub' ) . ' ' . esc_html( $ref ) . '</small>';
			}
			if ( '' !== $error ) {
				echo '<br><small style="color:#d63638;">' . esc_html( $error ) . '</small>';
			}
			echo '</li>';
		}
		echo '</ul>';

		// API RESPONSE only (per supplier) — no request payload, no call log.
		$calls = $order->get_meta( SupplierApiCapture::META_CALLS );
		if ( is_array( $calls ) && ! empty( $calls ) ) {
			// Keep the LAST response per supplier (a retry would add a 2nd row).
			$latest = array();
			foreach ( $calls as $call ) {
				$sup = (string) ( $call['supplier'] ?? '' );
				if ( '' !== $sup ) {
					$latest[ $sup ] = $call;
				}
			}

			echo '<hr><p style="margin:8px 0 4px;"><strong>' . esc_html__( 'API response', 'supplier-hub' ) . '</strong></p>';
			foreach ( $latest as $sup => $call ) {
				$label = 'msupply' === $sup ? 'mSupply' : ( 'encompass' === $sup ? 'Encompass' : $sup );
				echo '<p style="margin:6px 0 2px;font-weight:600;">' . esc_html( $label )
					. ' <span style="font-weight:400;color:#777;">(HTTP ' . esc_html( (string) ( $call['code'] ?? 0 ) ) . ')</span></p>';
				// Request payload (helps diagnose 4xx/5xx — what we actually sent).
				if ( '' !== (string) ( $call['request'] ?? '' ) ) {
					echo '<p style="margin:4px 0 2px;font-size:11px;color:#777;">' . esc_html__( 'Request:', 'supplier-hub' ) . '</p>';
					echo '<pre style="white-space:pre-wrap;word-break:break-word;background:#f0f6ff;padding:8px;max-height:200px;overflow:auto;font-size:11px;">'
						. esc_html( (string) $call['request'] ) . '</pre>';
				}
				echo '<p style="margin:4px 0 2px;font-size:11px;color:#777;">' . esc_html__( 'Response:', 'supplier-hub' ) . '</p>';
				echo '<pre style="white-space:pre-wrap;word-break:break-word;background:#f6f7f7;padding:8px;max-height:220px;overflow:auto;font-size:11px;">'
					. esc_html( (string) ( $call['response'] ?? '' ) ) . '</pre>';
			}
		}

		$this->renderMsupplyStepLog( $order );
	}

	/**
	 * Full mSupply step log (cartorder → cartstatus → validateaddress →
	 * purchaseorder) with each step's request AND response payload, read from
	 * mSupply's own order_logs table. This shows what was reserved at cartorder
	 * vs what was sent at purchaseorder — essential for diagnosing a
	 * purchaseorder 500 that the normalized "Unknown error" line hides.
	 *
	 * @param \WC_Order $order
	 */
	private function renderMsupplyStepLog( \WC_Order $order ): void {
		if ( ! class_exists( '\MSCE\Orders\OrderSubmissionLogger' ) ) {
			return;
		}

		$rows = \MSCE\Orders\OrderSubmissionLogger::for_order( (int) $order->get_id() );
		if ( ! is_array( $rows ) || empty( $rows ) ) {
			return;
		}

		echo '<hr><p style="margin:8px 0 4px;"><strong>' . esc_html__( 'mSupply step log (request + response)', 'supplier-hub' ) . '</strong></p>';

		foreach ( $rows as $row ) {
			$step   = (string) ( $row['step'] ?? '' );
			$status = (string) ( $row['status'] ?? '' );
			$color  = 'success' === $status ? '#1a7f37' : '#d63638';

			echo '<p style="margin:6px 0 2px;font-weight:600;">' . esc_html( $step )
				. ' <span style="font-weight:400;color:' . esc_attr( $color ) . ';">' . esc_html( $status ) . '</span></p>';

			if ( '' !== (string) ( $row['error_message'] ?? '' ) ) {
				echo '<p style="margin:2px 0;font-size:11px;color:#d63638;word-break:break-word;">' . esc_html( (string) $row['error_message'] ) . '</p>';
			}
			if ( '' !== (string) ( $row['request_payload'] ?? '' ) ) {
				echo '<p style="margin:4px 0 2px;font-size:11px;color:#777;">' . esc_html__( 'Request:', 'supplier-hub' ) . '</p>';
				echo '<pre style="white-space:pre-wrap;word-break:break-word;background:#f0f6ff;padding:8px;max-height:200px;overflow:auto;font-size:11px;">'
					. esc_html( (string) $row['request_payload'] ) . '</pre>';
			}
			if ( '' !== (string) ( $row['response_payload'] ?? '' ) ) {
				echo '<p style="margin:4px 0 2px;font-size:11px;color:#777;">' . esc_html__( 'Response:', 'supplier-hub' ) . '</p>';
				echo '<pre style="white-space:pre-wrap;word-break:break-word;background:#f6f7f7;padding:8px;max-height:200px;overflow:auto;font-size:11px;">'
					. esc_html( (string) $row['response_payload'] ) . '</pre>';
			}
		}
	}
}
