<?php
/**
 * @package MSCE
 */

namespace MSCE\Admin\Settings\Tabs;

use MSCE\Admin\Settings\AbstractTab;
use MSCE\Brands\BrandAliasManager;
use MSCE\Brands\BrandImporter;
use MSCE\Catalog\CatalogModule;
use MSCE\Database\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * Brand settings.
 *
 * Brands are no longer created as WooCommerce terms. This tab keeps the brand
 * ALIAS table (supplier MAKE code => canonical brand name) and the batch size
 * used when the catalogue brand table is built from msce_parts.
 */
final class BrandsTab extends AbstractTab {

    /** Brands processed per tick when the catalogue brand table is built. */
    const DEFAULT_BATCH = 10;

    public function slug() { return 'brands'; }
    public function label() { return __( 'Brands', 'msupply-commerce-engine' ); }
    public function option_key() { return 'msce_settings_brands'; }

    public function defaults() {
        return [
            'aliases'    => BrandAliasManager::format_textarea( BrandAliasManager::DEFAULT_ALIASES ),
            'batch_size' => self::DEFAULT_BATCH,
        ];
    }

    public function sanitize( array $input ) {
        $aliases_raw = isset( $input['aliases'] ) ? (string) $input['aliases'] : '';
        $aliases     = BrandAliasManager::parse_textarea( $aliases_raw );

        return [
            'aliases'    => BrandAliasManager::format_textarea( $aliases ),
            'batch_size' => max( 5, min( 500, (int) ( $input['batch_size'] ?? self::DEFAULT_BATCH ) ) ),
        ];
    }

    public function render( array $values ) {
        $unique_makes = BrandImporter::count_unique_makes();
        ?>
        <h2><?php esc_html_e( 'Brand settings', 'msupply-commerce-engine' ); ?></h2>
        <p class="description"><?php esc_html_e( 'Brands come straight from the MAKE column of the price file (msce_parts). They are no longer created as WooCommerce brand terms.', 'msupply-commerce-engine' ); ?></p>
        <table class="form-table">
            <tr>
                <th scope="row"><label for="msce-brands-aliases"><?php esc_html_e( 'Alias mapping', 'msupply-commerce-engine' ); ?></label></th>
                <td>
                    <textarea id="msce-brands-aliases" class="large-text code" rows="6" name="msce[aliases]" placeholder="L-G = LG&#10;WCI = Whirlpool&#10;SMS = Samsung"><?php echo esc_textarea( $values['aliases'] ); ?></textarea>
                    <p class="description"><?php esc_html_e( 'One alias per line as MAKE_CODE = Canonical Name. Supplier MAKE values are normalised through this table before they are used as the brand name.', 'msupply-commerce-engine' ); ?></p>
                </td>
            </tr>
            <tr>
                <th scope="row"><label for="msce-brands-batch-size"><?php esc_html_e( 'Batch size', 'msupply-commerce-engine' ); ?></label></th>
                <td>
                    <input id="msce-brands-batch-size" type="number" min="5" max="500" name="msce[batch_size]" value="<?php echo esc_attr( $values['batch_size'] ); ?>">
                    <p class="description"><?php esc_html_e( 'Brands processed per worker tick. Lower this if your host is slow.', 'msupply-commerce-engine' ); ?></p>
                </td>
            </tr>
        </table>
        <p class="description">
            <?php printf(
                /* translators: %s: count */
                esc_html__( 'Currently %s unique MAKE value(s) staged in msce_parts.', 'msupply-commerce-engine' ),
                '<strong>' . esc_html( number_format_i18n( $unique_makes ) ) . '</strong>'
            ); ?>
        </p>
        <?php
    }

    /** Brand logos: stored in the catalogue brand table (no WooCommerce brand terms). */
    public function render_after_form( array $values ) {
        global $wpdb;
        $table = Schema::table_name( 'cat_brands' );
        $per   = 50;
        $q     = isset( $_GET['brand_q'] ) ? sanitize_text_field( wp_unslash( $_GET['brand_q'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $page  = isset( $_GET['brand_page'] ) ? max( 1, (int) $_GET['brand_page'] ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $where = $q !== '' ? $wpdb->prepare( 'WHERE name LIKE %s', '%' . $wpdb->esc_like( $q ) . '%' ) : '';
        $total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} {$where}" );
        $rows  = $wpdb->get_results( $wpdb->prepare( "SELECT id, name, slug, logo_url, product_count FROM {$table} {$where} ORDER BY name ASC LIMIT %d OFFSET %d", $per, ( $page - 1 ) * $per ), ARRAY_A ) ?: [];
        $pages = max( 1, (int) ceil( $total / $per ) );
        $base  = add_query_arg( [ 'page' => 'msce-settings', 'tab' => 'brands', 'brand_q' => $q ], admin_url( 'admin.php' ) );
        ?>
        <h2 class="msce-section-title" style="margin-top:24px"><?php esc_html_e( 'Brand logos', 'msupply-commerce-engine' ); ?></h2>
        <p class="description"><?php esc_html_e( 'Brands are created from the price file when the catalogue is built. Paste the image URL of each brand logo (upload it under Media, then copy its URL). Brands without a logo use the default placeholder.', 'msupply-commerce-engine' ); ?></p>

        <form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>" style="margin:8px 0">
            <input type="hidden" name="page" value="msce-settings">
            <input type="hidden" name="tab" value="brands">
            <input type="search" name="brand_q" value="<?php echo esc_attr( $q ); ?>" placeholder="<?php esc_attr_e( 'Search brands', 'msupply-commerce-engine' ); ?>">
            <button type="submit" class="button"><?php esc_html_e( 'Search', 'msupply-commerce-engine' ); ?></button>
        </form>

        <?php if ( empty( $rows ) ) : ?>
            <p><?php esc_html_e( 'No brands yet. Build the catalogue first (Catalogue tab).', 'msupply-commerce-engine' ); ?></p>
        <?php else : ?>
            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                <?php wp_nonce_field( CatalogModule::ACTION_LOGOS ); ?>
                <input type="hidden" name="action" value="<?php echo esc_attr( CatalogModule::ACTION_LOGOS ); ?>">
                <table class="widefat striped">
                    <thead><tr>
                        <th><?php esc_html_e( 'Brand', 'msupply-commerce-engine' ); ?></th>
                        <th><?php esc_html_e( 'Products', 'msupply-commerce-engine' ); ?></th>
                        <th><?php esc_html_e( 'Logo', 'msupply-commerce-engine' ); ?></th>
                        <th><?php esc_html_e( 'Logo URL', 'msupply-commerce-engine' ); ?></th>
                    </tr></thead>
                    <tbody>
                    <?php foreach ( $rows as $b ) : ?>
                        <tr>
                            <td><strong><?php echo esc_html( $b['name'] ); ?></strong><br><code><?php echo esc_html( $b['slug'] ); ?></code></td>
                            <td><?php echo esc_html( number_format_i18n( (int) $b['product_count'] ) ); ?></td>
                            <td style="width:70px"><?php if ( $b['logo_url'] !== '' ) : ?><img src="<?php echo esc_url( $b['logo_url'] ); ?>" alt="" style="max-width:60px;max-height:40px"><?php endif; ?></td>
                            <td><input type="url" class="large-text" name="logo[<?php echo (int) $b['id']; ?>]" value="<?php echo esc_attr( $b['logo_url'] ); ?>" placeholder="https://"></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                <p><button type="submit" class="button button-primary"><?php esc_html_e( 'Save logos', 'msupply-commerce-engine' ); ?></button></p>
            </form>
            <?php if ( $pages > 1 ) : ?>
                <p>
                    <?php for ( $i = 1; $i <= $pages; $i++ ) : ?>
                        <?php if ( $i === $page ) : ?><strong><?php echo (int) $i; ?></strong><?php else : ?><a href="<?php echo esc_url( add_query_arg( 'brand_page', $i, $base ) ); ?>"><?php echo (int) $i; ?></a><?php endif; ?>
                        &nbsp;
                    <?php endfor; ?>
                </p>
            <?php endif; ?>
        <?php endif; ?>
        <?php
    }
}
