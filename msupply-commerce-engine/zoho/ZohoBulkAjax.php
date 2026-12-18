<?php
/**
 * @package MSCE
 */

namespace MSCE\Zoho;

defined( 'ABSPATH' ) || exit;

/**
 * AJAX endpoints for the manual bulk-sync buttons in the Zoho settings tab.
 *
 *   msce_zoho_bulk_products   sync all WC products
 *   msce_zoho_bulk_contacts   sync all WC customers
 *   msce_zoho_bulk_orders     sync last 30 days of WC orders
 *   msce_zoho_refresh_token   force-refresh the access token
 *
 * Each runs synchronously inside the AJAX request. The settings tab JS
 * shows a spinner + live count; for very large catalogs the admin can pass
 * `?limit=N` via the data attribute to chunk it.
 */
final class ZohoBulkAjax {

    const ACTION_PRODUCTS = 'msce_zoho_bulk_products';
    const ACTION_CONTACTS = 'msce_zoho_bulk_contacts';
    const ACTION_ORDERS   = 'msce_zoho_bulk_orders';
    const ACTION_REFRESH  = 'msce_zoho_refresh_token';
    const NONCE_ACTION    = 'msce_zoho_bulk';

    public function register() {
        add_action( 'wp_ajax_' . self::ACTION_PRODUCTS, [ $this, 'handle_products' ] );
        add_action( 'wp_ajax_' . self::ACTION_CONTACTS, [ $this, 'handle_contacts' ] );
        add_action( 'wp_ajax_' . self::ACTION_ORDERS,   [ $this, 'handle_orders' ] );
        add_action( 'wp_ajax_' . self::ACTION_REFRESH,  [ $this, 'handle_refresh' ] );
    }

    public function handle_products() {
        $this->guard();
        $limit = isset( $_POST['limit'] ) ? max( 0, (int) $_POST['limit'] ) : 0;
        $stats = ( new ZohoProductSync() )->bulk_sync_all( $limit );
        wp_send_json_success( $stats );
    }

    public function handle_contacts() {
        $this->guard();
        $limit = isset( $_POST['limit'] ) ? max( 0, (int) $_POST['limit'] ) : 0;
        $stats = ( new ZohoContactSync() )->bulk_sync_all( $limit );
        wp_send_json_success( $stats );
    }

    public function handle_orders() {
        $this->guard();
        $days  = isset( $_POST['days'] )  ? max( 1, (int) $_POST['days'] )  : 30;
        $limit = isset( $_POST['limit'] ) ? max( 0, (int) $_POST['limit'] ) : 0;
        $stats = ( new ZohoOrderSync() )->bulk_sync_recent( $days, $limit );
        wp_send_json_success( $stats );
    }

    public function handle_refresh() {
        $this->guard();
        try {
            $token = ZohoAuth::refresh_access_token();
            wp_send_json_success( [
                'masked' => self::mask( $token ),
                'message' => __( 'Access token refreshed successfully.', 'msupply-commerce-engine' ),
            ] );
        } catch ( \Throwable $e ) {
            wp_send_json_error( [ 'message' => $e->getMessage() ] );
        }
    }

    private function guard() {
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( [ 'message' => __( 'Insufficient permissions.', 'msupply-commerce-engine' ) ], 403 );
        }
        check_ajax_referer( self::NONCE_ACTION );
        if ( ! ZohoAuth::is_configured() ) {
            wp_send_json_error( [ 'message' => __( 'Zoho credentials are not configured.', 'msupply-commerce-engine' ) ], 412 );
        }
    }

    private static function mask( $token ) {
        $len = strlen( $token );
        if ( $len <= 12 ) {
            return str_repeat( '•', $len );
        }
        return substr( $token, 0, 4 ) . str_repeat( '•', $len - 8 ) . substr( $token, -4 );
    }
}
