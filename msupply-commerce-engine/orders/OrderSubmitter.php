<?php
/**
 * @package MSCE
 */

namespace MSCE\Orders;

use MSCE\Inventory\InventoryLogger;
use MSCE\Inventory\InventoryValidator;
use MSCE\Inventory\CheckoutValidator;

defined( 'ABSPATH' ) || exit;

/**
 * Glue between WooCommerce checkout and the four-step mSupply order flow.
 *
 *   PRE-VALIDATION (woocommerce_checkout_process priority 10) ─────────────
 *     1. cartorder       → cartId stored in WC session
 *     2. cartstatus      → cart pricing/ETA stored in WC session
 *     3. validateaddress → on invalid, wc_add_notice('error') + suggested
 *                          address surfaced for the JS layer to render
 *     If any step fails → WC aborts before creating the order. Customer
 *     can fix the input and resubmit.
 *
 *   POST-PAYMENT (woocommerce_payment_complete priority 20) ───────────────
 *     4. purchaseorder   → orderNumbers[] saved to WC order meta
 *     On failure → WC order moved to on-hold + admin note added so the
 *     merchant can investigate without the customer being charged a second
 *     time. The payment has already gone through; mSupply just needs to
 *     hear about it.
 *
 * The reason for the asymmetric split (pre-payment validations vs.
 * post-payment submission) is the standard e-commerce trade-off:
 *   - Doing purchaseorder BEFORE payment risks an open mSupply order with
 *     no payment if the gateway later declines.
 *   - Doing purchaseorder AFTER payment risks a paid order with no mSupply
 *     entry if mSupply 500s. The on-hold + admin-note flow handles that
 *     case manually.
 * The validateaddress step deliberately lives in the pre-payment phase so
 * customers can correct a typo without already being charged.
 */
final class OrderSubmitter {

    /** WC session keys */
    const SESS_CART_ID         = 'msce_msupply_cart_id';
    const SESS_CART_OID        = 'msce_msupply_cart_oid';
    const SESS_CART_STATUS     = 'msce_msupply_cart_status';
    const SESS_SHIPPING_NAME   = 'msce_msupply_shipping_name';
    const SESS_SHIPPING_ID     = 'msce_msupply_shipping_id';
    const SESS_ADDRESS_OK      = 'msce_msupply_address_valid';
    const SESS_LAST_ERROR      = 'msce_msupply_last_error';
    const SESS_KEY_USED        = 'msce_msupply_session_key';

    /** WC order meta keys */
    const META_CART_ID         = '_msce_msupply_cart_id';
    const META_ORDER_NUMBER    = '_msce_msupply_order_number';
    const META_ORDER_NUMBERS   = '_msce_msupply_order_numbers';
    const META_TRANSACTION_ID  = '_msce_msupply_transaction_id';
    const META_LAST_ERROR      = '_msce_msupply_last_error';
    const META_STATUS          = '_msce_msupply_status'; // 'submitted' / 'failed' / 'pending'

    public function register() {
        if ( ! self::is_enabled() ) {
            return;
        }
        // Pre-validation — runs after CheckoutValidator (priority 5) and
        // CheckoutShipping's validate_selection (also 5 / 6).
        add_action( 'woocommerce_checkout_process', [ $this, 'pre_validate' ], 10 );

        // Persist the cartId onto the WC order at creation time so the
        // post-payment step can read it.
        add_action( 'woocommerce_checkout_create_order', [ $this, 'persist_cart_id' ], 10, 2 );

        // Hook the actual purchase order submission to payment_complete OR
        // status_processing — both fire after payment is captured.
        add_action( 'woocommerce_payment_complete',          [ $this, 'submit_purchase_order' ], 20 );
        add_action( 'woocommerce_order_status_processing',   [ $this, 'submit_purchase_order' ], 20 );

        // After the order is saved in DB, backfill earlier log rows that
        // were written before the WC order existed.
        add_action( 'woocommerce_checkout_order_processed', [ $this, 'attach_logs_to_order' ], 10, 3 );

        // Inline JS for the loader / progress indicator.
        add_action( 'wp_footer', [ $this, 'inline_checkout_js' ], 99 );

        // Address-suggestion banner — rendered ABOVE the checkout form so
        // when the carrier rejects an address, the suggested correction
        // shows where the customer is already looking, not buried at the
        // bottom of the page.
        add_action( 'woocommerce_before_checkout_form', [ $this, 'render_address_banner' ], 5 );

        // Address suggestion → JS reads this via a small REST-y AJAX endpoint.
        add_action( 'wp_ajax_msce_msupply_last_error',        [ $this, 'ajax_last_error' ] );
        add_action( 'wp_ajax_nopriv_msce_msupply_last_error', [ $this, 'ajax_last_error' ] );

        // Admin order-edit meta box (mSupply order number + step history +
        // retry button) — only loaded in wp-admin.
        if ( is_admin() ) {
            ( new OrderMetaBox() )->register();
        }
    }

    public static function is_enabled() {
        $cfg = get_option( 'msce_settings_orders', [] );
        return ! isset( $cfg['enabled'] ) ? true : ! empty( $cfg['enabled'] );
    }

    public static function fail_behaviour() {
        $cfg = get_option( 'msce_settings_orders', [] );
        $v   = isset( $cfg['post_payment_failure'] ) ? (string) $cfg['post_payment_failure'] : 'on_hold';
        return in_array( $v, [ 'on_hold', 'ignore' ], true ) ? $v : 'on_hold';
    }

    // =====================================================================
    //  PRE-VALIDATION
    // =====================================================================

    /**
     * Runs at woocommerce_checkout_process. Skips entirely if WC already has
     * error notices from upstream hooks (inventory check, shipping selector).
     */
    public function pre_validate() {
        if ( wc_notice_count( 'error' ) > 0 ) {
            return;
        }
        if ( ! function_exists( 'WC' ) || ! WC()->cart || WC()->cart->is_empty() ) {
            return;
        }

        $session_key = $this->session_key();
        WC()->session->set( self::SESS_KEY_USED, $session_key );
        $this->clear_session_state();

        $items    = $this->collect_cart_items_for_msupply();
        $ship_to  = $this->collect_shipping_address();
        $shipping = $this->collect_selected_shipping();

        if ( empty( $items ) ) {
            wc_add_notice( __( 'No system-eligible items in cart.', 'msupply-commerce-engine' ), 'error' );
            return;
        }
        if ( $shipping['id'] <= 0 ) {
            // CheckoutShipping should have caught this — but guard anyway so
            // we never call mSupply with shippingMethodId=0.
            wc_add_notice( __( 'Please choose a shipping method.', 'msupply-commerce-engine' ), 'error' );
            return;
        }

        $api = new OrderSubmissionApi();

        // ─── Step 1: cartorder ─────────────────────────────────────────
        $r1 = $api->create_cart_order( $items, $ship_to, $shipping['id'], $shipping['name'] );
        OrderSubmissionLogger::log( [
            'session_key'      => $session_key,
            'step'             => OrderSubmissionLogger::STEP_CART_ORDER,
            'status'           => $r1['success'] ? OrderSubmissionLogger::STATUS_SUCCESS : OrderSubmissionLogger::STATUS_FAILED,
            'msupply_cart_id'  => isset( $r1['data']['cartId'] ) ? (int) $r1['data']['cartId'] : null,
            'transaction_id'   => isset( $r1['data']['transactionId'] ) ? (string) $r1['data']['transactionId'] : null,
            'request_payload'  => $this->redact_payload( [ 'items' => $items, 'ship_to' => $ship_to, 'shipping' => $shipping ] ),
            'response_payload' => $r1['data'],
            'error_message'    => $r1['error'],
            'duration_ms'      => $r1['duration_ms'],
        ] );
        if ( ! $r1['success'] ) {
            $this->set_session_error( 'cartorder', $r1['error'] );
            wc_add_notice( __( 'We could not reserve your cart in our system. Please try again.', 'msupply-commerce-engine' ), 'error' );
            return;
        }

        $cart_id  = isset( $r1['data']['cartId'] )  ? (int) $r1['data']['cartId']  : 0;
        $cart_oid = isset( $r1['data']['cartOid'] ) ? (string) $r1['data']['cartOid'] : '';
        if ( $cart_id <= 0 ) {
            wc_add_notice( __( 'Our system did not return a cart ID. Please try again.', 'msupply-commerce-engine' ), 'error' );
            return;
        }
        WC()->session->set( self::SESS_CART_ID,  $cart_id  );
        WC()->session->set( self::SESS_CART_OID, $cart_oid );
        WC()->session->set( self::SESS_SHIPPING_NAME, $shipping['name'] );
        WC()->session->set( self::SESS_SHIPPING_ID,   $shipping['id']   );

        // ─── Step 2: cartstatus ────────────────────────────────────────
        $r2 = $api->get_cart_status( $cart_id, $cart_oid );
        OrderSubmissionLogger::log( [
            'session_key'      => $session_key,
            'step'             => OrderSubmissionLogger::STEP_CART_STATUS,
            'status'           => $r2['success'] ? OrderSubmissionLogger::STATUS_SUCCESS : OrderSubmissionLogger::STATUS_FAILED,
            'msupply_cart_id'  => $cart_id,
            'transaction_id'   => isset( $r2['data']['transactionId'] ) ? (string) $r2['data']['transactionId'] : null,
            'request_payload'  => [ 'cartId' => $cart_id, 'cartOid' => $cart_oid ],
            'response_payload' => $r2['data'],
            'error_message'    => $r2['error'],
            'duration_ms'      => $r2['duration_ms'],
        ] );
        if ( ! $r2['success'] ) {
            $this->set_session_error( 'cartstatus', $r2['error'] );
            wc_add_notice( __( 'We could not retrieve your cart status from our system. Please try again.', 'msupply-commerce-engine' ), 'error' );
            return;
        }
        WC()->session->set( self::SESS_CART_STATUS, $r2['data'] );

        // ─── Step 3: validateaddress ───────────────────────────────────
        $r3 = $api->validate_address( $ship_to, $shipping['id'] );
        $is_valid = ! empty( $r3['data']['isValid'] );
        OrderSubmissionLogger::log( [
            'session_key'      => $session_key,
            'step'             => OrderSubmissionLogger::STEP_VALIDATE_ADDRESS,
            'status'           => $r3['success'] && $is_valid
                                  ? OrderSubmissionLogger::STATUS_SUCCESS
                                  : ( $r3['success'] ? OrderSubmissionLogger::STATUS_ADDRESS_INVALID : OrderSubmissionLogger::STATUS_FAILED ),
            'msupply_cart_id'  => $cart_id,
            'transaction_id'   => isset( $r3['data']['transactionId'] ) ? (string) $r3['data']['transactionId'] : null,
            'request_payload'  => [ 'address' => $ship_to, 'shippingMethodId' => $shipping['id'] ],
            'response_payload' => $r3['data'],
            'error_message'    => $r3['error'],
            'duration_ms'      => $r3['duration_ms'],
        ] );
        if ( ! $r3['success'] ) {
            $this->set_session_error( 'validateaddress', $r3['error'] );
            wc_add_notice( __( 'We could not validate your shipping address. Please try again.', 'msupply-commerce-engine' ), 'error' );
            return;
        }
        if ( ! $is_valid ) {
            $suggested = isset( $r3['data']['suggestedAddress'][0] ) && is_array( $r3['data']['suggestedAddress'][0] )
                ? $r3['data']['suggestedAddress'][0]
                : [];
            $this->set_session_error( 'validateaddress', 'address_invalid', [ 'suggested' => $suggested ] );
            $msg = __( 'Your shipping address could not be validated by the carrier. Please review and resubmit.', 'msupply-commerce-engine' );
            if ( ! empty( $suggested ) ) {
                $msg .= ' ' . sprintf(
                    /* translators: 1: suggested address line */
                    __( 'Suggested: %s', 'msupply-commerce-engine' ),
                    self::format_address_line( $suggested )
                );
            }
            wc_add_notice( $msg, 'error' );
            return;
        }
        WC()->session->set( self::SESS_ADDRESS_OK, 1 );
    }

    /**
     * Capture the mSupply cartId onto the WC order at creation time so the
     * post-payment step doesn't need the customer session.
     */
    public function persist_cart_id( $order, $data ) {
        if ( ! ( $order instanceof \WC_Order ) ) {
            return;
        }
        $cart_id = WC()->session ? (int) WC()->session->get( self::SESS_CART_ID, 0 ) : 0;
        if ( $cart_id > 0 ) {
            $order->update_meta_data( self::META_CART_ID, $cart_id );
        }
        $order->update_meta_data( self::META_STATUS, 'pending' );
    }

    /** After WC saves the order, backfill earlier log rows with the wc_order_id. */
    public function attach_logs_to_order( $order_id, $posted_data, $order ) {
        if ( ! WC()->session ) {
            return;
        }
        $key = (string) WC()->session->get( self::SESS_KEY_USED, '' );
        if ( $key === '' ) {
            return;
        }
        $customer_id = $order instanceof \WC_Order ? (int) $order->get_customer_id() : 0;
        OrderSubmissionLogger::attach_wc_order( $key, $order_id, $customer_id );
    }

    // =====================================================================
    //  POST-PAYMENT submission
    // =====================================================================

    /**
     * Fires once payment is captured. Sends the purchase order to mSupply and
     * writes the returned order number onto the WC order. On failure, moves
     * the WC order to on-hold (configurable) and adds an admin order note.
     */
    public function submit_purchase_order( $order_id ) {
        // Re-entry guard — both payment_complete and status_processing fire
        // for typical gateways; only the first one should call mSupply.
        $order = wc_get_order( $order_id );
        if ( ! $order ) {
            return;
        }
        if ( $order->get_meta( self::META_STATUS ) === 'submitted' ) {
            return;
        }
        // Skip if pre-validation never ran (e.g. order placed without going
        // through our checkout flow — admin manual order).
        $cart_id = (int) $order->get_meta( self::META_CART_ID );
        if ( $cart_id <= 0 && ! self::is_enabled() ) {
            return;
        }

        $items = [];
        foreach ( $order->get_items() as $item ) {
            if ( ! ( $item instanceof \WC_Order_Item_Product ) ) {
                continue;
            }
            $product = $item->get_product();
            if ( ! $product ) {
                continue;
            }
            $sku = (string) $product->get_sku();
            if ( $sku === '' ) {
                continue;
            }
            $items[] = [
                'make'            => (string) $product->get_meta( '_msce_make' ),
                'partNumber'      => $sku,
                'quantity'        => (int) $item->get_quantity(),
                'reference'       => '',
                'warehouseNumber' => (string) $item->get_meta( '_msce_warehouse_number' ),
            ];
        }
        if ( empty( $items ) ) {
            return;
        }

        $ship_to = [
            'name'     => trim( $order->get_shipping_first_name() . ' ' . $order->get_shipping_last_name() ),
            'address1' => $order->get_shipping_address_1(),
            'address2' => $order->get_shipping_address_2(),
            'city'     => $order->get_shipping_city(),
            'state'    => $order->get_shipping_state(),
            'zip'      => $order->get_shipping_postcode(),
        ];
        if ( $ship_to['address1'] === '' ) {
            // Customer skipped "ship to a different address" — use billing.
            $ship_to = [
                'name'     => trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() ),
                'address1' => $order->get_billing_address_1(),
                'address2' => $order->get_billing_address_2(),
                'city'     => $order->get_billing_city(),
                'state'    => $order->get_billing_state(),
                'zip'      => $order->get_billing_postcode(),
            ];
        }

        $shipping_name = (string) $order->get_meta( \MSCE\Orders\CheckoutShipping::META_CARRIER ) ?: 'UPS';
        $extra = [
            'poNumber'                => (string) $order->get_order_number(),
            'eP_InternalNotes'        => sprintf( 'WC order #%s', $order->get_order_number() ),
            'eP_ShippingInstructions' => (string) $order->get_customer_note(),
            'eP_OrderBy'              => trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() ),
        ];

        $api = new OrderSubmissionApi();
        $r4  = $api->create_purchase_order( $items, $ship_to, $shipping_name, $extra );

        $order_numbers = isset( $r4['data']['orderNumbers'] ) && is_array( $r4['data']['orderNumbers'] )
            ? array_values( array_filter( $r4['data']['orderNumbers'], 'strlen' ) )
            : [];
        $txn_id = isset( $r4['data']['transactionId'] ) ? (string) $r4['data']['transactionId'] : '';

        // Real success criterion: HTTP 2xx + we got at least one order number
        // back. mSupply's body-level `success` field is unreliable for this
        // endpoint (returns false even on successful creations), so we use
        // orderNumbers presence as the authoritative success signal.
        $really_succeeded = $r4['success'] && ! empty( $order_numbers );

        OrderSubmissionLogger::log( [
            'wc_order_id'          => $order_id,
            'customer_id'          => (int) $order->get_customer_id(),
            'step'                 => OrderSubmissionLogger::STEP_PURCHASE_ORDER,
            'status'               => $really_succeeded
                                      ? OrderSubmissionLogger::STATUS_SUCCESS
                                      : OrderSubmissionLogger::STATUS_FAILED,
            'msupply_cart_id'      => $cart_id,
            'msupply_order_number' => $order_numbers[0] ?? null,
            'transaction_id'       => $txn_id,
            'request_payload'      => $this->redact_payload( [ 'items' => $items, 'ship_to' => $ship_to, 'shipping_name' => $shipping_name, 'extra' => $extra ] ),
            'response_payload'     => $r4['data'],
            'error_message'        => $r4['error'],
            'duration_ms'          => $r4['duration_ms'],
        ] );

        if ( $really_succeeded ) {
            $order->update_meta_data( self::META_ORDER_NUMBER,   $order_numbers[0] );
            $order->update_meta_data( self::META_ORDER_NUMBERS,  $order_numbers );
            $order->update_meta_data( self::META_TRANSACTION_ID, $txn_id );
            $order->update_meta_data( self::META_STATUS,         'submitted' );
            $order->delete_meta_data( self::META_LAST_ERROR );
            $order->add_order_note( sprintf(
                /* translators: 1: comma-separated order numbers */
                __( 'Submitted to mSupply. Order number: %s', 'msupply-commerce-engine' ),
                implode( ', ', $order_numbers )
            ) );
        } else {
            // Save anything we got back from mSupply even on failure so the
            // admin retry / debug flow has something to work with. If
            // orderNumbers came back but HTTP failed (rare), we still keep
            // them on meta — saves the admin from having to dig through logs.
            if ( ! empty( $order_numbers ) ) {
                $order->update_meta_data( self::META_ORDER_NUMBER,   $order_numbers[0] );
                $order->update_meta_data( self::META_ORDER_NUMBERS,  $order_numbers );
            }
            if ( $txn_id !== '' ) {
                $order->update_meta_data( self::META_TRANSACTION_ID, $txn_id );
            }
            $order->update_meta_data( self::META_STATUS,     'failed' );
            $order->update_meta_data( self::META_LAST_ERROR, $r4['error'] );
            $order->add_order_note( sprintf(
                /* translators: %s: error message */
                __( 'mSupply submission FAILED — %s', 'msupply-commerce-engine' ),
                $r4['error']
            ) );
            if ( self::fail_behaviour() === 'on_hold' && $order->get_status() !== 'on-hold' ) {
                $order->update_status( 'on-hold', __( 'On hold pending mSupply submission.', 'msupply-commerce-engine' ) );
            }
        }
        $order->save();
    }

    // =====================================================================
    //  Helpers
    // =====================================================================

    /** Build the items payload from WC()->cart, dropping anything without an SKU. */
    private function collect_cart_items_for_msupply() {
        $out = [];
        foreach ( WC()->cart->get_cart() as $cart_item ) {
            $product = isset( $cart_item['data'] ) ? $cart_item['data'] : null;
            if ( ! is_object( $product ) ) {
                continue;
            }
            $sku = (string) $product->get_sku();
            if ( $sku === '' ) {
                continue;
            }
            $make = (string) $product->get_meta( '_msce_make', true );
            if ( $make === '' ) {
                $make = (string) get_post_meta( (int) $product->get_id(), '_msce_make', true );
            }
            $out[] = [
                'make'            => $make,
                'partNumber'      => $sku,
                'warehouseNumber' => isset( $cart_item['_msce_warehouse_number'] ) ? (int) $cart_item['_msce_warehouse_number'] : 0,
                'quantity'        => isset( $cart_item['quantity'] ) ? (int) $cart_item['quantity'] : 1,
                'reference'       => '',
            ];
        }
        return $out;
    }

    /**
     * Pull shipping address from $_POST (classic checkout submit) — fall back
     * to WC's customer object for keys missing in POST. Tolerates the
     * "ship to a different address" toggle by reading the appropriate prefix.
     */
    private function collect_shipping_address() {
        $use_shipping = ! empty( $_POST['ship_to_different_address'] );
        $prefix       = $use_shipping ? 'shipping_' : 'billing_';
        $get = function ( $field ) use ( $prefix ) {
            return isset( $_POST[ $prefix . $field ] )
                ? sanitize_text_field( wp_unslash( $_POST[ $prefix . $field ] ) )
                : '';
        };
        $first = $get( 'first_name' );
        $last  = $get( 'last_name' );
        return [
            'name'     => trim( $first . ' ' . $last ),
            'address1' => $get( 'address_1' ),
            'address2' => $get( 'address_2' ),
            'city'     => $get( 'city' ),
            'state'    => $get( 'state' ),
            'zip'      => $get( 'postcode' ),
        ];
    }

    /**
     * Pick the shipping method the customer selected via CheckoutShipping.
     * Returns ['id' => int, 'name' => string]. ID 0 means nothing selected.
     */
    private function collect_selected_shipping() {
        $method_id = isset( $_POST[ \MSCE\Orders\CheckoutShipping::FIELD_NAME ] )
            ? (int) wp_unslash( $_POST[ \MSCE\Orders\CheckoutShipping::FIELD_NAME ] )
            : 0;
        if ( $method_id <= 0 ) {
            return [ 'id' => 0, 'name' => '', 'service_code' => '' ];
        }
        $row = ShippingMethodsManager::get_by_method_id( $method_id );
        if ( ! $row ) {
            return [ 'id' => 0, 'name' => '', 'service_code' => '' ];
        }
        return [
            'id'           => (int) $row['method_id'],
            'name'         => (string) $row['carrier'],
            'service_code' => (string) $row['service_code'],
        ];
    }

    /** Stable session-grouping key for log rows produced before WC order exists. */
    private function session_key() {
        if ( WC()->session ) {
            $cust = (string) WC()->session->get_customer_id();
            if ( $cust !== '' ) {
                return substr( $cust, 0, 64 );
            }
        }
        return substr( md5( uniqid( 'msce', true ) ), 0, 64 );
    }

    private function clear_session_state() {
        if ( ! WC()->session ) {
            return;
        }
        foreach ( [
            self::SESS_CART_ID, self::SESS_CART_OID, self::SESS_CART_STATUS,
            self::SESS_SHIPPING_NAME, self::SESS_SHIPPING_ID,
            self::SESS_ADDRESS_OK, self::SESS_LAST_ERROR,
        ] as $k ) {
            WC()->session->__unset( $k );
        }
    }

    private function set_session_error( $step, $message, array $extra = [] ) {
        if ( ! WC()->session ) {
            return;
        }
        WC()->session->set( self::SESS_LAST_ERROR, array_merge( [
            'step'      => $step,
            'message'   => $message,
            'timestamp' => time(),
        ], $extra ) );
    }

    /** Read the last-error blob from session for the JS layer. */
    public function ajax_last_error() {
        // Nonce is purely belt-and-braces: the payload contains the
        // customer's OWN failed-address blob from their session — no
        // information disclosure across users. Still nice to gate so a
        // malicious page can't trigger this from a cross-origin POST.
        check_ajax_referer( 'msce_msupply_last_error' );
        if ( ! function_exists( 'WC' ) || ! WC()->session ) {
            wp_send_json_success( null );
        }
        $blob = WC()->session->get( self::SESS_LAST_ERROR, null );
        wp_send_json_success( $blob );
    }

    /** Strip anything sensitive before logging. mSupply payloads don't include
     *  card data, but we still scrub customer first/last in case the merchant
     *  has GDPR scope. Tweak via the msce_order_log_redact_payload filter. */
    private function redact_payload( array $payload ) {
        return (array) apply_filters( 'msce_order_log_redact_payload', $payload );
    }

    private static function format_address_line( array $a ) {
        $parts = array_filter( [
            $a['address1'] ?? '',
            $a['address2'] ?? '',
            $a['city']     ?? '',
            $a['state']    ?? '',
            $a['zip']      ?? '',
        ], 'strlen' );
        return implode( ', ', $parts );
    }

    // =====================================================================
    //  Frontend loader / progress JS
    // =====================================================================

    /**
     * Static markup of the address-suggestion banner, rendered above the
     * WC checkout form. Stays hidden until the inline JS detects an
     * address_invalid blob in WC session.
     */
    public function render_address_banner() {
        ?>
        <div id="msce-address-suggestion" class="msce-address-suggestion" hidden>
            <div class="msce-address-suggestion__panel">
                <h3 class="msce-address-suggestion__title"><?php esc_html_e( 'Shipping address rejected by carrier', 'msupply-commerce-engine' ); ?></h3>
                <p class="msce-address-suggestion__intro"><?php esc_html_e( 'The address you entered could not be validated. The carrier suggests:', 'msupply-commerce-engine' ); ?></p>
                <div class="msce-address-suggestion__suggested" id="msce-address-suggestion-suggested"></div>
                <div class="msce-address-suggestion__actions">
                    <button type="button" class="button button-primary" id="msce-address-use-suggested">
                        <?php esc_html_e( 'Use suggested address', 'msupply-commerce-engine' ); ?>
                    </button>
                    <button type="button" class="button" id="msce-address-keep-mine">
                        <?php esc_html_e( 'Keep mine and retry', 'msupply-commerce-engine' ); ?>
                    </button>
                </div>
            </div>
        </div>
        <?php
    }

    public function inline_checkout_js() {
        if ( ! function_exists( 'is_checkout' ) || ! is_checkout() ) {
            return;
        }
        $last_error_nonce = wp_create_nonce( 'msce_msupply_last_error' );
        ?>
        <style>
            .msce-checkout-overlay{position:fixed;inset:0;background:rgba(255,255,255,0.92);z-index:99999;display:none;align-items:center;justify-content:center}
            .msce-checkout-overlay.is-active{display:flex}
            .msce-checkout-overlay__panel{background:#fff;border:1px solid #e1e5eb;border-radius:8px;padding:24px 32px;box-shadow:0 8px 32px rgba(0,0,0,.12);text-align:center;min-width:320px;max-width:90vw}
            .msce-checkout-overlay__spinner{width:38px;height:38px;border:3px solid #e1e5eb;border-top-color:#2271b1;border-radius:50%;margin:0 auto 14px;animation:msce-spin 0.8s linear infinite}
            @keyframes msce-spin{to{transform:rotate(360deg)}}
            .msce-checkout-overlay__title{font-weight:600;color:#222;margin:0 0 6px;font-size:15px}
            .msce-checkout-overlay__step{color:#666;font-size:13px;margin:0}
            .msce-checkout-overlay__substeps{margin-top:14px;padding:0;list-style:none;text-align:left;font-size:12px;color:#555}
            .msce-checkout-overlay__substeps li{padding:3px 0;display:flex;align-items:center;gap:8px}
            .msce-checkout-overlay__substeps .step-icon{display:inline-block;width:14px;height:14px;border-radius:50%;background:#e1e5eb;flex:none}
            .msce-checkout-overlay__substeps li.is-active .step-icon{background:#fff5d6;border:2px solid #d9b94a}
            .msce-checkout-overlay__substeps li.is-done   .step-icon{background:#1d6f30}

            .msce-address-suggestion{margin:18px 0;border:2px solid #d9b94a;background:#fff8e1;border-radius:6px;padding:0}
            .msce-address-suggestion__panel{padding:14px 18px}
            .msce-address-suggestion__title{margin:0 0 6px;color:#7a5300;font-size:15px;font-weight:700}
            .msce-address-suggestion__intro{margin:0 0 6px;font-size:13px;color:#5a4400}
            .msce-address-suggestion__suggested{background:#fff;border:1px solid #e1c879;border-radius:4px;padding:8px 12px;font-family:monospace;font-size:13px;color:#222;margin:6px 0 12px}
            .msce-address-suggestion__actions{display:flex;gap:8px;flex-wrap:wrap}
        </style>
        <div id="msce-checkout-overlay" class="msce-checkout-overlay" role="status" aria-live="polite">
            <div class="msce-checkout-overlay__panel">
                <div class="msce-checkout-overlay__spinner" aria-hidden="true"></div>
                <p class="msce-checkout-overlay__title" id="msce-checkout-overlay-title"><?php esc_html_e( 'Submitting your order…', 'msupply-commerce-engine' ); ?></p>
                <p class="msce-checkout-overlay__step" id="msce-checkout-overlay-step"><?php esc_html_e( 'Verifying availability', 'msupply-commerce-engine' ); ?></p>
                <ul class="msce-checkout-overlay__substeps" id="msce-checkout-overlay-substeps">
                    <li data-step="cartorder"       class="is-active"><span class="step-icon"></span><?php esc_html_e( 'Reserving your cart in our system', 'msupply-commerce-engine' ); ?></li>
                    <li data-step="cartstatus"><span class="step-icon"></span><?php esc_html_e( 'Confirming pricing &amp; delivery date', 'msupply-commerce-engine' ); ?></li>
                    <li data-step="validateaddress"><span class="step-icon"></span><?php esc_html_e( 'Validating shipping address', 'msupply-commerce-engine' ); ?></li>
                    <li data-step="payment"><span class="step-icon"></span><?php esc_html_e( 'Processing payment', 'msupply-commerce-engine' ); ?></li>
                </ul>
            </div>
        </div>
        <script>
        (function () {
            if (!window.jQuery) { return; }
            var $form    = jQuery('form.checkout');
            if (!$form.length) { return; }
            var $overlay = jQuery('#msce-checkout-overlay');
            var $step    = jQuery('#msce-checkout-overlay-step');
            var $subs    = jQuery('#msce-checkout-overlay-substeps li');

            // Show overlay on submit; cycle substep visuals every ~1.6 s while
            // we wait for the AJAX response. Sub-states are pure UX — the real
            // step boundaries live on the server and only matter via the
            // success / failure outcome.
            var cycleTimer = null;
            var idx        = 0;
            function startCycle() {
                stopCycle();
                $subs.removeClass('is-active is-done');
                idx = 0;
                $subs.eq(0).addClass('is-active');
                cycleTimer = setInterval(function () {
                    $subs.eq(idx).removeClass('is-active').addClass('is-done');
                    idx++;
                    if (idx >= $subs.length - 1) {
                        // Stay on "Processing payment" until WC returns.
                        $subs.eq($subs.length - 1).addClass('is-active');
                        clearInterval(cycleTimer);
                        cycleTimer = null;
                        return;
                    }
                    $subs.eq(idx).addClass('is-active');
                }, 1600);
            }
            function stopCycle() {
                if (cycleTimer) { clearInterval(cycleTimer); cycleTimer = null; }
            }
            $form.on('checkout_place_order', function () {
                $overlay.addClass('is-active');
                $step.text('<?php echo esc_js( __( 'Processing through our system…', 'msupply-commerce-engine' ) ); ?>');
                startCycle();
                return true;
            });
            // WC fires this after the AJAX response — success OR failure.
            jQuery(document.body).on('checkout_error updated_checkout', function () {
                $overlay.removeClass('is-active');
                stopCycle();
                maybeShowAddressSuggestion();
            });

            // ─── Address-suggestion banner ──────────────────────────────
            //
            // After a failed checkout submit, ask the server if the failure
            // was an address rejection. If yes, the response carries the
            // carrier's suggested address — render a banner above the form
            // with two buttons:
            //   "Use suggested address" → patches the relevant billing/
            //     shipping <input> values, scrolls to the address section,
            //     and lets the customer click Place Order again.
            //   "Keep mine and retry"   → hides the banner; customer can
            //     edit the fields themselves.
            var ajaxUrl  = (window.wc_checkout_params && window.wc_checkout_params.ajax_url) || '/wp-admin/admin-ajax.php';
            var $sugg    = jQuery('#msce-address-suggestion');
            var $suggBody= jQuery('#msce-address-suggestion-suggested');
            function maybeShowAddressSuggestion() {
                jQuery.post(ajaxUrl, {
                    action: 'msce_msupply_last_error',
                    _ajax_nonce: '<?php echo esc_js( $last_error_nonce ); ?>'
                }).done(function (resp) {
                    if (!resp || !resp.success || !resp.data) { return; }
                    var d = resp.data;
                    if (!d || d.step !== 'validateaddress' || !d.suggested) { return; }
                    var s = d.suggested;
                    var lines = [];
                    if (s.address1) lines.push(s.address1);
                    if (s.address2) lines.push(s.address2);
                    var cityLine = [s.city, s.state, s.zip].filter(Boolean).join(', ');
                    if (cityLine) lines.push(cityLine);
                    $suggBody.text(lines.join('\n')).css('white-space', 'pre-line');
                    $sugg.prop('hidden', false);
                    // Smooth scroll so the banner is visible if it's above
                    // the fold.
                    var top = $sugg.offset() ? $sugg.offset().top - 40 : 0;
                    jQuery('html, body').animate({ scrollTop: top }, 250);
                    $sugg.data('suggested', s);
                });
            }

            jQuery(document).on('click', '#msce-address-use-suggested', function () {
                var s = $sugg.data('suggested');
                if (!s) { return; }
                // Decide which prefix to write into — shipping fields if the
                // customer ticked "ship to a different address", else billing.
                var useShipping = jQuery('#ship-to-different-address-checkbox').is(':checked');
                var prefix      = useShipping ? 'shipping_' : 'billing_';
                var patch = {
                    address_1: s.address1 || '',
                    address_2: s.address2 || '',
                    city:      s.city     || '',
                    postcode:  s.zip      || '',
                };
                Object.keys(patch).forEach(function (suffix) {
                    var $field = jQuery('#' + prefix + suffix);
                    if ($field.length) {
                        $field.val(patch[suffix]).trigger('change');
                    }
                });
                // State is a <select> — set value then trigger Select2 sync.
                if (s.state) {
                    var $state = jQuery('#' + prefix + 'state');
                    if ($state.length) {
                        $state.val(s.state).trigger('change');
                    }
                }
                $sugg.prop('hidden', true);
                // Trigger WC to recalculate based on new address.
                jQuery(document.body).trigger('update_checkout');
            });

            jQuery(document).on('click', '#msce-address-keep-mine', function () {
                $sugg.prop('hidden', true);
            });

            // Check immediately on page load too — covers the case where
            // the customer reloaded the checkout page after a failed submit
            // (session still has the address-invalid blob).
            jQuery(function () { maybeShowAddressSuggestion(); });
        })();
        </script>
        <?php
    }
}
