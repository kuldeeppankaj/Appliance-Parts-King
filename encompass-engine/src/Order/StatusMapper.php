<?php
/**
 * Maps Encompass order-status records to WooCommerce statuses.
 *
 * Pure logic (no WP calls), extracted from the theme's run_encompass_cron_job so
 * the mapping rules live in one testable place. Records come from the Encompass
 * orderStatus response (`data.records`).
 *
 * @package EncompassEngine
 */

namespace EncompassEngine\Order;

defined( 'ABSPATH' ) || exit;

class StatusMapper {

	/**
	 * Which part types are present across all records.
	 *
	 * @param array $records Encompass records.
	 * @return array{has_order:bool, has_return:bool}
	 */
	public function detect_types( array $records ) {
		$has_order  = false;
		$has_return = false;
		foreach ( $records as $record ) {
			foreach ( (array) ( $record['parts'] ?? array() ) as $part ) {
				$type = strtoupper( $part['type'] ?? '' );
				if ( 'RETURN' === $type ) {
					$has_return = true;
				} elseif ( 'ORDER' === $type ) {
					$has_order = true;
				}
			}
		}
		return array( 'has_order' => $has_order, 'has_return' => $has_return );
	}

	/**
	 * Delivery state from carrierActivity (code 'D' = delivered).
	 *
	 * @param array $records Encompass records.
	 * @return array{delivered:bool, date:string}
	 */
	public function delivery( array $records ) {
		foreach ( $records as $record ) {
			if ( ( $record['carrierActivity']['code'] ?? '' ) === 'D' ) {
				return array( 'delivered' => true, 'date' => $record['carrierActivity']['date'] ?? '' );
			}
		}
		return array( 'delivered' => false, 'date' => '' );
	}

	/**
	 * Map an ORDER-type part status to a WooCommerce status slug ('' = no change).
	 *
	 * @param string $encompass_status Raw status.
	 * @return string
	 */
	public function map_order_status( $encompass_status ) {
		switch ( strtoupper( (string) $encompass_status ) ) {
			case 'ON HOLD':
			case 'BACKORDER':
				return 'on-hold';
			case 'SHIPPING':
				return 'processing';
			case 'SHIPPED':
				return 'shipped';
			case 'CANCELLED':
			case 'CANCELED':
				return 'cancelled';
		}
		return '';
	}

	/**
	 * Map a RETURN-type part status to a WooCommerce status slug.
	 *
	 * @param string $encompass_status Raw status.
	 * @return string
	 */
	public function map_return_status( $encompass_status ) {
		switch ( strtoupper( (string) $encompass_status ) ) {
			case 'NOT RECEIVED':
				return 'return-initiated';
		}
		return '';
	}
}
