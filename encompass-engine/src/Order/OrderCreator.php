<?php
/**
 * Creates the Encompass order after WooCommerce checkout.
 *
 * Ports the theme's Encompass_CreateOrder. Two differences, both deliberate:
 *  - reads the cart summary from the WC session / order meta (set by the cart
 *    bridge in Phase 5) instead of raw $_SESSION;
 *  - ship-to verification does NOT block checkout on a transport error (only on
 *    an explicit "errors" response from Encompass), so an API hiccup can't wedge
 *    your checkout. The theme blocked on any empty response.
 *
 * @package EncompassEngine
 */

namespace EncompassEngine\Order;

use EncompassEngine\Api\Client;
use EncompassEngine\Api\Endpoints;
use EncompassEngine\Api\Exceptions\ApiException;
use EncompassEngine\Cart\WooBridge;
use EncompassEngine\Config\Settings;
use EncompassEngine\Support\Logger;

defined( 'ABSPATH' ) || exit;

class OrderCreator {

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
		add_action( 'woocommerce_after_checkout_validation', array( $this, 'validate_ship_to' ), 10, 2 );
		add_action( 'woocommerce_checkout_order_processed', array( $this, 'handle' ), 10, 1 );
	}

	/**
	 * Validate the shipping address against Encompass before the order is placed.
	 *
	 * @param array     $data   Posted checkout data.
	 * @param \WP_Error $errors Error bag.
	 * @return void
	 */
	public function validate_ship_to( $data, $errors ) {
		$payload = array(
			'shipToAddress' => array(
				'name'        => trim( ( $data['shipping_first_name'] ?? '' ) . ' ' . ( $data['shipping_last_name'] ?? '' ) ),
				'address1'    => $data['shipping_address_1'] ?? '',
				'address2'    => $data['shipping_address_2'] ?? '',
				'city'        => $data['shipping_city'] ?? '',
				'state'       => $data['shipping_state'] ?? '',
				'zipCode'     => $data['shipping_postcode'] ?? '',
				'countryCode' => $data['shipping_country'] ?? '',
				'phoneNumber' => $data['billing_phone'] ?? '',
			),
		);

		try {
			$response = $this->client->call( Endpoints::SHIP_TO, $payload );
		} catch ( ApiException $e ) {
			// Don't block checkout on a transport failure.
			$this->logger->warning( 'Ship-to verification could not run; allowing checkout.', array( 'error' => $e->getMessage() ) );
			return;
		}

		$raw = $response->raw();
		if ( isset( $raw['errors'] ) ) {
			$errors->add( 'encompass_shipto_error', __( 'We cannot ship to this address. Please check your shipping details.', 'encompass-engine' ) );
		}
	}

	/**
	 * Create the Encompass order once WooCommerce has processed checkout.
	 *
	 * @param int $order_id Order id.
	 * @return void
	 */
	public function handle( $order_id ) {
		$order = $order_id ? wc_get_order( $order_id ) : false;
		if ( ! $order ) {
			return;
		}

		$data = $this->prepare_order_data( $order );
		if ( empty( $data ) ) {
			$this->logger->warning( 'No Encompass order payload built; skipping.', array( 'order' => $order_id ) );
			return;
		}

		try {
			$response = $this->client->call( Endpoints::CREATE_ORDER, $data );
			$this->logger->info( 'Encompass order created.', array( 'order' => $order_id, 'errorCode' => $response->error_code() ) );
		} catch ( ApiException $e ) {
			$this->logger->error( 'Encompass order creation failed.', array( 'order' => $order_id, 'error' => $e->getMessage() ) );
		}

		// Persist the reference regardless, so status sync / cancel can find it.
		$order->update_meta_data( ReferenceNumber::META_KEY, $this->reference->build( $order_id ) );
		$order->save();
	}

	/**
	 * Build the createOrder payload from the order + cart summary.
	 *
	 * @param \WC_Order $order Order.
	 * @return array Empty if invalid.
	 */
	private function prepare_order_data( $order ) {
		$summary = $this->get_summary( $order );
		if ( empty( $summary ) ) {
			$this->logger->warning( 'Cart summary missing for order.', array( 'order' => $order->get_id() ) );
			return array();
		}

		$ship_to = array(
			'name'        => trim( $order->get_shipping_first_name() . ' ' . $order->get_shipping_last_name() ),
			'address1'    => $order->get_shipping_address_1(),
			'city'        => $order->get_shipping_city(),
			'state'       => $order->get_shipping_state(),
			'zipCode'     => $order->get_shipping_postcode(),
			'countryCode' => $order->get_shipping_country(),
			'phoneNumber' => $order->get_billing_phone(),
		);
		foreach ( $ship_to as $key => $value ) {
			if ( empty( $value ) ) {
				$this->logger->warning( 'Ship-to validation failed; missing field.', array( 'order' => $order->get_id(), 'field' => $key ) );
				return array();
			}
		}

		$parts = array();
		foreach ( $summary as $item ) {
			if ( ! is_array( $item ) ) {
				continue; // Skip the scalar summary entries (cart_total, etc).
			}
			if ( empty( $item['partNumber'] ) || empty( $item['mfgCode'] ) ) {
				continue;
			}
			$parts[] = array(
				'basePN'           => $item['basePN'] ?? '',
				'mfgCode'          => $item['mfgCode'],
				'partNumber'       => $item['partNumber'],
				'orderQuantity'    => (string) ( $item['quantity'] ?? 1 ),
				'allowAutoSub'     => 'N',
				'symptomID'        => $item['symptom_id'] ?? '',
				'customPartFields' => array( array( 'value' => '' ) ),
			);
		}

		if ( empty( $parts ) ) {
			return array();
		}

		return array(
			'referenceNumber1'      => $this->reference->build( $order->get_id() ),
			'shipToAddress'         => array(
				'name'        => $ship_to['name'],
				'address1'    => $ship_to['address1'],
				'address2'    => $order->get_shipping_address_2(),
				'city'        => $ship_to['city'],
				'state'       => $ship_to['state'],
				'zipCode'     => $ship_to['zipCode'],
				'countryCode' => $ship_to['countryCode'],
				'phoneNumber' => $ship_to['phoneNumber'],
			),
			'emailAddress'          => $this->settings->order_email(),
			'requestLocationNumber' => '1',
			'parts'                 => $parts,
			'customOrderFields'     => array( array( 'value' => '' ) ),
		);
	}

	/**
	 * Resolve the cart summary: WC session first, then order meta (both set by
	 * the cart bridge), never $_SESSION.
	 *
	 * @param \WC_Order $order Order.
	 * @return array
	 */
	private function get_summary( $order ) {
		$summary = ( function_exists( 'WC' ) && WC()->session ) ? WC()->session->get( WooBridge::SUMMARY_KEY ) : null;

		if ( empty( $summary ) ) {
			$meta = $order->get_meta( 'custom_cart_summary' );
			if ( $meta ) {
				$decoded = json_decode( $meta, true );
				if ( is_array( $decoded ) ) {
					$summary = $decoded;
				}
			}
		}

		return is_array( $summary ) ? $summary : array();
	}
}
