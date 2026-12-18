<?php
/**
 * @package MSCE
 */

namespace MSCE\Admin\Settings\Tabs;

use MSCE\Admin\Settings\AbstractTab;
use MSCE\Inventory\InventoryCache;
use MSCE\Inventory\InventoryLogger;
use MSCE\Inventory\InventoryValidator;

defined( 'ABSPATH' ) || exit;

final class InventoryTab extends AbstractTab {

    public function slug() { return 'inventory'; }
    public function label() { return __( 'Inventory', 'msupply-commerce-engine' ); }
    public function option_key() { return 'msce_settings_inventory'; }

    public function defaults() {
        return InventoryValidator::default_settings();
    }

    public function sanitize( array $input ) {
        $defaults = $this->defaults();
        return [
            'enabled'                => empty( $input['enabled'] ) ? 0 : 1,
            'cache_ttl_seconds'      => max( 0, min( 3600, (int) ( $input['cache_ttl_seconds'] ?? $defaults['cache_ttl_seconds'] ) ) ),
            // PDP cache (DB-backed) is a separate setting from the cart/transient
            // cache above. 5 min minimum (so fast-moving stock isn't stale for
            // hours) and 7 days max (anything longer defeats the point).
            'pdp_cache_ttl_seconds'  => max( 300, min( 7 * DAY_IN_SECONDS, (int) ( $input['pdp_cache_ttl_seconds'] ?? $defaults['pdp_cache_ttl_seconds'] ) ) ),
            'fail_mode'              => in_array( ( $input['fail_mode'] ?? '' ), [ InventoryValidator::FAIL_CLOSED, InventoryValidator::FAIL_OPEN ], true )
                                        ? $input['fail_mode']
                                        : InventoryValidator::FAIL_OPEN,
            'message_out_of_stock'   => sanitize_textarea_field( $input['message_out_of_stock'] ?? $defaults['message_out_of_stock'] ),
            'message_quantity'       => sanitize_textarea_field( $input['message_quantity']     ?? $defaults['message_quantity'] ),
            'message_api_error'      => sanitize_textarea_field( $input['message_api_error']    ?? $defaults['message_api_error'] ),
        ];
    }

    public function render( array $values ) {
        ?>
        <h2><?php esc_html_e( 'Real-time inventory validation', 'msupply-commerce-engine' ); ?></h2>
        <p class="msce-subtitle"><?php esc_html_e( 'Before WooCommerce creates an order, validate every cart item against mSupply via /parts/productlistlookup. Out-of-stock or short-quantity items block checkout and surface a customer-facing notice.', 'msupply-commerce-engine' ); ?></p>

        <table class="form-table">
            <tr>
                <th scope="row"><?php esc_html_e( 'Enable validation', 'msupply-commerce-engine' ); ?></th>
                <td>
                    <label>
                        <input type="checkbox" name="msce[enabled]" value="1" <?php checked( $values['enabled'], 1 ); ?>>
                        <?php esc_html_e( 'Validate cart items against supplier inventory before order creation.', 'msupply-commerce-engine' ); ?>
                    </label>
                    <p class="description"><?php esc_html_e( 'Requires API base URL, OAuth credentials, and Customer number (custNo) to be set on the API tab.', 'msupply-commerce-engine' ); ?></p>
                </td>
            </tr>
            <tr>
                <th scope="row"><label for="msce-inv-cache"><?php esc_html_e( 'Cart cache TTL (seconds)', 'msupply-commerce-engine' ); ?></label></th>
                <td>
                    <input id="msce-inv-cache" type="number" min="0" max="3600" name="msce[cache_ttl_seconds]" value="<?php echo esc_attr( $values['cache_ttl_seconds'] ); ?>">
                    <p class="description"><?php esc_html_e( 'Transient cache used by the cart page validator only. Checkout always bypasses the cache to get fresh inventory. Set to 0 to disable.', 'msupply-commerce-engine' ); ?></p>
                </td>
            </tr>
            <tr>
                <th scope="row"><label for="msce-pdp-cache"><?php esc_html_e( 'Product page cache TTL (seconds)', 'msupply-commerce-engine' ); ?></label></th>
                <td>
                    <input id="msce-pdp-cache" type="number" min="300" max="604800" step="60" name="msce[pdp_cache_ttl_seconds]" value="<?php echo esc_attr( $values['pdp_cache_ttl_seconds'] ); ?>">
                    <p class="description"><?php
                        printf(
                            /* translators: 1: default seconds (43200), 2: default hours (12) */
                            esc_html__( 'DB-backed cache for /parts/lookup responses shown on the product page. Default %1$s seconds (%2$s hours). On miss we call the API and upsert the row; further views within the TTL read from the DB only. Cache is automatically refreshed by every checkout-time bulk lookup.', 'msupply-commerce-engine' ),
                            esc_html( (string) InventoryCache::DEFAULT_TTL_SECONDS ),
                            '12'
                        );
                    ?></p>
                </td>
            </tr>
            <tr>
                <th scope="row"><?php esc_html_e( 'When supplier API is unreachable', 'msupply-commerce-engine' ); ?></th>
                <td>
                    <select name="msce[fail_mode]">
                        <option value="<?php echo esc_attr( InventoryValidator::FAIL_OPEN ); ?>"   <?php selected( $values['fail_mode'], InventoryValidator::FAIL_OPEN );   ?>><?php esc_html_e( 'Fail open — allow checkout (recommended; customer never sees backend errors)', 'msupply-commerce-engine' ); ?></option>
                        <option value="<?php echo esc_attr( InventoryValidator::FAIL_CLOSED ); ?>" <?php selected( $values['fail_mode'], InventoryValidator::FAIL_CLOSED ); ?>><?php esc_html_e( 'Fail closed — block checkout with the API-failure message below', 'msupply-commerce-engine' ); ?></option>
                    </select>
                    <p class="description">
                        <?php esc_html_e( 'Applies to API call failures (network down, supplier 5xx, etc.). Token-refresh failures NEVER reach the customer — they always silently fail open and are logged for the admin. Customers only ever see real stock verdicts: "out of stock", "only N available", etc.', 'msupply-commerce-engine' ); ?>
                    </p>
                </td>
            </tr>
        </table>

        <h2><?php esc_html_e( 'Customer messages', 'msupply-commerce-engine' ); ?></h2>
        <table class="form-table">
            <tr>
                <th scope="row"><label for="msce-msg-oos"><?php esc_html_e( 'Out-of-stock notice', 'msupply-commerce-engine' ); ?></label></th>
                <td>
                    <textarea id="msce-msg-oos" rows="2" class="large-text" name="msce[message_out_of_stock]"><?php echo esc_textarea( $values['message_out_of_stock'] ); ?></textarea>
                </td>
            </tr>
            <tr>
                <th scope="row"><label for="msce-msg-qty"><?php esc_html_e( 'Quantity-limit notice', 'msupply-commerce-engine' ); ?></label></th>
                <td>
                    <textarea id="msce-msg-qty" rows="2" class="large-text" name="msce[message_quantity]"><?php echo esc_textarea( $values['message_quantity'] ); ?></textarea>
                    <p class="description"><?php
                        esc_html_e( 'Use %1$d for the available quantity and %2$s for the product name. Example: "Only %1$d unit(s) of %2$s are available."', 'msupply-commerce-engine' );
                    ?></p>
                </td>
            </tr>
            <tr>
                <th scope="row"><label for="msce-msg-api"><?php esc_html_e( 'API failure notice', 'msupply-commerce-engine' ); ?></label></th>
                <td>
                    <textarea id="msce-msg-api" rows="2" class="large-text" name="msce[message_api_error]"><?php echo esc_textarea( $values['message_api_error'] ); ?></textarea>
                </td>
            </tr>
        </table>
        <?php
    }

    public function render_after_form( array $values ) {
        $summary = InventoryLogger::summary( 24 );
        $recent  = InventoryLogger::recent( 10 );
        ?>
        <h2 class="msce-section-title"><?php esc_html_e( 'Activity (last 24 hours)', 'msupply-commerce-engine' ); ?></h2>
        <div class="msce-grid">
            <?php
            $cells = [
                'pass'      => __( 'Passed',     'msupply-commerce-engine' ),
                'fail'      => __( 'Failed',     'msupply-commerce-engine' ),
                'inactive'  => __( 'Inactive',   'msupply-commerce-engine' ),
                'missing'   => __( 'Missing',    'msupply-commerce-engine' ),
                'api_error' => __( 'API errors', 'msupply-commerce-engine' ),
            ];
            foreach ( $cells as $key => $label ) :
                $count = isset( $summary[ $key ] ) ? (int) $summary[ $key ] : 0;
                $class = $key === 'pass' ? 'pass' : ( $key === 'api_error' ? 'warn' : 'fail' );
                ?>
                <div class="msce-card">
                    <h2><?php echo esc_html( $label ); ?></h2>
                    <p class="msce-stat <?php echo $count > 0 && $class === 'fail' ? 'msce-error' : ''; ?>"><?php echo esc_html( number_format_i18n( $count ) ); ?></p>
                </div>
            <?php endforeach; ?>
        </div>

        <h2 class="msce-section-title"><?php esc_html_e( 'Recent inventory checks', 'msupply-commerce-engine' ); ?></h2>
        <table class="widefat striped">
            <thead>
                <tr>
                    <th><?php esc_html_e( 'Time', 'msupply-commerce-engine' ); ?></th>
                    <th><?php esc_html_e( 'Context', 'msupply-commerce-engine' ); ?></th>
                    <th><?php esc_html_e( 'SKU', 'msupply-commerce-engine' ); ?></th>
                    <th><?php esc_html_e( 'Make', 'msupply-commerce-engine' ); ?></th>
                    <th><?php esc_html_e( 'Requested', 'msupply-commerce-engine' ); ?></th>
                    <th><?php esc_html_e( 'Supplier', 'msupply-commerce-engine' ); ?></th>
                    <th><?php esc_html_e( 'Result', 'msupply-commerce-engine' ); ?></th>
                    <th><?php esc_html_e( 'API ms', 'msupply-commerce-engine' ); ?></th>
                    <th><?php esc_html_e( 'Cache?', 'msupply-commerce-engine' ); ?></th>
                    <th><?php esc_html_e( 'Error', 'msupply-commerce-engine' ); ?></th>
                </tr>
            </thead>
            <tbody>
                <?php if ( empty( $recent ) ) : ?>
                    <tr><td colspan="10"><?php esc_html_e( 'No inventory checks yet.', 'msupply-commerce-engine' ); ?></td></tr>
                <?php else : foreach ( $recent as $r ) :
                    $result_class = $r['validation_result'] === 'pass' ? 'pass'
                        : ( $r['validation_result'] === 'api_error' ? 'warn' : 'fail' );
                    ?>
                    <tr>
                        <td><?php echo esc_html( $r['created_at'] ); ?></td>
                        <td><?php echo esc_html( $r['context'] ); ?></td>
                        <td><code><?php echo esc_html( $r['product_sku'] ); ?></code></td>
                        <td><?php echo esc_html( $r['product_make'] ?: '—' ); ?></td>
                        <td><?php echo esc_html( $r['requested_qty'] ); ?></td>
                        <td><?php echo esc_html( $r['supplier_qty'] === null ? '—' : $r['supplier_qty'] ); ?></td>
                        <td><span class="msce-status msce-status-<?php echo esc_attr( $result_class ); ?>"><?php echo esc_html( strtoupper( $r['validation_result'] ) ); ?></span></td>
                        <td><?php echo esc_html( $r['api_response_ms'] === null ? '—' : $r['api_response_ms'] ); ?></td>
                        <td><?php echo $r['cache_hit'] ? '✓' : '—'; ?></td>
                        <td>
                            <?php if ( ! empty( $r['error_message'] ) ) :
                                $err = (string) $r['error_message'];
                                // Split prefix tag `[... @ file:line:fn()]` from the rest so the
                                // location is visually distinct from the upstream HTTP body.
                                $loc  = '';
                                $rest = $err;
                                if ( preg_match( '/^(\[[^\]]+\])\s*(.*)$/s', $err, $m ) ) {
                                    $loc  = $m[1];
                                    $rest = $m[2];
                                }
                                ?>
                                <div class="msce-inv-error" style="max-width:520px">
                                    <?php if ( $loc !== '' ) : ?>
                                        <div class="msce-inv-error-loc" style="font-family:monospace;font-size:11px;color:#8a6d3b;margin-bottom:2px"><?php echo esc_html( $loc ); ?></div>
                                    <?php endif; ?>
                                    <pre class="msce-inv-error-body" style="white-space:pre-wrap;word-break:break-word;background:#fcf3cf;border:1px solid #f7dc6f;padding:6px 8px;margin:0;font-family:monospace;font-size:11px;color:#7a4a00;max-height:140px;overflow:auto"><?php echo esc_html( $rest !== '' ? $rest : $err ); ?></pre>
                                </div>
                            <?php else : ?>—<?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; endif; ?>
            </tbody>
        </table>

        <h3 class="msce-section-title" style="margin-top:24px"><?php esc_html_e( 'Diagnose API failures', 'msupply-commerce-engine' ); ?></h3>
        <p class="msce-subtitle">
            <?php esc_html_e( 'If every check shows API_ERROR, the supplier endpoint is returning a non-2xx response. The actual HTTP code + body lands in msce_api_logs — search for /parts/productlistlookup to see the raw response. Common causes: missing/typo in custNo (API tab → Customer number), missing OAuth scope, or an outdated bearer token. Re-run the API console (Settings → API → API console) with the exact body shape from your spec to confirm endpoint + auth before retrying checkout.', 'msupply-commerce-engine' ); ?>
        </p>
        <?php
    }
}
