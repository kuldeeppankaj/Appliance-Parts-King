<?php
/**
 * Checkout login / registration behaviour.
 *
 * Goals:
 *   1. Show BOTH the login form and a registration form on the checkout page
 *      (login stays required — no guest checkout).
 *   2. After logging in OR registering FROM the checkout page, return the
 *      customer to checkout — never redirect them to My Account.
 *
 * Theme-side only; does not touch the Supplier Hub flow.
 *
 * @package TechOneChildUnified
 */

defined( 'ABSPATH' ) || exit;

/**
 * Keep login + registration on the checkout page.
 *
 * WooCommerce redirects to My Account after login/registration by default.
 * When the request originated from checkout, send them back to checkout instead.
 */
function apk_redirect_auth_to_checkout( $redirect ) {
	// Only override when the auth request came from the checkout page.
	$from_checkout = false;

	// Referer check (login/register forms POST from the checkout page).
	$referer = wp_get_referer();
	if ( $referer && false !== strpos( $referer, wc_get_page_permalink( 'checkout' ) ) ) {
		$from_checkout = true;
	}

	// Explicit marker we add to the checkout forms (survives even if referer is
	// stripped by a proxy/cache).
	if ( isset( $_REQUEST['redirect_to_checkout'] ) && '1' === (string) $_REQUEST['redirect_to_checkout'] ) { // phpcs:ignore WordPress.Security.NonceVerification
		$from_checkout = true;
	}

	if ( $from_checkout ) {
		return wc_get_page_permalink( 'checkout' );
	}

	return $redirect;
}
add_filter( 'woocommerce_login_redirect', 'apk_redirect_auth_to_checkout', 20 );
add_filter( 'woocommerce_registration_redirect', 'apk_redirect_auth_to_checkout', 20 );

/**
 * Add a hidden marker to the checkout login + register forms so the redirect
 * filter can reliably detect a checkout-originated auth.
 */
function apk_checkout_auth_marker() {
	if ( ! function_exists( 'is_checkout' ) || ! is_checkout() ) {
		return;
	}
	echo '<input type="hidden" name="redirect_to_checkout" value="1" />';
}
add_action( 'woocommerce_login_form', 'apk_checkout_auth_marker' );
add_action( 'woocommerce_register_form', 'apk_checkout_auth_marker' );

/*
 * The two-column login (left) + register (right) layout on checkout is rendered
 * directly by the theme's woocommerce/checkout/form-login.php override — it
 * mirrors the My Account form-login.php structure so one CSS rule styles both.
 */
