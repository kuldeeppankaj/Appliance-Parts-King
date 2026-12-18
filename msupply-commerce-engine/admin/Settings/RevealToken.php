<?php
/**
 * @package MSCE
 */

namespace MSCE\Admin\Settings;

use MSCE\Admin\Admin;
use MSCE\Api\AuthManager;

defined( 'ABSPATH' ) || exit;

/**
 * AJAX endpoint that returns the current decrypted access token.
 *
 * Used by the API settings page "Show" button in the token-status panel —
 * lets admins copy the live bearer token (e.g. to paste into Postman for
 * debugging) without exposing it in the HTML source on page load.
 *
 * Security:
 *  - admin-only (manage_woocommerce capability)
 *  - nonce-protected
 *  - token is NOT echoed in HTML; returned only in the JSON response over
 *    the active admin session, so it isn't cached by reverse proxies and
 *    doesn't appear in browser view-source.
 */
final class RevealToken {

    const ACTION       = 'msce_reveal_token';
    const NONCE_ACTION = 'msce_reveal_token';

    public function register() {
        add_action( 'wp_ajax_' . self::ACTION, [ $this, 'handle' ] );
    }

    public function handle() {
        if ( ! current_user_can( Admin::CAPABILITY ) ) {
            wp_send_json_error( [ 'message' => __( 'Insufficient permissions.', 'msupply-commerce-engine' ) ], 403 );
        }
        check_ajax_referer( self::NONCE_ACTION );

        $auth  = new AuthManager();
        $token = $auth->current_access_token();
        if ( $token === '' ) {
            wp_send_json_error( [ 'message' => __( 'No token issued yet. Click "Get New Access Token" first.', 'msupply-commerce-engine' ) ], 404 );
        }
        wp_send_json_success( [ 'token' => $token ] );
    }
}
