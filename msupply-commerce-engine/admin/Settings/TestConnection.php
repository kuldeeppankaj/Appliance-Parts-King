<?php
/**
 * @package MSCE
 */

namespace MSCE\Admin\Settings;

use MSCE\Admin\Admin;
use MSCE\Api\ApiLogger;
use MSCE\Api\ApiManager;
use MSCE\Api\AuthManager;

defined( 'ABSPATH' ) || exit;

final class TestConnection {

    const ACTION       = 'msce_test_connection';
    const NONCE_ACTION = 'msce_test_connection';

    public function register() {
        add_action( 'wp_ajax_' . self::ACTION, [ $this, 'handle' ] );
    }

    public function handle() {
        if ( ! current_user_can( Admin::CAPABILITY ) ) {
            wp_send_json_error( [
                'checks' => [
                    [
                        'ok'      => false,
                        'message' => __( 'Insufficient permissions.', 'msupply-commerce-engine' ),
                    ],
                ],
            ], 403 );
        }
        check_ajax_referer( self::NONCE_ACTION );

        $checks = [];
        $auth   = new AuthManager();

        try {
            $auth->refresh();
            $checks[] = [ 'ok' => true, 'message' => __( 'OAuth authentication successful', 'msupply-commerce-engine' ) ];
            $checks[] = [ 'ok' => true, 'message' => __( 'Access token generated', 'msupply-commerce-engine' ) ];
        } catch ( \Throwable $e ) {
            ApiLogger::log( [
                'context'       => 'test_connection.failure',
                'error_message' => $e->getMessage(),
            ] );
            $checks[] = [ 'ok' => false, 'message' => $e->getMessage() ];
            wp_send_json_error( [ 'checks' => $checks ] );
        }

        $config   = $auth->api_config();
        $endpoint = trim( (string) $config['test_endpoint'] );

        if ( $endpoint !== '' ) {
            $api    = new ApiManager( $auth );
            $result = $api->get( $endpoint );
            if ( $result['success'] ) {
                $checks[] = [
                    'ok'      => true,
                    'message' => sprintf( __( 'API reachable (HTTP %d, %d ms)', 'msupply-commerce-engine' ), $result['code'], $result['duration_ms'] ),
                ];
            } else {
                $msg = $result['error']
                    ? $result['error']
                    : sprintf( __( 'Test endpoint returned HTTP %d', 'msupply-commerce-engine' ), $result['code'] );
                $checks[] = [ 'ok' => false, 'message' => $msg ];
                wp_send_json_error( [ 'checks' => $checks ] );
            }
        } else {
            $checks[] = [
                'ok'      => true,
                'message' => __( 'API reachable (token endpoint validated; no test endpoint configured)', 'msupply-commerce-engine' ),
            ];
        }

        wp_send_json_success( [ 'checks' => $checks ] );
    }
}
