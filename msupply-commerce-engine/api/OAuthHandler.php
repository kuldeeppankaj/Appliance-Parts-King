<?php
/**
 * @package MSCE
 */

namespace MSCE\Api;

defined( 'ABSPATH' ) || exit;

/**
 * Low-level OAuth 2.0 client_credentials token request.
 *
 * Sends form-encoded credentials per RFC 6749. Returns a normalized array on
 * success, throws \RuntimeException on transport/credential failures.
 */
final class OAuthHandler {

    public function request_token( array $config ) {
        $url           = isset( $config['token_url'] ) ? trim( (string) $config['token_url'] ) : '';
        $client_id     = isset( $config['client_id'] ) ? trim( (string) $config['client_id'] ) : '';
        $client_secret = isset( $config['client_secret'] ) ? trim( (string) $config['client_secret'] ) : '';
        $grant_type    = ! empty( $config['grant_type'] ) ? (string) $config['grant_type'] : 'client_credentials';
        $timeout       = isset( $config['timeout'] ) ? max( 1, (int) $config['timeout'] ) : 30;
        $scope         = isset( $config['scope'] ) ? trim( (string) $config['scope'] ) : '';
        $auth_method   = isset( $config['client_auth_method'] ) && $config['client_auth_method'] === 'request_body'
            ? 'request_body'
            : 'basic_auth';

        if ( ! $url ) {
            throw new \RuntimeException( __( 'OAuth token URL is not configured.', 'msupply-commerce-engine' ) );
        }
        if ( ! $client_id || ! $client_secret ) {
            throw new \RuntimeException( __( 'Client ID and Client Secret are required.', 'msupply-commerce-engine' ) );
        }

        $body    = [ 'grant_type' => $grant_type ];
        $headers = [
            'Accept'       => 'application/json',
            'Content-Type' => 'application/x-www-form-urlencoded',
        ];

        if ( $auth_method === 'basic_auth' ) {
            // RFC 6749 §2.3.1 + Postman default — credentials in the Authorization
            // header, NOT in the body. Most OAuth providers (mSupply included)
            // reject body-form credentials with "invalid_client" when they
            // expect Basic Auth.
            $headers['Authorization'] = 'Basic ' . base64_encode( $client_id . ':' . $client_secret );
        } else {
            $body['client_id']     = $client_id;
            $body['client_secret'] = $client_secret;
        }

        if ( $scope !== '' ) {
            $body['scope'] = $scope;
        }

        $start    = microtime( true );
        $response = wp_remote_post( $url, [
            'timeout' => $timeout,
            'headers' => $headers,
            'body'    => $body,
        ] );
        $duration = (int) round( ( microtime( true ) - $start ) * 1000 );

        if ( is_wp_error( $response ) ) {
            ApiLogger::log( [
                'endpoint'        => $url,
                'method'          => 'POST',
                'request_payload' => $body,
                'duration_ms'     => $duration,
                'error_message'   => $response->get_error_message(),
                'context'         => 'oauth.token',
            ] );
            throw new \RuntimeException( 'OAuth request failed: ' . $response->get_error_message() );
        }

        $code = (int) wp_remote_retrieve_response_code( $response );
        $raw  = wp_remote_retrieve_body( $response );
        $data = json_decode( $raw, true );

        ApiLogger::log( [
            'endpoint'         => $url,
            'method'           => 'POST',
            'request_payload'  => $body,
            'response_code'    => $code,
            'response_payload' => $raw,
            'duration_ms'      => $duration,
            'context'          => 'oauth.token',
        ] );

        if ( $code < 200 || $code >= 300 ) {
            $error = $this->extract_error( $data, $code );
            throw new \RuntimeException( 'OAuth token request failed: ' . $error );
        }

        if ( ! is_array( $data ) || empty( $data['access_token'] ) ) {
            throw new \RuntimeException( 'OAuth response did not contain an access_token.' );
        }

        return [
            'access_token'  => (string) $data['access_token'],
            'token_type'    => isset( $data['token_type'] ) ? (string) $data['token_type'] : 'Bearer',
            'expires_in'    => isset( $data['expires_in'] ) ? (int) $data['expires_in'] : 3600,
            'refresh_token' => isset( $data['refresh_token'] ) ? (string) $data['refresh_token'] : '',
            'scope'         => isset( $data['scope'] ) ? (string) $data['scope'] : '',
        ];
    }

    private function extract_error( $data, $code ) {
        if ( is_array( $data ) ) {
            if ( isset( $data['error_description'] ) ) {
                return (string) $data['error_description'];
            }
            if ( isset( $data['error'] ) ) {
                return is_string( $data['error'] ) ? $data['error'] : wp_json_encode( $data['error'] );
            }
            if ( isset( $data['message'] ) ) {
                return (string) $data['message'];
            }
        }
        return 'HTTP ' . $code;
    }
}
