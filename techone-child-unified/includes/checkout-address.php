<?php
/**
 * Google Places autocomplete on the checkout BILLING address.
 *
 * Typing in the billing "Street address" field shows address suggestions
 * (via the Supplier Hub PlacesService proxy — key stays server-side). Picking
 * one auto-fills Address 1, City, State, ZIP, and Country.
 *
 * Prints its script only on the checkout page, and only when the Hub's
 * ShubLocationApi is available (location feature enabled + key configured).
 *
 * @package TechOneChildUnified
 */

defined( 'ABSPATH' ) || exit;

/**
 * Inline the checkout billing-address autocomplete script.
 */
function apk_checkout_billing_autocomplete() {
	if ( ! function_exists( 'is_checkout' ) || ! is_checkout() || is_wc_endpoint_url( 'order-received' ) ) {
		return;
	}
	?>
	<script>
	( function () {
		function ready( fn ) {
			if ( document.readyState !== 'loading' ) { fn(); }
			else { document.addEventListener( 'DOMContentLoaded', fn ); }
		}

		ready( function () {
			var input = document.getElementById( 'billing_address_1' );
			if ( ! input || ! window.ShubLocationApi || input.dataset.shubAcBound ) { return; }
			input.dataset.shubAcBound = '1';

			// Build a dropdown container anchored under the field.
			var wrap = input.parentNode;
			wrap.style.position = wrap.style.position || 'relative';
			var list = document.createElement( 'ul' );
			list.className = 'shub-ac-list';
			list.setAttribute( 'role', 'listbox' );
			wrap.appendChild( list );

			var session = 's' + Math.random().toString( 36 ).slice( 2 ) + Date.now();
			function newSession() { session = 's' + Math.random().toString( 36 ).slice( 2 ) + Date.now(); }

			function clearList() { list.innerHTML = ''; list.style.display = 'none'; }

			function setField( id, value ) {
				var el = document.getElementById( id );
				if ( el && value ) {
					el.value = value;
					// Trigger change so WC/select2 + our validation react.
					el.dispatchEvent( new Event( 'change', { bubbles: true } ) );
				}
			}

			function setSelect( id, code ) {
				var el = document.getElementById( id );
				if ( ! el || ! code ) { return; }
				el.value = code;
				// WooCommerce state/country use select2 — notify it via jQuery if present.
				if ( window.jQuery ) { window.jQuery( el ).val( code ).trigger( 'change' ); }
				else { el.dispatchEvent( new Event( 'change', { bubbles: true } ) ); }
			}

			function fill( addr ) {
				if ( ! addr ) { return; }
				// Country + state FIRST (they repopulate dependent fields in WC).
				setSelect( 'billing_country', addr.country );
				setSelect( 'billing_state', addr.state_code || addr.state );
				setField( 'billing_address_1', addr.address_1 );
				setField( 'billing_city', addr.city );
				setField( 'billing_postcode', addr.postcode );
			}

			var timer = null;
			input.addEventListener( 'input', function () {
				var q = ( input.value || '' ).trim();
				clearTimeout( timer );
				if ( q.length < 3 ) { clearList(); return; }
				timer = setTimeout( function () {
					window.ShubLocationApi.autocomplete( q, session, function ( err, preds ) {
						list.innerHTML = '';
						if ( err || ! preds || ! preds.length ) { list.style.display = 'none'; return; }
						preds.forEach( function ( p ) {
							var li = document.createElement( 'li' );
							li.className = 'shub-ac-item';
							li.textContent = p.description || p.main;
							li.addEventListener( 'mousedown', function ( e ) {
								// mousedown (not click) so it fires before the input blur.
								e.preventDefault();
								input.value = p.description || p.main || '';
								clearList();
								window.ShubLocationApi.placeAddress( p.place_id, session, function ( e2, addr ) {
									newSession();
									if ( ! e2 && addr ) { fill( addr ); }
								} );
							} );
							list.appendChild( li );
						} );
						list.style.display = 'block';
					} );
				}, 250 );
			} );

			input.addEventListener( 'blur', function () { setTimeout( clearList, 150 ); } );
		} );
	} )();
	</script>
	<?php
}
add_action( 'wp_footer', 'apk_checkout_billing_autocomplete', 30 );

/*
|--------------------------------------------------------------------------
| Remove the separate shipping address (billing is the delivery address)
|--------------------------------------------------------------------------
| The store uses ONE address (billing). We hide the "ship to a different
| address" option on checkout + My Account, and copy billing -> shipping so
| orders still carry a valid shipping address for the supplier order APIs.
*/

/**
 * Hide the "Ship to a different address?" checkbox + shipping fields on
 * checkout by forcing the toggle off and removing the shipping fieldset.
 */
add_filter( 'woocommerce_cart_needs_shipping_address', '__return_false' );

/**
 * Remove the shipping address fields from the checkout field set.
 *
 * @param array $fields
 * @return array
 */
function apk_remove_shipping_checkout_fields( $fields ) {
	if ( isset( $fields['shipping'] ) ) {
		unset( $fields['shipping'] );
	}
	return $fields;
}
add_filter( 'woocommerce_checkout_fields', 'apk_remove_shipping_checkout_fields', 100 );

/**
 * On the My Account "Addresses" page, show only Billing (hide Shipping).
 *
 * @param array $items
 * @return array
 */
function apk_myaccount_hide_shipping_address( $items ) {
	// This filters the address types shown on the edit-address screen.
	if ( isset( $items['shipping'] ) ) {
		unset( $items['shipping'] );
	}
	return $items;
}
add_filter( 'woocommerce_my_account_get_addresses', 'apk_myaccount_hide_shipping_address', 100 );

/**
 * Copy billing -> shipping on every order so supplier APIs + shipping have a
 * valid ship-to, even though we never collect a separate shipping address.
 *
 * @param WC_Order $order
 */
function apk_copy_billing_to_shipping( $order ) {
	if ( ! $order instanceof WC_Order ) {
		return;
	}
	$order->set_shipping_first_name( $order->get_billing_first_name() );
	$order->set_shipping_last_name( $order->get_billing_last_name() );
	$order->set_shipping_company( $order->get_billing_company() );
	$order->set_shipping_address_1( $order->get_billing_address_1() );
	$order->set_shipping_address_2( $order->get_billing_address_2() );
	$order->set_shipping_city( $order->get_billing_city() );
	$order->set_shipping_state( $order->get_billing_state() );
	$order->set_shipping_postcode( $order->get_billing_postcode() );
	$order->set_shipping_country( $order->get_billing_country() );
	if ( is_callable( array( $order, 'set_shipping_phone' ) ) ) {
		$order->set_shipping_phone( $order->get_billing_phone() );
	}
}
add_action( 'woocommerce_checkout_create_order', 'apk_copy_billing_to_shipping', 20 );
