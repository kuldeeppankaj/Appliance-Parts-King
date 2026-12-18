<?php
/**
 * Custom WooCommerce order statuses: "Shipped" and "Return Initiated".
 *
 * Ports the theme's register_custom_order_status / add_custom_statuses_to_wc /
 * bulk-action helpers. Gated on the orders toggle.
 *
 * @package EncompassEngine
 */

namespace EncompassEngine\WooCommerce;

use EncompassEngine\Config\Settings;

defined( 'ABSPATH' ) || exit;

class CustomStatuses {

	const SHIPPED          = 'wc-shipped';
	const RETURN_INITIATED = 'wc-return-initiated';

	/** @var Settings */
	private $settings;

	public function __construct( Settings $settings ) {
		$this->settings = $settings;
	}

	/**
	 * @return void
	 */
	public function register() {
		if ( ! $this->settings->orders_enabled() ) {
			return;
		}
		add_action( 'init', array( $this, 'register_post_statuses' ) );
		add_filter( 'wc_order_statuses', array( $this, 'add_to_wc_statuses' ) );
		add_filter( 'bulk_actions-edit-shop_order', array( $this, 'add_bulk_actions' ) );
		add_filter( 'handle_bulk_actions-edit-shop_order', array( $this, 'handle_bulk_actions' ), 10, 3 );
	}

	/**
	 * @return void
	 */
	public function register_post_statuses() {
		register_post_status(
			self::SHIPPED,
			array(
				'label'                     => _x( 'Shipped', 'Order status', 'encompass-engine' ),
				'public'                    => true,
				'show_in_admin_all_list'    => true,
				'show_in_admin_status_list' => true,
				/* translators: %s: count */
				'label_count'               => _n_noop( 'Shipped (%s)', 'Shipped (%s)', 'encompass-engine' ),
			)
		);
		register_post_status(
			self::RETURN_INITIATED,
			array(
				'label'                     => _x( 'Return Initiated', 'Order status', 'encompass-engine' ),
				'public'                    => true,
				'show_in_admin_all_list'    => true,
				'show_in_admin_status_list' => true,
				/* translators: %s: count */
				'label_count'               => _n_noop( 'Return Initiated (%s)', 'Return Initiated (%s)', 'encompass-engine' ),
			)
		);
	}

	/**
	 * Insert the statuses right after "Processing".
	 *
	 * @param array $statuses Existing statuses.
	 * @return array
	 */
	public function add_to_wc_statuses( $statuses ) {
		$new = array();
		foreach ( $statuses as $key => $label ) {
			$new[ $key ] = $label;
			if ( 'wc-processing' === $key ) {
				$new[ self::SHIPPED ]          = _x( 'Shipped', 'Order status', 'encompass-engine' );
				$new[ self::RETURN_INITIATED ] = _x( 'Return Initiated', 'Order status', 'encompass-engine' );
			}
		}
		return $new;
	}

	/**
	 * @param array $actions Bulk actions.
	 * @return array
	 */
	public function add_bulk_actions( $actions ) {
		$actions['mark_shipped']           = __( 'Mark as Shipped', 'encompass-engine' );
		$actions['mark_return_initiated']  = __( 'Mark as Return Initiated', 'encompass-engine' );
		return $actions;
	}

	/**
	 * @param string $redirect_to Redirect URL.
	 * @param string $action      Action key.
	 * @param int[]  $ids         Order ids.
	 * @return string
	 */
	public function handle_bulk_actions( $redirect_to, $action, $ids ) {
		if ( ! in_array( $action, array( 'mark_shipped', 'mark_return_initiated' ), true ) ) {
			return $redirect_to;
		}
		foreach ( $ids as $id ) {
			$order = wc_get_order( $id );
			if ( ! $order ) {
				continue;
			}
			if ( 'mark_shipped' === $action ) {
				$order->update_status( 'shipped', __( 'Order marked as shipped.', 'encompass-engine' ) );
			} else {
				$order->update_status( 'return-initiated', __( 'Marked as return initiated.', 'encompass-engine' ) );
			}
		}
		return $redirect_to;
	}
}
