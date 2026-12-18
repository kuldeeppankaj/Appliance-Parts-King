<?php
/**
 * Public helper functions.
 *
 * @package WC_Product_Markup_Rules
 */

declare( strict_types=1 );

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! function_exists( 'get_markup_price' ) ) {
	/**
	 * Calculate the marked-up price for a base price.
	 *
	 * Reusable global wrapper around the calculator. Returns the original
	 * price unchanged when the system is disabled or no active rule matches.
	 *
	 * @param float|int|string $price Base price to mark up.
	 * @return float Final (possibly marked-up) price.
	 */
	function get_markup_price( $price ): float {
		return \WC_Product_Markup_Rules\Markup_Calculator::get_markup_price( (float) $price );
	}
}

if ( ! function_exists( 'wc_pmr_get_markup_price' ) ) {
	/**
	 * Prefixed alias of get_markup_price() to avoid naming collisions.
	 *
	 * @param float|int|string $price Base price to mark up.
	 * @return float Final (possibly marked-up) price.
	 */
	function wc_pmr_get_markup_price( $price ): float {
		return \WC_Product_Markup_Rules\Markup_Calculator::get_markup_price( (float) $price );
	}
}
