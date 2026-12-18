<?php

declare( strict_types=1 );

namespace SupplierHub\Return_;

use SupplierHub\Support\Logger;

/**
 * Processes an approved return request: calls the supplier return API and writes
 * the RMA / return-address / label data onto the WC order (replicates WRM's
 * approve_request success/failure paths).
 *
 * Encompass now: delegates to the Encompass plugin's Returner (which validates
 * delivery, builds the parts payload from the Encompass status records, and
 * submits JSON.RETURN.REQUEST) — so we DON'T depend on the broken theme class
 * CronEncompass_OrderStatusUpdate. mSupply / mixed are added here later.
 */
final class ReturnProcessor {

	public function __construct( private readonly Logger $logger ) {}

	/**
	 * Approve + process a return request. Returns the outcome for the admin UI.
	 *
	 * @return array{ok:bool,message:string}
	 */
	public function approve( int $request_id ): array {
		if ( get_post_type( $request_id ) !== ReturnRequest::POST_TYPE ) {
			return array( 'ok' => false, 'message' => 'Not a return request.' );
		}
		if ( ReturnRequest::status( $request_id ) !== ReturnRequest::ST_PENDING ) {
			return array( 'ok' => false, 'message' => 'Request is not pending.' );
		}

		$order_id = (int) get_post_meta( $request_id, ReturnRequest::M_ORDER_ID, true );
		$order    = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order ) {
			ReturnRequest::setStatus( $request_id, ReturnRequest::ST_FAILED );
			return array( 'ok' => false, 'message' => 'Order not found.' );
		}

		// Idempotency — never double-submit a return.
		if ( 'yes' === (string) $order->get_meta( ReturnRequest::O_RETURNED ) ) {
			ReturnRequest::setStatus( $request_id, ReturnRequest::ST_FAILED );
			delete_post_meta( $order_id, ReturnRequest::O_PENDING );
			return array( 'ok' => false, 'message' => 'This order was already returned.' );
		}

		ReturnRequest::setStatus( $request_id, ReturnRequest::ST_APPROVED );

		// Submit the return with the supplier. Encompass only for now.
		$result = $this->submitEncompass( $order );

		update_post_meta( $request_id, ReturnRequest::M_API_RESP, $result['response'] );

		if ( empty( $result['ok'] ) ) {
			ReturnRequest::setStatus( $request_id, ReturnRequest::ST_FAILED );
			$order->add_order_note( sprintf(
				/* translators: %s: message */
				__( 'Return request failed: %s', 'supplier-hub' ),
				(string) $result['message']
			) );
			$order->save();
			do_action( 'wrm_return_request_failed', $request_id, $order_id );
			return array( 'ok' => false, 'message' => (string) $result['message'] );
		}

		// Success — write RMA / return address / label onto the order + request.
		$rma  = (string) ( $result['rma'] ?? '' );
		$addr = $result['return_address'] ?? array();
		$svc  = $result['return_service'] ?? array();

		$order->update_meta_data( ReturnRequest::M_RMA, $rma );
		// Order-side return address key (synced to Zoho Return_Address on update).
		$order->update_meta_data( ReturnRequest::O_RETURN_ADDR, $addr );
		$order->update_meta_data( '_wrm_return_service', $svc );
		$order->update_meta_data( '_wrm_return_tracking_number', (string) ( $svc['number'] ?? '' ) );
		$order->update_meta_data( '_wrm_return_label_link', (string) ( $svc['link'] ?? '' ) );
		$order->update_meta_data( '_wrm_return_label_image', (string) ( $svc['image'] ?? '' ) );
		$order->update_meta_data( '_wrm_return_service_reject', (string) ( $svc['reject'] ?? '' ) );
		$order->update_meta_data( ReturnRequest::M_API_RESP, $result['response'] );
		$order->update_meta_data( ReturnRequest::O_RETURNED, 'yes' );
		$order->delete_meta_data( ReturnRequest::O_PENDING );
		$order->save();

		update_post_meta( $request_id, ReturnRequest::M_RMA, $rma );
		update_post_meta( $request_id, ReturnRequest::M_RETURN_ADDR, $addr );
		ReturnRequest::setStatus( $request_id, ReturnRequest::ST_SUCCESS );

		$order->update_status(
			ReturnStatuses::STATUS_INITIATED,
			sprintf( /* translators: %s: rma */ __( 'Return submitted to supplier. RMA: %s', 'supplier-hub' ), $rma )
		);

		do_action( 'wrm_return_request_approved', $request_id, $order_id );
		return array( 'ok' => true, 'message' => 'Return submitted. RMA: ' . $rma );
	}

	/** Reject a return request. */
	public function reject( int $request_id, string $reason ): array {
		if ( ReturnRequest::status( $request_id ) !== ReturnRequest::ST_PENDING ) {
			return array( 'ok' => false, 'message' => 'Request is not pending.' );
		}
		if ( '' === trim( $reason ) ) {
			return array( 'ok' => false, 'message' => 'A rejection reason is required.' );
		}
		$order_id = (int) get_post_meta( $request_id, ReturnRequest::M_ORDER_ID, true );

		update_post_meta( $request_id, ReturnRequest::M_REJECT_RSN, $reason );
		ReturnRequest::setStatus( $request_id, ReturnRequest::ST_REJECTED );

		$order = wc_get_order( $order_id );
		if ( $order instanceof \WC_Order ) {
			$order->update_meta_data( ReturnRequest::M_REJECT_RSN, $reason );
			$order->delete_meta_data( ReturnRequest::O_PENDING );
			$order->save();
			$order->update_status( ReturnStatuses::STATUS_REJECTED, __( 'Return request rejected.', 'supplier-hub' ) );
		}
		do_action( 'wrm_return_request_rejected', $request_id, $order_id );
		return array( 'ok' => true, 'message' => 'Return request rejected.' );
	}

	/**
	 * Submit the Encompass return via the Encompass plugin's Returner and parse
	 * the RMA / return-address / service from the raw response.
	 *
	 * @return array{ok:bool,message:string,response:mixed,rma?:string,return_address?:array,return_service?:array}
	 */
	private function submitEncompass( \WC_Order $order ): array {
		if ( ! class_exists( '\EncompassEngine\Plugin' ) ) {
			return array( 'ok' => false, 'message' => 'Encompass plugin not available.', 'response' => null );
		}

		try {
			$returner = \EncompassEngine\Plugin::instance()->container()->get( \EncompassEngine\Order\Returner::class );
		} catch ( \Throwable $e ) {
			return array( 'ok' => false, 'message' => 'Encompass Returner not available: ' . $e->getMessage(), 'response' => null );
		}

		$res = $returner->return_order( (int) $order->get_id() );

		if ( empty( $res['success'] ) ) {
			return array(
				'ok'       => false,
				'message'  => (string) ( $res['message'] ?? 'Encompass return failed.' ),
				'response' => $res['response'] ?? $res,
			);
		}

		// Parse RMA / address / service from the raw Encompass response body.data.
		$raw  = is_array( $res['response'] ?? null ) ? $res['response'] : array();
		$data = isset( $raw['data'] ) && is_array( $raw['data'] ) ? $raw['data'] : array();

		$rma = (string) ( $data['rmaNumber'] ?? ( $data['returnReferenceNumber'] ?? '' ) );

		return array(
			'ok'             => true,
			'message'        => 'Return submitted.',
			'response'       => $raw,
			'rma'            => $rma,
			'return_address' => isset( $data['returnAddress'] ) && is_array( $data['returnAddress'] ) ? $data['returnAddress'] : array(),
			'return_service' => isset( $data['returnService'] ) && is_array( $data['returnService'] ) ? $data['returnService'] : array(),
		);
	}
}
