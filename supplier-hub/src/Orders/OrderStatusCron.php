<?php

declare( strict_types=1 );

namespace SupplierHub\Orders;

use SupplierHub\Contracts\SupplierKey;
use SupplierHub\Flag\SupplierFlag;
use SupplierHub\Support\Logger;
use SupplierHub\Support\Settings;

/**
 * Module 6.5 — periodic mSupply order-status polling.
 *
 * Encompass already has its OWN recurring status cron (its StatusSync runs every
 * 10 minutes and pulls SHIPPING/SHIPPED/delivered into WC). mSupply does NOT — it
 * only refreshes when an admin opens the order-edit screen. So an mSupply order's
 * status would go stale until someone looked at it.
 *
 * This cron fills that gap: on a recurring schedule it finds not-yet-terminal
 * orders that have an mSupply order number and calls mSupply's own
 * OrderStatusSync::refresh() for each. That updates the mSupply status meta and
 * fires woocommerce_order_status_changed, which the Hub's OrderStatusManager then
 * uses to recompute the unified WC status. No plugin modification — we drive the
 * plugin's public refresh() method.
 *
 * We deliberately do NOT re-poll Encompass here (it self-crons); this is purely
 * the missing mSupply half.
 */
final class OrderStatusCron {

	private const HOOK        = 'shub_msupply_status_poll';
	private const SCHEDULE    = 'shub_hourly';
	private const INTERVAL    = 3600; // 1 hour.
	private const BATCH       = 20;

	/** mSupply plugin's status-sync class + order-number meta. */
	private const MS_SYNC_CLASS  = '\MSCE\Orders\OrderStatusSync';
	private const MS_ORDER_NUMBER = '_msce_msupply_order_number';

	public function __construct(
		private readonly Settings $settings,
		private readonly Logger $logger,
	) {}

	public function register(): void {
		// Only when mSupply order submission is on (no point polling otherwise).
		if ( ! $this->settings->msupply_orders_enabled() ) {
			return;
		}

		add_filter( 'cron_schedules', array( $this, 'addSchedule' ) );
		add_action( 'init', array( $this, 'ensureScheduled' ) );
		add_action( self::HOOK, array( $this, 'runBatch' ) );

		// Fix the mSupply /orders/orderstatus request body. The plugin sends
		// { custNo, orderNumbers: [...] }, but the endpoint requires the SINGULAR
		// { orderNumber, lookupType: "ByOrderNumber", ... } shape and otherwise
		// returns HTTP 400 "Order Number required." We rewrite the outgoing body
		// on the wire — for every orderstatus call (cron OR admin page-load
		// refresh) — without modifying the plugin.
		add_filter( 'http_request_args', array( $this, 'fixOrderStatusRequestBody' ), 10, 2 );
	}

	/**
	 * Rewrite the mSupply order-status request body to the shape the endpoint
	 * accepts. Only touches requests to `/orders/orderstatus`.
	 *
	 * @param array  $args http_request_args.
	 * @param string $url  request URL.
	 * @return array
	 */
	public function fixOrderStatusRequestBody( $args, $url ) {
		if ( ! is_array( $args ) || false === strpos( (string) $url, '/orders/orderstatus' ) ) {
			return $args;
		}
		if ( empty( $args['body'] ) || ! is_string( $args['body'] ) ) {
			return $args;
		}

		$body = json_decode( $args['body'], true );
		if ( ! is_array( $body ) ) {
			return $args;
		}

		// Extract the (plural) order number the plugin put in.
		$numbers = array();
		if ( isset( $body['orderNumbers'] ) && is_array( $body['orderNumbers'] ) ) {
			$numbers = array_values( array_filter( array_map( 'strval', $body['orderNumbers'] ), 'strlen' ) );
		} elseif ( ! empty( $body['orderNumber'] ) ) {
			$numbers = array( (string) $body['orderNumber'] );
		}
		if ( empty( $numbers ) ) {
			return $args; // nothing to rewrite.
		}

		$orderNumber = $numbers[0]; // endpoint is single-order; query the primary.
		$custNo      = isset( $body['custNo'] ) ? $body['custNo'] : ( $body['custNo'] ?? 0 );

		// The working shape (verified): singular orderNumber + lookupType, with the
		// same value mirrored into the optional lookup fields the endpoint accepts.
		$rewritten = array(
			'custNo'          => $custNo,
			'lookupType'      => 'ByOrderNumber',
			'orderNumber'     => $orderNumber,
			'invoiceNumber'   => $orderNumber,
			'poNumber'        => '',
			'referenceNumber' => '',
		);

		$args['body'] = wp_json_encode( $rewritten );

		if ( defined( 'SUPPLIER_HUB_DEBUG_ORDERS' ) && SUPPLIER_HUB_DEBUG_ORDERS && function_exists( 'error_log' ) ) {
			error_log( '[shub-order] fixOrderStatusRequestBody: rewrote orderstatus body -> orderNumber=' . $orderNumber );
		}

		return $args;
	}

	/**
	 * @param array<string,array{interval:int,display:string}> $schedules
	 * @return array<string,array{interval:int,display:string}>
	 */
	public function addSchedule( $schedules ) {
		if ( ! is_array( $schedules ) ) {
			$schedules = array();
		}
		$schedules[ self::SCHEDULE ] = array(
			'interval' => self::INTERVAL,
			'display'  => __( 'Hourly (Supplier Hub mSupply status)', 'supplier-hub' ),
		);
		return $schedules;
	}

	/** Schedule the recurring poll if not already scheduled. */
	public function ensureScheduled(): void {
		if ( ! function_exists( 'wp_next_scheduled' ) ) {
			return;
		}
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + 120, self::SCHEDULE, self::HOOK );
		}
	}

	/** Clear the schedule (call on plugin deactivation). */
	public static function clearSchedule(): void {
		if ( function_exists( 'wp_clear_scheduled_hook' ) ) {
			wp_clear_scheduled_hook( self::HOOK );
		}
	}

	/**
	 * Poll a batch of open mSupply orders and refresh each from mSupply.
	 */
	public function runBatch(): void {
		if ( ! $this->settings->msupply_orders_enabled() || ! class_exists( self::MS_SYNC_CLASS ) ) {
			return;
		}
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return;
		}

		// Not-yet-terminal orders (still worth polling). Include the custom Shipped
		// status so an order that shipped but isn't delivered keeps updating.
		$statuses = array( 'processing', 'on-hold', OrderStatusManager::STATUS_SHIPPED, 'msce-backorder', 'msce-pickup' );

		$orders = wc_get_orders(
			array(
				'limit'      => self::BATCH,
				'status'     => $statuses,
				'orderby'    => 'modified',
				'order'      => 'ASC', // least-recently-touched first.
				'meta_query' => array(
					array(
						'key'     => self::MS_ORDER_NUMBER,
						'compare' => 'EXISTS',
					),
				),
			)
		);

		if ( empty( $orders ) ) {
			return;
		}

		$sync    = new \MSCE\Orders\OrderStatusSync();
		$refreshed = 0;
		foreach ( $orders as $order ) {
			if ( ! $order instanceof \WC_Order ) {
				continue;
			}
			// Only orders that actually carry an mSupply line/number.
			if ( '' === (string) $order->get_meta( self::MS_ORDER_NUMBER ) ) {
				continue;
			}
			try {
				// force=true so the cron isn't blocked by the on-page-load throttle.
				$sync->refresh( (int) $order->get_id(), true );
				++$refreshed;
			} catch ( \Throwable $e ) {
				$this->logger->warning(
					'OrderStatusCron: mSupply refresh failed',
					array( 'order' => $order->get_id(), 'err' => $e->getMessage() )
				);
			}
		}

		if ( defined( 'SUPPLIER_HUB_DEBUG_ORDERS' ) && SUPPLIER_HUB_DEBUG_ORDERS && function_exists( 'error_log' ) ) {
			error_log( '[shub-order] OrderStatusCron: refreshed ' . $refreshed . ' mSupply order(s)' );
		}
	}

	/**
	 * Whether an order involves mSupply (used defensively; the meta_query already
	 * filters, but kept for clarity if called elsewhere).
	 */
	private function orderHasMsupply( \WC_Order $order ): bool {
		$set = $order->get_meta( SupplierFlag::META_ORDER_SET );
		if ( is_array( $set ) ) {
			return in_array( SupplierKey::MSUPPLY->value, array_map( 'strval', $set ), true );
		}
		return '' !== (string) $order->get_meta( self::MS_ORDER_NUMBER );
	}
}
