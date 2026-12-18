<?php
/**
 * @package MSCE
 */

namespace MSCE\Api;

defined( 'ABSPATH' ) || exit;

final class RequestHandler {

    public function send( $method, $url, array $headers = [], $body = null, $timeout = 30 ) {
        $method   = strtoupper( $method );
        $has_body = ( $body !== null && $body !== [] && $body !== '' );

        // Encode array bodies to JSON up front so the wire format is consistent.
        if ( $has_body && is_array( $body ) ) {
            if ( empty( $headers['Content-Type'] ) ) {
                $headers['Content-Type'] = 'application/json';
            }
            $body = wp_json_encode( $body );
        }

        // GET with a request body is valid HTTP but WordPress's bundled Requests
        // library throws "http_build_query() must be of type array, string given"
        // because it tries to fold the body into the URL as query string. mSupply
        // endpoints like /parts/lookup use this pattern, so we drop down to raw
        // cURL for that case. Everything else stays on wp_remote_request.
        if ( $method === 'GET' && $has_body && function_exists( 'curl_init' ) ) {
            return $this->send_with_curl( $method, $url, $headers, (string) $body, $timeout );
        }

        $args = [
            'method'  => $method,
            'timeout' => max( 1, (int) $timeout ),
            'headers' => $headers,
        ];
        if ( $has_body ) {
            $args['body'] = $body;
        }

        $start    = microtime( true );
        $response = wp_remote_request( $url, $args );
        $duration = (int) round( ( microtime( true ) - $start ) * 1000 );

        if ( is_wp_error( $response ) ) {
            return [
                'success'     => false,
                'code'        => 0,
                'body'        => null,
                'raw'         => '',
                'duration_ms' => $duration,
                'error'       => $response->get_error_message(),
            ];
        }

        $code    = (int) wp_remote_retrieve_response_code( $response );
        $raw     = wp_remote_retrieve_body( $response );
        $decoded = json_decode( $raw, true );

        return [
            'success'     => $code >= 200 && $code < 300,
            'code'        => $code,
            'body'        => $decoded !== null ? $decoded : $raw,
            'raw'         => (string) $raw,
            'duration_ms' => $duration,
            'error'       => null,
        ];
    }

    /**
     * Raw-cURL fallback for the cases wp_remote_request can't handle cleanly —
     * primarily GET requests carrying a JSON body. Returns the same array shape
     * as the wp_remote_request path so callers don't need to branch.
     */
    private function send_with_curl( $method, $url, array $headers, $body, $timeout ) {
        $ch = curl_init();
        if ( ! $ch ) {
            return [
                'success'     => false,
                'code'        => 0,
                'body'        => null,
                'raw'         => '',
                'duration_ms' => 0,
                'error'       => 'curl_init() failed',
            ];
        }

        $header_lines = [];
        foreach ( $headers as $k => $v ) {
            $header_lines[] = $k . ': ' . $v;
        }

        curl_setopt_array( $ch, [
            CURLOPT_URL            => $url,
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => max( 1, (int) $timeout ),
            CURLOPT_TIMEOUT        => max( 1, (int) $timeout ),
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_HTTPHEADER     => $header_lines,
            CURLOPT_POSTFIELDS     => $body,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ] );

        $start    = microtime( true );
        $raw      = curl_exec( $ch );
        $duration = (int) round( ( microtime( true ) - $start ) * 1000 );

        if ( $raw === false ) {
            $err = curl_error( $ch );
            curl_close( $ch );
            return [
                'success'     => false,
                'code'        => 0,
                'body'        => null,
                'raw'         => '',
                'duration_ms' => $duration,
                'error'       => $err !== '' ? $err : 'cURL transport failed',
            ];
        }

        $code = (int) curl_getinfo( $ch, CURLINFO_HTTP_CODE );
        curl_close( $ch );

        $decoded = json_decode( $raw, true );
        return [
            'success'     => $code >= 200 && $code < 300,
            'code'        => $code,
            'body'        => $decoded !== null ? $decoded : $raw,
            'raw'         => (string) $raw,
            'duration_ms' => $duration,
            'error'       => null,
        ];
    }
}
