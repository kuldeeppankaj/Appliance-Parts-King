<?php
/**
 * @package MSCE
 */

namespace MSCE\Admin\Settings\Tabs;

use MSCE\Admin\Settings\AbstractTab;
use MSCE\Admin\Settings\ApiConsole;
use MSCE\Admin\Settings\RefreshToken;
use MSCE\Admin\Settings\TestConnection;
use MSCE\Api\AuthManager;
use MSCE\Helpers\Crypto;

defined( 'ABSPATH' ) || exit;

final class ApiTab extends AbstractTab {

    const OPTION_KEY = 'msce_settings_api';

    public function slug() { return 'api'; }
    public function label() { return __( 'API', 'msupply-commerce-engine' ); }
    public function option_key() { return self::OPTION_KEY; }

    public function defaults() {
        return [
            'auth_type'            => 'oauth2_client_credentials',
            'environment'          => 'production',
            'base_url'             => '',
            'token_url'            => '',
            'client_id'            => '',
            'client_secret'        => '',
            'grant_type'           => 'client_credentials',
            'scope'                => '',
            'client_auth_method'   => 'basic_auth', // Postman default
            'header_prefix'        => 'Bearer',
            'auto_refresh'         => 1,
            'manual_token'         => '',
            'cust_no'              => '',
            'timeout'              => 30,
            'retries'              => 2,
            'test_endpoint'        => '',
            'debug_logging'        => 0,
        ];
    }

    public function sanitize( array $input ) {
        $existing = get_option( self::OPTION_KEY, [] );
        if ( ! is_array( $existing ) ) {
            $existing = [];
        }

        $header_prefix = isset( $input['header_prefix'] ) ? trim( (string) $input['header_prefix'] ) : 'Bearer';
        if ( $header_prefix === '' ) {
            $header_prefix = 'Bearer';
        }

        $clean = [
            'auth_type'          => in_array( ( $input['auth_type'] ?? '' ), [ 'oauth2_client_credentials' ], true ) ? $input['auth_type'] : 'oauth2_client_credentials',
            'environment'        => in_array( ( $input['environment'] ?? '' ), [ 'sandbox', 'production' ], true ) ? $input['environment'] : 'production',
            'base_url'           => esc_url_raw( trim( $input['base_url'] ?? '' ) ),
            'token_url'          => esc_url_raw( trim( $input['token_url'] ?? '' ) ),
            'grant_type'         => sanitize_key( $input['grant_type'] ?? 'client_credentials' ),
            'scope'              => sanitize_text_field( $input['scope'] ?? '' ),
            'client_auth_method' => in_array( ( $input['client_auth_method'] ?? '' ), [ 'basic_auth', 'request_body' ], true ) ? $input['client_auth_method'] : 'basic_auth',
            'header_prefix'      => sanitize_text_field( $header_prefix ),
            'auto_refresh'       => empty( $input['auto_refresh'] ) ? 0 : 1,
            'cust_no'            => sanitize_text_field( $input['cust_no'] ?? '' ),
            'timeout'            => max( 1, min( 300, (int) ( $input['timeout'] ?? 30 ) ) ),
            'retries'            => max( 0, min( 10, (int) ( $input['retries'] ?? 2 ) ) ),
            'test_endpoint'      => sanitize_text_field( $input['test_endpoint'] ?? '' ),
            'debug_logging'      => empty( $input['debug_logging'] ) ? 0 : 1,
        ];

        // Manual token field — same blank-keeps-existing pattern as client_id/secret
        // so admins can store a Postman-issued bearer for testing without it
        // sitting in plain wp_options. Two clear-paths:
        //  - paste a new value → encrypted and replaces the previous override
        //  - submit literal "clear" or "none" → wipes the override
        //  - leave blank → keeps the current value (no UI accident-overwrite)
        $manual_input = isset( $input['manual_token'] ) ? trim( (string) $input['manual_token'] ) : '';
        if ( $manual_input === '' ) {
            $clean['manual_token'] = isset( $existing['manual_token'] ) ? $existing['manual_token'] : '';
        } elseif ( in_array( strtolower( $manual_input ), [ 'clear', 'none', 'reset' ], true ) ) {
            $clean['manual_token'] = '';
        } else {
            $clean['manual_token'] = Crypto::encrypt( $manual_input );
        }

        // Sensitive fields: blank input keeps the existing encrypted value.
        $client_id_input = isset( $input['client_id'] ) ? trim( (string) $input['client_id'] ) : '';
        if ( $client_id_input !== '' ) {
            $clean['client_id'] = Crypto::encrypt( $client_id_input );
        } else {
            $clean['client_id'] = isset( $existing['client_id'] ) ? $existing['client_id'] : '';
        }

        $client_secret_input = isset( $input['client_secret'] ) ? trim( (string) $input['client_secret'] ) : '';
        if ( $client_secret_input !== '' ) {
            $clean['client_secret'] = Crypto::encrypt( $client_secret_input );
        } else {
            $clean['client_secret'] = isset( $existing['client_secret'] ) ? $existing['client_secret'] : '';
        }

        $creds_changed =
            ( $clean['client_id']          !== ( $existing['client_id']          ?? '' ) ) ||
            ( $clean['client_secret']      !== ( $existing['client_secret']      ?? '' ) ) ||
            ( $clean['token_url']          !== ( $existing['token_url']          ?? '' ) ) ||
            ( $clean['environment']        !== ( $existing['environment']        ?? 'production' ) ) ||
            ( $clean['client_auth_method'] !== ( $existing['client_auth_method'] ?? 'basic_auth' ) );

        if ( $creds_changed ) {
            ( new AuthManager() )->clear();
        }

        return $clean;
    }

    public function render( array $values ) {
        $auth   = new AuthManager();
        $status = $auth->status();

        $client_id_set     = ! empty( $values['client_id'] );
        $client_secret_set = ! empty( $values['client_secret'] );

        $client_id_placeholder     = $client_id_set
            ? __( '•••• (saved — leave blank to keep)', 'msupply-commerce-engine' )
            : __( 'Enter client ID', 'msupply-commerce-engine' );

        $client_secret_placeholder = $client_secret_set
            ? __( '•••• (saved — leave blank to keep)', 'msupply-commerce-engine' )
            : __( 'Enter client secret', 'msupply-commerce-engine' );

        $manual_token_set = ! empty( $values['manual_token'] );
        $manual_token_placeholder = $manual_token_set
            ? __( '•••• (override active — leave blank to keep, type "clear" to remove)', 'msupply-commerce-engine' )
            : __( 'Paste a token here to bypass the OAuth flow (debugging only)', 'msupply-commerce-engine' );
        ?>
        <h2><?php esc_html_e( 'Authentication', 'msupply-commerce-engine' ); ?></h2>
        <table class="form-table">
            <tr>
                <th scope="row"><label for="msce-auth-type"><?php esc_html_e( 'Authentication type', 'msupply-commerce-engine' ); ?></label></th>
                <td>
                    <select id="msce-auth-type" name="msce[auth_type]">
                        <option value="oauth2_client_credentials" <?php selected( $values['auth_type'], 'oauth2_client_credentials' ); ?>>
                            <?php esc_html_e( 'OAuth 2.0 — Client Credentials', 'msupply-commerce-engine' ); ?>
                        </option>
                    </select>
                    <p class="description"><?php esc_html_e( 'Only OAuth 2.0 Client Credentials is supported at this time. Additional flows can be added without changing the rest of the plugin.', 'msupply-commerce-engine' ); ?></p>
                </td>
            </tr>
            <tr>
                <th scope="row"><label for="msce-env"><?php esc_html_e( 'API environment', 'msupply-commerce-engine' ); ?></label></th>
                <td>
                    <select id="msce-env" name="msce[environment]">
                        <option value="sandbox" <?php selected( $values['environment'], 'sandbox' ); ?>><?php esc_html_e( 'Sandbox', 'msupply-commerce-engine' ); ?></option>
                        <option value="production" <?php selected( $values['environment'], 'production' ); ?>><?php esc_html_e( 'Production', 'msupply-commerce-engine' ); ?></option>
                    </select>
                </td>
            </tr>
        </table>

        <h2><?php esc_html_e( 'OAuth 2.0 — Client Credentials', 'msupply-commerce-engine' ); ?></h2>
        <table class="form-table">
            <tr>
                <th scope="row"><label for="msce-base-url"><?php esc_html_e( 'API base URL', 'msupply-commerce-engine' ); ?></label></th>
                <td>
                    <input id="msce-base-url" type="url" class="regular-text" name="msce[base_url]" value="<?php echo esc_attr( $values['base_url'] ); ?>" placeholder="https://api.msupply.example/v1">
                </td>
            </tr>
            <tr>
                <th scope="row"><label for="msce-token-url"><?php esc_html_e( 'OAuth token URL', 'msupply-commerce-engine' ); ?></label></th>
                <td>
                    <input id="msce-token-url" type="url" class="regular-text" name="msce[token_url]" value="<?php echo esc_attr( $values['token_url'] ); ?>" placeholder="https://api.msupply.example/oauth/token">
                </td>
            </tr>
            <tr>
                <th scope="row"><label for="msce-client-id"><?php esc_html_e( 'Client ID', 'msupply-commerce-engine' ); ?></label></th>
                <td>
                    <input id="msce-client-id" type="text" class="regular-text" name="msce[client_id]" value="" autocomplete="off" placeholder="<?php echo esc_attr( $client_id_placeholder ); ?>">
                    <p class="description"><?php esc_html_e( 'Stored encrypted (libsodium / AES-256). Leave blank to keep the current value.', 'msupply-commerce-engine' ); ?></p>
                </td>
            </tr>
            <tr>
                <th scope="row"><label for="msce-client-secret"><?php esc_html_e( 'Client secret', 'msupply-commerce-engine' ); ?></label></th>
                <td>
                    <input id="msce-client-secret" type="password" class="regular-text" name="msce[client_secret]" value="" autocomplete="new-password" placeholder="<?php echo esc_attr( $client_secret_placeholder ); ?>">
                    <p class="description"><?php esc_html_e( 'Stored encrypted. Never written to logs.', 'msupply-commerce-engine' ); ?></p>
                </td>
            </tr>
            <tr>
                <th scope="row"><label for="msce-grant-type"><?php esc_html_e( 'Grant type', 'msupply-commerce-engine' ); ?></label></th>
                <td>
                    <input id="msce-grant-type" type="text" class="regular-text" name="msce[grant_type]" value="<?php echo esc_attr( $values['grant_type'] ); ?>" placeholder="client_credentials">
                </td>
            </tr>
            <tr>
                <th scope="row"><label for="msce-client-auth-method"><?php esc_html_e( 'Client authentication', 'msupply-commerce-engine' ); ?></label></th>
                <td>
                    <select id="msce-client-auth-method" name="msce[client_auth_method]">
                        <option value="basic_auth"   <?php selected( $values['client_auth_method'], 'basic_auth' );   ?>><?php esc_html_e( 'Send as Basic Auth header', 'msupply-commerce-engine' ); ?></option>
                        <option value="request_body" <?php selected( $values['client_auth_method'], 'request_body' ); ?>><?php esc_html_e( 'Send client credentials in body', 'msupply-commerce-engine' ); ?></option>
                    </select>
                    <p class="description"><?php esc_html_e( 'How the Client ID + Secret are transmitted to the token endpoint. Match the setting that works in Postman — most OAuth providers (including mSupply) require Basic Auth and return "invalid_client" otherwise.', 'msupply-commerce-engine' ); ?></p>
                </td>
            </tr>
            <tr>
                <th scope="row"><label for="msce-scope"><?php esc_html_e( 'Scope (optional)', 'msupply-commerce-engine' ); ?></label></th>
                <td>
                    <input id="msce-scope" type="text" class="regular-text" name="msce[scope]" value="<?php echo esc_attr( $values['scope'] ); ?>">
                </td>
            </tr>
            <tr>
                <th scope="row"><label for="msce-cust-no"><?php esc_html_e( 'Customer number (custNo)', 'msupply-commerce-engine' ); ?></label></th>
                <td>
                    <input id="msce-cust-no" type="text" class="regular-text" name="msce[cust_no]" value="<?php echo esc_attr( $values['cust_no'] ); ?>" placeholder="e.g. 168749">
                    <p class="description"><?php esc_html_e( 'Dealer / customer number sent as `custNo` to /parts/lookup and /parts/productlistlookup. Required for real-time inventory validation.', 'msupply-commerce-engine' ); ?></p>
                </td>
            </tr>
            <tr>
                <th scope="row"><label for="msce-header-prefix"><?php esc_html_e( 'Header prefix', 'msupply-commerce-engine' ); ?></label></th>
                <td>
                    <input id="msce-header-prefix" type="text" class="regular-text" name="msce[header_prefix]" value="<?php echo esc_attr( $values['header_prefix'] ); ?>" placeholder="Bearer">
                    <p class="description"><?php esc_html_e( 'Prefix used in the Authorization header (e.g. "Bearer", "Token"). Defaults to Bearer.', 'msupply-commerce-engine' ); ?></p>
                </td>
            </tr>
            <tr>
                <th scope="row"><?php esc_html_e( 'Auto-refresh token', 'msupply-commerce-engine' ); ?></th>
                <td>
                    <label>
                        <input type="checkbox" name="msce[auto_refresh]" value="1" <?php checked( $values['auto_refresh'], 1 ); ?>>
                        <?php esc_html_e( 'Refresh the token 60s before expiry so requests never carry a stale token.', 'msupply-commerce-engine' ); ?>
                    </label>
                    <p class="description"><?php esc_html_e( 'When off, the token is only refreshed once it has fully expired or when an API call returns 401.', 'msupply-commerce-engine' ); ?></p>
                </td>
            </tr>
            <tr>
                <th scope="row"><label for="msce-manual-token"><?php esc_html_e( 'Test token (manual override)', 'msupply-commerce-engine' ); ?></label></th>
                <td>
                    <input id="msce-manual-token" type="password" class="large-text" name="msce[manual_token]" value="" autocomplete="off" placeholder="<?php echo esc_attr( $manual_token_placeholder ); ?>">
                    <p class="description">
                        <?php if ( $manual_token_set ) : ?>
                            <strong class="msce-error"><?php esc_html_e( 'Manual override is ACTIVE — the plugin uses this token verbatim and skips OAuth refresh.', 'msupply-commerce-engine' ); ?></strong><br>
                        <?php endif; ?>
                        <?php esc_html_e( 'Paste a bearer token here (e.g. one issued by Postman) to temporarily bypass the OAuth flow for debugging. Leave blank to keep current value. Type "clear" to remove the override and resume normal OAuth.', 'msupply-commerce-engine' ); ?>
                    </p>
                </td>
            </tr>
            <tr>
                <th scope="row"><label for="msce-timeout"><?php esc_html_e( 'Timeout (seconds)', 'msupply-commerce-engine' ); ?></label></th>
                <td>
                    <input id="msce-timeout" type="number" min="1" max="300" name="msce[timeout]" value="<?php echo esc_attr( $values['timeout'] ); ?>">
                </td>
            </tr>
            <tr>
                <th scope="row"><label for="msce-retries"><?php esc_html_e( 'Retry attempts', 'msupply-commerce-engine' ); ?></label></th>
                <td>
                    <input id="msce-retries" type="number" min="0" max="10" name="msce[retries]" value="<?php echo esc_attr( $values['retries'] ); ?>">
                </td>
            </tr>
            <tr>
                <th scope="row"><label for="msce-test-endpoint"><?php esc_html_e( 'Test endpoint', 'msupply-commerce-engine' ); ?></label></th>
                <td>
                    <input id="msce-test-endpoint" type="text" class="regular-text" name="msce[test_endpoint]" value="<?php echo esc_attr( $values['test_endpoint'] ); ?>" placeholder="/ping">
                    <p class="description"><?php esc_html_e( 'Relative path used by the Test API Connection button. Leave blank to verify only token generation.', 'msupply-commerce-engine' ); ?></p>
                </td>
            </tr>
            <tr>
                <th scope="row"><?php esc_html_e( 'Debug logging', 'msupply-commerce-engine' ); ?></th>
                <td>
                    <label>
                        <input type="checkbox" name="msce[debug_logging]" value="1" <?php checked( $values['debug_logging'], 1 ); ?>>
                        <?php esc_html_e( 'Capture full request + response bodies in msce_api_logs (verbose).', 'msupply-commerce-engine' ); ?>
                    </label>
                    <p class="description"><?php esc_html_e( 'When off, only endpoint, method, response code, duration, and errors are logged. Sensitive headers are always redacted regardless of this toggle.', 'msupply-commerce-engine' ); ?></p>
                </td>
            </tr>
        </table>

        <h2><?php esc_html_e( 'Connection test', 'msupply-commerce-engine' ); ?></h2>
        <p>
            <button type="button" class="button button-secondary" id="msce-test-connection"
                    data-nonce="<?php echo esc_attr( wp_create_nonce( TestConnection::NONCE_ACTION ) ); ?>"
                    data-action="<?php echo esc_attr( TestConnection::ACTION ); ?>">
                <?php esc_html_e( 'Test API Connection', 'msupply-commerce-engine' ); ?>
            </button>
            <button type="button" class="button" id="msce-force-refresh"
                    data-nonce="<?php echo esc_attr( wp_create_nonce( RefreshToken::NONCE_ACTION ) ); ?>"
                    data-action="<?php echo esc_attr( RefreshToken::ACTION ); ?>">
                <?php esc_html_e( 'Get New Access Token', 'msupply-commerce-engine' ); ?>
            </button>
            <span id="msce-test-spinner" class="spinner" style="float:none;visibility:hidden"></span>
        </p>
        <div id="msce-test-result" class="msce-test-result" aria-live="polite"></div>

        <h2><?php esc_html_e( 'Token status', 'msupply-commerce-engine' ); ?></h2>
        <div id="msce-token-status-wrap">
            <?php include MSCE_PATH . 'templates/admin/partials/token-status.php'; ?>
        </div>

        <h2><?php esc_html_e( 'API console', 'msupply-commerce-engine' ); ?></h2>
        <p class="msce-subtitle"><?php esc_html_e( 'Send a one-off request to any mSupply endpoint using the current access token. The Bearer header is added automatically — you only need to supply the method, path, optional body, and any extra headers. Useful for verifying connectivity and inspecting response shapes before wiring real modules.', 'msupply-commerce-engine' ); ?></p>

        <div class="msce-card msce-api-console"
             data-action="<?php echo esc_attr( ApiConsole::ACTION ); ?>"
             data-nonce="<?php echo esc_attr( wp_create_nonce( ApiConsole::NONCE_ACTION ) ); ?>">

            <p class="msce-console-row">
                <select id="msce-console-method" class="msce-console-method">
                    <option value="GET">GET</option>
                    <option value="POST">POST</option>
                    <option value="PUT">PUT</option>
                    <option value="PATCH">PATCH</option>
                    <option value="DELETE">DELETE</option>
                </select>
                <input type="text" id="msce-console-path" class="msce-console-path"
                       placeholder="/parts/lookup">
                <button type="button" class="button button-primary" id="msce-console-send">
                    <?php esc_html_e( 'Send', 'msupply-commerce-engine' ); ?>
                </button>
                <span id="msce-console-spinner" class="spinner" style="float:none;visibility:hidden"></span>
            </p>

            <table class="form-table msce-console-fields">
                <tr>
                    <th scope="row"><label for="msce-console-body"><?php esc_html_e( 'Body (JSON)', 'msupply-commerce-engine' ); ?></label></th>
                    <td>
                        <textarea id="msce-console-body" class="large-text code" rows="8" spellcheck="false" placeholder='{
  "partNumber": "318322112",
  "lookupType": "Default",
  "custNo": 168749,
  "make": "WCI"
}'></textarea>
                        <p class="description"><?php esc_html_e( 'Sent as application/json for POST/PUT/PATCH. Leave blank for verbs that don\'t take a body.', 'msupply-commerce-engine' ); ?></p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="msce-console-headers"><?php esc_html_e( 'Extra headers', 'msupply-commerce-engine' ); ?></label></th>
                    <td>
                        <textarea id="msce-console-headers" class="large-text code" rows="3" spellcheck="false" placeholder="X-Custom-Header: value
Accept-Language: en-US"></textarea>
                        <p class="description"><?php esc_html_e( 'One per line, "Key: Value". Authorization is set automatically and cannot be overridden here.', 'msupply-commerce-engine' ); ?></p>
                    </td>
                </tr>
            </table>

            <div id="msce-console-response" class="msce-console-response" hidden>
                <div class="msce-console-meta">
                    <span id="msce-console-status" class="msce-status msce-status-unknown">—</span>
                    <span id="msce-console-time" class="msce-muted"></span>
                    <span id="msce-console-error" class="msce-error" style="margin-left:8px"></span>
                </div>
                <pre id="msce-console-body-out" class="msce-log" style="max-height:480px;margin-top:8px"></pre>
            </div>
        </div>
        <?php
    }
}
