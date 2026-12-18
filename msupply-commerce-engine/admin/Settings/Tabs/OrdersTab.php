<?php
/**
 * @package MSCE
 */

namespace MSCE\Admin\Settings\Tabs;

use MSCE\Admin\Settings\AbstractTab;
use MSCE\Orders\OrderSubmissionLogger;

defined( 'ABSPATH' ) || exit;

/**
 * Settings → Orders tab.
 *
 * Controls:
 *   enabled                  master on/off for the four-step submission flow
 *   post_payment_failure     when purchaseorder fails after payment was captured,
 *                            move the WC order to on-hold ('on_hold') or leave
 *                            its status alone but flag the order ('ignore').
 *
 * Below the form: recent submission log (last 30 rows) with per-step status.
 */
final class OrdersTab extends AbstractTab {

    public function slug() { return 'orders'; }
    public function label() { return __( 'Orders', 'msupply-commerce-engine' ); }
    public function option_key() { return 'msce_settings_orders'; }

    public function defaults() {
        return [
            'enabled'              => 1,
            'post_payment_failure' => 'on_hold',
            'status_auto_refresh'  => 1,
            'status_refresh_secs'  => 1800,
        ];
    }

    public function sanitize( array $input ) {
        $defaults  = $this->defaults();
        $behaviour = (string) ( $input['post_payment_failure'] ?? $defaults['post_payment_failure'] );
        return [
            'enabled'              => empty( $input['enabled'] ) ? 0 : 1,
            'post_payment_failure' => in_array( $behaviour, [ 'on_hold', 'ignore' ], true ) ? $behaviour : 'on_hold',
            'status_auto_refresh'  => empty( $input['status_auto_refresh'] ) ? 0 : 1,
            'status_refresh_secs'  => max( 60, min( 86400, (int) ( $input['status_refresh_secs'] ?? $defaults['status_refresh_secs'] ) ) ),
        ];
    }

    public function render( array $values ) {
        ?>
        <h2><?php esc_html_e( 'mSupply order submission', 'msupply-commerce-engine' ); ?></h2>
        <p class="msce-subtitle">
            <?php esc_html_e( 'Four-step submission flow that runs at WooCommerce checkout: cart-reserve → cart-status → address-validation (pre-payment) and purchase-order (post-payment). If pre-payment steps fail, the customer is asked to fix the issue before being charged.', 'msupply-commerce-engine' ); ?>
        </p>

        <table class="form-table">
            <tr>
                <th scope="row"><?php esc_html_e( 'Enable submission', 'msupply-commerce-engine' ); ?></th>
                <td>
                    <label>
                        <input type="checkbox" name="msce[enabled]" value="1" <?php checked( $values['enabled'], 1 ); ?>>
                        <?php esc_html_e( 'Run the four mSupply order endpoints during WooCommerce checkout.', 'msupply-commerce-engine' ); ?>
                    </label>
                    <p class="description">
                        <?php esc_html_e( 'Disabling this is useful while testing — checkout still completes, but no mSupply API call fires.', 'msupply-commerce-engine' ); ?>
                    </p>
                </td>
            </tr>
            <tr>
                <th scope="row"><?php esc_html_e( 'When purchaseorder fails after payment', 'msupply-commerce-engine' ); ?></th>
                <td>
                    <select name="msce[post_payment_failure]">
                        <option value="on_hold" <?php selected( $values['post_payment_failure'], 'on_hold' ); ?>><?php esc_html_e( 'Move WC order to on-hold (recommended)', 'msupply-commerce-engine' ); ?></option>
                        <option value="ignore"  <?php selected( $values['post_payment_failure'], 'ignore' ); ?>><?php esc_html_e( 'Leave WC status alone — only add an admin note', 'msupply-commerce-engine' ); ?></option>
                    </select>
                    <p class="description">
                        <?php esc_html_e( 'Payment has already been captured by the time we hit /orders/purchaseorder, so a mSupply failure here cannot be retried by the customer. On-hold gives the merchant a clear inbox to act on; ignore is for shops that prefer to handle this with a custom workflow.', 'msupply-commerce-engine' ); ?>
                    </p>
                </td>
            </tr>
            <tr>
                <th scope="row"><?php esc_html_e( 'Auto-refresh mSupply status', 'msupply-commerce-engine' ); ?></th>
                <td>
                    <label>
                        <input type="checkbox" name="msce[status_auto_refresh]" value="1" <?php checked( $values['status_auto_refresh'], 1 ); ?>>
                        <?php esc_html_e( 'Pull fresh status from mSupply when an admin opens the order edit screen.', 'msupply-commerce-engine' ); ?>
                    </label>
                    <p class="description">
                        <?php esc_html_e( 'Throttled to one call per order per interval below. The admin can always force a refresh with the button in the order meta box.', 'msupply-commerce-engine' ); ?>
                    </p>
                </td>
            </tr>
            <tr>
                <th scope="row"><label for="msce-status-refresh-secs"><?php esc_html_e( 'Auto-refresh interval', 'msupply-commerce-engine' ); ?></label></th>
                <td>
                    <input id="msce-status-refresh-secs" type="number" min="60" max="86400" step="60" name="msce[status_refresh_secs]" value="<?php echo esc_attr( $values['status_refresh_secs'] ); ?>"> <?php esc_html_e( 'seconds', 'msupply-commerce-engine' ); ?>
                    <p class="description">
                        <?php esc_html_e( 'Minimum 60 s, maximum 24 h. Default 1800 (30 minutes).', 'msupply-commerce-engine' ); ?>
                    </p>
                </td>
            </tr>
            <tr>
                <th scope="row"><?php esc_html_e( 'Status mapping', 'msupply-commerce-engine' ); ?></th>
                <td>
                    <p class="description" style="margin-top:0">
                        <?php esc_html_e( 'mSupply status → WooCommerce status (defaults). Hook the `msce_status_map` filter to override per-site.', 'msupply-commerce-engine' ); ?>
                    </p>
                    <table class="widefat striped" style="max-width:520px;margin-top:6px">
                        <thead>
                            <tr><th><?php esc_html_e( 'mSupply', 'msupply-commerce-engine' ); ?></th><th><?php esc_html_e( 'WooCommerce', 'msupply-commerce-engine' ); ?></th></tr>
                        </thead>
                        <tbody>
                            <?php foreach ( \MSCE\Orders\OrderStatusSync::DEFAULT_STATUS_MAP as $m => $w ) : ?>
                                <tr><td><code><?php echo esc_html( $m ); ?></code></td><td><?php echo esc_html( $w ); ?></td></tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </td>
            </tr>
        </table>
        <?php
    }

    public function render_after_form( array $values ) {
        $recent = OrderSubmissionLogger::recent( 30 );
        ?>
        <h2 class="msce-section-title"><?php esc_html_e( 'Recent submission log', 'msupply-commerce-engine' ); ?></h2>
        <p class="msce-subtitle"><?php esc_html_e( 'One row per API step. Pre-payment steps may be present without a WC order ID — they happen before the order is saved.', 'msupply-commerce-engine' ); ?></p>
        <table class="widefat striped">
            <thead>
                <tr>
                    <th><?php esc_html_e( 'Time', 'msupply-commerce-engine' ); ?></th>
                    <th><?php esc_html_e( 'WC order', 'msupply-commerce-engine' ); ?></th>
                    <th><?php esc_html_e( 'Step', 'msupply-commerce-engine' ); ?></th>
                    <th><?php esc_html_e( 'Status', 'msupply-commerce-engine' ); ?></th>
                    <th><?php esc_html_e( 'Cart ID', 'msupply-commerce-engine' ); ?></th>
                    <th><?php esc_html_e( 'mSupply order #', 'msupply-commerce-engine' ); ?></th>
                    <th><?php esc_html_e( 'API ms', 'msupply-commerce-engine' ); ?></th>
                    <th><?php esc_html_e( 'Error / Transaction', 'msupply-commerce-engine' ); ?></th>
                </tr>
            </thead>
            <tbody>
                <?php if ( empty( $recent ) ) : ?>
                    <tr><td colspan="8"><?php esc_html_e( 'No submissions yet.', 'msupply-commerce-engine' ); ?></td></tr>
                <?php else : foreach ( $recent as $r ) :
                    $status_class = $r['status'] === 'success'        ? 'pass'
                                  : ( $r['status'] === 'address_invalid' ? 'warn' : 'fail' );
                    ?>
                    <tr>
                        <td><?php echo esc_html( $r['created_at'] ); ?></td>
                        <td><?php echo $r['wc_order_id'] ? '<a href="' . esc_url( admin_url( 'post.php?post=' . (int) $r['wc_order_id'] . '&action=edit' ) ) . '">#' . (int) $r['wc_order_id'] . '</a>' : '—'; ?></td>
                        <td><code><?php echo esc_html( $r['step'] ); ?></code></td>
                        <td><span class="msce-status msce-status-<?php echo esc_attr( $status_class ); ?>"><?php echo esc_html( strtoupper( $r['status'] ) ); ?></span></td>
                        <td><?php echo $r['msupply_cart_id'] ? esc_html( $r['msupply_cart_id'] ) : '—'; ?></td>
                        <td><?php echo $r['msupply_order_number'] ? '<strong>' . esc_html( $r['msupply_order_number'] ) . '</strong>' : '—'; ?></td>
                        <td><?php echo $r['duration_ms'] !== null ? esc_html( $r['duration_ms'] ) : '—'; ?></td>
                        <td>
                            <?php if ( ! empty( $r['error_message'] ) ) : ?>
                                <code class="msce-error" style="display:block;max-width:520px;word-break:break-word"><?php echo esc_html( $r['error_message'] ); ?></code>
                            <?php elseif ( ! empty( $r['transaction_id'] ) ) : ?>
                                <code class="msce-muted" style="font-size:11px"><?php echo esc_html( $r['transaction_id'] ); ?></code>
                            <?php else : ?>—<?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; endif; ?>
            </tbody>
        </table>
        <?php
    }
}
