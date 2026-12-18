<?php
/**
 * @package MSCE
 */

namespace MSCE\Api;

use MSCE\Helpers\Crypto;
use MSCE\Helpers\Lock;

defined( 'ABSPATH' ) || exit;

/**
 * OAuth 2.0 access-token lifecycle.
 *
 * Responsibilities:
 *   - Generate access tokens via OAuthHandler.
 *   - Cache tokens in transient + persist encrypted in options.
 *   - Refresh atomically using a MySQL named lock.
 *   - Expose current status to the admin UI.
 *
 * Concurrency: simultaneous get_access_token() calls during expiry will all
 * try to refresh; the lock serializes them and the double-check after
 * acquiring the lock prevents duplicate token requests.
 */
final class AuthManager {

    const TOKEN_OPTION         = 'msce_oauth_token';
    const TOKEN_TRANSIENT      = 'msce_oauth_token_cache';
    const LAST_ERROR_OPTION    = 'msce_oauth_last_error';
    const MANUAL_DISABLED_KEY  = 'msce_manual_token_disabled';
    const LOCK_KEY             = 'oauth_refresh';
    const REFRESH_THRESHOLD    = 60; // refresh when <= 60s remain.
    const LOCK_TIMEOUT         = 10;
    const MANUAL_BACKOFF_SECS  = 300;

    /** @var OAuthHandler */
    private $oauth;

    public function __construct( ?OAuthHandler $oauth = null ) {
        $this->oauth = $oauth ?: new OAuthHandler();
    }

    public function get_access_token( $force_refresh = false ) {
        // Manual override short-circuits everything — admin pasted a known-good
        // token in settings, we use it verbatim and never call the OAuth server.
        // Force-refresh ignores the override so admins can re-issue the OAuth
        // token via the button even while the override is set; they just need
        // to clear the manual_token field to actually use it.
        //
        // BUT — if a recent API call returned 401 while the manual token was
        // in use, that token is dead and stays dead until the admin replaces
        // it. Without a backoff, every subsequent request would hand out the
        // same expired token, eat a 401, force-refresh OAuth, and loop. So we
        // skip the manual override for MANUAL_BACKOFF_SECS once it 401s.
        if ( ! $force_refresh ) {
            $manual = $this->manual_token();
            if ( $manual !== '' && ! get_transient( self::MANUAL_DISABLED_KEY ) ) {
                return $manual;
            }
        }

        if ( ! $force_refresh ) {
            $cached = $this->cached_token();
            if ( $cached ) {
                // When auto-refresh is OFF, only refresh tokens that have actually
                // expired — skip the 60s preemptive refresh that auto-refresh
                // would normally do. Postman-parity flow: caller controls when
                // refreshes happen.
                $auto_refresh = $this->auto_refresh_enabled();
                $expired_now  = ( (int) $cached['expires_at'] - time() ) <= 0;
                if ( $auto_refresh && ! $this->is_expiring( $cached ) ) {
                    return $cached['access_token'];
                }
                if ( ! $auto_refresh && ! $expired_now ) {
                    return $cached['access_token'];
                }
            }
        }
        return $this->refresh();
    }

    /**
     * Decrypt the admin-pasted "test token" from settings (or empty string when
     * not set). Used by get_access_token() to short-circuit the OAuth flow.
     */
    public function manual_token() {
        $cfg     = get_option( 'msce_settings_api', [] );
        $stored  = is_array( $cfg ) && ! empty( $cfg['manual_token'] ) ? $cfg['manual_token'] : '';
        if ( $stored === '' ) {
            return '';
        }
        $decrypted = Crypto::decrypt( $stored );
        return is_string( $decrypted ) ? $decrypted : '';
    }

    /**
     * Mark the manual-token override as failed (typically because the API
     * just returned 401 while using it). Subsequent get_access_token() calls
     * fall through to the OAuth flow until the transient expires.
     */
    public function disable_manual_token_temporarily() {
        set_transient( self::MANUAL_DISABLED_KEY, 1, self::MANUAL_BACKOFF_SECS );
    }

    /** True if a recent 401 disabled the manual token override. */
    public function manual_token_disabled() {
        return (bool) get_transient( self::MANUAL_DISABLED_KEY );
    }

    /**
     * Return the current decrypted access token (or empty string if none).
     * Used by the settings page "Show" button to reveal the live token. Treat
     * as sensitive: only call from admin-only, nonce-protected endpoints.
     *
     * If a manual override is set, that wins — same precedence as the runtime
     * get_access_token() path so admins always see the token they actually
     * get used in API calls.
     */
    public function current_access_token() {
        $manual = $this->manual_token();
        if ( $manual !== '' ) {
            return $manual;
        }
        $cached = $this->cached_token();
        return is_array( $cached ) && ! empty( $cached['access_token'] )
            ? (string) $cached['access_token']
            : '';
    }

    /**
     * Token value with all but the last 6 characters masked. Safe to display
     * inline in the admin without exposing the token in HTML source.
     *
     * The mask is a FIXED 24 dots regardless of token length — JWTs can run
     * to 800+ characters and rendering "•" per char produces a single
     * unbreakable string that forces a horizontal scrollbar inside the
     * settings table.
     */
    public function token_preview() {
        $token = $this->current_access_token();
        if ( $token === '' ) {
            return '';
        }
        $len    = strlen( $token );
        $reveal = min( 6, $len );
        $masked = str_repeat( '•', 24 );
        return $masked . substr( $token, -$reveal );
    }

    private function auto_refresh_enabled() {
        $cfg = get_option( 'msce_settings_api', [] );
        // Default ON when the option doesn't yet exist (existing installs).
        return ! isset( $cfg['auto_refresh'] ) ? true : ! empty( $cfg['auto_refresh'] );
    }

    public function refresh() {
        if ( ! Lock::acquire( self::LOCK_KEY, self::LOCK_TIMEOUT ) ) {
            $cached = $this->cached_token();
            if ( $cached && ! $this->is_expiring( $cached ) ) {
                return $cached['access_token'];
            }
            throw new \RuntimeException( __( 'Could not acquire OAuth refresh lock.', 'msupply-commerce-engine' ) );
        }

        try {
            // Another request may have refreshed while we were waiting on the lock.
            $cached = $this->cached_token();
            if ( $cached && ! $this->is_expiring( $cached ) ) {
                return $cached['access_token'];
            }

            $config = $this->config();
            try {
                $token = $this->oauth->request_token( $config );
            } catch ( \Throwable $e ) {
                // Persist so the status panel can show "Last error" without
                // requiring the admin to scroll through msce_api_logs.
                update_option( self::LAST_ERROR_OPTION, [
                    'message'   => $e->getMessage(),
                    'at'        => time(),
                    'token_url' => $config['token_url'],
                ], false );
                throw $e;
            }

            $now    = time();
            $record = [
                'access_token'    => Crypto::encrypt( $token['access_token'] ),
                'refresh_token'   => $token['refresh_token'] ? Crypto::encrypt( $token['refresh_token'] ) : '',
                'token_type'      => $token['token_type'],
                'expires_in'      => $token['expires_in'],
                'expires_at'      => $now + (int) $token['expires_in'],
                'last_refresh_at' => $now,
                'scope'           => $token['scope'],
                'environment'     => isset( $config['environment'] ) ? $config['environment'] : 'production',
            ];

            update_option( self::TOKEN_OPTION, $record, false );
            // Successful refresh clears the stored last_error so the status
            // panel doesn't keep showing a stale failure indefinitely.
            delete_option( self::LAST_ERROR_OPTION );

            set_transient(
                self::TOKEN_TRANSIENT,
                [
                    'access_token'    => $token['access_token'],
                    'token_type'      => $token['token_type'],
                    'expires_at'      => $record['expires_at'],
                    'last_refresh_at' => $now,
                ],
                max( 60, $token['expires_in'] - self::REFRESH_THRESHOLD )
            );

            ApiLogger::log( [
                'endpoint'      => $config['token_url'],
                'method'        => 'POST',
                'response_code' => 200,
                'context'       => 'auth.refresh.success',
            ] );

            return $token['access_token'];
        } finally {
            Lock::release( self::LOCK_KEY );
        }
    }

    public function status() {
        $config        = $this->config();
        $record        = get_option( self::TOKEN_OPTION );
        $last_error    = get_option( self::LAST_ERROR_OPTION );
        $last_error    = is_array( $last_error ) ? $last_error : null;
        $manual_active = $this->manual_token() !== '';

        if ( $manual_active ) {
            $manual_disabled = $this->manual_token_disabled();
            // Manual override normally reports ACTIVE — but if a recent 401
            // disabled it, surface that so the admin can re-paste or remove it.
            return [
                'status'                 => $manual_disabled ? 'expired' : 'active',
                'expires_at'             => null,
                'expires_in'             => null,
                'last_refresh_at'        => null,
                'last_successful_auth'   => null,
                'last_error_message'     => $last_error['message'] ?? null,
                'last_error_at'          => $last_error['at']      ?? null,
                'environment'            => $config['environment'],
                'token_type'             => 'Bearer',
                'token_preview'          => $this->token_preview(),
                'has_token'              => true,
                'manual_override'        => true,
                'manual_disabled'        => $manual_disabled,
            ];
        }

        if ( ! is_array( $record ) || empty( $record['expires_at'] ) ) {
            return [
                'status'                 => 'never',
                'expires_at'             => null,
                'expires_in'             => null,
                'last_refresh_at'        => null,
                'last_successful_auth'   => null,
                'last_error_message'     => $last_error['message']   ?? null,
                'last_error_at'          => $last_error['at']        ?? null,
                'environment'            => $config['environment'],
                'token_type'             => 'Bearer',
                'token_preview'          => '',
                'has_token'              => false,
                'manual_override'        => false,
            ];
        }

        $now        = time();
        $expires_at = (int) $record['expires_at'];
        $expires_in = $expires_at - $now;
        $is_active  = $expires_in > 0;
        $last_ok    = isset( $record['last_refresh_at'] ) ? (int) $record['last_refresh_at'] : null;

        return [
            'status'                 => $is_active ? 'active' : 'expired',
            'expires_at'             => $expires_at,
            'expires_in'             => $expires_in,
            'last_refresh_at'        => $last_ok,
            'last_successful_auth'   => $last_ok,
            'last_error_message'     => $last_error['message'] ?? null,
            'last_error_at'          => $last_error['at']      ?? null,
            'environment'            => isset( $record['environment'] ) ? $record['environment'] : $config['environment'],
            'token_type'             => isset( $record['token_type'] ) ? $record['token_type'] : 'Bearer',
            'token_preview'          => $this->token_preview(),
            'has_token'              => $this->current_access_token() !== '',
            'manual_override'        => false,
        ];
    }

    public function clear() {
        delete_option( self::TOKEN_OPTION );
        delete_option( self::LAST_ERROR_OPTION );
        delete_transient( self::TOKEN_TRANSIENT );
        delete_transient( self::MANUAL_DISABLED_KEY );
    }

    public function api_config() {
        return $this->config();
    }

    private function cached_token() {
        $cached = get_transient( self::TOKEN_TRANSIENT );
        if ( is_array( $cached ) && ! empty( $cached['access_token'] ) && ! empty( $cached['expires_at'] ) ) {
            return $cached;
        }

        $record = get_option( self::TOKEN_OPTION );
        if ( ! is_array( $record ) || empty( $record['access_token'] ) || empty( $record['expires_at'] ) ) {
            return null;
        }
        $access = Crypto::decrypt( $record['access_token'] );
        if ( ! $access ) {
            return null;
        }
        return [
            'access_token'    => $access,
            'token_type'      => isset( $record['token_type'] ) ? $record['token_type'] : 'Bearer',
            'expires_at'      => (int) $record['expires_at'],
            'last_refresh_at' => isset( $record['last_refresh_at'] ) ? (int) $record['last_refresh_at'] : null,
        ];
    }

    private function is_expiring( array $token ) {
        return ( $token['expires_at'] - time() ) <= self::REFRESH_THRESHOLD;
    }

    private function config() {
        $settings = get_option( 'msce_settings_api', [] );
        $settings = is_array( $settings ) ? $settings : [];

        return [
            'environment'        => isset( $settings['environment'] ) ? $settings['environment'] : 'production',
            'base_url'           => isset( $settings['base_url'] ) ? $settings['base_url'] : '',
            'token_url'          => isset( $settings['token_url'] ) ? $settings['token_url'] : '',
            'client_auth_method' => isset( $settings['client_auth_method'] ) && $settings['client_auth_method'] === 'request_body'
                ? 'request_body' : 'basic_auth',
            'client_id'     => isset( $settings['client_id'] ) ? Crypto::decrypt( $settings['client_id'] ) : '',
            'client_secret' => isset( $settings['client_secret'] ) ? Crypto::decrypt( $settings['client_secret'] ) : '',
            'grant_type'    => isset( $settings['grant_type'] ) ? $settings['grant_type'] : 'client_credentials',
            'scope'         => isset( $settings['scope'] ) ? $settings['scope'] : '',
            'timeout'       => isset( $settings['timeout'] ) ? (int) $settings['timeout'] : 30,
            'retries'       => isset( $settings['retries'] ) ? (int) $settings['retries'] : 2,
            'test_endpoint' => isset( $settings['test_endpoint'] ) ? $settings['test_endpoint'] : '',
        ];
    }
}
