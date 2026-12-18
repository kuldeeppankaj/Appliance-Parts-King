<?php
/**
 * @package MSCE
 */

namespace MSCE\Storefront;

use MSCE\Inventory\InventoryCache;

defined( 'ABSPATH' ) || exit;

/**
 * Live stock for the cards on the CURRENT page only (never the whole catalogue), like the
 * old shop did: each visible part is looked up through the inventory cache (cached rows are
 * reused, the supplier API is called only on a miss), then in-stock cards are moved first,
 * keeping their relative order. Switch off with define( 'APK_PERF_SHOP_NO_LIVE', true ).
 */
final class LiveStock {

    const MAX_LIVE = 48;

    /**
     * @param array<int,array<string,mixed>> $cards
     * @param object|null                    $cache  object with get_or_fetch( $sku, $make, $force ) (tests inject one)
     * @return array<int,array<string,mixed>>
     */
    public static function apply( array $cards, $cache = null ) {
        if ( defined( 'APK_PERF_SHOP_NO_LIVE' ) && APK_PERF_SHOP_NO_LIVE ) {
            return $cards;
        }
        if ( $cache === null ) {
            if ( ! class_exists( InventoryCache::class ) ) {
                return $cards;
            }
            $cache = new InventoryCache();
        }
        $n = 0;
        foreach ( $cards as $i => $c ) {
            if ( $n++ >= self::MAX_LIVE ) {
                break;
            }
            if ( $c['sku'] === '' ) {
                continue;
            }
            try {
                $row = $cache->get_or_fetch( $c['sku'], $c['make'], false );
            } catch ( \Throwable $e ) {
                continue; // keep the stored value for this part.
            }
            if ( is_array( $row ) && array_key_exists( 'total_warehouse_qty', $row ) ) {
                $cards[ $i ]['in_stock'] = ( (int) $row['total_warehouse_qty'] > 0 ) && empty( $row['is_discontinued'] );
            }
        }
        $in  = [];
        $out = [];
        foreach ( $cards as $c ) {
            if ( $c['in_stock'] ) {
                $in[] = $c;
            } else {
                $out[] = $c;
            }
        }
        return array_merge( $in, $out );
    }
}
