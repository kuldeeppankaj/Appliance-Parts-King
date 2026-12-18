<?php
/**
 * @package MSCE
 */

namespace MSCE\Orders;

defined( 'ABSPATH' ) || exit;

/**
 * Manages the lifecycle of a WC order after it's been submitted to mSupply.
 *
 *   refresh($wc_order_id)
 *     - Reads the order's `_msce_msupply_order_number` (or order_numbers[])
 *     - Calls /orders/orderstatus for those numbers
 *     - Stores the FULL response as JSON in `_msce_msupply_status_response`
 *     - Extracts current status + tracking numbers and stores them flat too
 *     - Maps mSupply status → WC status via map_status() and updates WC
 *
 * Storage on the WC order (postmeta):
 *
 *   _msce_msupply_status_response  → JSON of last full /orders/orderstatus response
 *   _msce_msupply_msupply_status   → "Processing" / "Shipped" / "Completed" / etc.
 *   _msce_msupply_last_refreshed   → UNIX timestamp of last refresh
 *   _msce_msupply_tracking_numbers → comma-separated tracking numbers when present
 *   _msce_msupply_warehouse_number → mSupply warehouse code used for shipment
 *   _msce_msupply_invoice_number   → invoice number if returned
 *
 * Triggered by:
 *   - Manual "Refresh from mSupply" button in the order meta box
 *   - Auto-refresh on order-edit-page load (throttled 30 min per order via
 *     a transient — Settings → Orders can disable or change interval)
 */
final class OrderStatusSync {

    /** Order meta keys */
    const META_RESPONSE_JSON   = '_msce_msupply_status_response';
    const META_MSUPPLY_STATUS  = '_msce_msupply_msupply_status';
    const META_LAST_REFRESHED  = '_msce_msupply_last_refreshed';
    const META_TRACKING        = '_msce_msupply_tracking_numbers';
    const META_WAREHOUSE_NO    = '_msce_msupply_warehouse_number';
    const META_WAREHOUSE_NAME  = '_msce_msupply_warehouse_name';
    const META_INVOICE_NO      = '_msce_msupply_invoice_number';

    /** Throttle key per order (transient) */
    const THROTTLE_KEY = 'msce_order_status_throttle_';

    /** Default refresh interval (30 minutes). Configurable in settings. */
    const DEFAULT_INTERVAL_SECS = 1800;

    /**
     * Default mSupply → WC status mapping. Filter `msce_status_map` to
     * override. Keys are lower-cased mSupply status strings.
     *
     * Three "msce-*" targets are custom WC statuses registered by
     * MSCE\Orders\CustomOrderStatuses — see that class for visual styling
     * + reports inclusion + paid-status registration.
     */
    const DEFAULT_STATUS_MAP = [
        // === Native WC: processing ===
        'new'                  => 'processing',
        'open'                 => 'processing',
        'processing'           => 'processing',
        'pending'              => 'processing',
        'submitted'            => 'processing',
        'picking'              => 'processing',
        'packing'              => 'processing',
        'pickingandpacking'    => 'processing',
        'reserveinventory'     => 'processing',
        'direct'               => 'processing',
        'directthroughstock'   => 'processing',
        'shipticket'           => 'processing',
        'payment'              => 'processing',
        'ready'                => 'processing',

        // === Shipped states — NOT completed. WC is only moved to "completed"
        // when the package is actually DELIVERED (confirmed via /orders/
        // trackpackage). Shipped/invoiced map to processing here; the Hub's
        // OrderStatusManager further presents them as the "shub-shipped" status.
        'shipped'              => 'processing',
        'invoice'              => 'processing',
        'invoiced'             => 'processing',
        'shipitemcomplete'     => 'processing',
        'closed'               => 'processing',

        // === Native WC: completed — real delivery only ===
        'delivered'            => 'completed',
        'completed'            => 'completed',

        // === Native WC: cancelled ===
        'cancelled'            => 'cancelled',
        'canceled'             => 'cancelled',
        'cancel'               => 'cancelled',
        'voided'               => 'cancelled',

        // === Native WC: refunded (credit memos) ===
        'warrantycredit'       => 'refunded',
        'returncredit'         => 'refunded',

        // === Custom: msce-backorder ===
        'callwhenavailable'    => 'msce-backorder',
        'shipwhenavailable'    => 'msce-backorder',
        'callwhencomplete'     => 'msce-backorder',
        'shipwhencomplete'     => 'msce-backorder',
        'callwhenspecified'    => 'msce-backorder',
        'shipwhenspecified'    => 'msce-backorder',
        'backorder'            => 'msce-backorder',
        'backordered'          => 'msce-backorder',

        // === Custom: msce-pickup ===
        'pickupnow'            => 'msce-pickup',

        // === Custom: msce-quote ===
        'bid'                  => 'msce-quote',

        // === Native WC: failed ===
        'rejected'             => 'failed',
        'failed'               => 'failed',

        // === Explicit no-op ===
        // mSupply sometimes returns "None" — leave WC status untouched.
        'none'                 => '',
    ];

    /**
     * Pull fresh status from mSupply and persist + map it onto the WC order.
     *
     * @param int  $wc_order_id
     * @param bool $force        when true, bypass the throttle transient
     * @return array{ok:bool, msupply_status:string, wc_status_changed:bool, error:string}
     */
    public function refresh( $wc_order_id, $force = false ) {
        $order = wc_get_order( (int) $wc_order_id );
        if ( ! $order instanceof \WC_Order ) {
            return [ 'ok' => false, 'msupply_status' => '', 'wc_status_changed' => false, 'error' => 'WC order not found' ];
        }

        $order_numbers = self::collect_order_numbers( $order );
        if ( empty( $order_numbers ) ) {
            return [ 'ok' => false, 'msupply_status' => '', 'wc_status_changed' => false, 'error' => 'No mSupply order number on this WC order' ];
        }

        // Throttle: skip if we polled recently AND $force is false. This is
        // the "auto-refresh on page load" gate — manual button bypasses.
        if ( ! $force ) {
            $key  = self::THROTTLE_KEY . md5( implode( ',', $order_numbers ) );
            if ( get_transient( $key ) ) {
                return [ 'ok' => false, 'msupply_status' => (string) $order->get_meta( self::META_MSUPPLY_STATUS ), 'wc_status_changed' => false, 'error' => 'throttled' ];
            }
            set_transient( $key, 1, self::refresh_interval() );
        }

        $api      = new OrderSubmissionApi();
        $response = $api->get_order_status( $order_numbers );

        OrderSubmissionLogger::log( [
            'wc_order_id'          => (int) $wc_order_id,
            'customer_id'          => (int) $order->get_customer_id(),
            'step'                 => 'orderstatus',
            'status'               => $response['success']
                                      ? OrderSubmissionLogger::STATUS_SUCCESS
                                      : OrderSubmissionLogger::STATUS_FAILED,
            'msupply_order_number' => $order_numbers[0] ?? null,
            'transaction_id'       => isset( $response['data']['transactionId'] ) ? (string) $response['data']['transactionId'] : null,
            'request_payload'      => [ 'orderNumbers' => $order_numbers ],
            'response_payload'     => $response['data'],
            'error_message'        => $response['error'],
            'duration_ms'          => $response['duration_ms'],
        ] );

        if ( ! $response['success'] ) {
            return [ 'ok' => false, 'msupply_status' => (string) $order->get_meta( self::META_MSUPPLY_STATUS ), 'wc_status_changed' => false, 'error' => $response['error'] ];
        }

        $first_result = self::pick_first_result( $response['data'], $order_numbers[0] );
        if ( $first_result === null ) {
            return [ 'ok' => false, 'msupply_status' => '', 'wc_status_changed' => false, 'error' => 'orderResults missing in response' ];
        }

        $msupply_status = isset( $first_result['status'] ) ? (string) $first_result['status'] : '';
        $tracking       = isset( $first_result['trackingNumbers'] ) && is_array( $first_result['trackingNumbers'] )
            ? array_values( array_filter( array_map( 'strval', $first_result['trackingNumbers'] ), 'strlen' ) )
            : [];
        $warehouse_no   = isset( $first_result['warehouse']['number'] ) ? (string) $first_result['warehouse']['number'] : '';
        $warehouse_name = isset( $first_result['warehouse']['name'] )   ? (string) $first_result['warehouse']['name']   : '';
        $invoice_no     = isset( $first_result['invoiceNumber'] )       ? (string) $first_result['invoiceNumber']       : '';

        // Persist EVERYTHING from the response. Full JSON for traceability,
        // flat fields for fast UI rendering / admin search.
        $order->update_meta_data( self::META_RESPONSE_JSON,  wp_json_encode( $response['data'] ) );
        $order->update_meta_data( self::META_MSUPPLY_STATUS, $msupply_status );
        $order->update_meta_data( self::META_LAST_REFRESHED, time() );
        if ( ! empty( $tracking ) ) {
            $order->update_meta_data( self::META_TRACKING, implode( ', ', $tracking ) );
        }
        if ( $warehouse_no !== '' ) {
            $order->update_meta_data( self::META_WAREHOUSE_NO,   $warehouse_no );
            $order->update_meta_data( self::META_WAREHOUSE_NAME, $warehouse_name );
        }
        if ( $invoice_no !== '' ) {
            $order->update_meta_data( self::META_INVOICE_NO, $invoice_no );
        }

        // Map mSupply status → WC status. Only update WC status if the
        // mapping yields a new value AND the merchant hasn't manually moved
        // the order somewhere else (we only touch known "auto-managed"
        // statuses: processing, on-hold, completed, cancelled, failed).
        $wc_target = self::map_status( $msupply_status );

        // DELIVERY CHECK: an order is only "completed" once the package is
        // actually delivered. If we have a tracking number, query
        // /orders/trackpackage and look for a "Delivered" event. When found,
        // override the target to completed and stamp the delivery date.
        if ( ! empty( $tracking ) && $order->get_status() !== 'completed' ) {
            $delivered = self::check_delivered( $order, $tracking, $api );
            if ( $delivered ) {
                $wc_target = 'completed';
            }
        }

        $changed   = false;
        if ( $wc_target !== '' && $wc_target !== $order->get_status() ) {
            // The set of statuses mSupply is allowed to transition WC out
            // of. Includes the three custom statuses we registered so a
            // backordered order CAN flip back to processing when the part
            // finally ships, etc. Admin-set "Refunded" still stays sticky.
            $auto_managed = [
                'processing', 'on-hold', 'completed', 'cancelled', 'failed',
                // Hub's unified "shipped" status — an order sitting here must be
                // allowed to advance to completed once delivery is confirmed.
                'shub-shipped', 'shipped',
                CustomOrderStatuses::STATUS_BACKORDER,
                CustomOrderStatuses::STATUS_PICKUP,
                CustomOrderStatuses::STATUS_QUOTE,
            ];
            if ( in_array( $order->get_status(), $auto_managed, true ) ) {
                $order->update_status(
                    $wc_target,
                    sprintf(
                        /* translators: 1: mSupply status, 2: WC status slug */
                        __( 'Status synced from mSupply (%1$s → %2$s).', 'msupply-commerce-engine' ),
                        $msupply_status,
                        $wc_target
                    )
                );
                $changed = true;
            } else {
                $order->add_order_note( sprintf(
                    /* translators: 1: mSupply status, 2: WC status */
                    __( 'mSupply now reports "%1$s" (would map to WC "%2$s"). WC status left unchanged because admin moved it manually.', 'msupply-commerce-engine' ),
                    $msupply_status,
                    $wc_target
                ) );
            }
        }

        $order->save();

        return [
            'ok'                 => true,
            'msupply_status'     => $msupply_status,
            'wc_status_changed'  => $changed,
            'tracking'           => $tracking,
            'warehouse'          => $warehouse_no,
            'invoice'            => $invoice_no,
            'error'              => '',
        ];
    }

    /** Order meta: delivery date once a "Delivered" tracking event is seen. */
    const META_DELIVERED_DATE = '_msce_msupply_delivered_date';

    /**
     * Query /orders/trackpackage for each tracking number and return true if any
     * package reports a "Delivered" event. Stamps the delivery date + full
     * response on the order the first time delivery is detected.
     *
     * @param string[] $tracking_numbers
     */
    private static function check_delivered( \WC_Order $order, array $tracking_numbers, OrderSubmissionApi $api ) {
        // Already known delivered — no need to re-query.
        if ( (string) $order->get_meta( self::META_DELIVERED_DATE ) !== '' ) {
            return true;
        }

        foreach ( $tracking_numbers as $tracking ) {
            $tracking = trim( (string) $tracking );
            if ( $tracking === '' ) {
                continue;
            }

            $resp = $api->track_package( $tracking );

            OrderSubmissionLogger::log( [
                'wc_order_id'      => (int) $order->get_id(),
                'customer_id'      => (int) $order->get_customer_id(),
                'step'             => 'trackpackage',
                'status'           => $resp['success'] ? OrderSubmissionLogger::STATUS_SUCCESS : OrderSubmissionLogger::STATUS_ERROR,
                'request_payload'  => [ 'trackingNumber' => $tracking ],
                'response_payload' => $resp['data'],
                'error_message'    => $resp['error'],
                'duration_ms'      => $resp['duration_ms'],
            ] );

            if ( ! $resp['success'] || ! is_array( $resp['data'] ) ) {
                continue;
            }

            $events = isset( $resp['data']['events'] ) && is_array( $resp['data']['events'] ) ? $resp['data']['events'] : [];
            foreach ( $events as $event ) {
                $desc = isset( $event['description'] ) ? strtolower( trim( (string) $event['description'] ) ) : '';
                if ( $desc === 'delivered' ) {
                    $when = isset( $event['dateTime'] ) ? (string) $event['dateTime'] : gmdate( 'c' );
                    $order->update_meta_data( self::META_DELIVERED_DATE, $when );
                    $order->update_meta_data( '_msce_msupply_trackpackage_response', wp_json_encode( $resp['data'] ) );
                    return true;
                }
            }
        }

        return false;
    }

    /** Map an mSupply status string to a WC status slug. */
    public static function map_status( $msupply_status ) {
        $key = strtolower( trim( (string) $msupply_status ) );
        if ( $key === '' ) {
            return '';
        }
        $map = (array) apply_filters( 'msce_status_map', self::DEFAULT_STATUS_MAP );
        // Normalise keys for the comparison.
        $normalized = [];
        foreach ( $map as $k => $v ) {
            $normalized[ strtolower( trim( (string) $k ) ) ] = (string) $v;
        }
        return isset( $normalized[ $key ] ) ? $normalized[ $key ] : '';
    }

    /** Order numbers to query — primary + any extras stored on order meta. */
    private static function collect_order_numbers( \WC_Order $order ) {
        $primary = (string) $order->get_meta( OrderSubmitter::META_ORDER_NUMBER );
        $extras  = $order->get_meta( OrderSubmitter::META_ORDER_NUMBERS );
        if ( ! is_array( $extras ) ) {
            $extras = [];
        }
        $merged = array_values( array_unique( array_filter( array_merge( [ $primary ], $extras ), 'strlen' ) ) );
        return $merged;
    }

    /** Pull the result row matching our primary order number from the response. */
    private static function pick_first_result( array $data, $primary_number ) {
        $results = isset( $data['orderResults'] ) && is_array( $data['orderResults'] ) ? $data['orderResults'] : [];
        foreach ( $results as $r ) {
            if ( isset( $r['orderNumber'] ) && (string) $r['orderNumber'] === (string) $primary_number ) {
                return $r;
            }
        }
        return $results[0] ?? null;
    }

    /** Throttle interval — used by both the meta-box auto-refresh and refresh(). */
    public static function refresh_interval() {
        $cfg = get_option( 'msce_settings_orders', [] );
        $v   = isset( $cfg['status_refresh_secs'] ) ? (int) $cfg['status_refresh_secs'] : self::DEFAULT_INTERVAL_SECS;
        // 60 s minimum (don't hammer mSupply), 24 h maximum (else stale).
        return max( 60, min( 86400, $v ) );
    }

    /** Auto-refresh enabled? Defaults ON. */
    public static function auto_refresh_enabled() {
        $cfg = get_option( 'msce_settings_orders', [] );
        return ! isset( $cfg['status_auto_refresh'] ) ? true : ! empty( $cfg['status_auto_refresh'] );
    }
}
