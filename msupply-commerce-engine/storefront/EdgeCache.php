<?php
/**
 * @package MSCE
 */

namespace MSCE\Storefront;

use MSCE\Catalog\CatalogBuilder;

defined( 'ABSPATH' ) || exit;

/**
 * Cache-Control headers that let Cloudflare (already in front of the site) keep ANONYMOUS catalogue
 * listing pages for a while. OFF by default; switch on in the Catalogue tab after the Cloudflare cache
 * rule exists (see _audit/cloudflare-rules.md).
 *
 *  - Only shop / category / brand listings by default. Product pages hold a per-visitor add-to-cart nonce
 *    and live stock, so they are cached only if "edge_cache_products" is switched on too.
 *  - Never for logged-in users, visitors with a cart / WooCommerce session, non-GET requests, error or
 *    degraded responses.
 *  - s-maxage is for the shared cache (Cloudflare); browsers get max-age=0 so they always revalidate.
 */
final class EdgeCache {

    /**
     * Headers to send, or [] to leave the response alone.
     *
     * @param array<string,mixed> $ctx kind (shop|category|brand|product), logged_in, cookies (array), method, status, degraded
     * @param array<string,mixed> $s   catalogue settings
     * @return array<string,string>
     */
    public static function headers( array $ctx, array $s ) {
        if ( empty( $s['edge_cache'] ) ) {
            return [];
        }
        $kind = (string) ( $ctx['kind'] ?? '' );
        if ( ! in_array( $kind, [ 'shop', 'category', 'brand', 'product' ], true ) ) {
            return [];
        }
        if ( $kind === 'product' && empty( $s['edge_cache_products'] ) ) {
            return [];
        }
        if ( ! empty( $ctx['logged_in'] ) || ! empty( $ctx['degraded'] ) || ( $ctx['method'] ?? 'GET' ) !== 'GET' || (int) ( $ctx['status'] ?? 200 ) !== 200 ) {
            return [];
        }
        foreach ( array_keys( (array) ( $ctx['cookies'] ?? [] ) ) as $name ) {
            if ( preg_match( '/^(wordpress_logged_in|wp_woocommerce_session|woocommerce_items_in_cart|woocommerce_cart_hash|comment_author)/', (string) $name ) ) {
                return [];
            }
        }
        $ttl = max( 60, min( 86400, (int) ( $s['edge_ttl'] ?? 900 ) ) );
        return [
            'Cache-Control' => 'public, max-age=0, s-maxage=' . $ttl . ', stale-while-revalidate=60, stale-if-error=600',
        ];
    }

    /**
     * Send the headers for the current request.
     *
     * @return array<string,string> what was sent
     */
    public static function send( $kind, $degraded = false ) {
        $h = self::headers( [
            'kind'      => $kind,
            'logged_in' => function_exists( 'is_user_logged_in' ) && is_user_logged_in(),
            'cookies'   => $_COOKIE, // phpcs:ignore WordPress.Security.NonceVerification.Recommended
            'method'    => isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( (string) $_SERVER['REQUEST_METHOD'] ) : 'GET',
            'status'    => 200,
            'degraded'  => $degraded,
        ], CatalogBuilder::settings() );
        foreach ( $h as $k => $v ) {
            header( $k . ': ' . $v, true );
        }
        return $h;
    }
}
