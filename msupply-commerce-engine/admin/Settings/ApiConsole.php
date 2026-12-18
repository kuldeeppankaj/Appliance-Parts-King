<?php
/**
 * @package MSCE
 */

namespace MSCE\Admin\Settings;

use MSCE\Admin\Admin;
use MSCE\Api\ApiManager;
use MSCE\Api\AuthManager;

defined( 'ABSPATH' ) || exit;

/**
 * Admin AJAX endpoint that runs a one-off mSupply API request — a Postman-style
 * console inside WP admin. Lets admins verify connectivity and inspect response
 * shapes against any endpoint (e.g. /parts/lookup) without leaving the dashboard.
 *
 * Wire path: ApiTab UI → JS Send button → this handler → ApiManager::request()
 *  → mSupply API → JSON response back to the browser for rendering.
 *
 * Safety:
 *  - admin-only capability check
 *  - nonce on every call
 *  - URL composed from configured base_url + supplied path; absolute URLs are
 *    also allowed (ApiManager handles both), but the admin has to type one
 *    manually — no untrusted input is forwarded
 *  - bearer token comes from AuthManager, never echoed back in the response
 *  - request_payload + response_body still flow into msce_api_logs (subject
 *    to the Debug Logging toggle), so the console activity is auditable
 */
final class ApiConsole {

    const ACTION       = 'msce_api_console_send';
    const NONCE_ACTION = 'msce_api_console_send';

    const ALLOWED_METHODS = [ 'GET', 'POST', 'PUT', 'PATCH', 'DELETE' ];

    public function register() {
        add_action( 'wp_ajax_' . self::ACTION, [ $this, 'handle' ] );
    }

    public function handle() {
        // Wrap everything in try/catch so a PHP fatal/exception surfaces as a
        // structured JSON error rather than the browser receiving HTML / blank
        // body (which is what produces the "Request failed." generic message).
        try {
            if ( ! current_user_can( Admin::CAPABILITY ) ) {
                wp_send_json_error( [ 'message' => __( 'Insufficient permissions.', 'msupply-commerce-engine' ) ], 403 );
            }
            check_ajax_referer( self::NONCE_ACTION );

            $method      = isset( $_POST['method'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_POST['method'] ) ) ) : 'GET';
            $path        = isset( $_POST['path'] ) ? trim( (string) wp_unslash( $_POST['path'] ) ) : '';
            $body_raw    = isset( $_POST['body'] ) ? trim( (string) wp_unslash( $_POST['body'] ) ) : '';
            $headers_raw = isset( $_POST['headers'] ) ? trim( (string) wp_unslash( $_POST['headers'] ) ) : '';

            if ( ! in_array( $method, self::ALLOWED_METHODS, true ) ) {
                wp_send_json_error( [ 'message' => sprintf(
                    /* translators: %s: comma list of allowed methods */
                    __( 'Unsupported HTTP method. Use one of: %s', 'msupply-commerce-engine' ),
                    implode( ', ', self::ALLOWED_METHODS )
                ) ] );
            }
            if ( $path === '' ) {
                wp_send_json_error( [ 'message' => __( 'Endpoint path is required (e.g. /parts/lookup).', 'msupply-commerce-engine' ) ] );
            }

            // Body — accept either JSON or empty. Validate JSON up front so the
            // admin sees a clear parser error before we even hit the wire.
            $body = null;
            if ( $body_raw !== '' ) {
                $decoded = json_decode( $body_raw, true );
                if ( json_last_error() !== JSON_ERROR_NONE ) {
                    wp_send_json_error( [ 'message' => sprintf(
                        /* translators: %s: json_last_error_msg() */
                        __( 'Invalid JSON body: %s', 'msupply-commerce-engine' ),
                        json_last_error_msg()
                    ) ] );
                }
                $body = $decoded;
            }

            // Headers — one per line in "Key: Value" form. Skip blanks and lines
            // without a colon. Authorization header is reserved (AuthManager owns it).
            $headers = [];
            if ( $headers_raw !== '' ) {
                foreach ( preg_split( '/\r\n|\r|\n/', $headers_raw ) as $line ) {
                    $line = trim( $line );
                    if ( $line === '' || strpos( $line, ':' ) === false ) {
                        continue;
                    }
                    list( $k, $v ) = explode( ':', $line, 2 );
                    $k = trim( $k );
                    $v = trim( $v );
                    if ( $k === '' || strcasecmp( $k, 'authorization' ) === 0 ) {
                        continue;
                    }
                    $headers[ $k ] = $v;
                }
            }

            // Sanity-check that we have a usable token before firing the request.
            // Without this, the call would go through with `Authorization: Bearer `
            // (empty value) and mSupply would return a generic 401 with no useful body.
            $auth         = new AuthManager();
            $token        = $auth->current_access_token();
            $token_source = $auth->manual_token() !== ''
                ? 'manual_override'
                : ( $token !== '' ? 'oauth_cache' : 'none' );

            if ( $token === '' ) {
                wp_send_json_error( [
                    'message' => __( 'No access token available. Click "Get New Access Token" or paste a token into the manual-override field, then retry.', 'msupply-commerce-engine' ),
                ] );
            }

            $api                = new ApiManager( $auth );
            $start              = microtime( true );
            $result             = $api->request( $method, $path, $body, [], $headers );
            $client_duration_ms = (int) round( ( microtime( true ) - $start ) * 1000 );

            // Pretty-print the response body when it's JSON so the console
            // output is readable without the browser having to re-parse.
            $body_pretty = '';
            if ( is_array( $result['body'] ) || is_object( $result['body'] ) ) {
                $encoded = wp_json_encode( $result['body'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
                $body_pretty = $encoded === false ? (string) $result['raw'] : $encoded;
            } else {
                $body_pretty = (string) ( $result['raw'] !== '' ? $result['raw'] : ( $result['body'] ?? '' ) );
            }

            wp_send_json_success( [
                'request'  => [
                    'method'        => $method,
                    'path'          => $path,
                    'body'          => $body,
                    'headers'       => $headers,
                    'token_source'  => $token_source,
                    'token_preview' => $auth->token_preview(),
                ],
                'response' => [
                    'success'     => (bool) $result['success'],
                    'code'        => (int) $result['code'],
                    'duration_ms' => (int) $result['duration_ms'],
                    'wall_ms'     => $client_duration_ms,
                    'body'        => $body_pretty,
                    'error'       => $result['error'],
                ],
            ] );
        } catch ( \Throwable $e ) {
            wp_send_json_error( [
                'message' => $e->getMessage(),
                'where'   => $e->getFile() . ':' . $e->getLine(),
                'trace'   => ( defined( 'WP_DEBUG' ) && WP_DEBUG ) ? $e->getTraceAsString() : null,
            ] );
        }
    }
}
