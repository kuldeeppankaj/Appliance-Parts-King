<?php
/**
 * @package MSCE
 */

namespace MSCE\Admin\Settings;

use MSCE\Admin\Admin;
use MSCE\Orders\ShippingMethodsManager;

defined( 'ABSPATH' ) || exit;

/**
 * AJAX endpoints powering the Shipping settings tab:
 *
 *   msce_shipping_sync     POST   Pulls fresh list from mSupply, upserts the
 *                                 msce_shipping_methods table, returns the
 *                                 refreshed list for client-side re-render.
 *   msce_shipping_toggle   POST   {method_id, enabled}  →  flips the row.
 *
 * Both endpoints are gated on manage_woocommerce + nonce.
 */
final class ShippingMethodsAjax {

    const ACTION_SYNC   = 'msce_shipping_sync';
    const ACTION_TOGGLE = 'msce_shipping_toggle';
    const NONCE_ACTION  = 'msce_shipping';

    public function register() {
        add_action( 'wp_ajax_' . self::ACTION_SYNC,   [ $this, 'handle_sync' ] );
        add_action( 'wp_ajax_' . self::ACTION_TOGGLE, [ $this, 'handle_toggle' ] );
    }

    public function handle_sync() {
        $this->verify();

        $warehouse = isset( $_POST['warehouse_number'] )
            ? sanitize_text_field( wp_unslash( (string) $_POST['warehouse_number'] ) )
            : '';

        $manager = new ShippingMethodsManager();
        $result  = $manager->sync( $warehouse );

        if ( ! $result['success'] ) {
            wp_send_json_error( [
                'message' => $result['error'] ?: __( 'Sync failed.', 'msupply-commerce-engine' ),
            ], 502 );
        }

        wp_send_json_success( [
            'inserted' => (int) $result['inserted'],
            'updated'  => (int) $result['updated'],
            'total'    => (int) $result['total'],
            'methods'  => $result['methods'],
        ] );
    }

    public function handle_toggle() {
        $this->verify();

        $method_id = isset( $_POST['method_id'] ) ? (int) $_POST['method_id'] : 0;
        $enabled   = isset( $_POST['enabled'] ) && ( $_POST['enabled'] === '1' || $_POST['enabled'] === 1 || $_POST['enabled'] === true );
        if ( $method_id <= 0 ) {
            wp_send_json_error( [ 'message' => __( 'Missing method_id.', 'msupply-commerce-engine' ) ], 400 );
        }

        $row = ShippingMethodsManager::get_by_method_id( $method_id );
        if ( ! $row ) {
            wp_send_json_error( [ 'message' => __( 'Method not found — re-sync first.', 'msupply-commerce-engine' ) ], 404 );
        }

        ShippingMethodsManager::set_enabled( $method_id, $enabled );

        wp_send_json_success( [
            'method_id' => $method_id,
            'enabled'   => $enabled ? 1 : 0,
        ] );
    }

    private function verify() {
        if ( ! current_user_can( Admin::CAPABILITY ) ) {
            wp_send_json_error( [ 'message' => __( 'Insufficient permissions.', 'msupply-commerce-engine' ) ], 403 );
        }
        check_ajax_referer( self::NONCE_ACTION );
    }
}
