<?php
/**
 * @package MSCE
 */

namespace MSCE\Admin\Settings\Tabs;

use MSCE\Admin\Settings\AbstractTab;
use MSCE\Zoho\ZohoAuth;
use MSCE\Zoho\ZohoBulkAjax;
use MSCE\Zoho\ZohoLogger;

defined( 'ABSPATH' ) || exit;

/**
 * Settings → Zoho tab.
 *
 *   - OAuth credentials (client_id, client_secret, refresh_token)
 *     Secrets are encrypted in storage via ZohoAuth::save_credentials.
 *   - Optional: Zoho Functions API key (for guest contact + product lookup)
 *   - Per-entity sync toggles (products / contacts / orders)
 *   - Manual bulk sync buttons (one per entity)
 *   - Force token refresh button
 *   - Recent activity log (last 30 rows)
 */
final class ZohoTab extends AbstractTab {

    public function slug() { return 'zoho'; }
    public function label() { return __( 'Zoho CRM', 'msupply-commerce-engine' ); }
    public function option_key() { return ZohoAuth::OPTION_KEY; }

    public function defaults() {
        return [
            'client_id'        => '',
            'client_secret'    => '',
            'refresh_token'    => '',
            'functions_api_key'=> '',
            'token_url'        => ZohoAuth::TOKEN_URL,
            'api_base_url'     => ZohoAuth::API_BASE_URL,
            'sync_products'    => 1,
            'sync_contacts'    => 1,
            'sync_orders'      => 1,
        ];
    }

    public function sanitize( array $input ) {
        // Sanitisation for the secrets is encrypt-on-save inside
        // ZohoAuth::save_credentials. AbstractTab persists option_key; we
        // override here to route everything through ZohoAuth so encryption +
        // token-cache busting happen atomically.
        ZohoAuth::save_credentials( $input );

        $current = get_option( $this->option_key(), [] );
        $current = is_array( $current ) ? $current : [];

        // Persist the non-secret toggles directly.
        $merged = array_merge( $current, [
            'sync_products' => empty( $input['sync_products'] ) ? 0 : 1,
            'sync_contacts' => empty( $input['sync_contacts'] ) ? 0 : 1,
            'sync_orders'   => empty( $input['sync_orders'] )   ? 0 : 1,
        ] );

        // Returning the merged map — Settings::handle_save will update_option
        // again with this value, which is what we want (it overrides the
        // ZohoAuth::save_credentials write but preserves the encrypted
        // secrets because save_credentials already wrote them into the
        // option, and the merged $current we read above includes those.)
        return $merged;
    }

    public function render( array $values ) {
        // Secrets are decrypted by ZohoAuth::credentials() but we never
        // print them — instead we show a "configured / not configured"
        // chip and an empty input that, when filled, replaces the stored
        // value. Empty input = leave existing alone (handled in save).
        $cred = ZohoAuth::credentials();
        $is_configured = ZohoAuth::is_configured();
        ?>
        <h2><?php esc_html_e( 'Zoho CRM credentials', 'msupply-commerce-engine' ); ?></h2>
        <p class="msce-subtitle">
            <?php esc_html_e( 'OAuth client ID, secret, and refresh token from your Zoho API console. Secrets are encrypted in the database; leave the secret fields blank when re-saving to keep the existing value.', 'msupply-commerce-engine' ); ?>
        </p>
        <p>
            <?php if ( $is_configured ) : ?>
                <span class="msce-status msce-status-pass"><?php esc_html_e( 'CONFIGURED', 'msupply-commerce-engine' ); ?></span>
            <?php else : ?>
                <span class="msce-status msce-status-fail"><?php esc_html_e( 'MISSING CREDENTIALS', 'msupply-commerce-engine' ); ?></span>
            <?php endif; ?>
        </p>

        <table class="form-table">
            <tr>
                <th scope="row"><label for="msce-zoho-client-id"><?php esc_html_e( 'Client ID', 'msupply-commerce-engine' ); ?></label></th>
                <td><input id="msce-zoho-client-id" type="text" class="regular-text" name="msce[client_id]" value="<?php echo esc_attr( $cred['client_id'] ); ?>"></td>
            </tr>
            <tr>
                <th scope="row"><label for="msce-zoho-client-secret"><?php esc_html_e( 'Client Secret', 'msupply-commerce-engine' ); ?></label></th>
                <td>
                    <input id="msce-zoho-client-secret" type="password" class="regular-text" name="msce[client_secret]" value="" autocomplete="new-password" placeholder="<?php echo $cred['client_secret'] !== '' ? '••••••••' : ''; ?>">
                    <p class="description"><?php esc_html_e( 'Leave blank to keep existing.', 'msupply-commerce-engine' ); ?></p>
                </td>
            </tr>
            <tr>
                <th scope="row"><label for="msce-zoho-refresh-token"><?php esc_html_e( 'Refresh Token', 'msupply-commerce-engine' ); ?></label></th>
                <td>
                    <input id="msce-zoho-refresh-token" type="password" class="regular-text" name="msce[refresh_token]" value="" autocomplete="new-password" placeholder="<?php echo $cred['refresh_token'] !== '' ? '••••••••' : ''; ?>">
                    <p class="description"><?php esc_html_e( 'Leave blank to keep existing.', 'msupply-commerce-engine' ); ?></p>
                </td>
            </tr>
            <tr>
                <th scope="row"><label for="msce-zoho-functions-key"><?php esc_html_e( 'Functions API key', 'msupply-commerce-engine' ); ?></label></th>
                <td>
                    <input id="msce-zoho-functions-key" type="password" class="regular-text" name="msce[functions_api_key]" value="" autocomplete="new-password" placeholder="<?php echo $cred['functions_api_key'] !== '' ? '••••••••' : ''; ?>">
                    <p class="description"><?php esc_html_e( 'Optional. Used by guest-contact-creation and product-id-lookup Zoho Functions (theme-parity flow). Leave blank to disable that fallback.', 'msupply-commerce-engine' ); ?></p>
                </td>
            </tr>
            <tr>
                <th scope="row"><label for="msce-zoho-token-url"><?php esc_html_e( 'Token URL', 'msupply-commerce-engine' ); ?></label></th>
                <td><input id="msce-zoho-token-url" type="url" class="regular-text" name="msce[token_url]" value="<?php echo esc_attr( $cred['token_url'] ); ?>"></td>
            </tr>
            <tr>
                <th scope="row"><label for="msce-zoho-api-base"><?php esc_html_e( 'CRM API base URL', 'msupply-commerce-engine' ); ?></label></th>
                <td><input id="msce-zoho-api-base" type="url" class="regular-text" name="msce[api_base_url]" value="<?php echo esc_attr( $cred['api_base_url'] ); ?>"></td>
            </tr>
        </table>

        <h2 class="msce-section-title"><?php esc_html_e( 'Sync toggles', 'msupply-commerce-engine' ); ?></h2>
        <p class="msce-subtitle"><?php esc_html_e( 'Turn off individual entities to pause real-time sync without un-installing the module. Manual bulk sync below ignores these toggles.', 'msupply-commerce-engine' ); ?></p>
        <table class="form-table">
            <tr>
                <th scope="row"><?php esc_html_e( 'Sync products', 'msupply-commerce-engine' ); ?></th>
                <td>
                    <label><input type="checkbox" name="msce[sync_products]" value="1" <?php checked( $values['sync_products'], 1 ); ?>> <?php esc_html_e( 'On product create / update / delete', 'msupply-commerce-engine' ); ?></label>
                </td>
            </tr>
            <tr>
                <th scope="row"><?php esc_html_e( 'Sync customers', 'msupply-commerce-engine' ); ?></th>
                <td>
                    <label><input type="checkbox" name="msce[sync_contacts]" value="1" <?php checked( $values['sync_contacts'], 1 ); ?>> <?php esc_html_e( 'On user register / profile / address update / delete', 'msupply-commerce-engine' ); ?></label>
                </td>
            </tr>
            <tr>
                <th scope="row"><?php esc_html_e( 'Sync orders', 'msupply-commerce-engine' ); ?></th>
                <td>
                    <label><input type="checkbox" name="msce[sync_orders]" value="1" <?php checked( $values['sync_orders'], 1 ); ?>> <?php esc_html_e( 'On checkout, status change, payment complete, generic update', 'msupply-commerce-engine' ); ?></label>
                </td>
            </tr>
        </table>
        <?php
    }

    public function render_after_form( array $values ) {
        $nonce  = wp_create_nonce( ZohoBulkAjax::NONCE_ACTION );
        $recent = ZohoLogger::recent( 30 );
        $sum    = ZohoLogger::summary( 24 );
        ?>
        <div class="msce-card msce-zoho-tools" data-nonce="<?php echo esc_attr( $nonce ); ?>">
            <h2><?php esc_html_e( 'Manual bulk sync', 'msupply-commerce-engine' ); ?></h2>
            <p class="msce-subtitle"><?php esc_html_e( 'One-shot sweep through every record in the chosen entity. Useful for the initial migration or after a sync outage.', 'msupply-commerce-engine' ); ?></p>
            <p>
                <button type="button" class="button" id="msce-zoho-sync-products"
                        data-action="<?php echo esc_attr( ZohoBulkAjax::ACTION_PRODUCTS ); ?>">
                    <?php esc_html_e( 'Sync all products', 'msupply-commerce-engine' ); ?>
                </button>
                <button type="button" class="button" id="msce-zoho-sync-contacts"
                        data-action="<?php echo esc_attr( ZohoBulkAjax::ACTION_CONTACTS ); ?>">
                    <?php esc_html_e( 'Sync all customers', 'msupply-commerce-engine' ); ?>
                </button>
                <button type="button" class="button" id="msce-zoho-sync-orders"
                        data-action="<?php echo esc_attr( ZohoBulkAjax::ACTION_ORDERS ); ?>"
                        data-days="30">
                    <?php esc_html_e( 'Sync recent orders (30 days)', 'msupply-commerce-engine' ); ?>
                </button>
                <button type="button" class="button" id="msce-zoho-refresh-token"
                        data-action="<?php echo esc_attr( ZohoBulkAjax::ACTION_REFRESH ); ?>">
                    <?php esc_html_e( 'Refresh access token', 'msupply-commerce-engine' ); ?>
                </button>
                <span id="msce-zoho-bulk-spinner" class="spinner" style="float:none;visibility:hidden;margin-left:6px"></span>
                <span id="msce-zoho-bulk-status" class="description" style="margin-left:8px"></span>
            </p>
        </div>

        <h2 class="msce-section-title"><?php esc_html_e( 'Activity (last 24 hours)', 'msupply-commerce-engine' ); ?></h2>
        <div class="msce-grid">
            <?php foreach ( [ 'product', 'contact', 'order' ] as $entity ) :
                $row    = $sum[ $entity ] ?? [];
                $ok     = (int) ( $row['success'] ?? 0 );
                $fail   = (int) ( $row['failed']  ?? 0 );
                $skip   = (int) ( $row['skipped'] ?? 0 );
                ?>
                <div class="msce-card">
                    <h2><?php echo esc_html( ucfirst( $entity ) . 's' ); ?></h2>
                    <p class="msce-stat">
                        <span class="msce-status msce-status-pass"><?php echo esc_html( $ok ); ?></span>
                        <span class="msce-status msce-status-fail"><?php echo esc_html( $fail ); ?></span>
                        <span class="msce-status msce-status-warn"><?php echo esc_html( $skip ); ?></span>
                    </p>
                </div>
            <?php endforeach; ?>
        </div>

        <h2 class="msce-section-title"><?php esc_html_e( 'Recent sync activity', 'msupply-commerce-engine' ); ?></h2>
        <table class="widefat striped">
            <thead>
                <tr>
                    <th><?php esc_html_e( 'Time', 'msupply-commerce-engine' ); ?></th>
                    <th><?php esc_html_e( 'Entity', 'msupply-commerce-engine' ); ?></th>
                    <th><?php esc_html_e( 'WC id', 'msupply-commerce-engine' ); ?></th>
                    <th><?php esc_html_e( 'Zoho id', 'msupply-commerce-engine' ); ?></th>
                    <th><?php esc_html_e( 'Action', 'msupply-commerce-engine' ); ?></th>
                    <th><?php esc_html_e( 'Status', 'msupply-commerce-engine' ); ?></th>
                    <th><?php esc_html_e( 'ms', 'msupply-commerce-engine' ); ?></th>
                    <th><?php esc_html_e( 'Error', 'msupply-commerce-engine' ); ?></th>
                </tr>
            </thead>
            <tbody>
                <?php if ( empty( $recent ) ) : ?>
                    <tr><td colspan="8"><?php esc_html_e( 'No sync activity yet.', 'msupply-commerce-engine' ); ?></td></tr>
                <?php else : foreach ( $recent as $r ) :
                    $status_class = $r['status'] === 'success' ? 'pass' : ( $r['status'] === 'skipped' ? 'warn' : 'fail' );
                    ?>
                    <tr>
                        <td><?php echo esc_html( $r['created_at'] ); ?></td>
                        <td><?php echo esc_html( $r['entity_type'] ); ?></td>
                        <td><?php echo $r['wc_id'] ? esc_html( $r['wc_id'] ) : '—'; ?></td>
                        <td><?php echo $r['zoho_id'] ? '<code style="font-size:11px">' . esc_html( $r['zoho_id'] ) . '</code>' : '—'; ?></td>
                        <td><code><?php echo esc_html( $r['action'] ); ?></code></td>
                        <td><span class="msce-status msce-status-<?php echo esc_attr( $status_class ); ?>"><?php echo esc_html( strtoupper( $r['status'] ) ); ?></span></td>
                        <td><?php echo $r['duration_ms'] !== null ? esc_html( $r['duration_ms'] ) : '—'; ?></td>
                        <td>
                            <?php if ( ! empty( $r['error_message'] ) ) : ?>
                                <code class="msce-error" style="display:block;max-width:420px;word-break:break-word;font-size:11px"><?php echo esc_html( $r['error_message'] ); ?></code>
                            <?php else : ?>—<?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; endif; ?>
            </tbody>
        </table>

        <script>
        (function ($) {
            var $card  = $('.msce-zoho-tools');
            if (!$card.length) { return; }
            var nonce  = $card.data('nonce');
            var $spin  = $('#msce-zoho-bulk-spinner');
            var $stat  = $('#msce-zoho-bulk-status');
            function run($btn) {
                var action = $btn.data('action');
                var extra  = {};
                if ($btn.data('days')) { extra.days = $btn.data('days'); }
                $btn.prop('disabled', true);
                $spin.css('visibility','visible').addClass('is-active');
                $stat.text('Running…').css('color','');
                $.post(ajaxurl, $.extend({ action: action, _ajax_nonce: nonce }, extra))
                    .done(function (resp) {
                        if (resp && resp.success) {
                            var d = resp.data || {};
                            if (typeof d === 'object' && d.scanned !== undefined) {
                                $stat.css('color','#1d6f30').text(
                                    'Scanned ' + (d.scanned || 0) + ' · synced ' + (d.synced || 0) +
                                    ' · failed ' + (d.failed || 0)
                                );
                            } else if (d.message) {
                                $stat.css('color','#1d6f30').text(d.message);
                            } else {
                                $stat.css('color','#1d6f30').text('Done');
                            }
                            setTimeout(function () { window.location.reload(); }, 1200);
                        } else {
                            $stat.css('color','#9a2222').text((resp && resp.data && resp.data.message) || 'Failed');
                        }
                    })
                    .fail(function (xhr) {
                        $stat.css('color','#9a2222').text('HTTP ' + xhr.status);
                    })
                    .always(function () {
                        $btn.prop('disabled', false);
                        $spin.css('visibility','hidden').removeClass('is-active');
                    });
            }
            $card.find('button[data-action]').on('click', function () { run($(this)); });
        })(jQuery);
        </script>
        <?php
    }
}
