<?php
/**
 * @package MSCE
 */

namespace MSCE\Products;

defined( 'ABSPATH' ) || exit;

/**
 * Renders the supplier-provided CDN URL as the product image without ever
 * downloading it into the Media Library.
 *
 * Fast-sync writes the supplier URL to `_msce_image_url` postmeta and sets
 * `_thumbnail_id` to the shared placeholder attachment. When WordPress / WC
 * renders the product image we intercept the HTML and swap `<img src>` to the
 * CDN URL — zero filesystem I/O, zero attachment rows per product.
 *
 * Hook surface:
 *   HTML-level (catches WC/core templates):
 *   - post_thumbnail_html                                    (core WP / theme)
 *   - woocommerce_product_get_image                          (shop, PDP)
 *   - woocommerce_single_product_image_thumbnail_html        (PDP gallery main)
 *   - woocommerce_rest_prepare_product_object                (REST consumers)
 *
 *   URL-level (catches custom themes that build their own <img> tags):
 *   - wp_get_attachment_image_src                            (most themes)
 *   - wp_get_attachment_image_attributes                     (drops srcset)
 *   - wp_get_attachment_url                                  (direct URL lookups)
 *
 *   These URL-level filters fire on EVERY attachment lookup, so we only act when
 *   the surrounding context is a WC product whose `_msce_image_url` is set —
 *   other attachment images (logos, sidebar widgets, post featured images on
 *   non-product types) pass through unchanged.
 */
final class ImageUrlResolver {

    const META_KEY = '_msce_image_url';

    /** Register every filter we need at boot. Cheap — just adds to the hook map. */
    public static function register() {
        add_filter( 'post_thumbnail_html',                             [ __CLASS__, 'filter_thumbnail_html' ], 10, 5 );
        add_filter( 'woocommerce_product_get_image',                   [ __CLASS__, 'filter_wc_get_image' ],   10, 6 );
        add_filter( 'woocommerce_single_product_image_thumbnail_html', [ __CLASS__, 'filter_wc_gallery_html' ], 10, 2 );
        add_filter( 'woocommerce_rest_prepare_product_object',         [ __CLASS__, 'filter_rest_response' ],  10, 3 );

        // Lower-level filters that catch themes/plugins which build their own
        // <img> tags from attachment IDs (skipping WC's get_image helper).
        add_filter( 'wp_get_attachment_image_src',                     [ __CLASS__, 'filter_attachment_image_src' ],  10, 4 );
        add_filter( 'wp_get_attachment_url',                           [ __CLASS__, 'filter_attachment_url' ],        10, 2 );
        add_filter( 'wp_get_attachment_image_attributes',              [ __CLASS__, 'filter_attachment_attributes' ], 10, 3 );

        // Brand-image hooks — when WC/theme renders a brand thumbnail by
        // resolving term-meta `thumbnail_id`, return our locally-downloaded URL
        // instead of the (no-longer-existing) attachment's media-library URL.
        add_filter( 'get_term_metadata',                               [ __CLASS__, 'filter_term_thumbnail_meta' ], 10, 4 );

        // Performance hints. Front-end only — admin pages don't render the
        // shop, no point emitting preconnect there.
        if ( ! is_admin() ) {
            add_action( 'wp_head', [ __CLASS__, 'emit_resource_hints' ], 1 );
            add_action( 'wp_footer', [ __CLASS__, 'emit_placeholder_swap' ], 99 );
        }
    }

    /**
     * Emit <link rel="preconnect"> + <link rel="dns-prefetch"> for the
     * supplier CDN host(s) in <head>. The browser begins the DNS lookup +
     * TLS handshake to the CDN as soon as it parses these tags, so by the
     * time the <img> tags hit the parser the connection is warm — typically
     * saves 100–300 ms per page on cold cache.
     *
     * For product pages, also emit <link rel="preload" as="image"
     * fetchpriority="high"> for the main product image. Tells the browser to
     * start downloading the hero image IMMEDIATELY without waiting for the
     * body to render — biggest single LCP improvement available.
     */
    public static function emit_resource_hints() {
        $hosts = self::supplier_cdn_hosts();
        foreach ( $hosts as $host ) {
            $url = 'https://' . $host;
            printf(
                "<link rel=\"preconnect\" href=\"%s\" crossorigin>\n",
                esc_url( $url )
            );
            printf(
                "<link rel=\"dns-prefetch\" href=\"%s\">\n",
                esc_url( '//' . $host )
            );
        }

        // Preload the hero image on product pages — the single biggest LCP win.
        if ( function_exists( 'is_product' ) && is_product() ) {
            global $product;
            if ( $product instanceof \WC_Product ) {
                $hero = self::url_for_product( $product->get_id() );
                if ( $hero !== '' ) {
                    printf(
                        "<link rel=\"preload\" as=\"image\" href=\"%s\" fetchpriority=\"high\">\n",
                        esc_url( $hero )
                    );
                }
            }
        }
    }

    /**
     * Detect the supplier CDN host(s) in use. Cached in a transient because
     * the host(s) don't change between price-file imports and we don't want
     * to hit `wp_postmeta` on every front-end request.
     *
     * @return string[]
     */
    public static function supplier_cdn_hosts() {
        $cached = get_transient( 'msce_cdn_hosts' );
        if ( is_array( $cached ) ) {
            return $cached;
        }
        global $wpdb;
        // Sample the most recent image URLs and extract unique hosts. We cap
        // the scan at 200 rows — supplier feeds typically have 1–3 CDN hosts
        // and that's plenty to find them all.
        // The catalogue table is the source now; WooCommerce postmeta is only used when
        // the catalogue has no images (an older site that has not built it yet).
        $cat  = \MSCE\Database\Schema::table_name( 'cat_products' );
        $rows = $wpdb->get_col( "SELECT image_url FROM {$cat} WHERE image_url <> '' ORDER BY id DESC LIMIT 200" );
        if ( empty( $rows ) ) {
            $rows = $wpdb->get_col(
                "SELECT meta_value FROM {$wpdb->postmeta}
                 WHERE meta_key = '_msce_image_url' AND meta_value != ''
                 ORDER BY meta_id DESC
                 LIMIT 200"
            );
        }
        $hosts = [];
        foreach ( (array) $rows as $url ) {
            $host = parse_url( $url, PHP_URL_HOST );
            if ( is_string( $host ) && $host !== '' && ! isset( $hosts[ $host ] ) ) {
                $hosts[ $host ] = true;
            }
        }
        $list = array_keys( $hosts );
        // Cache for an hour — plenty long, but short enough that adding a new
        // supplier CDN host gets picked up before next morning's traffic.
        set_transient( 'msce_cdn_hosts', $list, HOUR_IN_SECONDS );
        return $list;
    }

    /**
     * Return the image URL to render for a product: always the stored supplier
     * CDN URL (the real product image), or '' when the product has none.
     *
     * The supplier serves an "IMAGE NOT AVAILABLE" placeholder (a 135×135 image)
     * for parts without a photo. That cannot be told apart by URL or stock status,
     * so the swap to the brand logo is done in the browser once the image has
     * loaded — see emit_placeholder_swap().
     */
    public static function url_for_product( $product_id ) {
        $product_id = (int) $product_id;
        if ( $product_id <= 0 ) {
            return '';
        }
        $url = get_post_meta( $product_id, self::META_KEY, true );
        if ( ! is_string( $url ) ) {
            return '';
        }

        return trim( $url );
    }

    /** Pixel size of the supplier's "image not available" placeholder. */
    const PLACEHOLDER_SIZE = 135;

    /**
     * Front-end only: replace the supplier's 135×135 "image not available"
     * placeholder with the brand logo, in the browser, after the image loads.
     * Real product photos (any other size) are never touched. Only images served
     * from the supplier CDN host(s) are considered, so the logo, theme images and
     * the brand logo itself are left alone. No server/DB cost per product.
     */
    public static function emit_placeholder_swap() {
        $logo  = self::brand_logo_url();
        $hosts = self::supplier_cdn_hosts();
        if ( $logo === '' || empty( $hosts ) ) {
            return;
        }
        $cfg = wp_json_encode( array(
            'logo'  => esc_url_raw( $logo ),
            'hosts' => array_values( $hosts ),
            'size'  => self::PLACEHOLDER_SIZE,
        ) );
        ?>
<script>
(function () {
    var cfg = <?php echo $cfg; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>;
    function host(u) { try { return new URL(u, location.href).hostname; } catch (e) { return ''; } }
    function fix(img) {
        if (!img || img.tagName !== 'IMG' || img.getAttribute('data-msce-logo')) { return; }
        var src = img.currentSrc || img.src || '';
        if (!src || cfg.hosts.indexOf(host(src)) === -1) { return; }
        if (img.naturalWidth === cfg.size && img.naturalHeight === cfg.size) {
            img.setAttribute('data-msce-logo', '1');
            img.removeAttribute('srcset');
            img.removeAttribute('sizes');
            img.src = cfg.logo;
        }
    }
    // load doesn't bubble — capture it so every (also lazy / AJAX-inserted) image is seen.
    document.addEventListener('load', function (e) { fix(e.target); }, true);
    function scan() {
        var imgs = document.getElementsByTagName('img');
        for (var i = 0; i < imgs.length; i++) { if (imgs[i].complete) { fix(imgs[i]); } }
    }
    if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', scan); } else { scan(); }
})();
</script>
        <?php
    }

    /**
     * URL of the Hub-owned brand-logo fallback. Looks in
     * supplier-hub/assets/brand-logos/ and uses the first image it finds — so the
     * exact filename (brand-logo.png / brand-placeholder.png / …) doesn't matter.
     * Empty string if the Hub plugin / folder / image isn't present. Cached per
     * request.
     */
    public static function brand_logo_url() {
        static $cached = null;
        if ( $cached !== null ) {
            return $cached;
        }
        $cached = '';

        $dir_rel = 'supplier-hub/assets/brand-logos';
        $dir_abs = WP_PLUGIN_DIR . '/' . $dir_rel;

        // Preferred names first, then any image in the folder.
        foreach ( array( 'placeholder.webp', 'brand-logo.png', 'brand-logo.jpg', 'brand-logo.webp', 'brand-placeholder.png', 'brand-placeholder.webp' ) as $name ) {
            if ( file_exists( $dir_abs . '/' . $name ) ) {
                $cached = plugins_url( $dir_rel . '/' . $name );
                return $cached;
            }
        }

        // Fallback: first image file in the folder.
        if ( is_dir( $dir_abs ) ) {
            foreach ( (array) glob( $dir_abs . '/*.{png,jpg,jpeg,gif,webp,svg}', GLOB_BRACE ) as $file ) {
                $cached = plugins_url( $dir_rel . '/' . basename( $file ) );
                return $cached;
            }
        }

        return $cached;
    }

    public static function filter_thumbnail_html( $html, $post_id, $attachment_id, $size, $attr ) {
        if ( $html === '' ) {
            return $html;
        }
        $url = self::url_for_product( $post_id );
        if ( $url === '' ) {
            return $html;
        }
        return self::swap_img_src( $html, $url );
    }

    public static function filter_wc_get_image( $html, $product, $size, $attr, $placeholder, $image ) {
        if ( $html === '' || ! is_object( $product ) || ! method_exists( $product, 'get_id' ) ) {
            return $html;
        }
        $url = self::url_for_product( $product->get_id() );
        if ( $url === '' ) {
            return $html;
        }
        return self::swap_img_src( $html, $url );
    }

    /**
     * Single-product gallery main image. WC passes the attachment ID but no
     * product context here, so we read from the loop's global $product.
     */
    public static function filter_wc_gallery_html( $html, $attachment_id ) {
        if ( $html === '' ) {
            return $html;
        }
        global $product;
        if ( ! $product instanceof \WC_Product ) {
            return $html;
        }
        $url = self::url_for_product( $product->get_id() );
        if ( $url === '' ) {
            return $html;
        }
        return self::swap_img_src( $html, $url );
    }

    /**
     * REST API surface: replace the `images` array on the product response so
     * headless/storefront consumers also see the supplier CDN URL instead of
     * the placeholder media item.
     */
    public static function filter_rest_response( $response, $product, $request ) {
        if ( ! is_object( $product ) || ! method_exists( $product, 'get_id' ) ) {
            return $response;
        }
        $url = self::url_for_product( $product->get_id() );
        if ( $url === '' ) {
            return $response;
        }
        $data = $response->get_data();
        $entry = [
            'id'                => 0,
            'date_created'      => null,
            'date_created_gmt'  => null,
            'date_modified'     => null,
            'date_modified_gmt' => null,
            'src'               => $url,
            'name'              => '',
            'alt'               => '',
        ];
        if ( ! empty( $data['images'] ) && is_array( $data['images'] ) ) {
            foreach ( $data['images'] as $i => $existing ) {
                $data['images'][ $i ]['src'] = $url;
            }
        } else {
            $data['images'] = [ $entry ];
        }
        $response->set_data( $data );
        return $response;
    }

    /**
     * Surface our locally-downloaded brand image when WC asks for the brand's
     * featured image. WC native brands taxonomy renders the archive header by
     * calling `wp_get_attachment_image( get_term_meta($term_id, 'thumbnail_id') )`
     * — but we no longer create attachment IDs for brand logos. Instead we
     * intercept the attachment-src lookup when a brand term is in context and
     * return the path under `brands/cache/<slug>.<ext>`.
     *
     * We hook `get_term_metadata` (not just attachment_src) because some
     * themes call get_term_meta('thumbnail_id') and rely on the attachment ID
     * cascade — when we return '' the theme skips rendering. By substituting
     * a sentinel value when our local URL exists, themes that build their own
     * <img> from a meta-derived URL still work.
     */
    public static function filter_term_thumbnail_meta( $value, $term_id, $meta_key, $single ) {
        if ( $meta_key !== 'thumbnail_id' ) {
            return $value;
        }

        // Re-entry guard. WordPress fires `get_term_metadata` from inside
        // `get_metadata_raw()` — and we *also* call `get_metadata_raw()` below
        // to detect an admin-set attachment ID. Without this guard we'd loop:
        // filter → get_metadata_raw → filter → get_metadata_raw → … until PHP
        // runs out of stack/heap. (The WP admin brand list previously OOM'd
        // at 4 GB exactly because of this.)
        static $in_progress = [];
        $guard_key = $term_id . ':' . $meta_key;
        if ( isset( $in_progress[ $guard_key ] ) ) {
            return $value;
        }

        // Resolution priority for a brand term's thumbnail_id:
        //   1. Admin-set attachment via WP brand-edit screen — respected
        //   2. Auto-generated placeholder — only for brand-taxonomy terms
        //
        // Other taxonomies (categories, tags) pass through unchanged.
        $in_progress[ $guard_key ] = true;
        $stored = get_metadata_raw( 'term', $term_id, 'thumbnail_id', $single );
        unset( $in_progress[ $guard_key ] );

        if ( $stored !== null && ! ( is_array( $stored ) && empty( array_filter( $stored ) ) ) ) {
            return $value;
        }
        if ( self::is_brand_term( $term_id ) ) {
            $placeholder_id = (int) \MSCE\Brands\PlaceholderImage::attachment_id();
            if ( $placeholder_id > 0 ) {
                return $single ? $placeholder_id : [ $placeholder_id ];
            }
        }
        return $value;
    }

    /**
     * Is this term in the brands taxonomy? Memoized per request because
     * the brand-archive page can call get_term_meta(thumbnail_id) hundreds
     * of times in a single render.
     */
    private static function is_brand_term( $term_id ) {
        static $cache = [];
        if ( isset( $cache[ $term_id ] ) ) {
            return $cache[ $term_id ];
        }
        $term = get_term( (int) $term_id );
        if ( ! ( $term instanceof \WP_Term ) ) {
            return $cache[ $term_id ] = false;
        }
        $tax = (string) $term->taxonomy;
        return $cache[ $term_id ] = ( $tax === 'product_brand' );
    }

    /**
     * Find the product context for an attachment-level filter callback.
     *  - First preference: the WC loop's global $product (set on shop/PDP)
     *  - Second: get_the_ID() when the current loop post is a `product` type
     *  - Returns 0 when we have no product context (admin lists, sidebars,
     *    non-product pages) — caller passes the original value through.
     */
    private static function current_product_id() {
        // Only trust the loop's global $product while we're ACTUALLY inside the
        // main loop. On shop/archive pages WooCommerce leaves the global $product
        // set to the LAST product even after the loop ends — so header/footer/
        // widget attachment lookups (e.g. the site logo) would otherwise pick up
        // that product's id and get swapped for its CDN image / out-of-stock
        // placeholder. Gating on in_the_loop() prevents that leak.
        if ( ! in_the_loop() ) {
            return 0;
        }
        global $product;
        if ( $product instanceof \WC_Product && method_exists( $product, 'get_id' ) ) {
            return (int) $product->get_id();
        }
        $loop_id = get_the_ID();
        if ( $loop_id && get_post_type( $loop_id ) === 'product' ) {
            return (int) $loop_id;
        }
        return 0;
    }

    /**
     * Override the [url, width, height, is_intermediate] tuple WP returns for
     * any attachment fetched while a WC product is the current context AND
     * that product has _msce_image_url set. This is the hook most custom
     * themes hit when they build their own <img> tags from a thumbnail ID.
     *
     * @param array|false $image
     * @param int         $attachment_id
     * @param string|int[] $size
     * @param bool        $icon
     */
    public static function filter_attachment_image_src( $image, $attachment_id, $size, $icon ) {
        if ( ! is_array( $image ) ) {
            return $image;
        }

        // Critical guard — never replace a brand thumbnail with a product CDN
        // URL. Symptoms before this guard: admin uploads a fresh brand logo
        // via WP backend → on the brand archive, the page is inside a product
        // loop, so current_product_id() returns the first product → our code
        // happily swapped the brand logo URL with that product's image. Result
        // was the customer seeing a part image where the brand logo should be.
        if ( self::is_brand_attachment( (int) $attachment_id ) ) {
            return $image;
        }

        $product_id = self::current_product_id();
        if ( $product_id <= 0 ) {
            return $image;
        }
        $url = self::url_for_product( $product_id );
        if ( $url === '' ) {
            return $image;
        }
        // Replace the URL; keep WP's reported width/height so themes that
        // build <img width=… height=…> still get sensible numbers.
        $image[0] = $url;
        return $image;
    }

    /**
     * Decide whether an attachment is one we use as a brand logo. Two
     * signals, both fast:
     *
     *   1. Legacy plugin-created brand attachments carry the
     *      `_msce_brand_attachment = 1` postmeta flag (from older versions
     *      that owned the upload flow themselves).
     *   2. Attachments uploaded by an admin via the brand taxonomy edit screen
     *      don't have that flag, but they ARE referenced by some brand term's
     *      `thumbnail_id` term meta — one indexed lookup catches them.
     *
     * Result is memoized per request so the brand archive loop doesn't
     * re-query for every product card.
     */
    private static function is_brand_attachment( $attachment_id ) {
        static $cache = [];
        if ( $attachment_id <= 0 ) {
            return false;
        }
        if ( isset( $cache[ $attachment_id ] ) ) {
            return $cache[ $attachment_id ];
        }
        // Plugin-created brand attachment (legacy upload flow). These are
        // ALWAYS brand images and should never be product-CDN-substituted.
        if ( get_post_meta( $attachment_id, '_msce_brand_attachment', true ) ) {
            return $cache[ $attachment_id ] = true;
        }
        // NOTE: the auto-generated brand placeholder (`_msce_brand_placeholder`)
        // is intentionally NOT treated as a brand attachment here. The same
        // image is also wired in as every product's `_thumbnail_id` so WC has
        // *something* to render. On shop / category cards we WANT the
        // product-CDN substitution to replace it with the supplier image —
        // the placeholder is only the visible fallback inside a true brand
        // context, which is decided by current_product_id() returning 0.
        //
        // Real admin-uploaded brand attachments (referenced by some brand
        // term's `thumbnail_id` term meta) get caught here:
        global $wpdb;
        $found = $wpdb->get_var( $wpdb->prepare(
            "SELECT 1 FROM {$wpdb->termmeta} WHERE meta_key = 'thumbnail_id' AND meta_value = %s LIMIT 1",
            (string) $attachment_id
        ) );
        return $cache[ $attachment_id ] = (bool) $found;
    }


    /**
     * Direct URL-only lookup (wp_get_attachment_url). Less common than _src
     * above but still used by some themes for OG-tag generation, JSON-LD,
     * or gallery shortcodes.
     */
    public static function filter_attachment_url( $url, $attachment_id ) {
        // Same guard as filter_attachment_image_src — don't substitute a
        // brand logo URL with a product CDN URL just because we happen to be
        // inside a product loop on the brand archive.
        if ( self::is_brand_attachment( (int) $attachment_id ) ) {
            return $url;
        }
        $product_id = self::current_product_id();
        if ( $product_id <= 0 ) {
            return $url;
        }
        $cdn = self::url_for_product( $product_id );
        return $cdn !== '' ? $cdn : $url;
    }

    /**
     * Image-attribute filter — fires when wp_get_attachment_image() builds the
     * src/srcset/sizes/class hash. We drop srcset + sizes here so the browser
     * doesn't second-guess our single CDN URL with mismatched intermediate
     * sizes that point at the placeholder file.
     *
     * @param string[] $attr
     * @param \WP_Post $attachment
     * @param string|int[] $size
     */
    public static function filter_attachment_attributes( $attr, $attachment, $size ) {
        // Don't rewrite a brand thumbnail just because we happen to be inside
        // a product loop on the brand archive — same bug class as the one
        // fixed in filter_attachment_image_src.
        if ( $attachment instanceof \WP_Post && self::is_brand_attachment( (int) $attachment->ID ) ) {
            return $attr;
        }
        $product_id = self::current_product_id();
        if ( $product_id <= 0 ) {
            return $attr;
        }
        $url = self::url_for_product( $product_id );
        if ( $url === '' ) {
            return $attr;
        }
        $attr['src'] = esc_url( $url );
        unset( $attr['srcset'], $attr['sizes'] );
        // Encourage non-blocking decode. Don't override an explicit
        // decoding="sync" if one's already set (some themes set this on
        // hero images intentionally).
        if ( ! isset( $attr['decoding'] ) ) {
            $attr['decoding'] = 'async';
        }
        return $attr;
    }

    /**
     * Replace `src=`, drop `srcset=` and `sizes=` (we only have one CDN URL,
     * not a responsive size set), add `decoding="async"` if missing so image
     * decoding doesn't block the main thread. Loading=lazy/eager is left
     * alone — WP's wp_lazy_loading_enabled() already picked the right value
     * based on the image's position on the page.
     *
     * Operates on the first `<img>` it finds — which is the product
     * thumbnail in every template that ships with WC.
     */
    private static function swap_img_src( $html, $new_url ) {
        $new_url_esc = esc_url( $new_url );
        $patched = preg_replace(
            '#\bsrc\s*=\s*("[^"]*"|\'[^\']*\')#i',
            'src="' . $new_url_esc . '"',
            $html,
            1
        );
        if ( $patched !== null ) {
            $html = $patched;
        }
        // srcset / sizes would point at the placeholder's intermediate sizes
        // — strip them so the browser doesn't second-guess our single CDN URL.
        $html = preg_replace( '#\s+srcset\s*=\s*("[^"]*"|\'[^\']*\')#i', '', $html );
        $html = preg_replace( '#\s+sizes\s*=\s*("[^"]*"|\'[^\']*\')#i',  '', $html );
        // Add decoding="async" if the tag doesn't already have a decoding attr.
        if ( stripos( $html, ' decoding=' ) === false ) {
            $html = preg_replace( '/<img\b/i', '<img decoding="async"', $html, 1 );
        }
        return $html;
    }
}
