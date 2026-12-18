<?php
/**
 * @package MSCE
 */

namespace MSCE\Admin\Settings\Tabs;

use MSCE\Admin\Settings\AbstractTab;

defined( 'ABSPATH' ) || exit;

final class MappingTab extends AbstractTab {

    public function slug() { return 'mapping'; }
    public function label() { return __( 'WooCommerce Mapping', 'msupply-commerce-engine' ); }
    public function option_key() { return 'msce_settings_mapping'; }

    public function defaults() {
        return [
            'identifier_field'             => 'sku',
            'default_status'               => 'publish',
            'sync_stock'                   => 1,
            'sync_price'                   => 1,
            'manage_stock'                 => 1,
            'sync_product_images'          => 1,
            'use_placeholder_for_products' => 1,
            'auto_wc_sync_after_brands'    => 1,
        ];
    }

    public function sanitize( array $input ) {
        return [
            'identifier_field'             => in_array( ( $input['identifier_field'] ?? 'sku' ), [ 'sku', 'supplier_sku', 'gtin' ], true ) ? $input['identifier_field'] : 'sku',
            'default_status'               => in_array( ( $input['default_status'] ?? 'publish' ), [ 'draft', 'pending', 'publish' ], true ) ? $input['default_status'] : 'publish',
            'sync_stock'                   => empty( $input['sync_stock'] ) ? 0 : 1,
            'sync_price'                   => empty( $input['sync_price'] ) ? 0 : 1,
            'manage_stock'                 => empty( $input['manage_stock'] ) ? 0 : 1,
            'sync_product_images'          => empty( $input['sync_product_images'] ) ? 0 : 1,
            'use_placeholder_for_products' => empty( $input['use_placeholder_for_products'] ) ? 0 : 1,
            'auto_wc_sync_after_brands'    => empty( $input['auto_wc_sync_after_brands'] ) ? 0 : 1,
        ];
    }

    public function render( array $values ) {
        ?>
        <table class="form-table">
            <tr>
                <th scope="row"><label for="msce-identifier"><?php esc_html_e( 'Match products by', 'msupply-commerce-engine' ); ?></label></th>
                <td>
                    <select id="msce-identifier" name="msce[identifier_field]">
                        <option value="sku" <?php selected( $values['identifier_field'], 'sku' ); ?>>SKU</option>
                        <option value="supplier_sku" <?php selected( $values['identifier_field'], 'supplier_sku' ); ?>>Supplier SKU</option>
                        <option value="gtin" <?php selected( $values['identifier_field'], 'gtin' ); ?>>GTIN</option>
                    </select>
                </td>
            </tr>
            <tr>
                <th scope="row"><label for="msce-default-status"><?php esc_html_e( 'New product status', 'msupply-commerce-engine' ); ?></label></th>
                <td>
                    <select id="msce-default-status" name="msce[default_status]">
                        <option value="draft" <?php selected( $values['default_status'], 'draft' ); ?>>Draft</option>
                        <option value="pending" <?php selected( $values['default_status'], 'pending' ); ?>>Pending</option>
                        <option value="publish" <?php selected( $values['default_status'], 'publish' ); ?>>Publish</option>
                    </select>
                </td>
            </tr>
            <tr>
                <th scope="row"><?php esc_html_e( 'Inventory sync', 'msupply-commerce-engine' ); ?></th>
                <td>
                    <label><input type="checkbox" name="msce[sync_stock]" value="1" <?php checked( $values['sync_stock'], 1 ); ?>> <?php esc_html_e( 'Push stock quantity to WooCommerce', 'msupply-commerce-engine' ); ?></label><br>
                    <label><input type="checkbox" name="msce[manage_stock]" value="1" <?php checked( $values['manage_stock'], 1 ); ?>> <?php esc_html_e( 'Enable manage_stock on synced products', 'msupply-commerce-engine' ); ?></label>
                </td>
            </tr>
            <tr>
                <th scope="row"><?php esc_html_e( 'Price sync', 'msupply-commerce-engine' ); ?></th>
                <td>
                    <label><input type="checkbox" name="msce[sync_price]" value="1" <?php checked( $values['sync_price'], 1 ); ?>> <?php esc_html_e( 'Push prices to WooCommerce on import', 'msupply-commerce-engine' ); ?></label>
                </td>
            </tr>
            <tr>
                <th scope="row"><?php esc_html_e( 'Product images', 'msupply-commerce-engine' ); ?></th>
                <td>
                    <label><input type="checkbox" name="msce[sync_product_images]" value="1" <?php checked( $values['sync_product_images'], 1 ); ?>> <?php esc_html_e( 'Download the URL field as the WooCommerce featured image during sync (dedupes by source URL + content hash).', 'msupply-commerce-engine' ); ?></label><br>
                    <label><input type="checkbox" name="msce[use_placeholder_for_products]" value="1" <?php checked( $values['use_placeholder_for_products'], 1 ); ?>> <?php esc_html_e( 'Assign the shared placeholder image when a product URL is empty, returns an error, or fails the size/mime check (prevents empty image uploads).', 'msupply-commerce-engine' ); ?></label>
                </td>
            </tr>
            <tr>
                <th scope="row"><?php esc_html_e( 'Automation', 'msupply-commerce-engine' ); ?></th>
                <td>
                    <label><input type="checkbox" name="msce[auto_wc_sync_after_brands]" value="1" <?php checked( $values['auto_wc_sync_after_brands'], 1 ); ?>> <?php esc_html_e( 'Run WooCommerce product sync automatically after brand sync completes (completes the upload → brands → products chain).', 'msupply-commerce-engine' ); ?></label>
                </td>
            </tr>
        </table>
        <?php
    }
}
