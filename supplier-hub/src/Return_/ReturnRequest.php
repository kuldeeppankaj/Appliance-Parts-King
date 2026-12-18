<?php

declare( strict_types=1 );

namespace SupplierHub\Return_;

/**
 * Return-request custom post type + storage (replicates WRM's wrm_return_request
 * CPT and _wrm_* meta so this is a drop-in replacement for the WRM plugin).
 *
 * Request lifecycle (stored in _wrm_status): pending → approved → success/failed,
 * or pending → rejected. Post status stays 'publish'; lifecycle lives in meta.
 */
final class ReturnRequest {

	public const POST_TYPE = 'wrm_return_request';

	// Lifecycle statuses.
	public const ST_PENDING  = 'pending';
	public const ST_APPROVED = 'approved';
	public const ST_SUCCESS  = 'success';
	public const ST_FAILED   = 'failed';
	public const ST_REJECTED = 'rejected';

	// Request meta.
	public const M_ORDER_ID    = '_wrm_order_id';
	public const M_CUSTOMER_ID = '_wrm_customer_id';
	public const M_REASON      = '_wrm_reason';
	public const M_NOTE        = '_wrm_note';
	public const M_STATUS      = '_wrm_status';
	public const M_CREATED_AT  = '_wrm_created_at';
	public const M_REJECT_RSN  = '_wrm_rejection_reason';
	public const M_RMA         = '_wrm_rma_number';
	public const M_RETURN_ADDR = '_wrm_return_address';
	public const M_API_RESP    = '_wrm_api_response';

	// Order-side meta (shared conventions).
	public const O_PENDING     = '_return_request_pending';
	public const O_REQUEST_ID  = '_wrm_request_id';
	public const O_RETURNED    = 'encompass_returned';
	// Return address saved on the ORDER (synced to Zoho Return_Address on update).
	public const O_RETURN_ADDR = '_wrm_return_encompass_address';

	public function register(): void {
		add_action( 'init', array( $this, 'registerPostType' ) );
	}

	public function registerPostType(): void {
		if ( ! function_exists( 'register_post_type' ) ) {
			return;
		}
		register_post_type(
			self::POST_TYPE,
			array(
				'label'           => __( 'Return Requests', 'supplier-hub' ),
				'public'          => false,
				'show_ui'         => true,
				'show_in_menu'    => false, // surfaced under WooCommerce manually.
				'capability_type' => 'shop_order',
				'map_meta_cap'    => true,
				'capabilities'    => array( 'create_posts' => 'do_not_allow' ),
				'supports'        => array( 'title' ),
			)
		);
	}

	/**
	 * Create a return request post for an order.
	 *
	 * @return int request post id (0 on failure)
	 */
	public static function create( int $order_id, int $customer_id, string $reason, string $note ): int {
		$post_id = wp_insert_post(
			array(
				'post_type'   => self::POST_TYPE,
				'post_status' => 'publish',
				'post_title'  => sprintf( 'Return for Order #%d', $order_id ),
			),
			true
		);
		if ( is_wp_error( $post_id ) || ! $post_id ) {
			return 0;
		}
		update_post_meta( $post_id, self::M_ORDER_ID, $order_id );
		update_post_meta( $post_id, self::M_CUSTOMER_ID, $customer_id );
		update_post_meta( $post_id, self::M_REASON, $reason );
		update_post_meta( $post_id, self::M_NOTE, $note );
		update_post_meta( $post_id, self::M_STATUS, self::ST_PENDING );
		update_post_meta( $post_id, self::M_CREATED_AT, current_time( 'mysql' ) );

		do_action( 'wrm_return_request_created', $post_id, $order_id );
		return (int) $post_id;
	}

	/** Set request lifecycle status + fire the change hook. */
	public static function setStatus( int $request_id, string $status ): void {
		update_post_meta( $request_id, self::M_STATUS, $status );
		do_action( 'wrm_request_status_changed', $request_id, $status );
	}

	public static function status( int $request_id ): string {
		return (string) get_post_meta( $request_id, self::M_STATUS, true );
	}

	/** Active (in-flight) request id for an order, else 0. */
	public static function activeRequestForOrder( int $order_id ): int {
		$q = get_posts(
			array(
				'post_type'      => self::POST_TYPE,
				'post_status'    => 'publish',
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'meta_query'     => array(
					'relation' => 'AND',
					array( 'key' => self::M_ORDER_ID, 'value' => $order_id ),
					array( 'key' => self::M_STATUS, 'value' => array( self::ST_PENDING, self::ST_APPROVED, self::ST_SUCCESS ), 'compare' => 'IN' ),
				),
			)
		);
		return ! empty( $q ) ? (int) $q[0] : 0;
	}

	/**
	 * Return reason codes (replicates WRM_Helper::get_reasons).
	 *
	 * @return array<string,string>
	 */
	public static function reasons(): array {
		return apply_filters(
			'wrm_return_reasons',
			array(
				'RTS' => __( 'Good Unused Part Return', 'supplier-hub' ),
				'IWR' => __( 'Defective Return', 'supplier-hub' ),
				'BBM' => __( 'Bought by Mistake', 'supplier-hub' ),
				'DAP' => __( 'Did not approve purchase', 'supplier-hub' ),
				'IID' => __( 'Inaccurate item description', 'supplier-hub' ),
				'WP'  => __( 'Wrong Part Shipped', 'supplier-hub' ),
			)
		);
	}
}
