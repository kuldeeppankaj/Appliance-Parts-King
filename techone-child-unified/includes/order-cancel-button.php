<?php
/**
 * Customer "Cancel Order" button + handler (My Account).
 *
 * Shows a "Cancel Order" button on the My Account order views for orders that are
 * still cancellable, and on click moves the WC order to "cancelled". The Hub's
 * OrderCancelModule (hooked to the status change) then cancels the order with
 * each supplier (mSupply /orders/cancel, Encompass Canceller) and confirms or
 * reverts the status based on the API results.
 *
 * Flow (mirrors the old Encompass cancel UX):
 *   button → admin-post handler (nonce) → status = cancelled → supplier cancel
 *          → redirect back to the order with a notice.
 *
 * @package TechOneChildUnified
 */

defined( 'ABSPATH' ) || exit;

/** Statuses from which a customer may still cancel. */
function shub_cancellable_statuses() {
	/**
	 * Delivered/completed/already-cancelled/refunded are NOT cancellable.
	 * Shipped states are still cancellable up front (supplier API decides).
	 */
	return apply_filters(
		'shub_cancellable_statuses',
		array( 'pending', 'processing', 'on-hold', 'shipped', 'shub-shipped', 'msce-backorder' )
	);
}

/** Whether this order can be cancelled by the customer right now. */
function shub_order_is_cancellable( $order ) {
	if ( ! $order instanceof WC_Order ) {
		return false;
	}
	return in_array( $order->get_status(), shub_cancellable_statuses(), true );
}

/** Build the nonce-protected cancel URL for an order. */
function shub_order_cancel_url( $order ) {
	return wp_nonce_url(
		add_query_arg(
			array(
				'action'   => 'shub_cancel_order',
				'order_id' => $order->get_id(),
			),
			admin_url( 'admin-post.php' )
		),
		'shub_cancel_order_' . $order->get_id(),
		'shub_cancel_nonce'
	);
}

/**
 * Render the button on the My Account "view order" page (below order details).
 */
add_action( 'woocommerce_order_details_after_order_table', 'shub_render_cancel_button', 20 );
function shub_render_cancel_button( $order ) {
	if ( ! is_account_page() || ! shub_order_is_cancellable( $order ) ) {
		return;
	}
	// Only the order's owner may cancel.
	if ( (int) $order->get_customer_id() !== get_current_user_id() ) {
		return;
	}
	printf(
		'<p class="shub-cancel-order-wrap"><a href="%s" class="button shub-cancel-order" onclick="return confirm(%s);">%s</a></p>',
		esc_url( shub_order_cancel_url( $order ) ),
		esc_js( wp_json_encode( __( 'Are you sure you want to cancel this order?', 'techone' ) ) ),
		esc_html__( 'Cancel Order', 'techone' )
	);
}

/**
 * Also add a "Cancel" action on the My Account orders LIST (alongside View).
 */
add_filter( 'woocommerce_my_account_my_orders_actions', 'shub_add_cancel_list_action', 20, 2 );
function shub_add_cancel_list_action( $actions, $order ) {
	if ( shub_order_is_cancellable( $order ) && (int) $order->get_customer_id() === get_current_user_id() ) {
		$actions['shub_cancel'] = array(
			'url'  => shub_order_cancel_url( $order ),
			'name' => __( 'Cancel', 'techone' ),
		);
	}
	return $actions;
}

/**
 * Handle the cancel click: verify, set status to cancelled (fires the Hub cancel
 * module), then redirect back to the order with a notice.
 */
add_action( 'admin_post_shub_cancel_order', 'shub_handle_cancel_order' );
add_action( 'admin_post_nopriv_shub_cancel_order', 'shub_handle_cancel_order' );
function shub_handle_cancel_order() {
	$order_id = isset( $_GET['order_id'] ) ? (int) $_GET['order_id'] : 0;

	if ( $order_id <= 0
		|| empty( $_GET['shub_cancel_nonce'] )
		|| ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['shub_cancel_nonce'] ) ), 'shub_cancel_order_' . $order_id )
	) {
		wp_safe_redirect( wc_get_page_permalink( 'myaccount' ) );
		exit;
	}

	$order = wc_get_order( $order_id );
	if ( ! $order instanceof WC_Order || (int) $order->get_customer_id() !== get_current_user_id() ) {
		wp_safe_redirect( wc_get_page_permalink( 'myaccount' ) );
		exit;
	}

	$redirect = $order->get_view_order_url();

	// NOTE: wc_add_notice() is NOT available in the admin-post.php context (WC's
	// notice functions load on the front-end only). So we pass the result via a
	// query param and render the notice on the front-end order page instead.

	if ( ! shub_order_is_cancellable( $order ) ) {
		wp_safe_redirect( add_query_arg( 'shub_cancel', 'not_allowed', $redirect ) );
		exit;
	}

	// Move to cancelled — the Hub OrderCancelModule (hooked to the status change)
	// cancels with each supplier and confirms/reverts based on the API results.
	$order->update_status( 'cancelled', __( 'Cancelled by customer.', 'techone' ) );

	// Re-read: the cancel module may have reverted the status on API failure.
	$fresh  = wc_get_order( $order_id );
	$result = ( $fresh instanceof WC_Order && 'cancelled' === $fresh->get_status() ) ? 'ok' : 'failed';

	wp_safe_redirect( add_query_arg( 'shub_cancel', $result, $redirect ) );
	exit;
}

/**
 * Render the cancel result as a WooCommerce notice on the front-end order page
 * (where wc_add_notice IS available), based on the ?shub_cancel= query param.
 */
add_action( 'wp', 'shub_cancel_result_notice' );
function shub_cancel_result_notice() {
	if ( is_admin() || empty( $_GET['shub_cancel'] ) || ! function_exists( 'wc_add_notice' ) ) {
		return;
	}
	switch ( sanitize_text_field( wp_unslash( $_GET['shub_cancel'] ) ) ) {
		case 'ok':
			wc_add_notice( __( 'Your order has been cancelled.', 'techone' ), 'success' );
			break;
		case 'failed':
			wc_add_notice( __( 'We could not cancel your order with the supplier. Please contact support.', 'techone' ), 'error' );
			break;
		case 'not_allowed':
			wc_add_notice( __( 'This order can no longer be cancelled.', 'techone' ), 'error' );
			break;
	}
}
