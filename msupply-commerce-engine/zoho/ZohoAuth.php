<?php
/**
 * @package MSCE
 */

namespace MSCE\Zoho;

use MSCE\Helpers\Crypto;

defined( 'ABSPATH' ) || exit;

/**
 * Single source of truth for Zoho CRM OAuth credentials + access tokens.
 *
 * Credentials live in `msce_settings_zoho` (admin sets via the Zoho tab).
 * Secret fields (`client_secret`, `refresh_token`, `functions_api_key`) are
 * encrypted in storage via the existing Crypto helper — the raw values
 * never sit in the options table.
 *
 * Access tokens are cached in a transient with a 5-minute pre-expiry buffer
 * so that requests don't race the token's natural expiration window.
 */
final class ZohoAuth {

    const OPTION_KEY         = 'msce_settings_zoho';
    const TOKEN_TRANSIENT    = 'msce_zoho_access_token';
    const TOKEN_EXPIRY_OPT   = 'msce_zoho_token_expiry';

    /** Standard Zoho CRM endpoints. (Switchable if user opens sandbox later.) */
    const TOKEN_URL          = 'https://accounts.zoho.com/oauth/v2/token';
    const API_BASE_URL       = 'https://www.zohoapis.com/crm/v2/';

    /** Read credentials with secrets decrypted. */
    public static function credentials() {
        $cfg = get_option( self::OPTION_KEY, [] );
        $cfg = is_array( $cfg ) ? $cfg : [];
        return [
            'client_id'         => (string) ( $cfg['client_id']    ?? '' ),
            'client_secret'     => isset( $cfg['client_secret'] )    ? (string) Crypto::decrypt( $cfg['client_secret'] )    : '',
            'refresh_token'     => isset( $cfg['refresh_token'] )    ? (string) Crypto::decrypt( $cfg['refresh_token'] )    : '',
            'functions_api_key' => isset( $cfg['functions_api_key'] )? (string) Crypto::decrypt( $cfg['functions_api_key'] ): '',
            'token_url'         => (string) ( $cfg['token_url']    ?? self::TOKEN_URL ),
            'api_base_url'      => (string) ( $cfg['api_base_url'] ?? self::API_BASE_URL ),
        ];
    }

    /** True once admin has filled in the three required credentials. */
    public static function is_configured() {
        $c = self::credentials();
        return $c['client_id'] !== '' && $c['client_secret'] !== '' && $c['refresh_token'] !== '';
    }

    /** Persist sanitised credential set, encrypting secrets. */
    public static function save_credentials( array $values ) {
        $current = get_option( self::OPTION_KEY, [] );
        $current = is_array( $current ) ? $current : [];

        $out = array_merge( $current, [
            'client_id'    => sanitize_text_field( $values['client_id']    ?? '' ),
            'token_url'    => esc_url_raw( $values['token_url']    ?? self::TOKEN_URL ),
            'api_base_url' => esc_url_raw( $values['api_base_url'] ?? self::API_BASE_URL ),
        ] );

        // Encrypt secrets. Empty input means "leave existing value alone" so
        // admin can save the form without re-typing secrets.
        foreach ( [ 'client_secret', 'refresh_token', 'functions_api_key' ] as $secret_key ) {
            $raw = (string) ( $values[ $secret_key ] ?? '' );
            if ( $raw !== '' ) {
                $out[ $secret_key ] = Crypto::encrypt( $raw );
            }
        }
        update_option( self::OPTION_KEY, $out, false );
        // Bust the access-token cache so the next request picks up the new
        // credentials immediately rather than reusing a token issued under
        // the previous refresh_token.
        delete_transient( self::TOKEN_TRANSIENT );
        delete_option( self::TOKEN_EXPIRY_OPT );
    }

    /**
     * Return a valid access token, refreshing if expired.
     * Throws \RuntimeException when credentials are missing or refresh fails.
     */
    public static function get_access_token() {
        $token  = get_transient( self::TOKEN_TRANSIENT );
        $expiry = (int) get_option( self::TOKEN_EXPIRY_OPT, 0 );

        // 5-min buffer — refresh slightly before actual expiry so an
        // in-flight request never races the token clock.
        if ( $token && $expiry > ( time() + 300 ) ) {
            return $token;
        }
        return self::refresh_access_token();
    }

    /** Force a new access token via the refresh_token grant. */
    public static function refresh_access_token() {
        $c = self::credentials();
        if ( $c['client_id'] === '' || $c['client_secret'] === '' || $c['refresh_token'] === '' ) {
            throw new \RuntimeException( 'Zoho credentials not configured.' );
        }
        $response = wp_remote_post( $c['token_url'], [
            'body' => [
                'grant_type'    => 'refresh_token',
                'client_id'     => $c['client_id'],
                'client_secret' => $c['client_secret'],
                'refresh_token' => $c['refresh_token'],
            ],
            'timeout' => 30,
        ] );
        if ( is_wp_error( $response ) ) {
            throw new \RuntimeException( 'Zoho token request failed: ' . $response->get_error_message() );
        }
        $code = (int) wp_remote_retrieve_response_code( $response );
        $body = json_decode( wp_remote_retrieve_body( $response ), true );
        if ( $code !== 200 || empty( $body['access_token'] ) ) {
            $err = is_array( $body ) && isset( $body['error'] ) ? (string) $body['error'] : 'unknown';
            throw new \RuntimeException( sprintf( 'Zoho token refresh failed (HTTP %d, error=%s)', $code, $err ) );
        }
        $access_token = (string) $body['access_token'];
        $expires_in   = isset( $body['expires_in'] ) ? (int) $body['expires_in'] : 3600;
        $expiry       = time() + $expires_in;

        set_transient( self::TOKEN_TRANSIENT, $access_token, max( 60, $expires_in - 300 ) );
        update_option( self::TOKEN_EXPIRY_OPT, $expiry, false );
        return $access_token;
    }

    /** Wipe stored token state (admin → Zoho tab → "Clear cached token" button). */
    public static function clear_token() {
        delete_transient( self::TOKEN_TRANSIENT );
        delete_option( self::TOKEN_EXPIRY_OPT );
    }
}
