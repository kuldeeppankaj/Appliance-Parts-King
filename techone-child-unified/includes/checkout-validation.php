<?php
/**
 * Checkout validation (unified storefront).
 *
 * Three concerns, all scoped to the checkout page:
 *   1. Phone field — digits only, hard-capped at 10 (keypress + paste), with an
 *      inline, auto-hiding error message and a blur "valid length" check.
 *   2. Server-side format validation — phone must be 10 digits and US ZIP must
 *      be 5 digits (WooCommerce already enforces "required", so we only add the
 *      FORMAT rules here to avoid duplicate "is required" errors).
 *   3. Stripe Express Checkout gate — Google Pay / Apple Pay / Link buttons stay
 *      hidden until the required billing fields are filled and valid, so the
 *      express popup can't submit an incomplete order.
 *
 * Loaded from functions.php. Presentation/behaviour only — does not touch the
 * Supplier Hub cart/order flow.
 *
 * @package TechOneChildUnified
 */

defined( 'ABSPATH' ) || exit;

/**
 * Server-side FORMAT validation for phone + US ZIP.
 *
 * Runs after WooCommerce's built-in required-field validation, so we only add
 * the extra format rules (not "required", which is already handled by the
 * billing_phone required filter + core postcode validation).
 *
 * @param array    $data   Posted checkout data.
 * @param WP_Error $errors Error accumulator.
 */
function apk_checkout_format_validation( $data, $errors ) {
	$country = isset( $data['billing_country'] ) ? (string) $data['billing_country'] : '';

	// Phone: require exactly 10 digits (ignoring any formatting characters).
	if ( ! empty( $data['billing_phone'] ) ) {
		$digits = preg_replace( '/\D/', '', (string) $data['billing_phone'] );
		if ( 10 !== strlen( $digits ) ) {
			$errors->add(
				'billing_phone_format',
				__( 'Please enter a valid 10-digit phone number.', 'woocommerce' )
			);
		}
	}

	// ZIP: US postcodes must be exactly 5 digits. Leave other countries to
	// WooCommerce's own per-country postcode validation.
	if ( 'US' === $country && ! empty( $data['billing_postcode'] ) ) {
		$zip = preg_replace( '/\s/', '', (string) $data['billing_postcode'] );
		if ( ! preg_match( '/^\d{5}$/', $zip ) ) {
			$errors->add(
				'billing_postcode_format',
				__( 'Please enter a valid 5-digit ZIP code.', 'woocommerce' )
			);
		}
	}
}
add_action( 'woocommerce_after_checkout_validation', 'apk_checkout_format_validation', 10, 2 );

/**
 * Front-end checkout validation + Stripe Express Checkout gate.
 *
 * Printed in the footer on the checkout page only.
 */
function apk_checkout_validation_scripts() {
	if ( ! function_exists( 'is_checkout' ) || ! is_checkout() ) {
		return;
	}
	?>
	<style>
		.apk-phone-error { color: #d63638; font-size: 13px; display: none; margin-top: 4px; }

		/* Stripe Express Checkout stays hidden until billing fields are valid. */
		#wc-stripe-express-checkout-element,
		#wc-stripe-express-checkout-element-googlePay,
		#wc-stripe-express-checkout-element-link {
			display: none !important;
		}
		body.apk-show-express #wc-stripe-express-checkout-element,
		body.apk-show-express #wc-stripe-express-checkout-element-googlePay,
		body.apk-show-express #wc-stripe-express-checkout-element-link {
			display: block !important;
		}

		/* Place Order button: visible but greyed until valid, with a block
		 * ("not-allowed") cursor. We keep pointer events ON so the cursor shows,
		 * and block the actual click in JS instead. */
		#place_order.apk-disabled,
		button.wc-block-components-checkout-place-order-button.apk-disabled {
			opacity: 0.5 !important;
			cursor: not-allowed !important;
		}
	</style>
	<script>
	jQuery( function ( $ ) {

		/* ---- 0. Force the phone field to REQUIRED on the client. ----
		 * The PHP filter marks phone required, but the Checkout Block / Stripe
		 * re-renders the field on load and resets it to "(optional)". Re-apply
		 * required + strip the "(optional)" label text after every render. */
		function forcePhoneRequired() {
			var $phone = $( '#billing_phone' );
			if ( ! $phone.length ) { return; }

			$phone.prop( 'required', true ).attr( 'required', 'required' );

			// The field row: classic markup uses <p class="form-row" id="billing_phone_field">.
			var $row = $phone.closest( '.form-row, .wc-block-components-text-input, p' );

			// Ensure the row carries the "validate-required" class WooCommerce uses.
			$row.addClass( 'validate-required' );

			// Fix the label: drop "(optional)", add the required asterisk if absent.
			var $label = $row.find( 'label' ).first();
			if ( $label.length ) {
				// Remove any explicit "(optional)" span WooCommerce injects.
				$label.find( '.optional' ).remove();

				// Clean stray "(optional)" text and ensure a required marker.
				var html = $label.html() || '';
				html = html.replace( /\s*\(optional\)\s*/i, '' );
				if ( -1 === html.indexOf( 'required' ) && -1 === html.indexOf( '*' ) ) {
					html = html.replace( /\s*$/, '' ) +
						' <abbr class="required" title="required">*</abbr>';
				}
				$label.html( html );
			}
		}

		/* ---- 1. Phone field: digits only, hard cap 10, inline error. ---- */
		function bindPhone() {
			var $phone = $( '#billing_phone' );
			if ( ! $phone.length || $phone.data( 'apkBound' ) ) {
				return;
			}
			$phone.data( 'apkBound', true );

			var $wrap = $phone.closest( '.woocommerce-input-wrapper' );
			if ( ! $wrap.length ) { $wrap = $phone.parent(); }

			var $err = $wrap.find( '.apk-phone-error' );
			if ( ! $err.length ) {
				$err = $( '<span class="apk-phone-error"></span>' );
				$wrap.append( $err );
			}

			var errTimer;
			function showError( msg ) {
				$err.text( msg ).stop( true, true ).show();
				clearTimeout( errTimer );
				errTimer = setTimeout( function () { $err.fadeOut(); }, 3000 );
			}

			// Block non-digit keystrokes (allow control keys).
			$phone.on( 'keypress', function ( e ) {
				var code = e.which || e.keyCode;
				if ( 8 === code || 46 === code || 37 === code || 39 === code || 0 === code ) {
					return true;
				}
				if ( code < 48 || code > 57 ) {
					e.preventDefault();
					showError( 'Please use numbers only (0-9).' );
					return false;
				}
			} );

			// Enforce digits-only + max 10 on any input (covers paste/autofill).
			$phone.on( 'input', function () {
				var digits = ( $( this ).val() || '' ).replace( /\D/g, '' );
				if ( digits.length > 10 ) {
					digits = digits.slice( 0, 10 );
					showError( 'Maximum 10 digits allowed.' );
				}
				if ( digits !== $( this ).val() ) {
					$( this ).val( digits );
				}
			} );

			// Length check on blur.
			$phone.on( 'blur', function () {
				var digits = ( $( this ).val() || '' ).replace( /\D/g, '' );
				if ( 10 !== digits.length ) {
					showError( 'Please enter a valid 10-digit number.' );
				}
			} );
		}

		/* ---- 2. Required-field + format validation, gating Express Checkout. ---- */
		var REQUIRED = [
			'#billing_first_name',
			'#billing_last_name',
			'#billing_email',
			'#billing_phone',
			'#billing_address_1',
			'#billing_city',
			'#billing_postcode'
		];

		function validateFields() {
			var valid = true;

			REQUIRED.forEach( function ( sel ) {
				var $f = $( sel );
				if ( ! $f.length ) { return; }
				var v = ( $f.val() || '' ).trim();
				if ( '' === v ) {
					valid = false;
					$f.css( 'border-color', '#d63638' );
				} else {
					$f.css( 'border-color', '' );
				}
			} );

			// Email format.
			var email = ( $( '#billing_email' ).val() || '' ).trim();
			if ( email && ! /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test( email ) ) {
				valid = false;
				$( '#billing_email' ).css( 'border-color', '#d63638' );
			}

			// Phone = 10 digits.
			var phone = ( $( '#billing_phone' ).val() || '' ).replace( /\D/g, '' );
			if ( phone && phone.length < 10 ) {
				valid = false;
				$( '#billing_phone' ).css( 'border-color', '#d63638' );
			}

			// ZIP = 5 digits (US). Only enforce strict format when country is US.
			var country = $( '#billing_country' ).val() || 'US';
			var zip = ( $( '#billing_postcode' ).val() || '' ).replace( /\s/g, '' );
			if ( 'US' === country ) {
				if ( ! /^\d{5}$/.test( zip ) ) {
					valid = false;
					$( '#billing_postcode' ).css( 'border-color', '#d63638' );
				} else {
					$( '#billing_postcode' ).css( 'border-color', '' );
				}
			}

			$( 'body' ).toggleClass( 'apk-show-express', valid );

			// Enable/disable the Place Order button (classic + Checkout Block).
			// Kept visible but greyed + unclickable until every field is valid.
			var $place = $( '#place_order, button.wc-block-components-checkout-place-order-button' );
			if ( $place.length ) {
				$place.prop( 'disabled', ! valid )
					.toggleClass( 'apk-disabled', ! valid );
			}

			return valid;
		}

		/* ---- 3. Wire it up. ---- */
		forcePhoneRequired();
		bindPhone();
		validateFields();

		$( document ).on(
			'keyup change input blur',
			REQUIRED.join( ',' ) + ', #billing_country',
			validateFields
		);

		// WooCommerce re-renders the checkout form on totals refresh.
		$( document.body ).on( 'updated_checkout', function () {
			forcePhoneRequired();
			bindPhone();
			validateFields();
		} );

		// The Checkout Block re-renders asynchronously after page load; re-apply
		// the required state a few times to win against that late render.
		var _forceTries = 0;
		var _forceTimer = setInterval( function () {
			forcePhoneRequired();
			if ( ++_forceTries >= 5 ) { clearInterval( _forceTimer ); }
		}, 800 );

		// Guard: block the express popup if fields are invalid at click time.
		$( document ).on(
			'click',
			'#wc-stripe-express-checkout-element, #wc-stripe-express-checkout-element-googlePay, #wc-stripe-express-checkout-element-link',
			function ( e ) {
				if ( ! validateFields() ) {
					e.preventDefault();
					e.stopImmediatePropagation();
					e.stopPropagation();
					var $anchor = $( '.woocommerce-billing-fields' );
					if ( $anchor.length ) {
						$( 'html, body' ).animate( { scrollTop: $anchor.offset().top - 100 }, 400 );
					}
					window.alert( 'Please fill all required billing details correctly before using express checkout.' );
					return false;
				}
			}
		);

		// Guard: block clicks on the greyed Place Order button. pointer-events is
		// left ON so the "not-allowed" cursor shows, so we stop the click here.
		$( document ).on(
			'click',
			'#place_order.apk-disabled, button.wc-block-components-checkout-place-order-button.apk-disabled',
			function ( e ) {
				e.preventDefault();
				e.stopImmediatePropagation();
				return false;
			}
		);

		// Guard: block the classic checkout submit if fields are invalid (in case
		// the button gets re-enabled by other scripts). Server-side validation is
		// still the final authority.
		$( 'form.checkout' ).on( 'submit', function ( e ) {
			if ( ! validateFields() ) {
				e.preventDefault();
				e.stopImmediatePropagation();
				var $anchor = $( '.woocommerce-billing-fields' );
				if ( $anchor.length ) {
					$( 'html, body' ).animate( { scrollTop: $anchor.offset().top - 100 }, 400 );
				}
				return false;
			}
		} );
	} );
	</script>
	<?php
}
add_action( 'wp_footer', 'apk_checkout_validation_scripts' );
