<?php

declare( strict_types=1 );

namespace SupplierHub\Backorder;

/**
 * Hands Zoho the backorder signal (the customer email is a Zoho workflow — the
 * theme keeps every WooCommerce order email disabled).
 *
 * Backorder order lines are sent with Product_Details `Line_Status` = "back
 * order" (configurable). That is an EXISTING subform field, so no new Zoho field
 * is introduced; non-backorder lines are untouched. The order-level `Status`
 * already forwards the WC slug, so `msce-backorder` reaches Zoho on every
 * status change as it does today.
 */
final class BackorderZoho {

	public function register(): void {
		add_filter( 'shub_zoho_line_status', array( $this, 'lineStatus' ), 10, 3 );
	}

	/**
	 * @param mixed                  $status Value the Zoho module would send.
	 * @param \WC_Order              $order
	 * @param \WC_Order_Item_Product $item
	 * @return mixed
	 */
	public function lineStatus( $status, $order = null, $item = null ) {
		if ( $item instanceof \WC_Order_Item && '1' === (string) $item->get_meta( BackorderState::LINE_META ) ) {
			return BackorderConfig::zohoLineStatus();
		}

		return $status;
	}
}
