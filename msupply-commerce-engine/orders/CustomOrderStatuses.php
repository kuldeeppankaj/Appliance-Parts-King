<?php
/**
 * @package MSCE
 */

namespace MSCE\Orders;

defined( 'ABSPATH' ) || exit;

/**
 * Three custom WooCommerce order statuses driven by mSupply state:
 *
 *   wc-msce-backorder  → "Backordered"        (amber)
 *     Sources:  CallWhenAvailable, ShipWhenAvailable, CallWhenComplete,
 *               ShipWhenComplete, CallWhenSpecified, ShipWhenSpecified
 *
 *   wc-msce-pickup     → "Ready for Pickup"   (blue)
 *     Sources:  PickUpNow
 *
 *   wc-msce-quote      → "Quote Pending"      (slate)
 *     Sources:  Bid
 *
 * Behaviour:
 *   - All three appear in WC's status dropdown, filter chips on the order
 *     list, bulk actions, and the order edit screen — admin can move
 *     orders into and out of them manually.
 *   - OrderStatusSync's auto-managed list includes them, so when mSupply
 *     reports a new status (e.g. backordered part finally ships → Invoice),
 *     the WC order transitions OUT of msce-backorder automatically.
 *   - "Ready for Pickup" counts as a fulfilled status in WC reports —
 *     pickup revenue rolls into completed totals. Backorder and Quote do
 *     not count (revenue-pending).
 *   - Emails are NOT wired here. The merchant plans to drive customer
 *     comms from Zoho CRM via the status-changed hooks; nothing else fires.
 *
 * Registration covers both classic post-type orders and HPOS — WC reads
 * order statuses from the same `register_post_status` registry for both.
 */
final class CustomOrderStatuses {

    const STATUS_BACKORDER = 'msce-backorder';
    const STATUS_PICKUP    = 'msce-pickup';
    const STATUS_QUOTE     = 'msce-quote';

    /** Slug → display label. */
    const STATUSES = [
        self::STATUS_BACKORDER => 'Backordered',
        self::STATUS_PICKUP    => 'Ready for Pickup',
        self::STATUS_QUOTE     => 'Quote Pending',
    ];

    /** Slugs that should count as "fulfilled" in WC reports. */
    const FULFILLED_FOR_REPORTS = [ self::STATUS_PICKUP ];

    public function register() {
        add_action( 'init',                                [ $this, 'register_post_statuses' ] );
        add_filter( 'wc_order_statuses',                   [ $this, 'add_to_wc_statuses' ] );
        add_filter( 'woocommerce_reports_order_statuses',  [ $this, 'extend_report_statuses' ] );
        add_filter( 'woocommerce_order_is_paid_statuses',  [ $this, 'mark_pickup_as_paid' ] );
        add_filter( 'bulk_actions-edit-shop_order',        [ $this, 'add_bulk_actions' ] );
        add_filter( 'bulk_actions-woocommerce_page_wc-orders', [ $this, 'add_bulk_actions' ] );
        // CSS for the order-list status pills.
        add_action( 'admin_head',                          [ $this, 'admin_pill_css' ] );
    }

    /**
     * Register each custom status with WordPress so they're valid post
     * statuses on the `shop_order` post type AND visible in the admin
     * filter row above the order list.
     */
    public function register_post_statuses() {
        $defs = [
            self::STATUS_BACKORDER => [
                'label'       => _x( 'Backordered', 'Order status', 'msupply-commerce-engine' ),
                /* translators: %s: count */
                'label_count' => _n_noop( 'Backordered <span class="count">(%s)</span>', 'Backordered <span class="count">(%s)</span>', 'msupply-commerce-engine' ),
            ],
            self::STATUS_PICKUP => [
                'label'       => _x( 'Ready for Pickup', 'Order status', 'msupply-commerce-engine' ),
                /* translators: %s: count */
                'label_count' => _n_noop( 'Ready for Pickup <span class="count">(%s)</span>', 'Ready for Pickup <span class="count">(%s)</span>', 'msupply-commerce-engine' ),
            ],
            self::STATUS_QUOTE => [
                'label'       => _x( 'Quote Pending', 'Order status', 'msupply-commerce-engine' ),
                /* translators: %s: count */
                'label_count' => _n_noop( 'Quote Pending <span class="count">(%s)</span>', 'Quote Pending <span class="count">(%s)</span>', 'msupply-commerce-engine' ),
            ],
        ];
        foreach ( $defs as $slug => $args ) {
            register_post_status( 'wc-' . $slug, array_merge( $args, [
                'public'                    => false,
                'exclude_from_search'       => false,
                'show_in_admin_all_list'    => true,
                'show_in_admin_status_list' => true,
            ] ) );
        }
    }

    /**
     * Inject the labels into WC's status registry so they appear in the
     * order edit-screen dropdown, the order list filter chips, and bulk
     * actions menu.
     *
     * Order matters here — we insert after "On hold" (the most logically
     * adjacent state) so the dropdown reads top-to-bottom in workflow
     * order.
     */
    public function add_to_wc_statuses( $statuses ) {
        $insert = [];
        foreach ( self::STATUSES as $slug => $label ) {
            $insert[ 'wc-' . $slug ] = $label;
        }
        // Splice after wc-on-hold if it exists, otherwise append.
        $pos = array_search( 'wc-on-hold', array_keys( $statuses ), true );
        if ( $pos === false ) {
            return $statuses + $insert;
        }
        return array_slice( $statuses, 0, $pos + 1, true )
             + $insert
             + array_slice( $statuses, $pos + 1, null, true );
    }

    /**
     * WC reports filter by status — only `processing` and `completed`
     * count toward "Sales" by default. Add pickup to that set so revenue
     * from orders waiting on customer pickup still shows in totals.
     */
    public function extend_report_statuses( $statuses ) {
        if ( ! is_array( $statuses ) ) {
            $statuses = [];
        }
        foreach ( self::FULFILLED_FOR_REPORTS as $slug ) {
            if ( ! in_array( $slug, $statuses, true ) ) {
                $statuses[] = $slug;
            }
        }
        return $statuses;
    }

    /**
     * Pickup orders ARE paid orders (customer has paid, just hasn't
     * collected). Without this, WC would think `msce-pickup` orders still
     * need payment — breaks the "thank you" page, refund flow, etc.
     */
    public function mark_pickup_as_paid( $paid ) {
        if ( ! is_array( $paid ) ) {
            $paid = [];
        }
        $paid[] = self::STATUS_PICKUP;
        $paid[] = self::STATUS_BACKORDER; // also paid, just waiting
        return $paid;
    }

    public function add_bulk_actions( $actions ) {
        $actions[ 'mark_' . self::STATUS_BACKORDER ] = __( 'Change status to backordered', 'msupply-commerce-engine' );
        $actions[ 'mark_' . self::STATUS_PICKUP    ] = __( 'Change status to ready for pickup', 'msupply-commerce-engine' );
        $actions[ 'mark_' . self::STATUS_QUOTE     ] = __( 'Change status to quote pending', 'msupply-commerce-engine' );
        return $actions;
    }

    /**
     * Inject the order-list pill colors. WC builds pill classes as
     * `order-status status-<slug>` so we target that combo. Colors match
     * the table in the docblock at the top of the class.
     */
    public function admin_pill_css() {
        $screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
        if ( ! $screen ) {
            return;
        }
        $relevant = in_array( $screen->id, [ 'edit-shop_order', 'woocommerce_page_wc-orders', 'shop_order' ], true );
        if ( ! $relevant ) {
            return;
        }
        ?>
        <style>
            .wp-list-table mark.order-status.status-msce-backorder,
            .wp-list-table  mark.status-msce-backorder,
            .order-status.status-msce-backorder {
                background: #fef3cd;
                color: #7a4a00;
            }
            .wp-list-table mark.order-status.status-msce-pickup,
            .wp-list-table mark.status-msce-pickup,
            .order-status.status-msce-pickup {
                background: #d6e9f8;
                color: #1c4f7c;
            }
            .wp-list-table mark.order-status.status-msce-quote,
            .wp-list-table mark.status-msce-quote,
            .order-status.status-msce-quote {
                background: #e1e4e8;
                color: #444;
            }
        </style>
        <?php
    }
}
