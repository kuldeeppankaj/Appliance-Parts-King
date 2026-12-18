<?php
/**
 * @package MSCE
 */

namespace MSCE\Admin\Settings\Tabs;

use MSCE\Admin\Settings\AbstractTab;

defined( 'ABSPATH' ) || exit;

final class GeneralTab extends AbstractTab {

    public function slug() { return 'general'; }
    public function label() { return __( 'General', 'msupply-commerce-engine' ); }
    public function option_key() { return 'msce_settings_general'; }

    public function defaults() {
        return [
            'plugin_enabled' => 1,
            'debug_mode'     => 0,
            'admin_email'    => get_option( 'admin_email' ),
            // Moved here from the removed "WooCommerce Mapping" tab. The storefront
            // shows the shared placeholder image when a part has no usable image URL.
            'use_placeholder_for_products' => 1,
        ];
    }

    public function sanitize( array $input ) {
        return [
            'plugin_enabled' => empty( $input['plugin_enabled'] ) ? 0 : 1,
            'debug_mode'     => empty( $input['debug_mode'] ) ? 0 : 1,
            'admin_email'    => sanitize_email( isset( $input['admin_email'] ) ? $input['admin_email'] : '' ),
            'use_placeholder_for_products' => empty( $input['use_placeholder_for_products'] ) ? 0 : 1,
        ];
    }

    public function render( array $values ) {
        ?>
        <table class="form-table">
            <tr>
                <th scope="row"><?php esc_html_e( 'Plugin enabled', 'msupply-commerce-engine' ); ?></th>
                <td>
                    <label>
                        <input type="checkbox" name="msce[plugin_enabled]" value="1" <?php checked( $values['plugin_enabled'], 1 ); ?>>
                        <?php esc_html_e( 'Allow background workers and API calls to run.', 'msupply-commerce-engine' ); ?>
                    </label>
                </td>
            </tr>
            <tr>
                <th scope="row"><?php esc_html_e( 'Debug mode', 'msupply-commerce-engine' ); ?></th>
                <td>
                    <label>
                        <input type="checkbox" name="msce[debug_mode]" value="1" <?php checked( $values['debug_mode'], 1 ); ?>>
                        <?php esc_html_e( 'Verbose logging to api_logs and PHP error_log.', 'msupply-commerce-engine' ); ?>
                    </label>
                </td>
            </tr>
            <tr>
                <th scope="row"><label for="msce-admin-email"><?php esc_html_e( 'Notifications email', 'msupply-commerce-engine' ); ?></label></th>
                <td>
                    <input id="msce-admin-email" type="email" class="regular-text" name="msce[admin_email]" value="<?php echo esc_attr( $values['admin_email'] ); ?>">
                    <p class="description"><?php esc_html_e( 'Where critical alerts (auth failures, queue stalls) are sent.', 'msupply-commerce-engine' ); ?></p>
                </td>
            </tr>
            <tr>
                <th scope="row"><?php esc_html_e( 'Product images', 'msupply-commerce-engine' ); ?></th>
                <td>
                    <label>
                        <input type="checkbox" name="msce[use_placeholder_for_products]" value="1" <?php checked( $values['use_placeholder_for_products'], 1 ); ?>>
                        <?php esc_html_e( 'Show the shared placeholder image when a part has no usable image URL.', 'msupply-commerce-engine' ); ?>
                    </label>
                </td>
            </tr>
        </table>
        <?php
    }
}
