<?php
/**
 * @package MSCE
 */

namespace MSCE\Storefront;

defined( 'ABSPATH' ) || exit;

/**
 * Displayed price of a catalogue product: the LIST price from the price file with the
 * "WooCommerce Product Markup Rules" markup applied. This is the same value the shop
 * showed before (that plugin marked up `_regular_price`), now computed from the table.
 */
final class Pricing {

    /** @param string|float|null $regular raw LIST price @return float|null null = no price */
    public static function display( $regular ) {
        if ( $regular === null || $regular === '' ) {
            return null;
        }
        $base = (float) $regular;
        if ( $base <= 0 ) {
            return null;
        }
        if ( function_exists( 'wc_pmr_get_markup_price' ) ) {
            return (float) wc_pmr_get_markup_price( $base );
        }
        return $base;
    }

    /** Price HTML in WooCommerce's loop format. */
    public static function html( $price ) {
        $amount = function_exists( 'wc_price' ) ? wc_price( $price ) : '$' . number_format( (float) $price, 2 );
        return '<span class="price">' . $amount . '</span>';
    }
}
