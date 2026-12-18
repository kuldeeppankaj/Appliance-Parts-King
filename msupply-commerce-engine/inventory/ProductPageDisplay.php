<?php
/**
 * @package MSCE
 */

namespace MSCE\Inventory;

use MSCE\Orders\ShippingMethodsManager;

defined( 'ABSPATH' ) || exit;

/**
 * Renders a real-time inventory block on the WooCommerce single-product page
 * using the InventoryCache.
 *
 * Display sequence (top to bottom):
 *   - Stock status: "In stock — X available across N warehouses" / "Out of stock"
 *   - Discontinued notice (when isDiscontinued)
 *   - Drop-ship notice (when isDropShipOnly)
 *   - Hazmat / oversize badges
 *   - Per-warehouse breakdown (collapsible, admin-only)
 *
 * Performance: 1 DB row read on cache hit (no API call). On cache miss the
 * first PDP view per part pays one /parts/lookup call; everyone else in the
 * TTL window reads the row.
 */
final class ProductPageDisplay {

    /**
     * Inventory row fetched by preflight_sync() in this request, keyed "sku|make".
     *
     * @var array<string,array|null>
     */
    private static $entries = [];

    public function register() {
        if ( ! InventoryValidator::is_enabled() ) {
            return;
        }

        // CRITICAL: sync stock BEFORE WC builds the product object.
        //
        // WooCommerce hooks `wc_setup_product_data` to `the_post`, which fires
        // when WP starts the post loop on the product page. That handler
        // constructs a WC_Product instance and caches its stock_quantity from
        // postmeta. If we sync `_stock` later (e.g. during
        // woocommerce_single_product_summary), the postmeta value updates but
        // the in-memory $product object still holds the old number — so the
        // add-to-cart form at priority 30 reads stale stock and the cart cap
        // is wrong.
        //
        // template_redirect fires AFTER the main query but BEFORE templates +
        // the_post run. Doing the API call + WC sync here means by the time
        // WC builds $product, postmeta is already correct.
        add_action( 'template_redirect', [ $this, 'preflight_sync' ] );

        // After the price (priority 10), before excerpt (priority 20). This
        // is the natural slot for stock info in WC's single-product template.
        add_action( 'woocommerce_single_product_summary', [ $this, 'render' ], 15 );

        // "Ships via" renders AFTER WC's product-meta block (priority 40
        // outputs SKU / Categories / Brands). Priority 45 lands it directly
        // below the brand taxonomy row, matching the design.
        add_action( 'woocommerce_single_product_summary', [ $this, 'render_ships_via' ], 45 );

        // Suppress WC's native "Availability: N in stock" string on the PDP so
        // the customer sees ONE counter — ours. Shop archive / category pages
        // are left alone (is_product() is false there), and admin order/edit
        // screens still get the real value because the filter only kicks in
        // on the front-end product page.
        add_filter( 'woocommerce_get_stock_html', [ $this, 'suppress_native_stock_html' ], 10, 2 );
    }

    /**
     * Runs before WC's the_post handler constructs $product. Pulls the
     * inventory cache row (re-hits the API on cache miss) and lets
     * InventoryCache::sync_row_to_wc() write the fresh values into
     * _stock / _stock_status / _manage_stock + dimensions postmeta.
     *
     * After this returns, any later render path that loads the WC product
     * will see the current values — including the global $product used by
     * WC's price block, stock html, add-to-cart form, and our own render().
     */
    public function preflight_sync() {
        if ( ! function_exists( 'is_product' ) || ! is_product() ) {
            return;
        }
        // Diagnostic lines below used to be written on EVERY product view; they are
        // now opt-in (define MSCE_DEBUG as true) so they don't flood the log.
        $debug      = defined( 'MSCE_DEBUG' ) && MSCE_DEBUG;
        $product_id = (int) get_queried_object_id();
        if ( $product_id <= 0 ) {
            if ( $debug ) {
                error_log( '[MSCE] preflight_sync fired but queried_object_id is 0 — cannot sync' );
            }
            return;
        }
        $sku = (string) get_post_meta( $product_id, '_sku', true );
        if ( $sku === '' ) {
            if ( $debug ) {
                error_log( '[MSCE] preflight_sync skipping product_id=' . $product_id . ' — no _sku postmeta' );
            }
            return;
        }
        if ( $debug ) {
            error_log( '[MSCE] preflight_sync running for product_id=' . $product_id . ' sku="' . $sku . '"' );
        }
        $make = $this->resolve_make( $product_id );

        // Admin-only force-refresh — add ?msce_refresh=1 to the PDP URL to
        // invalidate the cache row before the sync runs. Useful for verifying
        // the API → WC stock sync without waiting 12 h for the TTL to expire.
        $force_refresh = false;
        if ( isset( $_GET['msce_refresh'] )
             && function_exists( 'current_user_can' )
             && current_user_can( 'manage_woocommerce' )
        ) {
            InventoryCache::invalidate( $sku, $make );
            $force_refresh = true;
        }

        $cache = new InventoryCache();
        // get_or_fetch() invokes sync_row_to_wc() on both hit and miss — that
        // side-effect is what we came for. The returned row is remembered for this
        // request so render() doesn't read + sync (and, after a failure, call the
        // API) a second time. Diagnostics are stashed on InventoryCache for render()
        // to surface to admins.
        self::$entries[ $sku . '|' . $make ] = $cache->get_or_fetch( $sku, $make, $force_refresh );
    }

    /**
     * Filter callback — returns '' when we're rendering a single-product
     * front-end page so WC's native stock line disappears. Returns the
     * original html everywhere else.
     */
    public function suppress_native_stock_html( $html, $product ) {
        if ( ! is_admin() && function_exists( 'is_product' ) && is_product() ) {
            return '';
        }
        return $html;
    }

    public function render() {
        global $product;
        if ( ! ( $product instanceof \WC_Product ) ) {
            return;
        }
        $sku = (string) $product->get_sku();
        if ( $sku === '' ) {
            return;
        }
        $make = $this->resolve_make( (int) $product->get_id() );

        // Reuse what preflight_sync() already fetched + synced for this product in
        // this request (identical data); otherwise fall back to the normal lookup.
        $memo_key = $sku . '|' . $make;
        if ( array_key_exists( $memo_key, self::$entries ) ) {
            $entry = self::$entries[ $memo_key ];
        } else {
            $cache = new InventoryCache();
            $entry = $cache->get_or_fetch( $sku, $make );
        }

        $this->render_for( $sku, $make, $entry );
    }

    /**
     * The stock block for a part, without needing a WooCommerce product. Used by the
     * catalogue product page (which passes the inventory row it already fetched).
     *
     * @param string     $sku
     * @param string     $make  supplier brand code
     * @param array|null $entry inventory cache row; fetched through the cache when null
     */
    public function render_for( $sku, $make, $entry = null ) {
        $sku  = (string) $sku;
        $make = (string) $make;
        if ( $sku === '' ) {
            return;
        }
        if ( $entry === null ) {
            $entry = ( new InventoryCache() )->get_or_fetch( $sku, $make );
        }

        if ( ! is_array( $entry ) ) {
            // No cache and no API — fall back silently. The default WC stock
            // status from the price-file import still renders separately.
            return;
        }

        $total          = (int) ( $entry['total_warehouse_qty'] ?? 0 );
        $is_discontinued= ! empty( $entry['is_discontinued'] );
        $is_drop_ship   = ! empty( $entry['is_drop_ship_only'] );
        $is_hazmat      = ! empty( $entry['is_hazmat'] );
        $is_oversize    = ! empty( $entry['is_oversize'] );
        $warehouses     = isset( $entry['warehouses'] ) && is_array( $entry['warehouses'] ) ? $entry['warehouses'] : [];

        // Dimensions intentionally NOT rendered inline. sync_dimensions_to_wc()
        // has already written _length/_width/_height/_weight to WC postmeta, so
        // WooCommerce's native "Additional information" tab renders the same
        // data with the theme's own styling — no duplicate block needed.
        $with_stock     = array_values( array_filter( $warehouses, static function ( $w ) {
            return is_array( $w ) && (int) ( $w['quantityAvailable'] ?? 0 ) > 0;
        } ) );
        $stock_locations= count( $with_stock );

        $can_see_warehouses = function_exists( 'current_user_can' ) && current_user_can( 'manage_woocommerce' );
        ?>
        <div class="msce-inventory-block">
            <?php if ( $is_discontinued ) : ?>
                <div class="msce-notice msce-notice--discontinued">
                    <strong><?php esc_html_e( 'Discontinued', 'msupply-commerce-engine' ); ?>:</strong>
                    <?php esc_html_e( 'This part has been discontinued by the manufacturer and will not be restocked.', 'msupply-commerce-engine' ); ?>
                </div>
            <?php elseif ( $total <= 0 ) : ?>
                <div class="msce-notice msce-notice--oos">
                    <strong><?php esc_html_e( 'Out of Stock', 'msupply-commerce-engine' ); ?></strong>
                </div>
            <?php else : ?>
                <div class="msce-notice msce-notice--stock">
                    <strong>
                        <?php echo esc_html( sprintf(
                            /* translators: 1: total qty, 2: number of warehouses with stock */
                            _n(
                                '%1$d in stock at %2$d warehouse',
                                '%1$d in stock across %2$d warehouses',
                                $stock_locations,
                                'msupply-commerce-engine'
                            ),
                            $total,
                            $stock_locations
                        ) ); ?>
                    </strong>
                </div>
            <?php endif; ?>

            <?php if ( $is_drop_ship ) : ?>
                <div class="msce-badge msce-badge--dropship">
                    <?php esc_html_e( 'Drop-shipped directly — shipping times may vary.', 'msupply-commerce-engine' ); ?>
                </div>
            <?php endif; ?>

            <?php if ( $is_hazmat || $is_oversize ) : ?>
                <div class="msce-badge-row">
                    <?php if ( $is_hazmat ) : ?>
                        <span class="msce-badge msce-badge--hazmat"><?php esc_html_e( 'Hazardous material', 'msupply-commerce-engine' ); ?></span>
                    <?php endif; ?>
                    <?php if ( $is_oversize ) : ?>
                        <span class="msce-badge msce-badge--oversize"><?php esc_html_e( 'Oversize item', 'msupply-commerce-engine' ); ?></span>
                    <?php endif; ?>
                </div>
            <?php endif; ?>

            <?php if ( $can_see_warehouses ) :
                $sync = InventoryCache::last_sync_for( $sku );
                if ( is_array( $sync ) ) :
                    $before_stock = $sync['before']['stock'] ?? '';
                    $after_stock  = $sync['after']['stock']  ?? '';
                    $reason       = $sync['reason'] ?? '';
                    $refresh_url  = esc_url( add_query_arg( 'msce_refresh', '1' ) );
                ?>
                <div class="msce-sync-diag">
                    <strong><?php esc_html_e( 'WC stock sync (admin)', 'msupply-commerce-engine' ); ?>:</strong>
                    <?php if ( $reason === 'updated' ) : ?>
                        <span class="msce-sync-diag__updated">
                            <?php echo esc_html( sprintf(
                                /* translators: 1: previous stock, 2: new stock */
                                __( 'was %1$s → synced to %2$s from API', 'msupply-commerce-engine' ),
                                $before_stock === '' ? '(empty)' : $before_stock,
                                $after_stock
                            ) ); ?>
                        </span>
                    <?php elseif ( $reason === 'already_in_sync' ) : ?>
                        <span class="msce-sync-diag__ok">
                            <?php echo esc_html( sprintf(
                                /* translators: %s: current stock */
                                __( 'already at %s — no write needed', 'msupply-commerce-engine' ),
                                $after_stock
                            ) ); ?>
                        </span>
                    <?php elseif ( $reason === 'no_product_for_sku' ) : ?>
                        <span class="msce-sync-diag__err">
                            <?php echo esc_html( sprintf(
                                /* translators: %s: SKU */
                                __( 'No WC product matched SKU "%s" — sync skipped. Check that the WooCommerce product\'s _sku exactly matches the cache row\'s part_number.', 'msupply-commerce-engine' ),
                                $sku
                            ) ); ?>
                        </span>
                    <?php else : ?>
                        <span class="msce-sync-diag__err">
                            <?php echo esc_html( $reason ); ?>
                        </span>
                    <?php endif; ?>
                    &nbsp;·&nbsp;
                    <a href="<?php echo $refresh_url; ?>"><?php esc_html_e( 'Force refresh from API', 'msupply-commerce-engine' ); ?></a>
                </div>

                <?php $dim_sync = InventoryCache::last_dim_sync_for( $sku ); ?>
                <?php if ( is_array( $dim_sync ) ) : ?>
                    <div class="msce-sync-diag">
                        <strong><?php esc_html_e( 'WC dimensions sync (admin)', 'msupply-commerce-engine' ); ?>:</strong>
                        <?php if ( $dim_sync['reason'] === 'no_product_for_sku' ) : ?>
                            <span class="msce-sync-diag__err">
                                <?php echo esc_html( sprintf( __( 'No WC product matched SKU "%s" — sync skipped.', 'msupply-commerce-engine' ), $sku ) ); ?>
                            </span>
                        <?php elseif ( empty( $dim_sync['fields'] ) ) : ?>
                            <span class="msce-sync-diag__ok"><?php esc_html_e( 'No dimension fields in API response', 'msupply-commerce-engine' ); ?></span>
                        <?php else : ?>
                            <table class="msce-sync-diag__table">
                                <tr>
                                    <th><?php esc_html_e( 'Field', 'msupply-commerce-engine' ); ?></th>
                                    <th><?php esc_html_e( 'Before', 'msupply-commerce-engine' ); ?></th>
                                    <th><?php esc_html_e( 'After',  'msupply-commerce-engine' ); ?></th>
                                    <th><?php esc_html_e( 'Action', 'msupply-commerce-engine' ); ?></th>
                                </tr>
                                <?php foreach ( $dim_sync['fields'] as $key => $row ) :
                                    $action_class = $row['action'] === 'updated' ? 'msce-sync-diag__updated'
                                        : ( $row['action'] === 'skipped_empty_api' ? 'msce-sync-diag__ok' : '' );
                                    ?>
                                    <tr>
                                        <td><code><?php echo esc_html( $key ); ?></code></td>
                                        <td><?php echo $row['before'] === '' ? '<em>(empty)</em>' : esc_html( $row['before'] ); ?></td>
                                        <td><?php echo $row['after']  === '' ? '<em>(empty)</em>' : esc_html( $row['after'] ); ?></td>
                                        <td class="<?php echo esc_attr( $action_class ); ?>">
                                            <?php
                                            $labels = [
                                                'updated'           => __( 'wrote to WC',         'msupply-commerce-engine' ),
                                                'already_in_sync'   => __( 'already matched',     'msupply-commerce-engine' ),
                                                'skipped_empty_api' => __( 'API was 0/null/empty', 'msupply-commerce-engine' ),
                                            ];
                                            echo esc_html( $labels[ $row['action'] ] ?? $row['action'] );
                                            ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </table>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>
            <?php endif; endif; ?>

            <?php if ( $can_see_warehouses && ! empty( $warehouses ) ) : ?>
                <details class="msce-warehouse-breakdown">
                    <summary><?php esc_html_e( 'Warehouse breakdown (admin)', 'msupply-commerce-engine' ); ?></summary>
                    <table class="msce-warehouse-table">
                        <thead>
                            <tr>
                                <th><?php esc_html_e( '#', 'msupply-commerce-engine' ); ?></th>
                                <th><?php esc_html_e( 'Warehouse', 'msupply-commerce-engine' ); ?></th>
                                <th><?php esc_html_e( 'Qty', 'msupply-commerce-engine' ); ?></th>
                                <th><?php esc_html_e( 'Transit (days)', 'msupply-commerce-engine' ); ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ( $warehouses as $w ) :
                                $num  = isset( $w['warehouseNumber'] )   ? (string) $w['warehouseNumber']   : '';
                                $name = isset( $w['warehouseName'] )     ? (string) $w['warehouseName']     : '';
                                $qty  = isset( $w['quantityAvailable'] ) ? (int) $w['quantityAvailable']    : 0;
                                $tnt  = isset( $w['timeInTransitDays'] ) && is_numeric( $w['timeInTransitDays'] )
                                        ? (int) $w['timeInTransitDays'] : null;
                                ?>
                                <tr class="<?php echo $qty > 0 ? 'msce-row-has-stock' : 'msce-row-no-stock'; ?>">
                                    <td><?php echo esc_html( $num ); ?></td>
                                    <td><?php echo esc_html( $name ); ?></td>
                                    <td><?php echo esc_html( $qty ); ?></td>
                                    <td><?php echo $tnt === null ? '—' : esc_html( $tnt ); ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                    <p class="msce-cache-note">
                        <?php echo esc_html( sprintf(
                            /* translators: 1: last synced datetime UTC, 2: expires datetime UTC */
                            __( 'Last supplier sync: %1$s UTC · Cache expires: %2$s UTC', 'msupply-commerce-engine' ),
                            (string) $entry['last_synced'],
                            (string) $entry['expires_at']
                        ) ); ?>
                    </p>
                </details>
            <?php endif; ?>
        </div>
        <style>
            .msce-inventory-block{margin:8px 0 16px;font-size:14px}
            .msce-notice{padding:8px 12px;border-radius:4px;margin-bottom:8px}
            .msce-notice--stock{background:#e7f6ec;border:1px solid #69b97c;color:#1d6f30}
            .msce-notice--oos{background:#fbeaea;border:1px solid #d18686;color:#9a2222}
            .msce-notice--discontinued{background:#f4f4f4;border:1px solid #999;color:#444}
            .msce-badge{display:inline-block;padding:3px 8px;border-radius:3px;background:#fff5d6;border:1px solid #d9b94a;color:#7a5300;font-size:12px;margin-right:6px}
            .msce-badge--dropship{background:#e6f0fb;border-color:#7099cc;color:#244c7a;display:block;padding:6px 10px;margin:6px 0}
            .msce-badge--hazmat{background:#fbeaea;border-color:#d18686;color:#9a2222}
            .msce-badge--oversize{background:#f1eafb;border-color:#a08bcc;color:#4a2a7a}
            .msce-warehouse-breakdown{margin-top:10px;border:1px dashed #bbb;padding:8px 10px;background:#fafafa}
            .msce-warehouse-breakdown summary{cursor:pointer;color:#444;font-weight:600}
            .msce-warehouse-table{width:100%;border-collapse:collapse;margin-top:8px;font-size:12px}
            .msce-warehouse-table th,.msce-warehouse-table td{padding:4px 8px;border:1px solid #ddd;text-align:left}
            .msce-row-has-stock td{background:#f0faf2}
            .msce-row-no-stock td{color:#999}
            .msce-cache-note{margin-top:6px;font-size:11px;color:#666}
            .msce-sync-diag{margin-top:10px;padding:6px 10px;font-size:12px;background:#fff8e1;border:1px dashed #c89c2e;border-radius:3px;color:#5a4400}
            .msce-sync-diag a{margin-left:2px;color:#1c6cd6;text-decoration:underline}
            .msce-sync-diag__updated{color:#1d6f30;font-weight:600}
            .msce-sync-diag__ok{color:#444}
            .msce-sync-diag__err{color:#9a2222;font-weight:600}
            .msce-sync-diag__table{width:100%;border-collapse:collapse;margin-top:4px;font-size:11px}
            .msce-sync-diag__table th,.msce-sync-diag__table td{padding:3px 6px;border:1px solid #e5d59c;text-align:left}
            .msce-sync-diag__table th{background:#fff3cd}
            .msce-sync-diag__table em{color:#999}
            .msce-ships-via{margin:8px 0;font-size:16px;display:flex;align-items:center;gap:10px;flex-wrap:wrap; font-weight:600;}
            .msce-ships-via strong{color:#000}
            .msce-carrier-row{display:inline-flex;align-items:center;gap:14px;flex-wrap:wrap}
            .msce-carrier{display:inline-flex;align-items:center;background:#fff;border:1px solid #e1e5eb;border-radius:4px;padding:4px 8px;line-height:1}
            .msce-carrier svg{height:34px;width:auto;display:block}
            .msce-carrier-text{font-size:11px;font-weight:600;color:#444;letter-spacing:.5px}
        </style>
        <?php
    }

    /**
     * "Ships via" carrier strip rendered below the brands taxonomy on the
     * PDP. Kept in its own action callback (priority 45 on
     * woocommerce_single_product_summary) so the carrier marks sit just
     * below the brand row instead of being buried in the stock block.
     *
     * Only distinct CARRIERS across enabled shipping methods are shown —
     * customers see the recognisable brand mark, not service-level detail.
     */
    public function render_ships_via() {
        $carriers = ShippingMethodsManager::enabled_carriers();
        if ( empty( $carriers ) ) {
            return;
        }
        ?>
        <div class="msce-ships-via">
            <strong><?php esc_html_e( 'Ships via', 'msupply-commerce-engine' ); ?>:</strong>
            <span class="msce-carrier-row">
                <?php foreach ( $carriers as $carrier ) :
                    $logo = self::carrier_logo_svg( $carrier );
                    ?>
                    <span class="msce-carrier" title="<?php echo esc_attr( $carrier ); ?>" aria-label="<?php echo esc_attr( $carrier ); ?>">
                        <?php echo $logo !== '' ? $logo : '<span class="msce-carrier-text">' . esc_html( $carrier ) . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- inline SVG is hard-coded ?>
                    </span>
                <?php endforeach; ?>
            </span>
        </div>
        <?php
    }

    /**
     * Inline SVG carrier marks. Why inline:
     *   - No external HTTP request (the PDP block is above the fold)
     *   - No binary asset to ship with the plugin
     *   - Each mark stays themable via `currentColor`
     *
     * Returns '' for unrecognised carriers; caller falls back to plain text.
     */
    private static function carrier_logo_svg( $carrier ) {
        $key = strtoupper( trim( (string) $carrier ) );
        switch ( $key ) {
            case 'UPS':
                // Stylised UPS shield wordmark. Simplified geometry — does not
                // claim to be the registered trademark; conveys carrier identity.
                return '<svg viewBox="0 0 60 32" xmlns="http://www.w3.org/2000/svg" role="img" aria-hidden="true">'
                    . '<path fill="#5a3520" d="M30 1l-22 6v13c0 6 9 10 22 11 13-1 22-5 22-11V7L30 1z"/>'
                    . '<text x="30" y="22" text-anchor="middle" font-family="Helvetica,Arial,sans-serif" font-size="11" font-weight="700" fill="#ffb500" letter-spacing="0.5">UPS</text>'
                    . '</svg>';
            case 'FEDEX':
            case 'FDX':
            case 'FX':
                // FedEx purple "Fed" + orange "Ex" simplified wordmark.
                return '<svg viewBox="0 0 80 28" xmlns="http://www.w3.org/2000/svg" role="img" aria-hidden="true">'
                    . '<text x="0" y="22" font-family="Helvetica,Arial,sans-serif" font-size="22" font-weight="800" fill="#4d148c" letter-spacing="-1">Fed</text>'
                    . '<text x="42" y="22" font-family="Helvetica,Arial,sans-serif" font-size="22" font-weight="800" fill="#ff6600" letter-spacing="-1">Ex</text>'
                    . '</svg>';
            case 'USPS':
                return '<svg viewBox="0 0 80 24" xmlns="http://www.w3.org/2000/svg" role="img" aria-hidden="true">'
                    . '<text x="0" y="18" font-family="Helvetica,Arial,sans-serif" font-size="15" font-weight="800" fill="#004b87">USPS</text>'
                    . '</svg>';
            case 'DHL':
                return '<svg viewBox="0 0 70 24" xmlns="http://www.w3.org/2000/svg" role="img" aria-hidden="true">'
                    . '<rect x="0" y="2" width="70" height="20" fill="#ffcc00"/>'
                    . '<text x="35" y="17" text-anchor="middle" font-family="Helvetica,Arial,sans-serif" font-size="13" font-weight="800" fill="#d40511">DHL</text>'
                    . '</svg>';
        }
        return '';
    }

    /** Same lookup chain CheckoutValidator uses — keep them in sync. */
    private function resolve_make( $product_id ) {
        $make = get_post_meta( $product_id, '_msce_make', true );
        if ( is_string( $make ) && $make !== '' ) {
            return $make;
        }
        if ( function_exists( 'taxonomy_exists' ) && taxonomy_exists( 'product_brand' ) ) {
            $terms = get_the_terms( $product_id, 'product_brand' );
            if ( is_array( $terms ) && ! empty( $terms ) ) {
                return (string) $terms[0]->name;
            }
        }
        return '';
    }
}
