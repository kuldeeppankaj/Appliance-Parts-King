<?php
/**
 * Encompass order reference number helper.
 *
 * One place to build/read the reference. This also FIXES a theme inconsistency:
 * orders were created with referenceNumber1 = "appliance-{id}" and the meta was
 * saved lowercase, but the status cron queried with "APPLIANCE-{id}" (uppercase).
 * Here everything uses the exact value stored on the order (or the canonical
 * lowercase build), so create / status / cancel / return all agree.
 *
 * @package EncompassEngine
 */

namespace EncompassEngine\Order;

use EncompassEngine\Config\Settings;

defined( 'ABSPATH' ) || exit;

class ReferenceNumber {

	const META_KEY = 'encompass_reference_number';

	/** @var Settings */
	private $settings;

	public function __construct( Settings $settings ) {
		$this->settings = $settings;
	}

	/**
	 * Canonical reference for an order id, e.g. "appliance-123".
	 *
	 * @param int $order_id Order id.
	 * @return string
	 */
	public function build( $order_id ) {
		return $this->settings->reference_prefix() . '-' . (string) $order_id;
	}

	/**
	 * Reference stored on the order, falling back to the canonical build.
	 *
	 * @param \WC_Order $order Order.
	 * @return string
	 */
	public function for_order( $order ) {
		$stored = $order->get_meta( self::META_KEY );
		return $stored ? (string) $stored : $this->build( $order->get_id() );
	}
}
