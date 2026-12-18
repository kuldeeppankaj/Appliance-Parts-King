<?php
/**
 * Periodic Encompass order-status synchronisation.
 *
 * Replaces the theme's run_encompass_cron_job (a 10-minute wp_schedule_event
 * PLUS an `add_action('wp', …)` that re-ran it on every front-end page load).
 * This version uses Action Scheduler (bundled with WooCommerce) for a reliable,
 * non-overlapping recurring job, and falls back to WP-Cron if AS is absent.
 *
 * Each run processes one paginated batch of orders, advancing a page option and
 * resetting when it runs dry — same batching the theme used.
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

class StatusSync {

	const HOOK      = 'encompass_engine_status_sync';
	const GROUP     = 'encompass-engine';
	const PAGE_OPT  = 'encompass_engine_sync_page';
	const BATCH     = 20;
	const INTERVAL  = 600; // 10 minutes.

	/** @var Client */
	private $client;

	/** @var Settings */
	private $settings;

	/** @var StatusMapper */
	private $mapper;

	/** @var ReferenceNumber */
	private $reference;

	/** @var Logger */
	private $logger;

	public function __construct( Client $client, Settings $settings, StatusMapper $mapper, ReferenceNumber $reference, Logger $logger ) {
		$this->client    = $client;
		$this->settings  = $settings;
		$this->mapper    = $mapper;
		$this->reference = $reference;
		$this->logger    = $logger;
	}

	/**
	 * @return void
	 */
	public function register() {
		add_action( self::HOOK, array( $this, 'run_batch' ) );
		add_filter( 'cron_schedules', array( $this, 'cron_schedule' ) );
		add_action( 'init', array( $this, 'ensure_scheduled' ) );
	}

	/**
	 * WP-Cron fallback interval.
	 *
	 * @param array $schedules Schedules.
	 * @return array
	 */
	public function cron_schedule( $schedules ) {
		$schedules['encompass_every_10_minutes'] = array(
			'interval' => self::INTERVAL,
			'display'  => __( 'Every 10 Minutes (Encompass)', 'encompass-engine' ),
		);
		return $schedules;
	}

	/**
	 * Schedule (or unschedule) the recurring job to match the orders toggle.
	 *
	 * @return void
	 */
	public function ensure_scheduled() {
		$enabled = $this->settings->orders_enabled();

		// This runs on `init` for EVERY request and used to query Action Scheduler
		// (a DB lookup) each time. With a persistent object cache, remember the last
		// verified state for a few minutes; a change of the orders toggle is still
		// applied immediately (the remembered state no longer matches). Disabled with
		// APK_PERF_REQUEST_QUERIES=false.
		$memo = ( ! defined( 'APK_PERF_REQUEST_QUERIES' ) || (bool) APK_PERF_REQUEST_QUERIES )
			&& function_exists( 'wp_using_ext_object_cache' ) && wp_using_ext_object_cache();
		$want = $enabled ? 'on' : 'off';
		if ( $memo && $want === wp_cache_get( 'status_sync_sched', 'encompass_engine_rt' ) ) {
			return;
		}

		$this->reconcile_schedule( $enabled );

		if ( $memo ) {
			wp_cache_set( 'status_sync_sched', $want, 'encompass_engine_rt', 600 );
		}
	}

	/**
	 * Make the scheduled job match the orders toggle (the original ensure_scheduled body).
	 *
	 * @param bool $enabled Orders integration enabled.
	 * @return void
	 */
	private function reconcile_schedule( $enabled ) {
		if ( function_exists( 'as_schedule_recurring_action' ) ) {
			$scheduled = as_next_scheduled_action( self::HOOK, array(), self::GROUP );
			if ( $enabled && ! $scheduled ) {
				as_schedule_recurring_action( time() + 60, self::INTERVAL, self::HOOK, array(), self::GROUP );
			} elseif ( ! $enabled && $scheduled ) {
				as_unschedule_all_actions( self::HOOK, array(), self::GROUP );
			}
			return;
		}

		// WP-Cron fallback.
		$next = wp_next_scheduled( self::HOOK );
		if ( $enabled && ! $next ) {
			wp_schedule_event( time() + 60, 'encompass_every_10_minutes', self::HOOK );
		} elseif ( ! $enabled && $next ) {
			wp_unschedule_event( $next, self::HOOK );
		}
	}

	/**
	 * Process one batch of orders.
	 *
	 * @return void
	 */
	public function run_batch() {
		if ( ! $this->settings->orders_enabled() ) {
			return;
		}

		$page   = max( 1, (int) get_option( self::PAGE_OPT, 1 ) );
		$orders = wc_get_orders(
			array(
				'limit'   => self::BATCH,
				'paged'   => $page,
				// Include the Hub's unified "shub-shipped" status — mixed/unified
				// orders sit there while shipped, and must still be polled so they
				// can advance to completed once carrierActivity confirms delivery.
				// Filterable so add-on modules (e.g. Hub Backorder) can add their own
				// order status to the polled set. Default list is unchanged.
				'status'  => apply_filters(
					'encompass_engine_status_sync_statuses',
					array( 'pending', 'processing', 'on-hold', 'shipped', 'shub-shipped', 'completed', 'refunded', 'return-initiated' )
				),
				'orderby' => 'date',
				'order'   => 'DESC',
			)
		);

		if ( empty( $orders ) ) {
			update_option( self::PAGE_OPT, 1, false );
			return;
		}

		foreach ( $orders as $order ) {
			$this->sync_order( $order );
		}

		update_option( self::PAGE_OPT, $page + 1, false );
	}

	/**
	 * Sync a single order's status from Encompass.
	 *
	 * @param \WC_Order $order Order.
	 * @return void
	 */
	private function sync_order( $order ) {
		$order_id  = $order->get_id();
		$reference = $this->reference->for_order( $order );

		try {
			$response = $this->client->call( Endpoints::ORDER_STATUS, array( 'referenceNumber' => (string) $reference ), array( 'timeout' => 120 ) );
		} catch ( ApiException $e ) {
			$this->logger->warning( 'Order status lookup failed.', array( 'order' => $order_id, 'error' => $e->getMessage() ) );
			return;
		}

		$records = $response->get( 'records', array() );
		if ( empty( $records ) || ! is_array( $records ) ) {
			return;
		}

		$this->save_tracking( $order, $records );

		/**
		 * Fires with the order's raw Encompass status records, before any status
		 * mapping. Observers only — nothing is expected back.
		 *
		 * @param \WC_Order $order   Order.
		 * @param array     $records Encompass orderStatus records.
		 */
		do_action( 'encompass_engine_order_status_records', $order, $records );

		$types    = $this->mapper->detect_types( $records );
		$delivery = $this->mapper->delivery( $records );

		// Delivered (and not a return) → completed.
		if ( $delivery['delivered'] && ! $types['has_return'] ) {
			if ( 'completed' !== $order->get_status() ) {
				$note = __( 'Order delivered', 'encompass-engine' );
				if ( $delivery['date'] ) {
					$note .= ' ' . sprintf( /* translators: %s: date */ __( 'on %s', 'encompass-engine' ), $delivery['date'] );
					$order->update_meta_data( '_encompass_delivered_date', $delivery['date'] );
				}
				$order->update_status( 'completed', $note );
			}
			$this->touch( $order );
			return;
		}

		// Return flow takes priority over order flow.
		if ( $types['has_return'] ) {
			$this->apply_return( $order, $records );
			$this->touch( $order );
			return;
		}

		if ( $types['has_order'] ) {
			$this->apply_order( $order, $records );
		}

		$this->touch( $order );
	}

	/**
	 * @param \WC_Order $order   Order.
	 * @param array     $records Records.
	 * @return void
	 */
	private function apply_order( $order, array $records ) {
		/**
		 * Lets an add-on module that owns the order status (e.g. Hub Backorder)
		 * skip the per-part ORDER mapping. Default false = unchanged behaviour.
		 *
		 * @param bool      $skip    Whether to skip.
		 * @param \WC_Order $order   Order.
		 * @param array     $records Encompass orderStatus records.
		 */
		if ( apply_filters( 'encompass_engine_skip_apply_order', false, $order, $records ) ) {
			return;
		}

		foreach ( $records as $record ) {
			foreach ( (array) ( $record['parts'] ?? array() ) as $part ) {
				if ( strtoupper( $part['type'] ?? '' ) !== 'ORDER' ) {
					continue;
				}
				$new = $this->mapper->map_order_status( $part['status'] ?? '' );
				if ( $new && $order->get_status() !== $new ) {
					$order->update_status( $new, 'Order Flow: ' . strtoupper( $part['status'] ?? '' ) );
				}
			}
		}
	}

	/**
	 * @param \WC_Order $order   Order.
	 * @param array     $records Records.
	 * @return void
	 */
	private function apply_return( $order, array $records ) {
		foreach ( $records as $record ) {
			foreach ( (array) ( $record['parts'] ?? array() ) as $part ) {
				if ( strtoupper( $part['type'] ?? '' ) !== 'RETURN' ) {
					continue;
				}
				if ( ! empty( $part['creditReasonDesc'] ) ) {
					$order->update_meta_data( '_return_reason', $part['creditReasonDesc'] );
				}
				$new = $this->mapper->map_return_status( $part['status'] ?? '' );
				if ( $new && $order->get_status() !== $new ) {
					$order->update_status( $new, 'Return Flow: ' . strtoupper( $part['status'] ?? '' ) );
				}
			}
		}
	}

	/**
	 * Persist outbound tracking numbers/links onto the order.
	 *
	 * @param \WC_Order $order   Order.
	 * @param array     $records Records.
	 * @return void
	 */
	private function save_tracking( $order, array $records ) {
		foreach ( $records as $record ) {
			foreach ( (array) ( $record['parts'] ?? array() ) as $part ) {
				foreach ( (array) ( $part['outboundTrackings'] ?? array() ) as $tracking ) {
					if ( ! empty( $tracking['trackingNumber'] ) ) {
						$order->update_meta_data( '_encompass_tracking_number', $tracking['trackingNumber'] );
						$order->update_meta_data( '_encompass_tracking_link', $tracking['link'] ?? '' );
					}
				}
			}
		}
		$order->save();
	}

	/**
	 * Record the last-checked timestamp.
	 *
	 * @param \WC_Order $order Order.
	 * @return void
	 */
	private function touch( $order ) {
		$order->update_meta_data( '_encompass_last_checked', time() );
		$order->save();
	}
}
