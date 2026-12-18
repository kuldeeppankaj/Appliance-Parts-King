<?php

declare( strict_types=1 );

namespace SupplierHub\Orders;

/**
 * Module 6 — capture the supplier order-API request + response for the admin
 * "Supplier Orders" metabox.
 *
 * The supplier plugins submit orders via wp_remote_post() but don't persist the
 * full request/response on the order. WordPress fires `http_api_debug` for every
 * HTTP request with the response + the request args. We listen ONLY during the
 * order-submission window (set by the payment hook) and capture the calls whose
 * URL matches a known supplier order endpoint, storing them on the order.
 *
 * Endpoints matched:
 *   Encompass createOrder → URL path contains "/restfulservice/createOrder"
 *   mSupply   order       → URL path contains "/orders/cart"|"/orders/purchase"
 *
 * Stored on the order as `_shub_api_calls` = [ { supplier, endpoint, request,
 * response, code, ts }, ... ] (secrets redacted).
 */
final class SupplierApiCapture {

	public const META_CALLS = '_shub_api_calls';

	/** Endpoint fragments → supplier key. */
	private const ENDPOINTS = array(
		'/restfulservice/createOrder' => 'encompass',
		'/orders/cart'                => 'msupply',
		'/orders/purchase'            => 'msupply',
	);

	/** Current WC order id during a submission window (0 = not capturing). */
	private int $activeOrderId = 0;

	public function register(): void {
		// Open/close the capture window around supplier submission. mSupply
		// submits at priority 20 on the payment/processing hooks; ENCOMPASS
		// submits at priority 10 on `woocommerce_checkout_order_processed` (fires
		// at checkout, e.g. for COD/manual orders that never hit
		// payment_complete). We must wrap ALL of these so no supplier's API call
		// is missed.
		foreach ( array( 'woocommerce_payment_complete', 'woocommerce_order_status_processing' ) as $hook ) {
			add_action( $hook, array( $this, 'openWindow' ), 5 );
			add_action( $hook, array( $this, 'closeWindow' ), 60 );
		}
		// Encompass's checkout-time submission: open before its priority-10
		// handler, close after.
		add_action( 'woocommerce_checkout_order_processed', array( $this, 'openWindow' ), 1 );
		add_action( 'woocommerce_checkout_order_processed', array( $this, 'closeWindow' ), 99 );
	}

	/**
	 * @param int $order_id
	 */
	public function openWindow( $order_id ): void {
		$this->activeOrderId = (int) $order_id;
		add_action( 'http_api_debug', array( $this, 'onHttp' ), 10, 5 );
	}

	public function closeWindow(): void {
		remove_action( 'http_api_debug', array( $this, 'onHttp' ), 10 );
		$this->activeOrderId = 0;
	}

	/**
	 * http_api_debug callback.
	 *
	 * @param array|\WP_Error $response The response or WP_Error.
	 * @param string          $context  'response'|'transport'.
	 * @param string          $class    Transport class.
	 * @param array           $args     Request args (method, body, headers…).
	 * @param string          $url      Request URL.
	 */
	public function onHttp( $response, $context, $class, $args, $url ): void {
		if ( $this->activeOrderId <= 0 || 'response' !== $context ) {
			return;
		}

		$supplier = $this->matchSupplier( (string) $url );
		if ( '' === $supplier ) {
			return;
		}

		$order = function_exists( 'wc_get_order' ) ? wc_get_order( $this->activeOrderId ) : null;
		if ( ! $order ) {
			return;
		}

		$request_body  = isset( $args['body'] ) ? $args['body'] : '';
		$response_body = '';
		$code          = 0;
		if ( is_wp_error( $response ) ) {
			$response_body = $response->get_error_message();
		} else {
			$response_body = function_exists( 'wp_remote_retrieve_body' ) ? (string) wp_remote_retrieve_body( $response ) : '';
			$code          = function_exists( 'wp_remote_retrieve_response_code' ) ? (int) wp_remote_retrieve_response_code( $response ) : 0;
		}

		$calls   = is_array( $order->get_meta( self::META_CALLS ) ) ? $order->get_meta( self::META_CALLS ) : array();
		$calls[] = array(
			'supplier' => $supplier,
			'endpoint' => $this->endpointLabel( (string) $url ),
			'request'  => $this->redact( $request_body ),
			'response' => $this->truncate( $response_body ),
			'code'     => $code,
			'ts'       => gmdate( 'Y-m-d H:i:s' ) . ' UTC',
		);

		$order->update_meta_data( self::META_CALLS, $calls );
		$order->save();
	}

	private function matchSupplier( string $url ): string {
		foreach ( self::ENDPOINTS as $fragment => $supplier ) {
			if ( false !== strpos( $url, $fragment ) ) {
				return $supplier;
			}
		}
		return '';
	}

	private function endpointLabel( string $url ): string {
		foreach ( array_keys( self::ENDPOINTS ) as $fragment ) {
			if ( false !== strpos( $url, $fragment ) ) {
				return $fragment;
			}
		}
		return $url;
	}

	/**
	 * Redact credentials from a JSON request body before storing.
	 *
	 * @param mixed $body
	 */
	private function redact( $body ): string {
		$str = is_string( $body ) ? $body : (string) wp_json_encode( $body );

		$decoded = json_decode( $str, true );
		if ( is_array( $decoded ) ) {
			// Encompass nests creds under "settings"; mSupply may send auth too.
			foreach ( array( 'jsonPassword', 'customerPassword', 'jsonUser', 'password', 'apiKey', 'key', 'token' ) as $secret ) {
				self::redactKey( $decoded, $secret );
			}
			$str = (string) wp_json_encode( $decoded );
		}

		return $this->truncate( $str );
	}

	/**
	 * Recursively replace a key's value with "***" wherever it appears.
	 *
	 * @param array  $arr
	 * @param string $key
	 */
	private static function redactKey( array &$arr, string $key ): void {
		foreach ( $arr as $k => &$v ) {
			if ( $k === $key ) {
				$v = '***';
			} elseif ( is_array( $v ) ) {
				self::redactKey( $v, $key );
			}
		}
	}

	private function truncate( string $s, int $max = 6000 ): string {
		return strlen( $s ) > $max ? substr( $s, 0, $max ) . '…[truncated]' : $s;
	}
}
