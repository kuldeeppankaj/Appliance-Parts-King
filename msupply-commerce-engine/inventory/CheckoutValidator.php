<?php
/**
 * @package MSCE
 */

namespace MSCE\Inventory;

defined( 'ABSPATH' ) || exit;

/**
 * WooCommerce-side glue for the inventory validator.
 *
 * Hooks we register (only when validation is enabled):
 *
 *   woocommerce_before_checkout_process
 *   woocommerce_checkout_process
 *      → Real-time validation against mSupply. On fail, emit wc_add_notice()
 *        with the configured error message, which prevents WC from creating
 *        the order. Both hooks run on the same POST cycle; we de-dupe via a
 *        per-request flag so we only call the supplier once per checkout.
 *
 *   woocommerce_before_cart                    (optional, shows live notice)
 *      → Re-validates with cache so the cart page warns customers if stock
 *        changed since they added items.
 *
 *   woocommerce_store_api_checkout_order_processed (Block checkout / Store API)
 *      → Same checks for headless / new Checkout block flows.
 */
final class CheckoutValidator {

    /** Per-request memo so we don't hit mSupply twice on the same checkout submit. */
    private $last_result = null;

    public function register() {
        if ( ! InventoryValidator::is_enabled() ) {
            return;
        }
        add_action( 'woocommerce_before_checkout_process', [ $this, 'validate_checkout' ], 5 );
        add_action( 'woocommerce_checkout_process',        [ $this, 'validate_checkout' ], 5 );
        add_action( 'woocommerce_store_api_checkout_order_processed', [ $this, 'validate_store_api_order' ], 5 );
        add_action( 'woocommerce_before_cart',             [ $this, 'soft_validate_cart' ], 20 );

        // Carry the warehouse + cached snapshot from the cart item into the
        // order item meta when WooCommerce assembles the order. Without this,
        // the OrderSubmitter has no idea which warehouse to fulfil from.
        add_action( 'woocommerce_checkout_create_order_line_item', [ $this, 'persist_warehouse_to_order_item' ], 10, 4 );
    }

    /**
     * Classic-checkout entry point. Both 'before_checkout_process' and
     * 'checkout_process' fire — we run once per request and reuse the result.
     */
    public function validate_checkout() {
        if ( $this->last_result !== null ) {
            return $this->emit_notices( $this->last_result, true );
        }

        $items = $this->collect_cart_items();
        if ( empty( $items ) ) {
            return;
        }

        $validator = new InventoryValidator();
        $this->last_result = $validator->validate_cart(
            $items,
            InventoryLogger::CONTEXT_CHECKOUT,
            $this->context_ids()
        );

        // Stamp warehouse selection onto each cart line so we can copy it
        // into order item meta in persist_warehouse_to_order_item().
        $this->stamp_warehouses_on_cart( $this->last_result );

        $this->emit_notices( $this->last_result, true );
    }

    /**
     * Block-checkout / Store API entry point. WC fires this when an order is
     * created via the new block-based Checkout. If validation fails we throw
     * a WC_REST_Exception which WC turns into a 4xx response back to the
     * Checkout block, surfacing the error to the customer.
     */
    public function validate_store_api_order( $order ) {
        if ( ! ( $order instanceof \WC_Order ) ) {
            return;
        }
        $items = $this->collect_order_items( $order );
        if ( empty( $items ) ) {
            return;
        }
        $validator = new InventoryValidator();
        $result    = $validator->validate_cart(
            $items,
            InventoryLogger::CONTEXT_CHECKOUT,
            array_merge( $this->context_ids(), [ 'order_id' => (int) $order->get_id() ] )
        );
        if ( ! $result['ok'] && function_exists( 'wc_get_logger' ) ) {
            // For Store API we can't use wc_add_notice — wp_die with the
            // blocking error so the block frontend surfaces it.
            wp_die(
                esc_html( $result['blocking_error'] ),
                esc_html__( 'Inventory check failed', 'msupply-commerce-engine' ),
                [ 'response' => 400, 'back_link' => true ]
            );
        }

        // Store API path: the order is already built by the time we get
        // here, so the warehouse goes straight onto the existing line items.
        $this->stamp_warehouses_on_order( $order, $result );
    }

    /**
     * Stamp warehouse meta onto an already-built order's line items. Used by
     * the Store API path, where there's no cart to mutate.
     */
    private function stamp_warehouses_on_order( \WC_Order $order, array $result ) {
        if ( empty( $result['results'] ) ) {
            return;
        }
        $by_sku = [];
        foreach ( $result['results'] as $row ) {
            if ( empty( $row['sku'] ) ) {
                continue;
            }
            $by_sku[ (string) $row['sku'] ] = $row;
        }
        foreach ( $order->get_items() as $item ) {
            if ( ! ( $item instanceof \WC_Order_Item_Product ) ) {
                continue;
            }
            $product = $item->get_product();
            if ( ! $product ) {
                continue;
            }
            $sku = (string) $product->get_sku();
            if ( $sku === '' || ! isset( $by_sku[ $sku ] ) ) {
                continue;
            }
            $row = $by_sku[ $sku ];
            if ( ( $row['verdict'] ?? '' ) !== InventoryLogger::RESULT_PASS ) {
                continue;
            }
            $wh_num  = (string) ( $row['warehouse_number'] ?? '' );
            $wh_name = (string) ( $row['warehouse_name']   ?? '' );
            $sup_qty = (int) ( $row['available']           ?? 0 );
            if ( $wh_num !== '' ) {
                $item->add_meta_data( '_msce_warehouse_number', $wh_num, true );
            }
            if ( $wh_name !== '' ) {
                $item->add_meta_data( '_msce_warehouse_name', $wh_name, true );
            }
            if ( $sup_qty > 0 ) {
                $item->add_meta_data( '_msce_supplier_qty', $sup_qty, true );
            }
            $item->save();
        }
    }

    /**
     * Cart page — informational. Uses cache (not fresh) and adds a notice
     * for any items that look short on stock, but does NOT block.
     */
    public function soft_validate_cart() {
        if ( ! function_exists( 'WC' ) || ! WC()->cart || WC()->cart->is_empty() ) {
            return;
        }
        $items = $this->collect_cart_items();
        if ( empty( $items ) ) {
            return;
        }
        $validator = new InventoryValidator();
        $result    = $validator->validate_cart(
            $items,
            InventoryLogger::CONTEXT_CART,
            $this->context_ids()
        );
        if ( ! $result['ok'] ) {
            foreach ( $result['results'] as $row ) {
                if ( $row['verdict'] === InventoryLogger::RESULT_PASS ) {
                    continue;
                }
                if ( $row['message'] !== '' && function_exists( 'wc_add_notice' ) ) {
                    wc_add_notice( $row['message'], 'notice' );
                }
            }
        }
    }

    /**
     * Build the validator's payload from the WC cart. Pulls supplier MAKE
     * code from the product's `_msce_make` meta (the catalogue part object, or the legacy product's postmeta)
     * — falls back to the brand-term name if that meta is missing.
     */
    private function collect_cart_items() {
        if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
            return [];
        }
        $items = [];
        foreach ( WC()->cart->get_cart() as $cart_item ) {
            $product = isset( $cart_item['data'] ) && is_object( $cart_item['data'] ) ? $cart_item['data'] : null;
            if ( ! $product ) {
                continue;
            }
            $sku = (string) $product->get_sku();
            if ( $sku === '' ) {
                continue;
            }
            $items[] = [
                'product_id' => (int) $product->get_id(),
                'sku'        => $sku,
                'make'       => $this->resolve_make( $product ),
                'qty'        => isset( $cart_item['quantity'] ) ? (int) $cart_item['quantity'] : 1,
                'name'       => $product->get_name(),
            ];
        }
        return $items;
    }

    /**
     * Build the validator's payload from an order (used by the Store API
     * checkout path, where the cart has already been converted into an order).
     */
    private function collect_order_items( \WC_Order $order ) {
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
                'product_id' => (int) $product->get_id(),
                'sku'        => $sku,
                'make'       => $this->resolve_make( $product ),
                'qty'        => (int) $item->get_quantity(),
                'name'       => $product->get_name(),
            ];
        }
        return $items;
    }

    /**
     * Look up the supplier brand code for a product. Order of preference:
     *   1. `_msce_make` meta (catalogue part object, or postmeta of a legacy WooCommerce product)
     *   2. First term name of the product_brand taxonomy
     *   3. Empty string — the API may still resolve the part without a make
     */
    private function resolve_make( $product ) {
        $pid = (int) $product->get_id();
        // Product meta first: works for catalogue parts (no post behind them) and reads the same post
        // meta for native products.
        $make = $product->get_meta( '_msce_make', true );
        if ( ! is_string( $make ) || $make === '' ) {
            $make = get_post_meta( $pid, '_msce_make', true );
        }
        if ( is_string( $make ) && $make !== '' ) {
            return $make;
        }
        $taxonomy = function_exists( 'taxonomy_exists' ) && taxonomy_exists( 'product_brand' ) ? 'product_brand' : '';
        if ( $taxonomy ) {
            $terms = get_the_terms( $pid, $taxonomy );
            if ( is_array( $terms ) && ! empty( $terms ) ) {
                return (string) $terms[0]->name;
            }
        }
        return '';
    }

    /**
     * After validate_cart returns, write the chosen warehouse onto each cart
     * item under custom keys. The cart array survives until the order is built,
     * so persist_warehouse_to_order_item() can read these on
     * `woocommerce_checkout_create_order_line_item`.
     *
     * Stored per cart item:
     *   _msce_warehouse_number   chosen warehouse for this line
     *   _msce_warehouse_name     human-readable warehouse name (for admin)
     *   _msce_supplier_qty       quantityAvailable at the supplier at validation time
     */
    private function stamp_warehouses_on_cart( array $result ) {
        if ( empty( $result['results'] ) || ! function_exists( 'WC' ) || ! WC()->cart ) {
            return;
        }
        // Index verdicts by SKU for O(1) lookup during the cart walk.
        $by_sku = [];
        foreach ( $result['results'] as $row ) {
            if ( empty( $row['sku'] ) ) {
                continue;
            }
            $by_sku[ (string) $row['sku'] ] = $row;
        }
        foreach ( WC()->cart->cart_contents as $key => $cart_item ) {
            $product = isset( $cart_item['data'] ) && is_object( $cart_item['data'] ) ? $cart_item['data'] : null;
            if ( ! $product ) {
                continue;
            }
            $sku = (string) $product->get_sku();
            if ( $sku === '' || ! isset( $by_sku[ $sku ] ) ) {
                continue;
            }
            $row = $by_sku[ $sku ];
            // Only PASS verdicts have warehouse data — for fail verdicts WC
            // won't create the order anyway.
            if ( ( $row['verdict'] ?? '' ) !== InventoryLogger::RESULT_PASS ) {
                continue;
            }
            WC()->cart->cart_contents[ $key ]['_msce_warehouse_number'] = (string) ( $row['warehouse_number'] ?? '' );
            WC()->cart->cart_contents[ $key ]['_msce_warehouse_name']   = (string) ( $row['warehouse_name']   ?? '' );
            WC()->cart->cart_contents[ $key ]['_msce_supplier_qty']     = (int) ( $row['available']           ?? 0 );
        }
    }

    /**
     * Hook callback for `woocommerce_checkout_create_order_line_item`.
     * Copies the warehouse data we stamped onto the cart item into the
     * WC_Order_Item_Product so the order keeps the selection forever (the
     * cart is discarded once the order is created).
     *
     * @param \WC_Order_Item_Product $item
     * @param string                 $cart_item_key
     * @param array                  $values
     * @param \WC_Order              $order
     */
    public function persist_warehouse_to_order_item( $item, $cart_item_key, $values, $order ) {
        if ( ! ( $item instanceof \WC_Order_Item_Product ) ) {
            return;
        }
        $wh_num  = isset( $values['_msce_warehouse_number'] ) ? (string) $values['_msce_warehouse_number'] : '';
        $wh_name = isset( $values['_msce_warehouse_name'] )   ? (string) $values['_msce_warehouse_name']   : '';
        $sup_qty = isset( $values['_msce_supplier_qty'] )     ? (int) $values['_msce_supplier_qty']        : 0;

        if ( $wh_num !== '' ) {
            $item->add_meta_data( '_msce_warehouse_number', $wh_num, true );
        }
        if ( $wh_name !== '' ) {
            $item->add_meta_data( '_msce_warehouse_name', $wh_name, true );
        }
        if ( $sup_qty > 0 ) {
            $item->add_meta_data( '_msce_supplier_qty', $sup_qty, true );
        }
    }

    private function context_ids() {
        return [
            'customer_id' => function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0,
            'session_id'  => function_exists( 'WC' ) && WC()->session ? substr( (string) WC()->session->get_customer_id(), 0, 64 ) : null,
        ];
    }

    /**
     * Push wc_add_notice() messages for the verdict. When called from
     * checkout_process, this also signals WC to abort the order — WC
     * checks for error notices automatically before creating the order.
     */
    private function emit_notices( array $result, $emit_blocker ) {
        if ( $result['ok'] || ! function_exists( 'wc_add_notice' ) ) {
            return;
        }
        $shown = [];
        foreach ( $result['results'] as $row ) {
            if ( $row['verdict'] === InventoryLogger::RESULT_PASS ) {
                continue;
            }
            if ( $row['message'] !== '' && ! isset( $shown[ $row['message'] ] ) ) {
                wc_add_notice( $row['message'], 'error' );
                $shown[ $row['message'] ] = true;
            }
        }
        if ( $emit_blocker && $result['blocking_error'] !== '' && ! isset( $shown[ $result['blocking_error'] ] ) ) {
            wc_add_notice( $result['blocking_error'], 'error' );
        }
        // Admin-only debug notice — shows the actual upstream error (HTTP code
        // + body) so privileged users can diagnose without checking msce_api_logs
        // or msce_inventory_logs. Customers without `manage_woocommerce` never see it.
        if ( ! empty( $result['api_error'] )
             && function_exists( 'current_user_can' )
             && current_user_can( 'manage_woocommerce' )
        ) {
            wc_add_notice(
                sprintf(
                    /* translators: %s: raw mSupply error response */
                    __( '[admin debug] Supplier inventory call failed — %s', 'msupply-commerce-engine' ),
                    $result['api_error']
                ),
                'notice'
            );
        }
    }
}
