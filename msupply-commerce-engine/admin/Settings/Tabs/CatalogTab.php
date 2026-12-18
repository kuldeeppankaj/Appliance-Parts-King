<?php
/**
 * @package MSCE
 */

namespace MSCE\Admin\Settings\Tabs;

use MSCE\Admin\Settings\AbstractTab;
use MSCE\Catalog\CatalogBuilder;
use MSCE\Catalog\CatalogModule;

defined( 'ABSPATH' ) || exit;

/**
 * Catalogue: status of the custom catalogue tables and the rebuild control.
 */
final class CatalogTab extends AbstractTab {

    public function slug() { return 'catalog'; }
    public function label() { return __( 'Catalogue', 'msupply-commerce-engine' ); }
    public function option_key() { return CatalogBuilder::SETTINGS_OPTION; }

    public function defaults() {
        return CatalogBuilder::defaults();
    }

    public function sanitize( array $input ) {
        $brand = sanitize_title( (string) ( $input['brand_base'] ?? 'brand' ) );
        return [
            'auto_build'         => empty( $input['auto_build'] ) ? 0 : 1,
            'batch_size'         => max( 200, min( 10000, (int) ( $input['batch_size'] ?? 2000 ) ) ),
            'storefront_enabled' => empty( $input['storefront_enabled'] ) ? 0 : 1,
            'brand_base'         => $brand !== '' ? $brand : 'brand',
            'cache_ttl'           => max( 0, min( 3600, (int) ( $input['cache_ttl'] ?? 600 ) ) ),
            'query_timeout_ms'    => max( 0, min( 60000, (int) ( $input['query_timeout_ms'] ?? 5000 ) ) ),
            'edge_cache'          => empty( $input['edge_cache'] ) ? 0 : 1,
            'edge_ttl'            => max( 60, min( 86400, (int) ( $input['edge_ttl'] ?? 900 ) ) ),
            'edge_cache_products' => empty( $input['edge_cache_products'] ) ? 0 : 1,
        ];
    }

    public function render( array $values ) {
        ?>
        <h2><?php esc_html_e( 'Catalogue settings', 'msupply-commerce-engine' ); ?></h2>
        <p class="description"><?php esc_html_e( 'The catalogue tables are built from msce_parts (the price file). They hold products, categories, brands and the links between them, and replace the WooCommerce product data for mSupply parts.', 'msupply-commerce-engine' ); ?></p>
        <table class="form-table">
            <tr>
                <th scope="row"><?php esc_html_e( 'Automatic rebuild', 'msupply-commerce-engine' ); ?></th>
                <td>
                    <label>
                        <input type="checkbox" name="msce[auto_build]" value="1" <?php checked( $values['auto_build'], 1 ); ?>>
                        <?php esc_html_e( 'Rebuild the catalogue automatically after a price-file import completes.', 'msupply-commerce-engine' ); ?>
                    </label>
                </td>
            </tr>
            <tr>
                <th scope="row"><?php esc_html_e( 'Storefront', 'msupply-commerce-engine' ); ?></th>
                <td>
                    <label>
                        <input type="checkbox" name="msce[storefront_enabled]" value="1" <?php checked( $values['storefront_enabled'], 1 ); ?>>
                        <?php esc_html_e( 'Serve the shop, product-category and brand pages from the catalogue tables (same URLs). Build the catalogue first. When off, WooCommerce serves these pages as before.', 'msupply-commerce-engine' ); ?>
                    </label>
                </td>
            </tr>
            <tr>
                <th scope="row"><label for="msce-brand-base"><?php esc_html_e( 'Brand URL base', 'msupply-commerce-engine' ); ?></label></th>
                <td>
                    <input id="msce-brand-base" type="text" class="regular-text" name="msce[brand_base]" value="<?php echo esc_attr( $values['brand_base'] ); ?>">
                    <p class="description"><?php esc_html_e( 'Brand pages live at /<base>/<brand>/. Use the same base your WooCommerce brand pages had (default "brand"). The category base is taken from Settings → Permalinks.', 'msupply-commerce-engine' ); ?></p>
                </td>
            </tr>
            <tr>
                <th scope="row"><label for="msce-cache-ttl"><?php esc_html_e( 'Object cache (seconds)', 'msupply-commerce-engine' ); ?></label></th>
                <td>
                    <input id="msce-cache-ttl" type="number" min="0" max="3600" name="msce[cache_ttl]" value="<?php echo esc_attr( $values['cache_ttl'] ); ?>">
                    <p class="description"><?php esc_html_e( 'How long page lists, category / brand lookups and product rows stay in Redis (0 = off, max 3600). Used only when a persistent object cache is active. A catalogue rebuild replaces everything at once. Live stock, price and cart are never cached here.', 'msupply-commerce-engine' ); ?></p>
                </td>
            </tr>
            <tr>
                <th scope="row"><label for="msce-qtimeout"><?php esc_html_e( 'Query time limit (ms)', 'msupply-commerce-engine' ); ?></label></th>
                <td>
                    <input id="msce-qtimeout" type="number" min="0" max="60000" name="msce[query_timeout_ms]" value="<?php echo esc_attr( $values['query_timeout_ms'] ); ?>">
                    <p class="description"><?php esc_html_e( 'A catalogue page or search query slower than this is stopped by MySQL and the visitor gets a "busy, try again" page (503, not cached) instead of piling up load. 0 = off. Needs MySQL 5.7.8+ (ignored by MariaDB).', 'msupply-commerce-engine' ); ?></p>
                </td>
            </tr>
            <tr>
                <th scope="row"><?php esc_html_e( 'Cloudflare cache headers', 'msupply-commerce-engine' ); ?></th>
                <td>
                    <label><input type="checkbox" name="msce[edge_cache]" value="1" <?php checked( $values['edge_cache'], 1 ); ?>> <?php esc_html_e( 'Let Cloudflare keep anonymous shop / category / brand pages', 'msupply-commerce-engine' ); ?></label>
                    &nbsp; <label><?php esc_html_e( 'for', 'msupply-commerce-engine' ); ?> <input type="number" min="60" max="86400" style="width:90px" name="msce[edge_ttl]" value="<?php echo esc_attr( $values['edge_ttl'] ); ?>"> <?php esc_html_e( 'seconds', 'msupply-commerce-engine' ); ?></label><br>
                    <label><input type="checkbox" name="msce[edge_cache_products]" value="1" <?php checked( $values['edge_cache_products'], 1 ); ?>> <?php esc_html_e( 'Also product pages (not recommended: they hold an add-to-cart nonce and live stock)', 'msupply-commerce-engine' ); ?></label>
                    <p class="description"><?php esc_html_e( 'Off by default. Create the Cloudflare cache rule first (see _audit/cloudflare-rules.md). Never sent to logged-in users or visitors with a cart. Stock on cached pages can be up to this many seconds old.', 'msupply-commerce-engine' ); ?></p>
                </td>
            </tr>
            <tr>
                <th scope="row"><label for="msce-cat-batch"><?php esc_html_e( 'Batch size', 'msupply-commerce-engine' ); ?></label></th>
                <td>
                    <input id="msce-cat-batch" type="number" min="200" max="10000" name="msce[batch_size]" value="<?php echo esc_attr( $values['batch_size'] ); ?>">
                    <p class="description"><?php esc_html_e( 'Parts processed per batch (200 - 10,000). Lower it on a slow server.', 'msupply-commerce-engine' ); ?></p>
                </td>
            </tr>
        </table>
        <?php
    }

    public function render_after_form( array $values ) {
        $state  = CatalogBuilder::state();
        $counts = get_transient( 'msce_catalog_counts' );
        if ( ! is_array( $counts ) ) {
            $counts = CatalogBuilder::counts();
            set_transient( 'msce_catalog_counts', $counts, 60 );
        }
        $running = $state['status'] === 'running';
        ?>
        <h2 class="msce-section-title"><?php esc_html_e( 'Catalogue status', 'msupply-commerce-engine' ); ?></h2>
        <table class="widefat striped" style="max-width:640px">
            <tbody>
                <tr><th><?php esc_html_e( 'Build', 'msupply-commerce-engine' ); ?></th>
                    <td><?php echo esc_html( strtoupper( $state['status'] ) ); ?>
                        <?php if ( $running ) : ?>
                            — <?php echo esc_html( number_format_i18n( (int) $state['processed'] ) ); ?> / <?php echo esc_html( number_format_i18n( (int) $state['total'] ) ); ?>
                            <?php esc_html_e( 'parts', 'msupply-commerce-engine' ); ?>
                        <?php endif; ?>
                        <?php if ( $state['error'] !== '' ) : ?><br><span class="msce-error"><?php echo esc_html( $state['error'] ); ?></span><?php endif; ?></td></tr>
                <tr><th><?php esc_html_e( 'Shop pages', 'msupply-commerce-engine' ); ?></th>
                    <td><?php if ( \MSCE\Storefront\StorefrontModule::enabled() ) : ?>
                        <strong style="color:#00a32a"><?php esc_html_e( 'ON - shop, categories, brands and product pages are served from the catalogue', 'msupply-commerce-engine' ); ?></strong>
                        <?php else : ?>
                        <strong style="color:#b32d2e"><?php esc_html_e( 'OFF - tick "Serve the shop..." above and click Save, otherwise the shop stays empty', 'msupply-commerce-engine' ); ?></strong>
                        <?php endif; ?></td></tr>
                <tr><th><?php esc_html_e( 'Last finished', 'msupply-commerce-engine' ); ?></th><td><?php echo esc_html( $state['finished_at'] ?: '—' ); ?></td></tr>
                <tr><th><?php esc_html_e( 'Parts in msce_parts', 'msupply-commerce-engine' ); ?></th><td><?php echo esc_html( number_format_i18n( $counts['parts'] ) ); ?></td></tr>
                <tr><th><?php esc_html_e( 'Catalogue products', 'msupply-commerce-engine' ); ?></th><td><?php echo esc_html( number_format_i18n( $counts['products'] ) ); ?> (<?php echo esc_html( number_format_i18n( $counts['in_stock'] ) ); ?> <?php esc_html_e( 'in stock', 'msupply-commerce-engine' ); ?>)</td></tr>
                <tr><th><?php esc_html_e( 'Categories', 'msupply-commerce-engine' ); ?></th><td><?php echo esc_html( number_format_i18n( $counts['categories'] ) ); ?></td></tr>
                <tr><th><?php esc_html_e( 'Brands', 'msupply-commerce-engine' ); ?></th><td><?php echo esc_html( number_format_i18n( $counts['brands'] ) ); ?></td></tr>
                <tr><th><?php esc_html_e( 'Without category / brand', 'msupply-commerce-engine' ); ?></th><td><?php echo esc_html( number_format_i18n( $counts['no_category'] ) ); ?> / <?php echo esc_html( number_format_i18n( $counts['no_brand'] ) ); ?></td></tr>
            </tbody>
        </table>

        <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-top:16px">
            <?php wp_nonce_field( CatalogModule::ACTION_REBUILD ); ?>
            <input type="hidden" name="action" value="<?php echo esc_attr( CatalogModule::ACTION_REBUILD ); ?>">
            <p>
                <button type="submit" class="button button-primary"><?php echo $running ? esc_html__( 'Restart rebuild', 'msupply-commerce-engine' ) : esc_html__( 'Rebuild catalogue now', 'msupply-commerce-engine' ); ?></button>
                <?php if ( $running ) : ?><input type="hidden" name="force" value="1"><?php endif; ?>
            </p>
            <p class="description"><?php esc_html_e( 'The build runs in small batches while this page is open (keep the tab open until it says Completed). It only reads msce_parts and never touches WooCommerce. For the fastest build run: wp msce catalog build', 'msupply-commerce-engine' ); ?></p>
        </form>

        <div id="msce-build-box" style="max-width:640px;margin-top:12px;<?php echo $running ? '' : 'display:none'; ?>">
            <progress id="msce-build-bar" max="100" value="<?php echo (int) ( $state['total'] > 0 ? min( 100, floor( 100 * (int) $state['processed'] / (int) $state['total'] ) ) : 0 ); ?>" style="width:100%;height:18px"></progress>
            <p id="msce-build-text" class="description"></p>
        </div>
        <?php if ( $running ) : ?>
        <script>
        (function () {
            var url = <?php echo wp_json_encode( admin_url( 'admin-ajax.php' ) ); ?>;
            var nonce = <?php echo wp_json_encode( wp_create_nonce( CatalogModule::ACTION_TICK ) ); ?>;
            var action = <?php echo wp_json_encode( CatalogModule::ACTION_TICK ); ?>;
            var bar = document.getElementById('msce-build-bar');
            var text = document.getElementById('msce-build-text');
            var fails = 0;
            function nf(n) { return Number(n).toLocaleString(); }
            function step() {
                var body = new URLSearchParams();
                body.set('action', action);
                body.set('nonce', nonce);
                fetch(url, { method: 'POST', credentials: 'same-origin', body: body })
                    .then(function (r) { return r.json(); })
                    .then(function (j) {
                        if (!j || !j.success) { throw new Error((j && j.data && j.data.message) || 'Request refused'); }
                        fails = 0;
                        var d = j.data;
                        bar.value = d.percent;
                        text.textContent = d.status === 'running'
                            ? 'Building... ' + nf(d.processed) + ' / ' + nf(d.total) + ' parts (' + d.percent + '%). Keep this page open.'
                            : (d.status === 'completed' ? 'Completed. Reloading...' : 'Stopped: ' + (d.error || d.status));
                        if (d.status === 'running') { setTimeout(step, 300); }
                        else { setTimeout(function () { window.location.reload(); }, 800); }
                    })
                    .catch(function (e) {
                        fails++;
                        text.textContent = 'Connection problem (' + e.message + '). Retrying...';
                        if (fails < 6) { setTimeout(step, 4000); }
                        else { text.textContent = 'Stopped after repeated errors. Reload the page to continue, or run: wp msce catalog build'; }
                    });
            }
            text.textContent = 'Starting...';
            step();
        })();
        </script>
        <?php endif; ?>
        <?php
    }
}
