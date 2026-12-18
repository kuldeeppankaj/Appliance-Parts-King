<?php
/**
 * @package MSCE
 */

namespace MSCE\Admin\Settings;

use MSCE\Admin\Admin;
use MSCE\Api\ApiLogger;
use MSCE\Api\AuthManager;

defined( 'ABSPATH' ) || exit;

/**
 * AJAX handler for the "Force refresh token" button on the API settings tab.
 *
 * Calls AuthManager::refresh() to discard the cached token and request a fresh
 * one from the OAuth provider. Returns the updated status payload so the
 * settings page can re-render the token panel without a full page reload.
 *
 * Why this exists separately from TestConnection:
 *  - TestConnection performs the full chain (refresh + test endpoint). It's a
 *    diagnostic.
 *  - Force refresh is an ops action — admins use it to recover from
 *    "token-server invalidated my token early" or to push a new token after
 *    rotating credentials, without also pinging the API.
 */
final class RefreshToken {

    const ACTION       = 'msce_force_refresh_token';
    const NONCE_ACTION = 'msce_force_refresh_token';

    public function register() {
        add_action( 'wp_ajax_' . self::ACTION, [ $this, 'handle' ] );
    }

    public function handle() {
        if ( ! current_user_can( Admin::CAPABILITY ) ) {
            wp_send_json_error( [ 'message' => __( 'Insufficient permissions.', 'msupply-commerce-engine' ) ], 403 );
        }
        check_ajax_referer( self::NONCE_ACTION );

        $auth = new AuthManager();
        try {
            $auth->refresh();
        } catch ( \Throwable $e ) {
            ApiLogger::log( [
                'context'       => 'force_refresh.failure',
                'error_message' => $e->getMessage(),
            ] );
            wp_send_json_error( [
                'message' => $e->getMessage(),
                'status'  => $auth->status(),
            ] );
        }
        wp_send_json_success( [
            'message' => __( 'New token issued successfully.', 'msupply-commerce-engine' ),
            'status'  => $auth->status(),
        ] );
    }
}
