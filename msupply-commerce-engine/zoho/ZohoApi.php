<?php
/**
 * @package MSCE
 */

namespace MSCE\Zoho;

defined( 'ABSPATH' ) || exit;

/**
 * Thin HTTP wrapper for Zoho CRM v2.
 *
 *   - Adds the OAuth Bearer header (refreshed transparently when expired).
 *   - On 401 retries once with a fresh token (covers cases where the
 *     transient races the server-side expiry).
 *   - Returns a uniform shape:
 *       [ 'success' => bool, 'code' => int, 'body' => array|null,
 *         'duration_ms' => int, 'error' => string ]
 *
 * Higher-level sync classes (ZohoProductSync, ZohoContactSync, ZohoOrderSync)
 * compose this wrapper — they never call wp_remote_* themselves.
 */
final class ZohoApi {

    public function get( $path, array $query = [] ) {
        return $this->request( 'GET', $path, null, $query );
    }

    public function post( $path, $body = null ) {
        return $this->request( 'POST', $path, $body );
    }

    public function put( $path, $body = null ) {
        return $this->request( 'PUT', $path, $body );
    }

    public function patch( $path, $body = null ) {
        return $this->request( 'PATCH', $path, $body );
    }

    public function delete( $path, array $query = [] ) {
        return $this->request( 'DELETE', $path, null, $query );
    }

    /**
     * Plain GET to an absolute Zoho Functions URL (the v7 functions endpoint).
     * The theme code uses these for guest contact creation + product lookup
     * via deployed Zoho Functions — we keep that capability.
     */
    public function functions_get( $url, array $query = [] ) {
        $cred = ZohoAuth::credentials();
        $query['auth_type'] = 'apikey';
        $query['zapikey']   = $cred['functions_api_key'];
        $url                = add_query_arg( $query, $url );
        $start              = microtime( true );
        $response           = wp_remote_get( $url, [ 'timeout' => 30 ] );
        return self::normalize( $response, $start );
    }

    /** Internal — full CRM v2 request with auth + automatic 401 retry. */
    private function request( $method, $path, $body, array $query = [] ) {
        $cred = ZohoAuth::credentials();
        $url  = self::join_url( $cred['api_base_url'], $path );
        if ( ! empty( $query ) ) {
            $url = add_query_arg( $query, $url );
        }

        try {
            $access_token = ZohoAuth::get_access_token();
        } catch ( \Throwable $e ) {
            return [
                'success'     => false,
                'code'        => 0,
                'body'        => null,
                'duration_ms' => 0,
                'error'       => $e->getMessage(),
            ];
        }

        $start    = microtime( true );
        $args     = self::build_args( $method, $access_token, $body );
        $response = wp_remote_request( $url, $args );
        $result   = self::normalize( $response, $start );

        // 401 → token may have expired between our check and Zoho's side
        // (clock skew, manual revocation). Refresh once and retry.
        if ( $result['code'] === 401 ) {
            try {
                $access_token = ZohoAuth::refresh_access_token();
            } catch ( \Throwable $e ) {
                $result['error'] = 'token refresh failed: ' . $e->getMessage();
                return $result;
            }
            $args     = self::build_args( $method, $access_token, $body );
            $start    = microtime( true );
            $response = wp_remote_request( $url, $args );
            $result   = self::normalize( $response, $start );
        }
        return $result;
    }

    private static function build_args( $method, $access_token, $body ) {
        $args = [
            'method'  => strtoupper( $method ),
            'headers' => [
                'Authorization' => 'Zoho-oauthtoken ' . $access_token,
                'Accept'        => 'application/json',
            ],
            'timeout' => 30,
        ];
        if ( $body !== null && $body !== '' ) {
            $args['headers']['Content-Type'] = 'application/json';
            $args['body'] = is_array( $body ) || is_object( $body ) ? wp_json_encode( $body ) : (string) $body;
        }
        return $args;
    }

    private static function normalize( $response, $start ) {
        $duration_ms = (int) round( ( microtime( true ) - $start ) * 1000 );
        if ( is_wp_error( $response ) ) {
            return [
                'success'     => false,
                'code'        => 0,
                'body'        => null,
                'duration_ms' => $duration_ms,
                'error'       => $response->get_error_message(),
            ];
        }
        $code = (int) wp_remote_retrieve_response_code( $response );
        $raw  = (string) wp_remote_retrieve_body( $response );
        $body = $raw !== '' ? json_decode( $raw, true ) : null;

        $success = $code >= 200 && $code < 300;
        $error   = '';
        if ( ! $success ) {
            $error = self::extract_error( $body, $raw, $code );
        }
        return [
            'success'     => $success,
            'code'        => $code,
            'body'        => is_array( $body ) ? $body : null,
            'duration_ms' => $duration_ms,
            'error'       => $error,
        ];
    }

    private static function extract_error( $body, $raw, $code ) {
        if ( is_array( $body ) ) {
            if ( isset( $body['message'] ) && is_string( $body['message'] ) ) {
                return sprintf( 'HTTP %d — %s', $code, $body['message'] );
            }
            if ( isset( $body['data'][0]['message'] ) && is_string( $body['data'][0]['message'] ) ) {
                return sprintf( 'HTTP %d — %s', $code, $body['data'][0]['message'] );
            }
        }
        $snippet = trim( preg_replace( '/\s+/', ' ', (string) $raw ) );
        if ( strlen( $snippet ) > 400 ) {
            $snippet = substr( $snippet, 0, 397 ) . '...';
        }
        return sprintf( 'HTTP %d — %s', $code, $snippet ?: '(empty)' );
    }

    private static function join_url( $base, $path ) {
        return rtrim( $base, '/' ) . '/' . ltrim( $path, '/' );
    }
}
