<?php
/**
 * Shipping rate display rules.
 *
 * Business rule: flat $9.95 shipping under $100, FREE at $100 and above — and
 * only ONE option ever shows (never both "Free shipping" and "Shipping
 * Charges" together).
 *
 * This decides entirely in code from the cart total, so it works regardless of
 * how the Free Shipping method's "minimum order amount" is configured:
 *   - total >= $100  -> keep ONLY free_shipping (drop flat rate)
 *   - total <  $100  -> keep ONLY the flat rate (drop free_shipping)
 *
 * @package TechOneChildUnified
 */

defined( 'ABSPATH' ) || exit;

/** Free-shipping threshold. */
if ( ! defined( 'APK_FREE_SHIPPING_MIN' ) ) {
	define( 'APK_FREE_SHIPPING_MIN', 100.0 );
}

/**
 * Force exactly one shipping option based on the cart total.
 *
 * @param array $rates   Available shipping rates for the package.
 * @param array $package The shipping package.
 * @return array
 */
function apk_single_shipping_rate( $rates, $package = array() ) {
	if ( ! is_array( $rates ) || empty( $rates ) ) {
		return $rates;
	}

	// Cart total used for the threshold: package contents total (subtotal of
	// items in this package). Falls back to the cart subtotal.
	$total = 0.0;
	if ( isset( $package['contents_cost'] ) ) {
		$total = (float) $package['contents_cost'];
	} elseif ( function_exists( 'WC' ) && WC() && WC()->cart ) {
		$total = (float) WC()->cart->get_displayed_subtotal();
	}

	// Split rates by method.
	$free = array();
	$flat = array();
	foreach ( $rates as $id => $rate ) {
		if ( ! is_object( $rate ) ) {
			continue;
		}
		if ( 'free_shipping' === $rate->get_method_id() ) {
			$free[ $id ] = $rate;
		} else {
			$flat[ $id ] = $rate;
		}
	}

	if ( $total >= APK_FREE_SHIPPING_MIN ) {
		// Qualifies for free shipping -> show only free (if a free rate exists).
		return ! empty( $free ) ? $free : $rates;
	}

	// Below threshold -> show only the paid rate(s) (if any exist).
	return ! empty( $flat ) ? $flat : $rates;
}
add_filter( 'woocommerce_package_rates', 'apk_single_shipping_rate', 100, 2 );
