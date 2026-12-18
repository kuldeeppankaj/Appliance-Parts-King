<?php
/**
 * Submits an Encompass return request for a delivered order.
 *
 * Ports the theme's Encompass_ReturnOrder. As in the theme, the automatic
 * trigger is intentionally NOT wired (the theme had its hook commented out) —
 * return_order() is exposed for programmatic/manual use (e.g. an admin action
 * or a future return-request UI). register() is a no-op placeholder so the
 * class participates in the container uniformly.
 *
 * @package EncompassEngine
 */

namespace EncompassEngine\Order;

use EncompassEngine\Api\Client;
use EncompassEngine\Api\Endpoints;
use EncompassEngine\Api\Exceptions\ApiException;
use EncompassEngine\Config\Settings;
use EncompassEngine\Support\Logger;

defined( 'ABSPATH' ) || exit;

class Returner {

	const GUARD_META = 'encompass_returned';

	/** @var Client */
	private $client;

	/** @var Settings */
	private $settings;

	/** @var ReferenceNumber */
	private $reference;

	/** @var Logger */
	private $logger;

	public function __construct( Client $client, Settings $settings, ReferenceNumber $reference, Logger $logger ) {
		$this->client    = $client;
		$this->settings  = $settings;
		$this->reference = $reference;
		$this->logger    = $logger;
	}

	/**
	 * Wire the return request to the "return-initiated" WC status: when an order
	 * moves there (e.g. via the admin "Mark as Return Initiated" bulk action), we
	 * submit the Encompass return request. return_order() still validates that the
	 * order is actually delivered before contacting Encompass.
	 *
	 * @return void
	 */
	public function register() {
		if ( ! $this->settings->orders_enabled() ) {
			return;
		}
		add_action( 'woocommerce_order_status_return-initiated', array( $this, 'on_return_initiated' ), 10, 1 );
	}

	/**
	 * Hook callback: submit the Encompass return for the order.
	 *
	 * @param int $order_id Order id.
	 * @return void
	 */
	public function on_return_initiated( $order_id ) {
		$result = $this->return_order( (int) $order_id );

		$order = wc_get_order( (int) $order_id );
		if ( $order instanceof \WC_Order ) {
			if ( ! empty( $result['success'] ) ) {
				$order->add_order_note( __( 'Encompass return request submitted.', 'encompass-engine' ) );
			} else {
				$order->add_order_note( sprintf(
					/* translators: %s: reason */
					__( 'Encompass return not submitted: %s', 'encompass-engine' ),
					isset( $result['message'] ) ? (string) $result['message'] : 'unknown error'
				) );
			}
			$order->save();
		}

		if ( defined( 'ENCOMPASS_DEBUG' ) && ENCOMPASS_DEBUG && function_exists( 'error_log' ) ) {
			error_log( '[encompass-return] order #' . (int) $order_id . ' => ' . wp_json_encode( $result ) );
		}
	}

	/**
	 * Submit a return request for a delivered order.
	 *
	 * @param int $order_id Order id.
	 * @return array{success:bool, message?:string, response?:mixed}
	 */
	public function return_order( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return array( 'success' => false, 'message' => 'Order not found.' );
		}
		if ( 'yes' === $order->get_meta( self::GUARD_META ) ) {
			return array( 'success' => false, 'message' => 'Return already submitted.' );
		}

		$reference = $order->get_meta( ReferenceNumber::META_KEY );
		if ( ! $reference ) {
			return array( 'success' => false, 'message' => 'Reference number missing.' );
		}

		try {
			$status  = $this->client->call( Endpoints::ORDER_STATUS, array( 'referenceNumber' => (string) $reference ) );
			$records = $status->get( 'records', array() );
		} catch ( ApiException $e ) {
			$this->logger->error( 'Return aborted; status lookup failed.', array( 'order' => $order_id, 'error' => $e->getMessage() ) );
			return array( 'success' => false, 'message' => 'Could not verify order status.' );
		}

		if ( empty( $records ) || ! is_array( $records ) ) {
			return array( 'success' => false, 'message' => 'No Encompass records found.' );
		}

		$is_delivered   = false;
		$invoice_number = null;
		$parts          = array();

		foreach ( $records as $record ) {
			$invoice_number = $record['invoiceNumber'] ?? $invoice_number;

			if ( ! empty( $record['carrierActivity']['code'] ) && 'D' === strtoupper( $record['carrierActivity']['code'] ) ) {
				$is_delivered = true;
			}

			foreach ( (array) ( $record['parts'] ?? array() ) as $part ) {
				if ( strtoupper( $part['status'] ?? '' ) === 'SHIPPED' ) {
					$is_delivered = true;
				}
				$parts[] = array(
					'lineNumber'             => (string) ( $part['lineNumber'] ?? '' ),
					'basePN'                 => $part['basePN'] ?? '',
					'returnQuantity'         => (string) ( $part['orderQuantity'] ?? 1 ),
					'returnType'             => '1',
					'reasonCode'             => 'RTS',
					'modelNumber'            => $part['modelNumber'] ?? '',
					'serialNumber'           => $part['serialNumber'] ?? '',
					'replacementOrderNumber' => '',
				);
			}
		}

		if ( ! $is_delivered ) {
			return array( 'success' => false, 'message' => 'Order not delivered yet, cannot return.' );
		}
		if ( empty( $parts ) ) {
			return array( 'success' => false, 'message' => 'No items available for return.' );
		}

		try {
			$response = $this->client->call(
				Endpoints::RETURN_REQUEST,
				array(
					'customerType'          => '',
					'useCustomerCross'      => '',
					'invoiceNumber'         => $invoice_number,
					'returnReferenceNumber' => '',
					'returnServiceLabel'    => 'n',
					'returnTrackingNumber'  => '',
					'parts'                 => $parts,
				),
				array( 'timeout' => 120 )
			);
		} catch ( ApiException $e ) {
			$this->logger->error( 'Return request failed.', array( 'order' => $order_id, 'error' => $e->getMessage() ) );
			return array( 'success' => false, 'message' => 'Return request failed.' );
		}

		$order->update_meta_data( self::GUARD_META, 'yes' );
		$order->save();

		return array( 'success' => true, 'response' => $response->raw() );
	}
}
