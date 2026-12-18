<?php
/**
 * @package MSCE
 */

namespace MSCE\Storefront;

use MSCE\Catalog\CatalogBuilder;

defined( 'ABSPATH' ) || exit;

/**
 * Serves the shop, product-category, brand and PRODUCT pages from the catalogue tables
 * instead of WooCommerce products, plus their SEO tags and XML sitemaps. OFF by default
 * (Catalogue tab -> "Storefront"); when off, nothing here runs and WooCommerce behaves as before.
 *
 * Same URLs as before:
 *   /shop/, /shop/page/2/            (the WooCommerce shop page)
 *   /{category base}/parent/child/   (category base from WooCommerce permalinks)
 *   /{brand base}/slug/              (brand base: Catalogue setting, default "brand")
 *   /{product base}/slug/            (product base from WooCommerce permalinks, default "product")
 *   /msce-sitemap.xml ...            (new: catalogue sitemaps)
 *
 * The main query is short-circuited so WordPress/WooCommerce never run their product SQL.
 */
final class StorefrontModule {

    /** @var array<string,mixed>|null|false view for this request (false = not built yet) */
    private $view = false;

    public static function enabled() {
        $s = CatalogBuilder::settings();
        return ! empty( $s['storefront_enabled'] );
    }

    public function register() {
        if ( ! self::enabled() ) {
            return;
        }
        add_filter( 'query_vars', [ $this, 'query_vars' ] );
        add_action( 'init', [ $this, 'add_rewrite_rules' ], 20 );
        add_action( 'init', [ $this, 'maybe_flush_rewrite' ], 99 );
        add_filter( 'posts_pre_query', [ $this, 'skip_main_query' ], 10, 2 );
        add_filter( 'pre_handle_404', [ $this, 'pre_handle_404' ], 10, 2 );
        add_filter( 'template_include', [ $this, 'template' ], 99 );
        add_action( 'template_redirect', [ $this, 'maybe_sitemap' ], 1 );
        add_filter( 'pre_get_document_title', [ $this, 'document_title' ], 20 );
        add_action( 'wp_head', [ $this, 'head' ], 1 );
        add_filter( 'body_class', [ $this, 'body_class' ] );
        add_action( 'wp_enqueue_scripts', [ $this, 'assets' ], 30 );
        // Yoast cannot build tags for these pages (they are not posts/terms): print ours, mute its.
        add_filter( 'wpseo_frontend_presenters', [ $this, 'mute_yoast' ] );
        add_filter( 'wpseo_sitemap_index', [ $this, 'yoast_sitemap_index' ] );
        add_filter( 'robots_txt', [ $this, 'robots_txt' ], 20 );
        // There are no WooCommerce products to sync stock into any more.
        add_filter( 'msce_inventory_sync_to_wc', '__return_false' );
    }

    /** Storefront layout CSS (card grid, pagination, slider tweaks) - only on our pages. */
    public function assets() {
        if ( $this->current() === null ) {
            return;
        }
        $deps = wp_style_is( 'shub-storefront', 'registered' ) ? [ 'shub-storefront' ] : [];
        wp_enqueue_style( 'msce-storefront', MSCE_URL . 'assets/css/storefront.css', $deps, MSCE_VERSION );
    }

    // ----------------------------------------------------------------- routing

    public function query_vars( $vars ) {
        $vars[] = 'msce_store';
        $vars[] = 'msce_key';
        $vars[] = 'msce_sitemap';
        $vars[] = 'msce_sp';
        return $vars;
    }

    /** @return array<int,array{0:string,1:string}> regex => query, in priority order */
    public static function rewrite_rules() {
        $cat     = preg_quote( Urls::category_base(), '#' );
        $brand   = preg_quote( Urls::brand_base(), '#' );
        $product = preg_quote( Urls::product_base(), '#' );
        $rules   = [
            [ '^' . $cat . '/(.+?)/page/([0-9]{1,})/?$', 'index.php?msce_store=category&msce_key=$matches[1]&paged=$matches[2]' ],
            [ '^' . $cat . '/(.+?)/?$', 'index.php?msce_store=category&msce_key=$matches[1]' ],
            [ '^' . $brand . '/([^/]+)/page/([0-9]{1,})/?$', 'index.php?msce_store=brand&msce_key=$matches[1]&paged=$matches[2]' ],
            [ '^' . $brand . '/([^/]+)/?$', 'index.php?msce_store=brand&msce_key=$matches[1]' ],
            // one segment only: the Encompass runtime route /product/a/b/c/d/ has four and is not touched.
            [ '^' . $product . '/([^/]+)/?$', 'index.php?msce_store=product&msce_key=$matches[1]' ],
        ];
        return array_merge( $rules, Sitemap::rewrite_rules() );
    }

    public function add_rewrite_rules() {
        foreach ( self::rewrite_rules() as $r ) {
            add_rewrite_rule( $r[0], $r[1], 'top' );
        }
    }

    /** Flush the rewrite rules once whenever the bases (or this rule set) change. */
    public function maybe_flush_rewrite() {
        $sig = md5( wp_json_encode( self::rewrite_rules() ) );
        if ( get_option( 'msce_storefront_rewrite_sig' ) !== $sig ) {
            flush_rewrite_rules( false );
            update_option( 'msce_storefront_rewrite_sig', $sig, false );
        }
    }

    /** @return array{0:string,1:string}|null [kind, key] for this request, or null when it is not ours. */
    public function current() {
        $store = (string) get_query_var( 'msce_store' );
        if ( in_array( $store, [ 'category', 'brand', 'product' ], true ) ) {
            return [ $store, (string) get_query_var( 'msce_key' ) ];
        }
        if ( function_exists( 'is_shop' ) && is_shop() && ! is_search() && ! isset( $_GET['s'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
            return [ 'shop', '' ];
        }
        return null;
    }

    private function is_sitemap() {
        return (string) get_query_var( 'msce_sitemap' ) !== '';
    }

    /** Skip the main product SQL for our pages. */
    public function skip_main_query( $posts, $q ) {
        if ( $q instanceof \WP_Query && $q->is_main_query() && ! is_admin() && ( $this->current() !== null || $this->is_sitemap() ) ) {
            $q->found_posts   = 0;
            $q->max_num_pages = 0;
            $q->is_home       = false; // our rewrite URLs would otherwise look like the blog index.
            $q->is_archive    = true;
            return [];
        }
        return $posts;
    }

    /** WordPress would 404 an archive with no posts; unknown keys / pages are 404'd in template(). */
    public function pre_handle_404( $preempt, $q ) {
        return ( $this->current() !== null || $this->is_sitemap() ) ? true : $preempt;
    }

    // -------------------------------------------------------------------- view

    /** The database was too slow / failed for this page: answer "busy" (503, never cached). */
    private $degraded = false;

    private function view() {
        if ( $this->view !== false ) {
            return $this->view;
        }
        global $wpdb;
        Db::reset();
        $wpdb->last_error = '';
        $this->view = $this->build_view();
        // A guarded id query failed, or the last query of an early exit (unknown category / product) did: the database
        // is struggling - answer "busy", not an empty page or a false 404.
        if ( Db::failed() || ( $this->view === null && ! empty( $wpdb->last_error ) ) ) {
            $this->degraded = true;
            $this->view     = null;
        }
        return $this->view;
    }

    private function build_view() {
        $cur = $this->current();
        if ( $cur === null ) {
            return $this->view = null;
        }
        if ( $cur[0] === 'product' ) {
            return $this->view = ProductPage::build( $cur[1] );
        }
        $def = function_exists( 'techone_get_option' ) ? (int) techone_get_option( 'product_per_page', 12 ) : 12;
        $per = Page::resolve_per_page( isset( $_GET['product_per_page'] ) ? wp_unslash( $_GET['product_per_page'] ) : 0, $def ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $ord = isset( $_GET['orderby'] ) ? sanitize_key( wp_unslash( $_GET['orderby'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $this->view = Page::build( $cur[0], $cur[1], max( 1, (int) get_query_var( 'paged' ) ), $ord, (int) $per );
        return $this->view;
    }

    public function template( $template ) {
        if ( $this->current() === null ) {
            return $template;
        }
        $view = $this->view();
        global $wp_query;
        if ( $this->degraded ) {
            $wp_query->is_404 = false;
            status_header( 503 );
            nocache_headers();
            header( 'Retry-After: 30' );
            return MSCE_PATH . 'templates/storefront/busy.php';
        }
        if ( $view === null ) {
            $wp_query->set_404();
            status_header( 404 );
            nocache_headers();
            $t = get_404_template();
            return $t ? $t : $template;
        }
        $wp_query->is_404 = false;
        $GLOBALS['msce_view'] = $view;
        // Anonymous listing pages may be kept by Cloudflare (off unless switched on in the Catalogue tab).
        EdgeCache::send( (string) $view['kind'] );
        $file  = $view['kind'] === 'product' ? 'product.php' : 'archive.php';
        $theme = locate_template( [ 'msce/' . $file ] );
        return $theme ? $theme : MSCE_PATH . 'templates/storefront/' . $file;
    }

    // --------------------------------------------------------------------- seo

    private function view_for_seo() {
        return $this->current() !== null ? $this->view() : null;
    }

    public function document_title( $title ) {
        $view = $this->view_for_seo();
        if ( ! $view ) {
            return $title;
        }
        return Seo::title( $view, $this->yoast_titles(), get_bloginfo( 'name' ), get_bloginfo( 'description' ) );
    }

    public function head() {
        $view = $this->view_for_seo();
        if ( ! $view ) {
            return;
        }
        // Yoast removes WordPress' own <title> output and prints the title through its presenters,
        // which we switch off on these pages - so print the <title> ourselves when core no longer does.
        if ( ! has_action( 'wp_head', '_wp_render_title_tag' ) ) {
            echo '<title>' . esc_html( Seo::title( $view, $this->yoast_titles(), get_bloginfo( 'name' ), get_bloginfo( 'description' ) ) ) . "</title>\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        }
        echo Seo::head( $view, $this->yoast_titles(), get_bloginfo( 'name' ), function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : 'USD', get_bloginfo( 'description' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside Seo::head()
    }

    private function yoast_titles() {
        $t = get_option( 'wpseo_titles', [] );
        return is_array( $t ) ? $t : [];
    }

    /** Yoast prints nothing on our pages (we print the tags). */
    public function mute_yoast( $presenters ) {
        return $this->current() !== null && $this->view() ? [] : $presenters;
    }

    // ---------------------------------------------------------------- sitemaps

    public function maybe_sitemap() {
        $type = (string) get_query_var( 'msce_sitemap' );
        if ( $type === '' ) {
            return;
        }
        $xml = $type === 'index' ? Sitemap::index_xml() : Sitemap::xml( $type, (int) get_query_var( 'msce_sp' ) ?: 1 );
        if ( $xml === null ) {
            global $wp_query;
            $wp_query->set_404();
            status_header( 404 );
            return;
        }
        status_header( 200 );
        header( 'Content-Type: application/xml; charset=UTF-8' );
        header( 'X-Robots-Tag: noindex, follow' );
        header( 'Cache-Control: public, max-age=3600' );
        echo $xml; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside Sitemap
        exit;
    }

    public function yoast_sitemap_index( $xml ) {
        return (string) $xml . Sitemap::yoast_entries();
    }

    public function robots_txt( $output ) {
        return (string) $output . "\nSitemap: " . home_url( '/msce-sitemap.xml' ) . "\n";
    }

    public function body_class( $classes ) {
        $cur = $this->current();
        if ( $cur === null ) {
            return $classes;
        }
        $classes   = array_values( array_diff( (array) $classes, [ 'home', 'blog' ] ) );
        $classes[] = 'woocommerce';
        $classes[] = 'woocommerce-page';
        $classes[] = 'msce-storefront';
        $classes[] = 'msce-storefront-' . $cur[0];
        if ( $cur[0] === 'category' ) {
            $classes[] = 'tax-product_cat';
        } elseif ( $cur[0] === 'product' ) {
            $classes[] = 'single-product';
        }
        return $classes;
    }
}
