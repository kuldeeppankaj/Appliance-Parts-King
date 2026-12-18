<?php

declare( strict_types=1 );

namespace SupplierHub\Return_;

/**
 * Return-related WC order statuses (replicates WRM_Status registration):
 *   - return-initiated  ("Return Initiated")  after a return is submitted
 *   - return-rejected   ("Return Rejected")   when admin rejects a request
 *
 * Registered as post statuses and injected into wc_order_statuses right after
 * "completed".
 */
final class ReturnStatuses {

	public const STATUS_INITIATED = 'return-initiated';
	public const STATUS_REJECTED  = 'return-rejected';

	public function register(): void {
		add_action( 'init', array( $this, 'registerPostStatuses' ) );
		add_filter( 'wc_order_statuses', array( $this, 'injectStatuses' ) );
	}

	public function registerPostStatuses(): void {
		if ( ! function_exists( 'register_post_status' ) ) {
			return;
		}
		$defs = array(
			self::STATUS_INITIATED => __( 'Return Initiated', 'supplier-hub' ),
			self::STATUS_REJECTED  => __( 'Return Rejected', 'supplier-hub' ),
		);
		foreach ( $defs as $slug => $label ) {
			register_post_status(
				'wc-' . $slug,
				array(
					'label'                     => $label,
					'public'                    => true,
					'show_in_admin_status_list' => true,
					'show_in_admin_all_list'    => true,
					'exclude_from_search'       => false,
					/* translators: %s: count */
					'label_count'               => _n_noop( $label . ' (%s)', $label . ' (%s)', 'supplier-hub' ),
				)
			);
		}
	}

	/**
	 * @param array<string,string> $statuses
	 * @return array<string,string>
	 */
	public function injectStatuses( $statuses ) {
		if ( ! is_array( $statuses ) ) {
			return $statuses;
		}
		$out = array();
		foreach ( $statuses as $key => $label ) {
			$out[ $key ] = $label;
			if ( 'wc-completed' === $key ) {
				$out[ 'wc-' . self::STATUS_INITIATED ] = __( 'Return Initiated', 'supplier-hub' );
				$out[ 'wc-' . self::STATUS_REJECTED ]  = __( 'Return Rejected', 'supplier-hub' );
			}
		}
		return $out;
	}
}
