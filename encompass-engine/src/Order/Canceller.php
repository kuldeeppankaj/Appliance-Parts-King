<?php
/**
 * Cancels an Encompass order when the WooCommerce order is cancelled.
 *
 * Ports the theme's Encompass_CancelOrder and FIXES a bug: the theme `return`ed
 * the API response inside the records loop, so it only ever cancelled the first
 * record and never set the `encompass_cancelled` guard meta (meaning a re-cancel
 * could fire again). Here we cancel every record, then mark the guard once.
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

class Canceller {

	const GUARD_META = 'encompass_cancelled';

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
	 * @return void
	 */
	public function register() {
		if ( ! $this->settings->orders_enabled() ) {
			return;
		}
		add_action( 'woocommerce_order_status_cancelled', array( $this, 'cancel' ), 5, 1 );
	}

	/**
	 * Hook callback: cancel the Encompass order behind a cancelled WC order.
	 *
	 * @param int $order_id Order id.
	 * @return void
	 */
	public function cancel( $order_id ) {
		$this->cancel_now( $order_id );
	}

	/**
	 * Cancel an order's parts in Encompass and return the raw API response of
	 * the last cancel call (for synchronous callers like the guest-cancel REST
	 * flow). Idempotent via the guard meta, so a subsequent status-change hook
	 * won't double-cancel.
	 *
	 * @param int $order_id Order id.
	 * @return array{status?:array} Raw Encompass cancel response, or [] .
	 */
	public function cancel_now( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return array();
		}
		if ( 'yes' === $order->get_meta( self::GUARD_META ) ) {
			return array(); // Already cancelled.
		}

		$reference = $order->get_meta( ReferenceNumber::META_KEY );
		if ( ! $reference ) {
			$this->logger->warning( 'Cancel skipped; no reference number.', array( 'order' => $order_id ) );
			return array();
		}

		try {
			$status  = $this->client->call( Endpoints::ORDER_STATUS, array( 'referenceNumber' => (string) $reference ) );
			$records = $status->get( 'records', array() );
		} catch ( ApiException $e ) {
			$this->logger->error( 'Cancel aborted; status lookup failed.', array( 'order' => $order_id, 'error' => $e->getMessage() ) );
			return array();
		}

		if ( empty( $records ) || ! is_array( $records ) ) {
			$this->logger->warning( 'Cancel skipped; no Encompass records.', array( 'order' => $order_id ) );
			return array();
		}

		$any_cancelled = false;
		$last_response = array();

		foreach ( $records as $record ) {
			$parts = array();
			foreach ( (array) ( $record['parts'] ?? array() ) as $part ) {
				$parts[] = array(
					'lineNumber'     => (string) ( $part['lineNumber'] ?? '' ),
					'basePN'         => $part['basePN'] ?? '',
					'cancelQuantity' => (string) ( $part['orderQuantity'] ?? '' ),
				);
			}
			if ( empty( $parts ) ) {
				continue;
			}

			try {
				$response      = $this->client->call(
					Endpoints::CANCEL_ORDER,
					array(
						'customerType'     => '',
						'useCustomerCross' => '',
						'orderNumber'      => $record['orderNumber'] ?? '',
						'parts'            => $parts,
					)
				);
				$last_response = $response->raw();
				$any_cancelled = true;
			} catch ( ApiException $e ) {
				$this->logger->error( 'Cancel API call failed.', array( 'order' => $order_id, 'orderNumber' => $record['orderNumber'] ?? '', 'error' => $e->getMessage() ) );
			}
		}

		if ( $any_cancelled ) {
			$order->update_meta_data( self::GUARD_META, 'yes' );
			$order->save();
		}

		return $last_response;
	}
}
