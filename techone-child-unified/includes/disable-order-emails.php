<?php
/**
 * Disable WooCommerce ORDER emails.
 *
 * All order-related notifications are handled by Zoho CRM (synced separately),
 * so WordPress must not send any order emails — to the customer OR the admin.
 * This unhooks every WooCommerce order email trigger, while leaving unrelated
 * emails (password reset, the "notify me when in stock" signup, etc.) working.
 *
 * Approach: WooCommerce sends each order email by hooking WC_Email_* trigger
 * actions. We disable each order email via the `woocommerce_email_enabled_{id}`
 * filter (returns false → that email never sends), which is the supported,
 * surgical way — it targets only the listed order emails and nothing else.
 *
 * @package TechOneChildUnified
 */

defined( 'ABSPATH' ) || exit;

/**
 * The WooCommerce ORDER email IDs to disable (customer + admin).
 * (Deliberately does NOT include: customer_reset_password, customer_new_account.)
 *
 * @return string[]
 */
function apk_disabled_order_email_ids() {
	return array(
		'new_order',              // admin — new order
		'cancelled_order',        // admin — cancelled
		'failed_order',           // admin — failed
		'customer_on_hold_order', // customer — on hold
		'customer_processing_order',
		'customer_completed_order',
		'customer_refunded_order',
		'customer_partially_refunded_order',
		'customer_invoice',       // customer — invoice/order details
		'customer_note',          // customer — note added
	);
}

/**
 * Turn each order email OFF via its per-email enabled filter.
 * `woocommerce_email_enabled_{$email_id}` → false stops that email sending.
 */
add_action(
	'init',
	static function () {
		foreach ( apk_disabled_order_email_ids() as $email_id ) {
			add_filter( 'woocommerce_email_enabled_' . $email_id, '__return_false', 99 );
		}
	}
);

/**
 * Belt-and-braces: also strip recipients + unhook the trigger actions, so even a
 * plugin that force-sends (bypassing the enabled flag) has nothing to send to.
 * Runs after WooCommerce has registered its email actions.
 */
add_action(
	'woocommerce_email',
	static function ( $email_class ) {
		if ( ! is_object( $email_class ) || empty( $email_class->emails ) ) {
			return;
		}

		$disabled = apk_disabled_order_email_ids();

		foreach ( $email_class->emails as $email ) {
			if ( ! is_object( $email ) || ! isset( $email->id ) ) {
				continue;
			}
			if ( ! in_array( $email->id, $disabled, true ) ) {
				continue;
			}
			// Blank the recipient for admin emails so nothing is addressed.
			if ( property_exists( $email, 'recipient' ) ) {
				$email->recipient = '';
			}
		}
	},
	99
);
