<?php
/**
 * @package MSCE
 */

namespace MSCE\Admin\Settings\Tabs;

use MSCE\Admin\Settings\AbstractTab;
use MSCE\Admin\Settings\ShippingMethodsAjax;
use MSCE\Orders\ShippingMethodsManager;

defined( 'ABSPATH' ) || exit;

/**
 * Settings → Shipping tab.
 *
 * One section: an admin-toggleable list of every shipping method mSupply
 * exposed via /orders/getshippingmethods. Customer-facing rendering at
 * checkout / PDP reads from the same table.
 *
 * No persisted settings of its own — the underlying data lives in the
 * msce_shipping_methods table — so sanitize() is a no-op and the form is
 * AJAX-driven (sync button + per-row toggle).
 */
final class ShippingTab extends AbstractTab {

    public function slug() { return 'shipping'; }
    public function label() { return __( 'Shipping', 'msupply-commerce-engine' ); }
    public function option_key() { return 'msce_settings_shipping'; }

    public function defaults() {
        return [
            'require_at_checkout' => 1,
        ];
    }

    public function sanitize( array $input ) {
        return [
            'require_at_checkout' => empty( $input['require_at_checkout'] ) ? 0 : 1,
        ];
    }

    public function render( array $values ) {
        ?>
        <h2><?php esc_html_e( 'Shipping methods', 'msupply-commerce-engine' ); ?></h2>
        <p class="msce-subtitle">
            <?php esc_html_e( 'Methods come from mSupply via /orders/getshippingmethods. Tick a row to make it selectable at checkout; the customer sees the service name only — the internal code is sent to mSupply when the order is placed.', 'msupply-commerce-engine' ); ?>
        </p>

        <table class="form-table">
            <tr>
                <th scope="row"><?php esc_html_e( 'Checkout requirement', 'msupply-commerce-engine' ); ?></th>
                <td>
                    <label>
                        <input type="checkbox" name="msce[require_at_checkout]" value="1" <?php checked( $values['require_at_checkout'], 1 ); ?>>
                        <?php esc_html_e( 'Customer must pick a shipping method before placing the order. The Place Order button stays disabled until one is selected.', 'msupply-commerce-engine' ); ?>
                    </label>
                </td>
            </tr>
        </table>
        <?php
    }

    public function render_after_form( array $values ) {
        $rows  = ShippingMethodsManager::get_all();
        $nonce = wp_create_nonce( ShippingMethodsAjax::NONCE_ACTION );
        ?>
        <div class="msce-card msce-shipping-card"
             data-sync-action="<?php echo esc_attr( ShippingMethodsAjax::ACTION_SYNC ); ?>"
             data-toggle-action="<?php echo esc_attr( ShippingMethodsAjax::ACTION_TOGGLE ); ?>"
             data-nonce="<?php echo esc_attr( $nonce ); ?>">
            <h2><?php esc_html_e( 'Sync from mSupply', 'msupply-commerce-engine' ); ?></h2>
            <p>
                <button type="button" class="button button-primary" id="msce-shipping-sync">
                    <?php esc_html_e( 'Fetch Shipping Methods', 'msupply-commerce-engine' ); ?>
                </button>
                <span id="msce-shipping-sync-spinner" class="spinner" style="float:none;visibility:hidden;margin-left:6px"></span>
                <span id="msce-shipping-sync-status" class="description" style="margin-left:8px"></span>
            </p>
            <p class="description">
                <?php esc_html_e( 'Pulls every shipping method mSupply currently exposes for your account. New rows default to disabled — flip the toggle to make a service selectable at checkout.', 'msupply-commerce-engine' ); ?>
            </p>
        </div>

        <h2 class="msce-section-title"><?php esc_html_e( 'All shipping methods', 'msupply-commerce-engine' ); ?></h2>
        <table class="widefat striped msce-shipping-grid"
               data-toggle-action="<?php echo esc_attr( ShippingMethodsAjax::ACTION_TOGGLE ); ?>"
               data-nonce="<?php echo esc_attr( $nonce ); ?>">
            <thead>
                <tr>
                    <th style="width:60px"><?php esc_html_e( 'ID', 'msupply-commerce-engine' ); ?></th>
                    <th style="width:90px"><?php esc_html_e( 'Carrier', 'msupply-commerce-engine' ); ?></th>
                    <th><?php esc_html_e( 'Service name', 'msupply-commerce-engine' ); ?></th>
                    <th><?php esc_html_e( 'Code (internal)', 'msupply-commerce-engine' ); ?></th>
                    <th><?php esc_html_e( 'Last synced', 'msupply-commerce-engine' ); ?></th>
                    <th style="width:120px"><?php esc_html_e( 'Enabled', 'msupply-commerce-engine' ); ?></th>
                </tr>
            </thead>
            <tbody>
                <?php if ( empty( $rows ) ) : ?>
                    <tr><td colspan="6"><?php esc_html_e( 'No shipping methods stored yet — click "Fetch Shipping Methods" to pull them from mSupply.', 'msupply-commerce-engine' ); ?></td></tr>
                <?php else : foreach ( $rows as $row ) : ?>
                    <tr data-method-id="<?php echo esc_attr( (int) $row['method_id'] ); ?>">
                        <td><strong><?php echo esc_html( (int) $row['method_id'] ); ?></strong></td>
                        <td><?php echo esc_html( $row['carrier'] ?: '—' ); ?></td>
                        <td><?php echo esc_html( $row['service_name'] ?: '—' ); ?></td>
                        <td><code><?php echo esc_html( $row['service_code'] ?: '—' ); ?></code></td>
                        <td class="msce-muted"><?php echo esc_html( $row['last_synced'] ); ?></td>
                        <td>
                            <label class="msce-toggle">
                                <input type="checkbox" class="msce-shipping-enabled" <?php checked( (int) $row['enabled'], 1 ); ?>>
                                <span><?php echo (int) $row['enabled'] === 1 ? esc_html__( 'Enabled', 'msupply-commerce-engine' ) : esc_html__( 'Disabled', 'msupply-commerce-engine' ); ?></span>
                            </label>
                        </td>
                    </tr>
                <?php endforeach; endif; ?>
            </tbody>
        </table>
        <?php
    }
}
