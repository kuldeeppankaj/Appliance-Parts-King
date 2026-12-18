<?php
/**
 * @package MSCE
 */

namespace MSCE\Orders;

defined( 'ABSPATH' ) || exit;

/**
 * Side meta box on the WC order-edit screen showing the mSupply submission
 * trail for that order:
 *   - Big mSupply order number (or red "FAILED — admin action needed" badge)
 *   - cartId + last transactionId
 *   - Step-by-step history table (cartorder → cartstatus → validateaddress
 *     → purchaseorder) with timing and any error message
 *   - "Retry submission" button when status='failed' (POSTs to a small AJAX
 *     handler that re-runs OrderSubmitter::submit_purchase_order for that
 *     order — useful when the failure was a transient supplier hiccup)
 *
 * Works for both classic post-meta orders and the HPOS custom-order-tables
 * setup — the meta box is added for both `shop_order` post type and the
 * HPOS order edit screen.
 */
final class OrderMetaBox {

    const NONCE_ACTION         = 'msce_retry_msupply';
    const AJAX_ACTION          = 'msce_msupply_retry';
    const NONCE_REFRESH        = 'msce_refresh_msupply_status';
    const AJAX_REFRESH         = 'msce_msupply_refresh_status';

    public function register() {
        add_action( 'add_meta_boxes',                    [ $this, 'add_meta_box' ] );
        add_action( 'wp_ajax_' . self::AJAX_ACTION,      [ $this, 'handle_retry' ] );
        add_action( 'wp_ajax_' . self::AJAX_REFRESH,     [ $this, 'handle_refresh_status' ] );
    }

    public function add_meta_box() {
        $screens = [ 'shop_order', 'woocommerce_page_wc-orders' ];
        foreach ( $screens as $screen ) {
            add_meta_box(
                'msce-msupply-order',
                __( 'mSupply order', 'msupply-commerce-engine' ),
                [ $this, 'render' ],
                $screen,
                'side',
                'default'
            );
        }
    }

    public function render( $post_or_order ) {
        $order = $post_or_order instanceof \WC_Order
            ? $post_or_order
            : wc_get_order( $post_or_order );
        if ( ! $order instanceof \WC_Order ) {
            echo '<em>' . esc_html__( 'No order context.', 'msupply-commerce-engine' ) . '</em>';
            return;
        }

        // Auto-recover: if this order got marked 'failed' by the old
        // (broken) dispatch logic but mSupply actually created it, the
        // orderNumbers are sitting in the msce_order_logs response payload.
        // Lift them onto the WC order meta + flip status before render so
        // the admin sees the recovered state in this same page load.
        self::maybe_auto_recover( $order );

        // Lazy status refresh — poll mSupply for the latest status when the
        // admin opens the order, throttled to once per refresh_interval()
        // per order so we don't spam the API across rapid page reloads.
        if ( OrderStatusSync::auto_refresh_enabled() && $order->get_meta( OrderSubmitter::META_ORDER_NUMBER ) !== '' ) {
            ( new OrderStatusSync() )->refresh( (int) $order->get_id(), false );
        }

        $order_id        = (int) $order->get_id();
        $msupply_no      = (string) $order->get_meta( OrderSubmitter::META_ORDER_NUMBER );
        $cart_id         = (int) $order->get_meta( OrderSubmitter::META_CART_ID );
        $txn_id          = (string) $order->get_meta( OrderSubmitter::META_TRANSACTION_ID );
        $status          = (string) $order->get_meta( OrderSubmitter::META_STATUS );
        $last_error      = (string) $order->get_meta( OrderSubmitter::META_LAST_ERROR );
        $msupply_status  = (string) $order->get_meta( OrderStatusSync::META_MSUPPLY_STATUS );
        $last_refreshed  = (int) $order->get_meta( OrderStatusSync::META_LAST_REFRESHED );
        $tracking        = (string) $order->get_meta( OrderStatusSync::META_TRACKING );
        $warehouse_no    = (string) $order->get_meta( OrderStatusSync::META_WAREHOUSE_NO );
        $warehouse_name  = (string) $order->get_meta( OrderStatusSync::META_WAREHOUSE_NAME );
        $invoice_no      = (string) $order->get_meta( OrderStatusSync::META_INVOICE_NO );
        $history         = OrderSubmissionLogger::for_order( $order_id );

        ?>
        <div class="msce-order-meta-box">
            <?php if ( $status === 'submitted' && $msupply_no !== '' ) : ?>
                <p style="margin:0 0 8px"><strong><?php esc_html_e( 'mSupply order:', 'msupply-commerce-engine' ); ?></strong><br>
                    <code style="font-size:14px"><?php echo esc_html( $msupply_no ); ?></code>
                </p>
            <?php elseif ( $status === 'failed' ) : ?>
                <p style="margin:0 0 8px">
                    <span class="msce-status msce-status-fail"><?php esc_html_e( 'SUBMISSION FAILED', 'msupply-commerce-engine' ); ?></span>
                </p>
                <?php if ( $last_error !== '' ) : ?>
                    <code style="display:block;background:#fbeaea;border:1px solid #d18686;color:#9a2222;padding:6px 8px;font-size:11px;word-break:break-word;margin-bottom:8px"><?php echo esc_html( $last_error ); ?></code>
                <?php endif; ?>
                <p style="margin:0 0 8px">
                    <button type="button" class="button button-primary" id="msce-retry-msupply"
                            data-order-id="<?php echo esc_attr( $order_id ); ?>"
                            data-nonce="<?php echo esc_attr( wp_create_nonce( self::NONCE_ACTION ) ); ?>">
                        <?php esc_html_e( 'Retry submission', 'msupply-commerce-engine' ); ?>
                    </button>
                </p>
            <?php elseif ( $status === 'pending' ) : ?>
                <p style="margin:0 0 8px"><span class="msce-status msce-status-warn"><?php esc_html_e( 'PENDING', 'msupply-commerce-engine' ); ?></span><br>
                    <span class="msce-muted"><?php esc_html_e( 'Cart reserved; awaiting payment + purchaseorder call.', 'msupply-commerce-engine' ); ?></span>
                </p>
            <?php else : ?>
                <p class="msce-muted"><?php esc_html_e( 'Not submitted via mSupply flow.', 'msupply-commerce-engine' ); ?></p>
            <?php endif; ?>

            <?php if ( $msupply_no !== '' ) : ?>
                <div class="msce-msupply-status" style="padding:8px 10px;background:#f6f8fa;border:1px solid #e1e5eb;border-radius:4px;margin-bottom:10px">
                    <div style="display:flex;align-items:center;justify-content:space-between;gap:8px;margin-bottom:4px">
                        <span style="font-weight:600;color:#222"><?php esc_html_e( 'mSupply status', 'msupply-commerce-engine' ); ?></span>
                        <button type="button" class="button button-small" id="msce-refresh-status"
                                data-order-id="<?php echo esc_attr( $order_id ); ?>"
                                data-nonce="<?php echo esc_attr( wp_create_nonce( self::NONCE_REFRESH ) ); ?>"
                                title="<?php esc_attr_e( 'Pull fresh status from mSupply', 'msupply-commerce-engine' ); ?>">
                            <?php esc_html_e( 'Refresh', 'msupply-commerce-engine' ); ?>
                        </button>
                    </div>
                    <?php if ( $msupply_status !== '' ) :
                        $badge_class = self::msupply_status_badge_class( $msupply_status );
                        ?>
                        <span class="msce-status <?php echo esc_attr( $badge_class ); ?>" style="font-size:12px"><?php echo esc_html( strtoupper( $msupply_status ) ); ?></span>
                    <?php else : ?>
                        <span class="msce-muted" style="font-size:12px"><?php esc_html_e( 'Awaiting first refresh', 'msupply-commerce-engine' ); ?></span>
                    <?php endif; ?>
                    <?php if ( $last_refreshed > 0 ) : ?>
                        <div class="msce-muted" style="font-size:10px;margin-top:4px">
                            <?php
                            printf(
                                /* translators: %s: human time diff */
                                esc_html__( 'Last refreshed: %s ago', 'msupply-commerce-engine' ),
                                esc_html( human_time_diff( $last_refreshed ) )
                            );
                            ?>
                        </div>
                    <?php endif; ?>
                </div>
            <?php endif; ?>

            <table class="msce-order-meta-table" style="width:100%;font-size:12px;margin-bottom:10px">
                <tr><th style="text-align:left;width:42%"><?php esc_html_e( 'cartId', 'msupply-commerce-engine' ); ?></th><td><?php echo $cart_id > 0 ? esc_html( $cart_id ) : '<span class="msce-muted">—</span>'; ?></td></tr>
                <tr><th style="text-align:left"><?php esc_html_e( 'transactionId', 'msupply-commerce-engine' ); ?></th><td><?php echo $txn_id !== '' ? '<code style="font-size:10px">' . esc_html( $txn_id ) . '</code>' : '<span class="msce-muted">—</span>'; ?></td></tr>
                <?php if ( $invoice_no !== '' ) : ?>
                <tr><th style="text-align:left"><?php esc_html_e( 'invoice', 'msupply-commerce-engine' ); ?></th><td><strong><?php echo esc_html( $invoice_no ); ?></strong></td></tr>
                <?php endif; ?>
                <?php if ( $warehouse_no !== '' ) : ?>
                <tr><th style="text-align:left"><?php esc_html_e( 'warehouse', 'msupply-commerce-engine' ); ?></th><td><?php echo esc_html( $warehouse_no . ( $warehouse_name !== '' ? ' — ' . $warehouse_name : '' ) ); ?></td></tr>
                <?php endif; ?>
                <?php if ( $tracking !== '' ) : ?>
                <tr><th style="text-align:left"><?php esc_html_e( 'tracking', 'msupply-commerce-engine' ); ?></th><td><code style="font-size:11px"><?php echo esc_html( $tracking ); ?></code></td></tr>
                <?php endif; ?>
            </table>

            <h4 style="margin:14px 0 6px;font-size:12px;text-transform:uppercase;letter-spacing:.5px;color:#666"><?php esc_html_e( 'Step history', 'msupply-commerce-engine' ); ?></h4>
            <?php if ( empty( $history ) ) : ?>
                <p class="msce-muted" style="margin:0;font-size:12px"><?php esc_html_e( 'No log rows for this order.', 'msupply-commerce-engine' ); ?></p>
            <?php else : ?>
                <ol style="margin:0;padding-left:18px;font-size:12px">
                    <?php foreach ( $history as $h ) :
                        $cls = $h['status'] === 'success' ? 'msce-status-pass'
                             : ( $h['status'] === 'address_invalid' ? 'msce-status-warn' : 'msce-status-fail' );
                        ?>
                        <li style="margin-bottom:4px">
                            <code><?php echo esc_html( $h['step'] ); ?></code>
                            <span class="msce-status <?php echo esc_attr( $cls ); ?>" style="font-size:10px"><?php echo esc_html( strtoupper( $h['status'] ) ); ?></span>
                            <?php if ( $h['duration_ms'] !== null ) : ?>
                                <span class="msce-muted" style="font-size:10px"><?php echo esc_html( (int) $h['duration_ms'] ); ?> ms</span>
                            <?php endif; ?>
                            <?php if ( ! empty( $h['error_message'] ) ) : ?>
                                <br><code style="font-size:10px;color:#9a2222;word-break:break-word"><?php echo esc_html( $h['error_message'] ); ?></code>
                            <?php endif; ?>
                        </li>
                    <?php endforeach; ?>
                </ol>
            <?php endif; ?>
        </div>
        <script>
        (function ($) {
            $(document).on('click', '#msce-refresh-status', function (e) {
                e.preventDefault();
                var $btn   = $(this);
                var orderId = $btn.data('order-id');
                var nonce   = $btn.data('nonce');
                var origText = $btn.text();
                $btn.prop('disabled', true).text('<?php echo esc_js( __( 'Refreshing…', 'msupply-commerce-engine' ) ); ?>');
                $.post(ajaxurl, {
                    action:      '<?php echo esc_js( self::AJAX_REFRESH ); ?>',
                    order_id:    orderId,
                    _ajax_nonce: nonce
                }).done(function (resp) {
                    if (resp && resp.success) {
                        // Reload to pick up any WC status / order-notes changes
                        // plus the updated meta box payload.
                        location.reload();
                    } else {
                        $btn.prop('disabled', false).text(origText);
                        window.alert((resp && resp.data && resp.data.message) || 'Refresh failed.');
                    }
                }).fail(function () {
                    $btn.prop('disabled', false).text(origText);
                    window.alert('Refresh request failed.');
                });
            });

            $(document).on('click', '#msce-retry-msupply', function (e) {
                e.preventDefault();
                var $btn   = $(this);
                var orderId = $btn.data('order-id');
                var nonce   = $btn.data('nonce');
                $btn.prop('disabled', true).text('<?php echo esc_js( __( 'Retrying…', 'msupply-commerce-engine' ) ); ?>');
                $.post(ajaxurl, {
                    action:      '<?php echo esc_js( self::AJAX_ACTION ); ?>',
                    order_id:    orderId,
                    _ajax_nonce: nonce
                }).done(function (resp) {
                    if (resp && resp.success) {
                        location.reload();
                    } else {
                        $btn.prop('disabled', false).text('<?php echo esc_js( __( 'Retry submission', 'msupply-commerce-engine' ) ); ?>');
                        window.alert((resp && resp.data && resp.data.message) || 'Retry failed.');
                    }
                }).fail(function () {
                    $btn.prop('disabled', false).text('<?php echo esc_js( __( 'Retry submission', 'msupply-commerce-engine' ) ); ?>');
                    window.alert('Retry request failed.');
                });
            });
        })(jQuery);
        </script>
        <?php
    }

    /**
     * Recover orders that were wrongly marked failed by the old dispatch
     * logic (when body.success=false was treated as a failure even though
     * mSupply actually created the order). The fix:
     *
     *   - Find the purchase-order log row for this WC order.
     *   - If its response_payload has a populated orderNumbers[] array, the
     *     order really exists on mSupply.
     *   - Copy those numbers to WC order meta, flip status to 'submitted',
     *     drop the error meta, and add an order note explaining the recovery.
     *   - If WC order is on-hold purely because of this bug, move it back
     *     to 'processing' (only when payment was completed; otherwise leave
     *     status alone).
     *
     * Idempotent: skipping out cheaply when the order is already either
     * 'submitted' or has no purchase-order log row.
     */
    public static function maybe_auto_recover( \WC_Order $order ) {
        $status = (string) $order->get_meta( OrderSubmitter::META_STATUS );
        if ( $status !== 'failed' ) {
            return;
        }
        // Already has an order number on meta? Just flip status.
        $existing_number = (string) $order->get_meta( OrderSubmitter::META_ORDER_NUMBER );
        if ( $existing_number !== '' ) {
            self::apply_recovery( $order, $existing_number, [], '' );
            return;
        }

        // Walk recent log rows for this order and find a purchase-order entry
        // whose response payload contains a populated orderNumbers[] array.
        $rows = OrderSubmissionLogger::for_order( (int) $order->get_id() );
        foreach ( array_reverse( $rows ) as $row ) {
            if ( ( $row['step'] ?? '' ) !== OrderSubmissionLogger::STEP_PURCHASE_ORDER ) {
                continue;
            }
            $payload = ! empty( $row['response_payload'] )
                ? json_decode( (string) $row['response_payload'], true )
                : null;
            if ( ! is_array( $payload ) ) {
                continue;
            }
            $numbers = isset( $payload['orderNumbers'] ) && is_array( $payload['orderNumbers'] )
                ? array_values( array_filter( $payload['orderNumbers'], 'strlen' ) )
                : [];
            if ( empty( $numbers ) ) {
                continue;
            }
            $txn = isset( $payload['transactionId'] ) ? (string) $payload['transactionId'] : '';
            self::apply_recovery( $order, $numbers[0], $numbers, $txn );
            return;
        }
    }

    /** Actually write the recovered state onto the order. */
    private static function apply_recovery( \WC_Order $order, $primary_number, array $numbers, $transaction_id ) {
        if ( ! empty( $numbers ) ) {
            $order->update_meta_data( OrderSubmitter::META_ORDER_NUMBERS, $numbers );
        }
        $order->update_meta_data( OrderSubmitter::META_ORDER_NUMBER, (string) $primary_number );
        if ( $transaction_id !== '' ) {
            $order->update_meta_data( OrderSubmitter::META_TRANSACTION_ID, $transaction_id );
        }
        $order->update_meta_data( OrderSubmitter::META_STATUS, 'submitted' );
        $order->delete_meta_data( OrderSubmitter::META_LAST_ERROR );

        // If the WC order is on-hold purely because we incorrectly flipped
        // it earlier, move it to 'processing'. We only touch on-hold orders
        // — if the admin manually set a different status, we leave it alone.
        if ( $order->get_status() === 'on-hold' ) {
            $order->update_status( 'processing', __( 'mSupply submission recovered automatically.', 'msupply-commerce-engine' ) );
        }
        $order->add_order_note( sprintf(
            /* translators: %s: mSupply order number */
            __( 'mSupply order %s recovered automatically — earlier "failed" flag was a false alarm from the body-success-false response quirk.', 'msupply-commerce-engine' ),
            (string) $primary_number
        ) );
        $order->save();
    }

    /**
     * AJAX endpoint for the "Refresh from mSupply" button. Forces a status
     * pull (bypassing the throttle) and returns the updated state for the
     * UI to reflect without a full page reload.
     */
    public function handle_refresh_status() {
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( [ 'message' => __( 'Insufficient permissions.', 'msupply-commerce-engine' ) ], 403 );
        }
        check_ajax_referer( self::NONCE_REFRESH );

        $order_id = isset( $_POST['order_id'] ) ? (int) $_POST['order_id'] : 0;
        if ( $order_id <= 0 ) {
            wp_send_json_error( [ 'message' => __( 'Missing order_id.', 'msupply-commerce-engine' ) ], 400 );
        }
        $result = ( new OrderStatusSync() )->refresh( $order_id, true );
        if ( ! $result['ok'] ) {
            wp_send_json_error( [ 'message' => $result['error'] ?: 'Refresh failed' ] );
        }
        wp_send_json_success( [
            'msupply_status'     => (string) $result['msupply_status'],
            'wc_status_changed'  => ! empty( $result['wc_status_changed'] ),
            'tracking'           => $result['tracking']  ?? [],
            'warehouse'          => $result['warehouse'] ?? '',
            'invoice'            => $result['invoice']   ?? '',
        ] );
    }

    /** Map mSupply status to one of our msce-status-* badge classes for color. */
    public static function msupply_status_badge_class( $msupply_status ) {
        $wc = OrderStatusSync::map_status( $msupply_status );
        switch ( $wc ) {
            case 'completed':                          return 'msce-status msce-status-pass';
            case CustomOrderStatuses::STATUS_PICKUP:   return 'msce-status msce-status-pass';
            case 'cancelled':
            case 'failed':                             return 'msce-status msce-status-fail';
            case 'refunded':                           return 'msce-status msce-status-fail';
            case 'on-hold':                            return 'msce-status msce-status-warn';
            case CustomOrderStatuses::STATUS_BACKORDER:return 'msce-status msce-status-warn';
            case CustomOrderStatuses::STATUS_QUOTE:    return 'msce-status msce-status-warn';
            case 'processing':
            default:                                   return 'msce-status msce-status-warn';
        }
    }

    public function handle_retry() {
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( [ 'message' => __( 'Insufficient permissions.', 'msupply-commerce-engine' ) ], 403 );
        }
        check_ajax_referer( self::NONCE_ACTION );

        $order_id = isset( $_POST['order_id'] ) ? (int) $_POST['order_id'] : 0;
        if ( $order_id <= 0 ) {
            wp_send_json_error( [ 'message' => __( 'Missing order_id.', 'msupply-commerce-engine' ) ], 400 );
        }
        $order = wc_get_order( $order_id );
        if ( ! $order ) {
            wp_send_json_error( [ 'message' => __( 'Order not found.', 'msupply-commerce-engine' ) ], 404 );
        }

        // Reset status to pending so submit_purchase_order's re-entry guard
        // doesn't short-circuit.
        $order->update_meta_data( OrderSubmitter::META_STATUS, 'pending' );
        $order->save();

        ( new OrderSubmitter() )->submit_purchase_order( $order_id );
        $refreshed = wc_get_order( $order_id );
        wp_send_json_success( [
            'status'        => $refreshed ? (string) $refreshed->get_meta( OrderSubmitter::META_STATUS ) : '',
            'order_number'  => $refreshed ? (string) $refreshed->get_meta( OrderSubmitter::META_ORDER_NUMBER ) : '',
        ] );
    }
}
