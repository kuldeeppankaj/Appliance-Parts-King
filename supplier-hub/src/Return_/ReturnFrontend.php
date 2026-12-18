<?php

declare( strict_types=1 );

namespace SupplierHub\Return_;

/**
 * Customer return flow (replicates WRM_My_Account + WRM_Return_Form +
 * WRM_Request_Handler):
 *   - My Account order list + view-order "Request Return" buttons
 *   - [shub_return_form] shortcode (reason + note) on the return-order page
 *   - REST submit → create a pending return request
 *
 * Encompass only for now (button shows for Encompass orders); mSupply / mixed
 * eligibility is added here later.
 */
final class ReturnFrontend {

	private const RETURN_PAGE_SLUG = 'return-order';
	private const REST_NS          = 'shub-return/v1';

	public function register(): void {
		// My Account buttons.
		add_filter( 'woocommerce_my_account_my_orders_actions', array( $this, 'ordersListAction' ), 20, 2 );
		add_action( 'woocommerce_order_details_after_order_table', array( $this, 'viewOrderButton' ), 25 );

		// Shortcode form + REST submit.
		add_shortcode( 'shub_return_form', array( $this, 'renderForm' ) );
		add_action( 'rest_api_init', array( $this, 'registerRest' ) );

		// Auto-create the return-order page (idempotent).
		add_action( 'init', array( $this, 'ensureReturnPage' ) );
	}

	/* ----------------------------- eligibility ----------------------------- */

	private function isReturnable( \WC_Order $order ): bool {
		$allowed = apply_filters( 'wrm_allowed_order_statuses', array( 'completed' ) );
		if ( ! in_array( $order->get_status(), (array) $allowed, true ) ) {
			return false;
		}
		if ( in_array( $order->get_status(), array( ReturnStatuses::STATUS_INITIATED, ReturnStatuses::STATUS_REJECTED, 'refunded' ), true ) ) {
			return false;
		}
		if ( 'yes' === (string) $order->get_meta( ReturnRequest::O_RETURNED ) ) {
			return false;
		}
		if ( ReturnRequest::activeRequestForOrder( (int) $order->get_id() ) > 0 ) {
			return false;
		}
		return $this->hasEncompass( $order );
	}

	private function hasPending( \WC_Order $order ): bool {
		return 'yes' === (string) $order->get_meta( ReturnRequest::O_PENDING )
			|| ReturnRequest::activeRequestForOrder( (int) $order->get_id() ) > 0;
	}

	private function hasEncompass( \WC_Order $order ): bool {
		if ( '' !== (string) $order->get_meta( 'encompass_reference_number' ) ) {
			return true;
		}
		foreach ( $order->get_items() as $item ) {
			if ( $item instanceof \WC_Order_Item_Product && '' !== (string) $item->get_meta( '_shub_base_pn', true ) ) {
				return true;
			}
		}
		return false;
	}

	private function returnUrl( \WC_Order $order ): string {
		$page = get_page_by_path( self::RETURN_PAGE_SLUG );
		$base = $page ? get_permalink( $page ) : home_url( '/' . self::RETURN_PAGE_SLUG . '/' );
		return add_query_arg(
			array(
				'order_id' => $order->get_id(),
				'email_id' => rawurlencode( (string) $order->get_billing_email() ),
			),
			$base
		);
	}

	/* ------------------------------ buttons -------------------------------- */

	/** @param array<string,array{url:string,name:string}> $actions */
	public function ordersListAction( $actions, $order ) {
		if ( ! $order instanceof \WC_Order || (int) $order->get_customer_id() !== get_current_user_id() ) {
			return $actions;
		}
		if ( $this->hasPending( $order ) ) {
			$actions['wrm_pending'] = array( 'url' => '#', 'name' => __( 'Return Pending', 'supplier-hub' ) );
		} elseif ( $this->isReturnable( $order ) ) {
			$actions['wrm_return'] = array( 'url' => $this->returnUrl( $order ), 'name' => __( 'Request Return', 'supplier-hub' ) );
		}
		return $actions;
	}

	public function viewOrderButton( $order ): void {
		if ( ! is_account_page() || ! $order instanceof \WC_Order ) {
			return;
		}
		if ( (int) $order->get_customer_id() !== get_current_user_id() ) {
			return;
		}
		if ( $this->hasPending( $order ) ) {
			echo '<p class="wrm-return-pending">' . esc_html__( 'Return request pending.', 'supplier-hub' ) . '</p>';
			return;
		}
		if ( ! $this->isReturnable( $order ) ) {
			return;
		}
		printf(
			'<p class="wrm-return-wrap"><a href="%s" class="button wrm-request-return">%s</a></p>',
			esc_url( $this->returnUrl( $order ) ),
			esc_html__( 'Request Return', 'supplier-hub' )
		);
	}

	/* ---------------------------- form + REST ------------------------------ */

	public function renderForm(): string {
		$order_id = isset( $_GET['order_id'] ) ? (int) $_GET['order_id'] : 0;
		$email_id = isset( $_GET['email_id'] ) ? sanitize_email( wp_unslash( $_GET['email_id'] ) ) : '';

		$order = $order_id > 0 ? wc_get_order( $order_id ) : null;
		if ( ! $order instanceof \WC_Order ) {
			return '<div class="woocommerce-error">' . esc_html__( 'Order not found.', 'supplier-hub' ) . '</div>';
		}

		// Auth: registered order needs login match; guest order matches billing email.
		$owner = (int) $order->get_customer_id();
		if ( $owner > 0 ) {
			if ( ! is_user_logged_in() || get_current_user_id() !== $owner ) {
				return '<div class="woocommerce-info">' . esc_html__( 'Please log in to request a return.', 'supplier-hub' ) . '</div>';
			}
		} elseif ( '' === $email_id || ! hash_equals( strtolower( (string) $order->get_billing_email() ), strtolower( $email_id ) ) ) {
			return '<div class="woocommerce-error">' . esc_html__( 'This order could not be verified.', 'supplier-hub' ) . '</div>';
		}

		if ( ! $this->isReturnable( $order ) ) {
			return '<div class="woocommerce-error">' . esc_html__( 'This order is not eligible for return.', 'supplier-hub' ) . '</div>';
		}

		ob_start();
		$reasons = ReturnRequest::reasons();
		?>
		<form class="wrm-return-form" data-order-id="<?php echo esc_attr( (string) $order_id ); ?>"
			data-email-id="<?php echo esc_attr( $email_id ); ?>"
			data-nonce="<?php echo esc_attr( wp_create_nonce( 'wp_rest' ) ); ?>"
			data-rest="<?php echo esc_url( rest_url( self::REST_NS . '/submit-return' ) ); ?>">
			<p>
				<label><?php esc_html_e( 'Return reason', 'supplier-hub' ); ?> <span class="required">*</span></label>
				<select name="reason" required>
					<option value=""><?php esc_html_e( 'Select a reason…', 'supplier-hub' ); ?></option>
					<?php foreach ( $reasons as $code => $label ) : ?>
						<option value="<?php echo esc_attr( $code ); ?>"><?php echo esc_html( $label ); ?></option>
					<?php endforeach; ?>
				</select>
			</p>
			<p>
				<label><?php esc_html_e( 'Additional note', 'supplier-hub' ); ?></label>
				<textarea name="note" maxlength="500" rows="4"></textarea>
			</p>
			<p><button type="submit" class="button"><?php esc_html_e( 'Submit Return Request', 'supplier-hub' ); ?></button></p>
			<div class="wrm-return-result" style="margin-top:10px;"></div>
		</form>
		<script>
		(function(){
			var f = document.currentScript.previousElementSibling;
			if (!f || !f.classList.contains('wrm-return-form')) { f = document.querySelector('.wrm-return-form'); }
			if (!f) { return; }
			f.addEventListener('submit', function(e){
				e.preventDefault();
				if (!confirm(<?php echo wp_json_encode( __( 'Submit this return request?', 'supplier-hub' ) ); ?>)) { return; }
				var out = f.querySelector('.wrm-return-result');
				fetch(f.dataset.rest, {
					method: 'POST',
					headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': f.dataset.nonce },
					body: JSON.stringify({
						order_id: parseInt(f.dataset.orderId, 10),
						email_id: f.dataset.emailId,
						reason: f.querySelector('[name=reason]').value,
						note: f.querySelector('[name=note]').value
					})
				}).then(function(r){ return r.json(); }).then(function(j){
					out.innerHTML = '<div class="woocommerce-' + (j.success ? 'message' : 'error') + '">' + (j.message || '') + '</div>';
					if (j.success && j.redirect) { setTimeout(function(){ window.location = j.redirect; }, 1200); }
				}).catch(function(){
					out.innerHTML = '<div class="woocommerce-error"><?php echo esc_js( __( 'Something went wrong. Please try again.', 'supplier-hub' ) ); ?></div>';
				});
			});
		})();
		</script>
		<?php
		return (string) ob_get_clean();
	}

	public function registerRest(): void {
		register_rest_route(
			self::REST_NS,
			'/submit-return',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'restSubmit' ),
				'permission_callback' => static function () {
					return wp_verify_nonce( (string) ( $_SERVER['HTTP_X_WP_NONCE'] ?? '' ), 'wp_rest' ) ? true : false;
				},
			)
		);
	}

	public function restSubmit( \WP_REST_Request $req ) {
		$order_id = (int) $req->get_param( 'order_id' );
		$email_id = sanitize_email( (string) $req->get_param( 'email_id' ) );
		$reason   = sanitize_text_field( (string) $req->get_param( 'reason' ) );
		$note     = sanitize_textarea_field( (string) $req->get_param( 'note' ) );

		$order = $order_id > 0 ? wc_get_order( $order_id ) : null;
		if ( ! $order instanceof \WC_Order ) {
			return new \WP_REST_Response( array( 'success' => false, 'message' => __( 'Order not found.', 'supplier-hub' ) ), 200 );
		}

		// Auth (same as form).
		$owner = (int) $order->get_customer_id();
		if ( $owner > 0 ) {
			if ( get_current_user_id() !== $owner ) {
				return new \WP_REST_Response( array( 'success' => false, 'message' => __( 'Not authorised.', 'supplier-hub' ) ), 200 );
			}
		} elseif ( '' === $email_id || ! hash_equals( strtolower( (string) $order->get_billing_email() ), strtolower( $email_id ) ) ) {
			return new \WP_REST_Response( array( 'success' => false, 'message' => __( 'Could not verify order.', 'supplier-hub' ) ), 200 );
		}

		if ( ! array_key_exists( $reason, ReturnRequest::reasons() ) ) {
			return new \WP_REST_Response( array( 'success' => false, 'message' => __( 'Please choose a valid reason.', 'supplier-hub' ) ), 200 );
		}
		if ( ! $this->isReturnable( $order ) ) {
			return new \WP_REST_Response( array( 'success' => false, 'message' => __( 'This order is not eligible for return.', 'supplier-hub' ) ), 200 );
		}

		$request_id = ReturnRequest::create( $order_id, $owner, $reason, $note );
		if ( $request_id <= 0 ) {
			return new \WP_REST_Response( array( 'success' => false, 'message' => __( 'Could not create the return request.', 'supplier-hub' ) ), 200 );
		}

		$order->update_meta_data( ReturnRequest::O_PENDING, 'yes' );
		$order->update_meta_data( ReturnRequest::O_REQUEST_ID, $request_id );
		$order->add_order_note( __( 'Customer requested a return (pending admin approval).', 'supplier-hub' ) );
		$order->save();

		return new \WP_REST_Response(
			array(
				'success'    => true,
				'message'    => __( 'Your return request has been submitted and is pending review.', 'supplier-hub' ),
				'request_id' => $request_id,
				'redirect'   => wc_get_account_endpoint_url( 'orders' ),
			),
			200
		);
	}

	/* ---------------------------- return page ------------------------------ */

	/** Auto-create the return-order page with the shortcode (idempotent). */
	public function ensureReturnPage(): void {
		if ( ! function_exists( 'get_page_by_path' ) ) {
			return;
		}
		// Fast path (APK_PERF_REQUEST_QUERIES, ON by default): once the page was
		// created or found, skip the page lookup that used to run on every request.
		// Outcome is unchanged: a missing page is never re-created once the option is set.
		$once = ! defined( 'APK_PERF_REQUEST_QUERIES' ) || (bool) APK_PERF_REQUEST_QUERIES;
		if ( $once && get_option( 'shub_return_page_created' ) ) {
			return;
		}
		if ( get_page_by_path( self::RETURN_PAGE_SLUG ) ) {
			if ( $once ) {
				update_option( 'shub_return_page_created', 1, true );
			}
			return;
		}
		// Only create once; guard with an option so init doesn't retry forever.
		if ( get_option( 'shub_return_page_created' ) ) {
			return;
		}
		wp_insert_post(
			array(
				'post_title'   => __( 'Return Order', 'supplier-hub' ),
				'post_name'    => self::RETURN_PAGE_SLUG,
				'post_content' => '[shub_return_form]',
				'post_status'  => 'publish',
				'post_type'    => 'page',
			)
		);
		update_option( 'shub_return_page_created', 1, false );
	}
}
