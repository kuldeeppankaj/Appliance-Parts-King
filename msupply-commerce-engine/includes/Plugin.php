<?php
/**
 * @package MSCE
 */

namespace MSCE;

use MSCE\Admin\Admin;
use MSCE\Database\Installer;
use MSCE\Inventory\CheckoutValidator;
use MSCE\Inventory\InventoryCache;
use MSCE\Inventory\ProductPageDisplay;
use MSCE\Orders\CheckoutShipping;
use MSCE\Orders\CustomOrderStatuses;
use MSCE\Orders\OrderSubmitter;
use MSCE\Products\ImageUrlResolver;
use MSCE\Queues\Queue;
use MSCE\Queues\Worker;

defined( 'ABSPATH' ) || exit;

final class Plugin {

    /** @var Plugin|null */
    private static $instance = null;

    /** @var array<string,object> */
    private $modules = [];

    public static function instance() {
        if ( self::$instance === null ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {}

    private function __clone() {}

    public function __wakeup() {
        throw new \LogicException( 'Cannot unserialize singleton.' );
    }

    public function boot() {
        load_plugin_textdomain( 'msupply-commerce-engine', false, dirname( MSCE_BASENAME ) . '/languages' );

        require_once MSCE_PATH . 'brands/functions.php';

        add_action( 'admin_init', [ Installer::class, 'maybe_upgrade' ] );

        // Catalogue tables (categories, brands, products) built from msce_parts:
        // auto-rebuild after a price import, queue ticks, admin-post handlers.
        ( new \MSCE\Catalog\CatalogModule() )->register();

        // Shop / category / brand pages from the catalogue tables (OFF until enabled on the Catalogue tab).
        ( new \MSCE\Storefront\StorefrontModule() )->register();

        // The price-file import now ends at msce_parts. WooCommerce products,
        // brand terms and category terms are no longer created from it: the
        // storefront reads the custom catalogue tables instead. (The old
        // BrandManager / FastWooSync / TermCleanup hooks were removed here.)

        // Render the supplier CDN URL as the product image — no media download.
        // Hooks must register on every request (front + back office) so the
        // shop, PDP, REST API, and admin product list all show the right image.
        ImageUrlResolver::register();

        // Real-time inventory validation for WooCommerce checkout. Hooks
        // self-register only when the Inventory settings toggle is on, so
        // there's zero overhead in stores that don't need it.
        ( new CheckoutValidator() )->register();

        // PDP block: shows stock / warehouse breakdown / discontinued notice
        // using the DB-backed inventory cache (hits API only on cache miss).
        ( new ProductPageDisplay() )->register();

        // Shop / category / search listing: in-stock products first (default
        // ordering), plus a live stock refresh of the visible page.
        ( new \MSCE\Catalog\CatalogOrdering() )->register();

        // Custom shipping-method selector on the checkout page (with Place
        // Order gating). Methods come from msce_shipping_methods, populated
        // by Settings → Shipping → Sync.
        ( new CheckoutShipping() )->register();

        // Three custom WC order statuses that map from mSupply states
        // (Backordered / Ready for Pickup / Quote Pending). Must register
        // before OrderSubmitter so the new statuses are valid targets when
        // OrderStatusSync maps mSupply → WC.
        ( new CustomOrderStatuses() )->register();

        // Four-step mSupply order submission flow:
        //   pre-payment  → /orders/cartorder, /orders/cartstatus, /orders/validateaddress
        //   post-payment → /orders/purchaseorder (saves order number on WC order)
        ( new OrderSubmitter() )->register();

        // Zoho CRM sync is now owned entirely by the Supplier Hub plugin
        // (self-contained module). The mSupply Zoho classes have been removed.

        // Daily cron purge of expired inventory cache rows — keeps the table
        // bounded for parts no customer has viewed in PURGE_AFTER_DAYS.
        add_action( 'msce_inventory_cache_purge', [ InventoryCache::class, 'prune_expired' ] );
        if ( ! wp_next_scheduled( 'msce_inventory_cache_purge' ) ) {
            wp_schedule_event( time() + 3600, 'daily', 'msce_inventory_cache_purge' );
        }

        // One-shot self-cleanup: kill the legacy hourly/minute queue cron
        // events on any existing install. Replaced below with admin-driven
        // lazy draining (no recurring load when no one is browsing).
        wp_clear_scheduled_hook( 'msce_cron_tick' );
        wp_clear_scheduled_hook( Worker::HOOK );

        // The Worker handler stays wired in case any stale WP-Cron entry
        // fires before the unschedule above lands, but no NEW events get
        // scheduled. Same goes for the AJAX queue runner from the import UI.
        Worker::register();

        // Lazy queue drain: when an admin user is browsing the dashboard and
        // there's pending queued work, opportunistically drain a tiny batch.
        // Throttled to once per 5 minutes per site via a transient so we
        // don't re-process on every page load.
        add_action( 'admin_init', [ $this, 'maybe_drain_queue' ], 99 );

        if ( is_admin() ) {
            $this->modules['admin'] = new Admin();
            $this->modules['admin']->register();
        }

        do_action( 'msce_booted', $this );
    }

    public static function activate() {
        Installer::install();
        // Brand images are managed entirely through WP's native brand-edit
        // screen now — no plugin-owned upload folders to provision.
        // No msce_cron_tick / msce_queue_dispatch scheduling either —
        // queue work drains lazily on admin_init (see maybe_drain_queue).
        flush_rewrite_rules();
    }

    public static function deactivate() {
        // Clear all msce-related WP-Cron entries, including any legacy ones
        // that pre-existed on this install.
        wp_clear_scheduled_hook( 'msce_cron_tick' );
        wp_clear_scheduled_hook( Worker::HOOK );
        wp_clear_scheduled_hook( 'msce_inventory_cache_purge' );
        flush_rewrite_rules();
    }

    /**
     * Lazy queue drain — runs on admin_init at priority 99.
     *
     * Lighter than a 1-minute WP-Cron because:
     *   - Only fires when an admin user is actively browsing wp-admin.
     *   - Self-throttles via a 5-minute transient — at most one drain per
     *     5 minutes per site.
     *   - Skips AJAX / REST / cron / CLI requests so it doesn't pile onto
     *     the existing AJAX progress UI for imports.
     *   - Skips when the sync_queue table has zero pending rows (cheap
     *     `COUNT(*)` with an indexed WHERE).
     *
     * Net effect for the merchant: server stays quiet when nobody's
     * looking, but any stalled import / sync work still gets drained when
     * the admin opens the dashboard.
     */
    public function maybe_drain_queue() {
        if ( wp_doing_ajax() || wp_doing_cron() ) {
            return;
        }
        if ( defined( 'WP_CLI' ) && WP_CLI ) {
            return;
        }
        if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
            return;
        }
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            return;
        }
        // Throttle: at most one drain attempt per 5 minutes site-wide.
        if ( get_transient( 'msce_queue_drain_lock' ) ) {
            return;
        }
        // Cheap pending-work probe.
        if ( ! Queue::has_pending() ) {
            return;
        }
        set_transient( 'msce_queue_drain_lock', 1, 5 * MINUTE_IN_SECONDS );
        // Small budget — we're piggy-backing on an admin pageview, not a
        // dedicated cron tick. The user's page render shouldn't be held
        // up by a long drain.
        Worker::tick( 5 );
    }

    public function module( $key ) {
        return $this->modules[ $key ] ?? null;
    }
}
