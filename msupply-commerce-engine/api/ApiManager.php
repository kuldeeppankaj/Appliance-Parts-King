<?php
/**
 * @package MSCE
 */

namespace MSCE\Api;

use MSCE\Helpers\Helper;

defined( 'ABSPATH' ) || exit;

/**
 * Central API request orchestrator.
 *
 * - Injects Bearer token from AuthManager.
 * - Refreshes token automatically on 401 and retries once.
 * - Retries 5xx / network errors with exponential backoff.
 * - Logs every attempt to msce_api_logs.
 */
final class ApiManager {

    /** @var AuthManager */
    private $auth;

    /** @var RequestHandler */
    private $request;

    public function __construct( ?AuthManager $auth = null, ?RequestHandler $request = null ) {
        $this->auth    = $auth ?: new AuthManager();
        $this->request = $request ?: new RequestHandler();
    }

    public function get( $endpoint, array $query = [], array $headers = [] ) {
        return $this->dispatch( 'GET', $endpoint, null, $headers, $query );
    }

    public function post( $endpoint, $body = [], array $headers = [] ) {
        return $this->dispatch( 'POST', $endpoint, $body, $headers );
    }

    public function put( $endpoint, $body = [], array $headers = [] ) {
        return $this->dispatch( 'PUT', $endpoint, $body, $headers );
    }

    public function patch( $endpoint, $body = [], array $headers = [] ) {
        return $this->dispatch( 'PATCH', $endpoint, $body, $headers );
    }

    public function delete( $endpoint, array $headers = [] ) {
        return $this->dispatch( 'DELETE', $endpoint, null, $headers );
    }

    /**
     * Generic dispatcher — used by the API Console where the admin picks the
     * verb at runtime and may want to send a body on a GET (rare but valid).
     * The typed verb methods above stay the recommended path for plugin code;
     * this exists for the diagnostic console + future module wrappers.
     */
    public function request( $method, $endpoint, $body = null, array $query = [], array $headers = [] ) {
        return $this->dispatch( $method, $endpoint, $body, $headers, $query );
    }

    private function dispatch( $method, $endpoint, $body, array $headers, array $query = [] ) {
        $config        = $this->auth->api_config();
        $url           = $this->build_url( $config['base_url'], $endpoint, $query );
        $timeout       = (int) $config['timeout'];
        $max_retries   = max( 0, (int) $config['retries'] );
        $request_uid   = Helper::uuid();
        $context       = 'api.' . strtolower( $method );
        $header_prefix = self::resolve_header_prefix();

        $attempt        = 0;
        $force_refresh  = false;
        $result         = null;

        while ( $attempt <= $max_retries + 1 ) {
            $attempt++;

            try {
                $token = $this->auth->get_access_token( $force_refresh );
            } catch ( \Throwable $e ) {
                ApiLogger::log( [
                    'request_uid'   => $request_uid,
                    'endpoint'      => $url,
                    'method'        => $method,
                    'error_message' => $e->getMessage(),
                    'context'       => 'auth.failure',
                ] );
                return [
                    'success'     => false,
                    'code'        => 0,
                    'body'        => null,
                    'raw'         => '',
                    'duration_ms' => 0,
                    'error'       => $e->getMessage(),
                ];
            }
            $force_refresh = false;

            $final_headers = array_merge(
                [ 'Accept' => 'application/json' ],
                $headers,
                [ 'Authorization' => trim( $header_prefix . ' ' . $token ) ]
            );

            $result = $this->request->send( $method, $url, $final_headers, $body, $timeout );

            ApiLogger::log( [
                'request_uid'      => $request_uid,
                'endpoint'         => $url,
                'method'           => $method,
                'request_headers'  => $final_headers,
                'request_payload'  => is_array( $body ) && ! empty( $body ) ? $body : null,
                'response_code'    => $result['code'],
                'response_payload' => $result['raw'],
                'duration_ms'      => $result['duration_ms'],
                'error_message'    => $result['error'],
                'context'          => $context . '.attempt.' . $attempt,
            ] );

            // 401 — token was rejected. Force refresh and retry once.
            // If the rejected token was a manual-paste override, disable that
            // override briefly so subsequent calls don't loop on the same dead
            // token (we have no way to know its real expiry — only mSupply can
            // tell us it's bad, by 401ing).
            if ( $result['code'] === 401 && $attempt === 1 ) {
                if ( $this->auth->manual_token() !== '' ) {
                    $this->auth->disable_manual_token_temporarily();
                }
                $force_refresh = true;
                continue;
            }

            if ( $result['success'] ) {
                return $result;
            }

            $is_transient = ( $result['code'] === 0 || $result['code'] === 408 || $result['code'] === 429 || $result['code'] >= 500 );
            if ( $is_transient && $attempt <= $max_retries ) {
                $delay_us = min( 2_000_000, 200_000 * ( 1 << ( $attempt - 1 ) ) );
                usleep( $delay_us );
                continue;
            }

            return $result;
        }

        return $result;
    }

    /**
     * Read the configured Authorization header prefix (defaults to "Bearer").
     * Centralized so both ApiManager and any future caller see the same value.
     */
    private static function resolve_header_prefix() {
        $cfg = get_option( 'msce_settings_api', [] );
        $val = is_array( $cfg ) && isset( $cfg['header_prefix'] ) ? trim( (string) $cfg['header_prefix'] ) : 'Bearer';
        return $val !== '' ? $val : 'Bearer';
    }

    private function build_url( $base, $endpoint, array $query = [] ) {
        $endpoint = (string) $endpoint;
        if ( preg_match( '#^https?://#i', $endpoint ) ) {
            $url = $endpoint;
        } else {
            $base = rtrim( (string) $base, '/' );
            $url  = $base . '/' . ltrim( $endpoint, '/' );
        }
        if ( ! empty( $query ) ) {
            $url = add_query_arg( $query, $url );
        }
        return $url;
    }
}
