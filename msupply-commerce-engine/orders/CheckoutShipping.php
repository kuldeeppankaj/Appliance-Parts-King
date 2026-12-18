<?php
/**
 * @package MSCE
 */

namespace MSCE\Orders;

defined( 'ABSPATH' ) || exit;

/**
 * Custom shipping-method selector for the WooCommerce checkout.
 *
 * Why not WC's native shipping zones / methods? Because the carrier+service
 * list comes from mSupply (POST /orders/getshippingmethods) and changes
 * independently of WC's shipping zone configuration. Treating it as a custom
 * dropdown lets us keep mSupply as the single source of truth without
 * pretending each mSupply method is a WC shipping_method instance.
 *
 * Hooks in priority order:
 *
 *   woocommerce_review_order_before_payment     — renders the dropdown
 *                                                 above the payment-method
 *                                                 block on classic checkout
 *   woocommerce_checkout_process                — validates a selection
 *                                                 exists before WC creates
 *                                                 the order
 *   woocommerce_checkout_create_order           — stamps the method onto
 *                                                 the WC_Order via custom
 *                                                 _msce_shipping_method_id +
 *                                                 _msce_shipping_service_code
 *                                                 + _msce_shipping_service_name
 *                                                 meta keys (the code is
 *                                                 what the OrderSubmitter
 *                                                 will pass to mSupply;
 *                                                 the name is for the
 *                                                 customer-visible order
 *                                                 confirmation)
 *
 * The checkout-side JS (assets/js/admin.js — yes, same file, runs on both
 * front + back) listens for changes to the dropdown and toggles the
 * #place_order button's disabled state, providing the "can't place order
 * without selecting" requirement from the spec.
 */
final class CheckoutShipping {

    const FIELD_NAME            = 'msce_shipping_method';
    const META_METHOD_ID        = '_msce_shipping_method_id';
    const META_SERVICE_CODE     = '_msce_shipping_service_code';
    const META_SERVICE_NAME     = '_msce_shipping_service_name';
    const META_CARRIER          = '_msce_shipping_carrier';

    public function register() {
        // Render the dropdown — priority 9 puts us just above payment methods
        // (which is the default position 10 in classic checkout templates).
        add_action( 'woocommerce_review_order_before_payment', [ $this, 'render_dropdown' ] );

        // Server-side guard. Even if the JS disable were bypassed, WC won't
        // build the order without a selection because we add an error notice.
        add_action( 'woocommerce_checkout_process', [ $this, 'validate_selection' ] );

        // Persist the chosen method onto the order.
        add_action( 'woocommerce_checkout_create_order', [ $this, 'persist_to_order' ], 10, 2 );

        // Block-checkout (Store API) — same validation flow, different
        // entry hook because the cart isn't around when we get here.
        add_action( 'woocommerce_store_api_checkout_order_processed', [ $this, 'validate_store_api_order' ], 6 );

        // Feed the JS the list of enabled methods + nonce. Wired into the
        // existing msce-admin script handle because that's what's loaded on
        // the checkout page.
        add_action( 'wp_enqueue_scripts', [ $this, 'enqueue_assets' ] );
    }

    public function render_dropdown() {
        if ( ! $this->require_at_checkout() ) {
            return;
        }
        $methods = ShippingMethodsManager::get_enabled();
        if ( empty( $methods ) ) {
            return;
        }
        // Re-pick the last selection if WC reloaded the checkout fragment.
        $selected = isset( $_POST[ self::FIELD_NAME ] )
            ? (int) wp_unslash( $_POST[ self::FIELD_NAME ] )
            : 0;
        ?>
        <div id="msce-shipping-method-block" class="msce-shipping-method-block" data-required="1">
            <h3><?php esc_html_e( 'Shipping method', 'msupply-commerce-engine' ); ?> <span class="required" aria-hidden="true">*</span></h3>
            <p class="form-row form-row-wide validate-required">
                <label for="<?php echo esc_attr( self::FIELD_NAME ); ?>" class="screen-reader-text">
                    <?php esc_html_e( 'Choose a shipping method', 'msupply-commerce-engine' ); ?>
                </label>
                <select id="<?php echo esc_attr( self::FIELD_NAME ); ?>"
                        name="<?php echo esc_attr( self::FIELD_NAME ); ?>"
                        class="msce-shipping-select input-text"
                        required>
                    <option value=""><?php esc_html_e( '-- Select a shipping method --', 'msupply-commerce-engine' ); ?></option>
                    <?php foreach ( $methods as $m ) :
                        // Customer-facing label is service_name only — service_code is
                        // intentionally NOT rendered (it's internal).
                        ?>
                        <option value="<?php echo esc_attr( (int) $m['method_id'] ); ?>"
                            <?php selected( $selected, (int) $m['method_id'] ); ?>>
                            <?php echo esc_html( $m['service_name'] ); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </p>
            <p class="msce-shipping-method-help description">
                <?php esc_html_e( 'Please choose a shipping method to continue with your order.', 'msupply-commerce-engine' ); ?>
            </p>
        </div>
        <?php
    }

    public function validate_selection() {
        if ( ! $this->require_at_checkout() ) {
            return;
        }
        if ( empty( ShippingMethodsManager::get_enabled() ) ) {
            return;
        }
        $method_id = isset( $_POST[ self::FIELD_NAME ] ) ? (int) wp_unslash( $_POST[ self::FIELD_NAME ] ) : 0;
        if ( $method_id <= 0 ) {
            if ( function_exists( 'wc_add_notice' ) ) {
                wc_add_notice( __( 'Please select a shipping method before placing your order.', 'msupply-commerce-engine' ), 'error' );
            }
            return;
        }
        $row = ShippingMethodsManager::get_by_method_id( $method_id );
        if ( ! $row || (int) $row['enabled'] !== 1 ) {
            if ( function_exists( 'wc_add_notice' ) ) {
                wc_add_notice( __( 'The selected shipping method is no longer available. Please choose a different one.', 'msupply-commerce-engine' ), 'error' );
            }
        }
    }

    public function validate_store_api_order( $order ) {
        if ( ! ( $order instanceof \WC_Order ) || ! $this->require_at_checkout() ) {
            return;
        }
        if ( empty( ShippingMethodsManager::get_enabled() ) ) {
            return;
        }
        // Store API doesn't surface our custom field unless the block
        // extension layer (extend_schema) wires it through. For now: if no
        // method was passed via the standard request body, block with a 400
        // so the merchant can see they need a method-aware block extension.
        $method_id = isset( $_POST[ self::FIELD_NAME ] ) ? (int) wp_unslash( $_POST[ self::FIELD_NAME ] ) : 0;
        if ( $method_id <= 0 ) {
            wp_die(
                esc_html__( 'Please select a shipping method before placing your order.', 'msupply-commerce-engine' ),
                esc_html__( 'Shipping method required', 'msupply-commerce-engine' ),
                [ 'response' => 400, 'back_link' => true ]
            );
        }
    }

    public function persist_to_order( $order, $data ) {
        if ( ! ( $order instanceof \WC_Order ) ) {
            return;
        }
        $method_id = isset( $_POST[ self::FIELD_NAME ] ) ? (int) wp_unslash( $_POST[ self::FIELD_NAME ] ) : 0;
        if ( $method_id <= 0 ) {
            return;
        }
        $row = ShippingMethodsManager::get_by_method_id( $method_id );
        if ( ! $row ) {
            return;
        }
        $order->update_meta_data( self::META_METHOD_ID,    (int) $row['method_id'] );
        $order->update_meta_data( self::META_SERVICE_CODE, (string) $row['service_code'] );
        $order->update_meta_data( self::META_SERVICE_NAME, (string) $row['service_name'] );
        $order->update_meta_data( self::META_CARRIER,      (string) $row['carrier'] );
    }

    public function enqueue_assets() {
        if ( ! function_exists( 'is_checkout' ) || ! is_checkout() ) {
            return;
        }
        if ( ! $this->require_at_checkout() ) {
            return;
        }
        // Inline JS — small enough that a separate file isn't worth the HTTP
        // round-trip. Lives next to the dropdown it controls.
        add_action( 'wp_footer', [ $this, 'inline_checkout_js' ], 99 );
    }

    public function inline_checkout_js() {
        if ( ! function_exists( 'is_checkout' ) || ! is_checkout() ) {
            return;
        }
        ?>
        <script>
        (function () {
            // Disable #place_order until a shipping method is chosen. Runs on
            // every WC `updated_checkout` event because WC rebuilds the
            // order-review fragment after every field change.
            function syncPlaceOrder() {
                var $form = (window.jQuery && jQuery('form.checkout')) || null;
                if (!$form || !$form.length) { return; }
                var $select = $form.find('#msce_shipping_method');
                var $btn    = $form.find('#place_order');
                if (!$select.length || !$btn.length) { return; }
                var valid = parseInt($select.val(), 10) > 0;
                $btn.prop('disabled', !valid).toggleClass('msce-disabled', !valid);
                $form.find('.msce-shipping-method-help').toggle(!valid);
            }
            if (window.jQuery) {
                jQuery(document.body).on('updated_checkout init_checkout', syncPlaceOrder);
                jQuery(document).on('change', '#msce_shipping_method', syncPlaceOrder);
                jQuery(syncPlaceOrder);
            }
        })();
        </script>
        <style>
            .msce-shipping-method-block{margin:14px 0;padding:12px 14px;background:#f9fafb;border:1px solid #e1e5eb;border-radius:4px}
            .msce-shipping-method-block h3{margin:0 0 8px;font-size:15px}
            .msce-shipping-select{width:100%;padding:8px 10px;font-size:14px}
            .msce-shipping-method-help{margin:4px 0 0;font-size:12px;color:#7a5300}
            #place_order.msce-disabled,#place_order[disabled]{opacity:.5;cursor:not-allowed}
        </style>
        <?php
    }

    /** "Customer must pick a method" toggle — defaults ON. */
    private function require_at_checkout() {
        $cfg = get_option( 'msce_settings_shipping', [] );
        return ! isset( $cfg['require_at_checkout'] ) ? true : ! empty( $cfg['require_at_checkout'] );
    }
}
