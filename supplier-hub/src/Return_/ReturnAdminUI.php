<?php

declare( strict_types=1 );

namespace SupplierHub\Return_;

/**
 * Admin UI for return requests (replicates WRM_Admin_Menu + WRM_Admin_List +
 * WRM_Admin_Actions): submenu under WooCommerce, list columns + status filter,
 * edit-screen meta boxes, and approve/reject handlers that call ReturnProcessor.
 */
final class ReturnAdminUI {

	public function __construct( private readonly ReturnProcessor $processor ) {}

	public function register(): void {
		add_action( 'admin_menu', array( $this, 'menu' ) );

		// List columns.
		add_filter( 'manage_' . ReturnRequest::POST_TYPE . '_posts_columns', array( $this, 'columns' ) );
		add_action( 'manage_' . ReturnRequest::POST_TYPE . '_posts_custom_column', array( $this, 'columnContent' ), 10, 2 );
		add_action( 'restrict_manage_posts', array( $this, 'statusFilter' ) );
		add_action( 'pre_get_posts', array( $this, 'applyStatusFilter' ) );

		// Row actions + meta boxes.
		add_filter( 'post_row_actions', array( $this, 'rowActions' ), 10, 2 );
		add_action( 'add_meta_boxes', array( $this, 'metaBoxes' ) );

		// Approve / reject handlers.
		add_action( 'admin_post_wrm_approve_request', array( $this, 'handleApprove' ) );
		add_action( 'admin_post_wrm_reject_request', array( $this, 'handleReject' ) );

		add_action( 'admin_notices', array( $this, 'adminNotices' ) );
	}

	public function menu(): void {
		add_submenu_page(
			'woocommerce',
			__( 'Return Requests', 'supplier-hub' ),
			__( 'Return Requests', 'supplier-hub' ),
			'manage_woocommerce',
			'edit.php?post_type=' . ReturnRequest::POST_TYPE
		);
	}

	/* ------------------------------- list ---------------------------------- */

	public function columns( $cols ) {
		return array(
			'cb'         => $cols['cb'] ?? '<input type="checkbox">',
			'title'      => __( 'Request', 'supplier-hub' ),
			'wrm_order'  => __( 'Order', 'supplier-hub' ),
			'wrm_reason' => __( 'Reason', 'supplier-hub' ),
			'wrm_status' => __( 'Status', 'supplier-hub' ),
			'wrm_date'   => __( 'Date', 'supplier-hub' ),
		);
	}

	public function columnContent( $col, $post_id ): void {
		switch ( $col ) {
			case 'wrm_order':
				$oid = (int) get_post_meta( $post_id, ReturnRequest::M_ORDER_ID, true );
				echo '<a href="' . esc_url( get_edit_post_link( $oid ) ) . '">#' . esc_html( (string) $oid ) . '</a>';
				break;
			case 'wrm_reason':
				$code = (string) get_post_meta( $post_id, ReturnRequest::M_REASON, true );
				$all  = ReturnRequest::reasons();
				echo esc_html( $all[ $code ] ?? $code );
				break;
			case 'wrm_status':
				echo '<strong>' . esc_html( ucfirst( ReturnRequest::status( $post_id ) ) ) . '</strong>';
				break;
			case 'wrm_date':
				echo esc_html( (string) get_post_meta( $post_id, ReturnRequest::M_CREATED_AT, true ) );
				break;
		}
	}

	public function statusFilter(): void {
		if ( get_current_screen() && get_current_screen()->post_type === ReturnRequest::POST_TYPE ) {
			$current = isset( $_GET['wrm_status'] ) ? sanitize_text_field( wp_unslash( $_GET['wrm_status'] ) ) : '';
			$opts    = array( '' => __( 'All statuses', 'supplier-hub' ), 'pending' => 'Pending', 'approved' => 'Approved', 'success' => 'Success', 'failed' => 'Failed', 'rejected' => 'Rejected' );
			echo '<select name="wrm_status">';
			foreach ( $opts as $v => $l ) {
				printf( '<option value="%s"%s>%s</option>', esc_attr( $v ), selected( $current, $v, false ), esc_html( $l ) );
			}
			echo '</select>';
		}
	}

	public function applyStatusFilter( $query ): void {
		if ( ! is_admin() || ! $query->is_main_query() ) {
			return;
		}
		if ( ( $query->get( 'post_type' ) === ReturnRequest::POST_TYPE ) && ! empty( $_GET['wrm_status'] ) ) {
			$query->set( 'meta_key', ReturnRequest::M_STATUS );
			$query->set( 'meta_value', sanitize_text_field( wp_unslash( $_GET['wrm_status'] ) ) );
		}
	}

	public function rowActions( $actions, $post ) {
		if ( $post->post_type !== ReturnRequest::POST_TYPE ) {
			return $actions;
		}
		unset( $actions['inline hide-if-no-js'], $actions['trash'] );
		if ( ReturnRequest::status( (int) $post->ID ) === ReturnRequest::ST_PENDING ) {
			$actions['wrm_approve'] = '<a href="' . esc_url( $this->approveUrl( (int) $post->ID ) ) . '">' . esc_html__( 'Approve', 'supplier-hub' ) . '</a>';
			$actions['wrm_reject']  = '<a href="' . esc_url( $this->rejectUrl( (int) $post->ID ) ) . '">' . esc_html__( 'Reject', 'supplier-hub' ) . '</a>';
		}
		return $actions;
	}

	/* ---------------------------- meta boxes ------------------------------- */

	public function metaBoxes(): void {
		add_meta_box( 'wrm_details', __( 'Return Request Details', 'supplier-hub' ), array( $this, 'boxDetails' ), ReturnRequest::POST_TYPE, 'normal' );
		add_meta_box( 'wrm_actions', __( 'Actions', 'supplier-hub' ), array( $this, 'boxActions' ), ReturnRequest::POST_TYPE, 'side' );
		add_meta_box( 'wrm_response', __( 'Supplier Response', 'supplier-hub' ), array( $this, 'boxResponse' ), ReturnRequest::POST_TYPE, 'normal' );
	}

	public function boxDetails( $post ): void {
		$oid  = (int) get_post_meta( $post->ID, ReturnRequest::M_ORDER_ID, true );
		$rsn  = (string) get_post_meta( $post->ID, ReturnRequest::M_REASON, true );
		$note = (string) get_post_meta( $post->ID, ReturnRequest::M_NOTE, true );
		$all  = ReturnRequest::reasons();
		echo '<p><strong>' . esc_html__( 'Order:', 'supplier-hub' ) . '</strong> <a href="' . esc_url( get_edit_post_link( $oid ) ) . '">#' . esc_html( (string) $oid ) . '</a></p>';
		echo '<p><strong>' . esc_html__( 'Reason:', 'supplier-hub' ) . '</strong> ' . esc_html( $all[ $rsn ] ?? $rsn ) . '</p>';
		echo '<p><strong>' . esc_html__( 'Note:', 'supplier-hub' ) . '</strong> ' . esc_html( $note ) . '</p>';
	}

	public function boxActions( $post ): void {
		$status = ReturnRequest::status( (int) $post->ID );
		echo '<p><strong>' . esc_html__( 'Status:', 'supplier-hub' ) . '</strong> ' . esc_html( ucfirst( $status ) ) . '</p>';
		$rma = (string) get_post_meta( $post->ID, ReturnRequest::M_RMA, true );
		if ( '' !== $rma ) {
			echo '<p><strong>RMA:</strong> ' . esc_html( $rma ) . '</p>';
		}
		if ( ReturnRequest::ST_PENDING === $status ) {
			echo '<p><a href="' . esc_url( $this->approveUrl( (int) $post->ID ) ) . '" class="button button-primary">' . esc_html__( 'Approve', 'supplier-hub' ) . '</a></p>';
			echo '<p><a href="' . esc_url( $this->rejectUrl( (int) $post->ID ) ) . '" class="button">' . esc_html__( 'Reject', 'supplier-hub' ) . '</a></p>';
		}
	}

	public function boxResponse( $post ): void {
		$resp = get_post_meta( $post->ID, ReturnRequest::M_API_RESP, true );
		$addr = get_post_meta( $post->ID, ReturnRequest::M_RETURN_ADDR, true );
		echo '<h4>' . esc_html__( 'Return address', 'supplier-hub' ) . '</h4>';
		echo '<pre style="white-space:pre-wrap;">' . esc_html( wp_json_encode( $addr, JSON_PRETTY_PRINT ) ) . '</pre>';
		echo '<h4>' . esc_html__( 'API response', 'supplier-hub' ) . '</h4>';
		echo '<pre style="white-space:pre-wrap;max-height:300px;overflow:auto;">' . esc_html( wp_json_encode( $resp, JSON_PRETTY_PRINT ) ) . '</pre>';
	}

	/* ---------------------------- handlers --------------------------------- */

	private function approveUrl( int $id ): string {
		return wp_nonce_url( admin_url( 'admin-post.php?action=wrm_approve_request&request_id=' . $id ), 'wrm_approve_' . $id, 'wrm_nonce' );
	}

	private function rejectUrl( int $id ): string {
		return wp_nonce_url( admin_url( 'admin-post.php?action=wrm_reject_request&request_id=' . $id ), 'wrm_reject_' . $id, 'wrm_nonce' );
	}

	public function handleApprove(): void {
		$id = isset( $_GET['request_id'] ) ? (int) $_GET['request_id'] : 0;
		if ( ! current_user_can( 'manage_woocommerce' )
			|| $id <= 0
			|| ! wp_verify_nonce( (string) ( $_GET['wrm_nonce'] ?? '' ), 'wrm_approve_' . $id ) ) {
			wp_die( 'Not allowed.' );
		}
		$res = $this->processor->approve( $id );
		$this->redirectList( $res['ok'] ? 'approved' : 'error' );
	}

	public function handleReject(): void {
		$id     = isset( $_GET['request_id'] ) ? (int) $_GET['request_id'] : 0;
		$reason = isset( $_GET['reason'] ) ? sanitize_text_field( wp_unslash( $_GET['reason'] ) ) : '';
		if ( ! current_user_can( 'manage_woocommerce' )
			|| $id <= 0
			|| ! wp_verify_nonce( (string) ( $_GET['wrm_nonce'] ?? '' ), 'wrm_reject_' . $id ) ) {
			wp_die( 'Not allowed.' );
		}
		$res = $this->processor->reject( $id, $reason );
		$this->redirectList( $res['ok'] ? 'rejected' : 'error' );
	}

	private function redirectList( string $message ): void {
		wp_safe_redirect( add_query_arg( 'wrm_message', $message, admin_url( 'edit.php?post_type=' . ReturnRequest::POST_TYPE ) ) );
		exit;
	}

	public function adminNotices(): void {
		if ( empty( $_GET['wrm_message'] ) ) {
			return;
		}
		$map = array(
			'approved' => array( 'updated', __( 'Return request approved and submitted to the supplier.', 'supplier-hub' ) ),
			'rejected' => array( 'updated', __( 'Return request rejected.', 'supplier-hub' ) ),
			'error'    => array( 'error', __( 'The return action could not be completed. Check the request response.', 'supplier-hub' ) ),
		);
		$key = sanitize_text_field( wp_unslash( $_GET['wrm_message'] ) );
		if ( isset( $map[ $key ] ) ) {
			printf( '<div class="notice notice-%s is-dismissible"><p>%s</p></div>', esc_attr( 'error' === $map[ $key ][0] ? 'error' : 'success' ), esc_html( $map[ $key ][1] ) );
		}
	}
}
