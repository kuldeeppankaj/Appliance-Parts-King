<?php
/**
 * @package MSCE
 */

namespace MSCE\Orders;

use MSCE\Api\ApiManager;
use MSCE\Inventory\InventoryApi;

defined( 'ABSPATH' ) || exit;

/**
 * Typed wrapper for the four mSupply endpoints that participate in order
 * submission, in the order the checkout calls them:
 *
 *   POST /orders/cartorder        create cart on mSupply, get cartId
 *   POST /orders/cartstatus       fetch pricing / ETA for that cart
 *   POST /orders/validateaddress  ZIP+street validation, get suggested address
 *   POST /orders/purchaseorder    create the real order, get orderNumbers[]
 *
 * Each method returns a uniform shape:
 *   [
 *     'success'     => bool,
 *     'code'        => int   HTTP status
 *     'duration_ms' => int
 *     'error'       => string  empty when success
 *     'data'        => array   decoded body (success or failure)
 *   ]
 *
 * Behaviour rules:
 *   - HTTP 2xx + populated body  → success = true
 *   - HTTP 2xx + body with `success=false` (mSupply business error) → success=false
 *   - Anything else → success=false, error filled
 */
final class OrderSubmissionApi {

    const PATH_CART_ORDER       = '/orders/cartorder';
    const PATH_CART_STATUS      = '/orders/cartstatus';
    const PATH_VALIDATE_ADDRESS = '/orders/validateaddress';
    const PATH_PURCHASE_ORDER   = '/orders/purchaseorder';
    const PATH_ORDER_STATUS     = '/orders/orderstatus';
    const PATH_TRACK_PACKAGE    = '/orders/trackpackage';
    const PATH_CANCEL_ORDER     = '/orders/cancel';

    /** @var ApiManager */
    private $client;

    public function __construct( ?ApiManager $client = null ) {
        $this->client = $client ?: new ApiManager();
    }

    /**
     * Create cart on mSupply. Returns cartId in `data.cartId` on success.
     *
     * @param array $items         each: [make, partNumber, quantity, reference?, warehouseNumber?]
     * @param array $ship_to       [name, address1, address2, city, state, zip]
     * @param int   $shipping_id   shipping_methods.method_id (e.g. 15 UPS, 20 FedEx)
     * @param string $shipping_name carrier display name ("UPS" / "FEDEX")
     */
    public function create_cart_order( array $items, array $ship_to, $shipping_id, $shipping_name = '' ) {
        $body = [
            'custNo'            => InventoryApi::cust_no_int(),
            'cartId'            => 0,
            'poNumber'          => '',
            'warehouseNumber'   => 0,
            'shipTo'            => self::normalize_address( $ship_to ),
            'cartOrderItems'    => self::normalize_cart_items( $items ),
            'shippingMethodId'  => (int) $shipping_id,
            'eP_WarehouseId'    => '',
            'eP_ShippingMethod' => (string) $shipping_name,
        ];
        return $this->dispatch( self::PATH_CART_ORDER, $body );
    }

    /**
     * Fetch cart status (pricing, ETA, billTo, items).
     *
     * @param int|string $cart_id  mSupply cartId from create_cart_order response
     * @param string     $cart_oid optional — cartOid returned alongside cartId
     */
    public function get_cart_status( $cart_id, $cart_oid = '' ) {
        $body = [
            'cartId'  => (int) $cart_id,
            'custNo'  => InventoryApi::cust_no_int(),
            'cartOid' => (string) $cart_oid,
        ];
        return $this->dispatch( self::PATH_CART_STATUS, $body );
    }

    /**
     * Validate the customer's shipping address against the carrier.
     * Returns `data.isValid` + `data.suggestedAddress[]` for the UI to pick up.
     *
     * @param array $address       [name, address1, address2, city, state, zip]
     * @param int   $shipping_id   shipping_methods.method_id
     */
    public function validate_address( array $address, $shipping_id ) {
        $body = [
            'custNo'           => InventoryApi::cust_no_int(),
            'address'          => self::normalize_address( $address ),
            'shippingMethodId' => (int) $shipping_id,
        ];
        return $this->dispatch( self::PATH_VALIDATE_ADDRESS, $body );
    }

    /**
     * Create the actual purchase order on mSupply.
     *
     * @param array  $items           each: [make, partNumber, quantity, reference?, warehouseNumber?]
     * @param array  $ship_to         [name, address1, address2, city, state, zip]
     * @param string $shipping_name   carrier display name
     * @param array  $extra           optional eP_* fields (notes, required date, …)
     */
    public function create_purchase_order( array $items, array $ship_to, $shipping_name = '', array $extra = [] ) {
        $defaults = [
            'eP_ShipToCustomer'       => 0,
            'eP_ShipToBranch'         => '',
            'eP_InternalNotes'        => '',
            'eP_ShippingInstructions' => '',
            'eP_OrderBy'              => '',
            'eP_Writer'               => '',
            'eP_RequiredDate'         => '',
        ];
        $extra = wp_parse_args( $extra, $defaults );

        $body = [
            'custNo'             => InventoryApi::cust_no_int(),
            'poNumber'           => isset( $extra['poNumber'] ) ? (string) $extra['poNumber'] : '',
            'warehouseNumber'    => '',
            'shippingMethod'     => (string) $shipping_name,
            'shipTo'             => self::normalize_address( $ship_to ),
            'purchaseOrderItems' => self::normalize_purchase_items( $items ),
            'eP_ShipToCustomer'  => (int) $extra['eP_ShipToCustomer'],
            'eP_ShipToBranch'    => (string) $extra['eP_ShipToBranch'],
            'eP_InternalNotes'   => (string) $extra['eP_InternalNotes'],
            'eP_ShippingInstructions' => (string) $extra['eP_ShippingInstructions'],
            'eP_OrderBy'         => (string) $extra['eP_OrderBy'],
            'eP_Writer'          => (string) $extra['eP_Writer'],
            'eP_RequiredDate'    => (string) $extra['eP_RequiredDate'],
        ];
        return $this->dispatch( self::PATH_PURCHASE_ORDER, $body );
    }

    /**
     * Poll mSupply for the current status of one or more order numbers.
     * Returned `data.orderResults[]` carries the status, tracking numbers,
     * line-item ship/backorder counts, and so on.
     *
     * @param string|string[] $order_numbers
     */
    public function get_order_status( $order_numbers ) {
        $list = is_array( $order_numbers ) ? $order_numbers : [ (string) $order_numbers ];
        $list = array_values( array_filter( array_map( 'strval', $list ), 'strlen' ) );
        $body = [
            'custNo'       => InventoryApi::cust_no_int(),
            'orderNumbers' => $list,
        ];
        return $this->dispatch( self::PATH_ORDER_STATUS, $body );
    }

    /**
     * Fetch package tracking events for a tracking number. The response's
     * `events[]` carry a `description` ("Delivered", "In Transit", …) — used to
     * mark an order delivered/completed.
     *
     * @param string $tracking_number
     */
    public function track_package( $tracking_number ) {
        $body = [
            'custNo'         => InventoryApi::cust_no_int(),
            'trackingNumber' => (string) $tracking_number,
        ];
        return $this->dispatch( self::PATH_TRACK_PACKAGE, $body );
    }

    /**
     * Cancel an mSupply order line.
     *
     * @param string $order_number mSupply order number
     * @param string $po_number    WC order number (poNumber)
     * @param int    $line_number  line number to cancel
     * @param string $reason       cancel reason code (default CustomerCancelled)
     */
    public function cancel_order( $order_number, $po_number, $line_number = 1, $reason = 'CustomerCancelled' ) {
        $body = [
            'custNo'      => InventoryApi::cust_no_int(),
            'orderNumber' => (string) $order_number,
            'poNumber'    => (string) $po_number,
            'lineNumber'  => (int) $line_number,
            'reason'      => (string) $reason,
        ];
        return $this->dispatch( self::PATH_CANCEL_ORDER, $body );
    }

    /**
     * One dispatch path for all four endpoints. Centralises error normalisation
     * so callers always get the same shape regardless of which mSupply quirk
     * (HTTP error, transport error, business error in 200 body) tripped.
     */
    private function dispatch( $path, array $body ) {
        $response = $this->client->request( 'POST', $path, $body );

        $code        = (int) $response['code'];
        $duration_ms = (int) $response['duration_ms'];
        $body_data   = is_array( $response['body'] ) ? $response['body'] : [];
        $transport   = isset( $response['error'] ) ? (string) $response['error'] : '';
        $raw         = isset( $response['raw'] )   ? (string) $response['raw']   : '';

        // HTTP code is the source of truth. mSupply's `/orders/purchaseorder`
        // returns `success: false` even on successful order creation (with the
        // populated `orderNumbers[]` next to it), so the body-level `success`
        // flag is unreliable. All four endpoints use HTTP codes correctly:
        //   200 → operation completed
        //   400/500 → operation failed
        // The body-level reason/errorCode is still surfaced on HTTP failures
        // so the admin can see what went wrong.
        $success = (bool) $response['success'];

        $error = '';
        if ( ! $success ) {
            $parts = [];
            if ( $transport !== '' ) {
                $parts[] = $transport;
            }
            $reason   = isset( $body_data['reason'] )    ? (string) $body_data['reason']    : '';
            $err_code = isset( $body_data['errorCode'] ) ? (string) $body_data['errorCode'] : '';
            if ( $reason !== '' ) {
                $parts[] = $reason;
            }
            if ( $err_code !== '' ) {
                $parts[] = '(errorCode: ' . $err_code . ')';
            }
            if ( empty( $parts ) ) {
                $snippet = trim( preg_replace( '/\s+/', ' ', $raw ) );
                if ( strlen( $snippet ) > 400 ) {
                    $snippet = substr( $snippet, 0, 397 ) . '...';
                }
                if ( $snippet !== '' ) {
                    $parts[] = $snippet;
                }
            }
            $error = sprintf( 'HTTP %d %s — %s', $code, $path, implode( ' · ', $parts ) ?: '(empty response)' );
        }

        return [
            'success'     => $success,
            'code'        => $code,
            'duration_ms' => $duration_ms,
            'error'       => $error,
            'data'        => $body_data,
        ];
    }

    /** Apply mSupply's shipTo field shape, trimming and limiting to expected keys. */
    private static function normalize_address( array $addr ) {
        return [
            'name'     => self::str( $addr, 'name',     80 ),
            'address1' => self::str( $addr, 'address1', 80 ),
            'address2' => self::str( $addr, 'address2', 80 ),
            'city'     => self::str( $addr, 'city',     50 ),
            'state'    => self::str( $addr, 'state',    20 ),
            'zip'      => self::str( $addr, 'zip',      20 ),
        ];
    }

    /**
     * cartOrderItems and purchaseOrderItems share most fields but the cart
     * endpoint uses integer warehouseNumber while the purchase endpoint uses
     * string. Two distinct normalisers keep that boundary clean.
     */
    private static function normalize_cart_items( array $items ) {
        $out = [];
        foreach ( $items as $row ) {
            if ( empty( $row['partNumber'] ) ) {
                continue;
            }
            $out[] = [
                'make'            => (string) ( $row['make']        ?? '' ),
                'partNumber'      => (string) $row['partNumber'],
                'warehouseNumber' => isset( $row['warehouseNumber'] ) ? (int) $row['warehouseNumber'] : 0,
                'quantity'        => isset( $row['quantity'] )        ? (int) $row['quantity']        : 1,
                'reference'       => (string) ( $row['reference']   ?? '' ),
            ];
        }
        return $out;
    }

    private static function normalize_purchase_items( array $items ) {
        $out = [];
        foreach ( $items as $row ) {
            if ( empty( $row['partNumber'] ) ) {
                continue;
            }
            $out[] = [
                'make'            => (string) ( $row['make']        ?? '' ),
                'partNumber'      => (string) $row['partNumber'],
                'quantity'        => isset( $row['quantity'] ) ? (int) $row['quantity'] : 1,
                'reference'       => (string) ( $row['reference']   ?? '' ),
                'warehouseNumber' => isset( $row['warehouseNumber'] ) ? (string) $row['warehouseNumber'] : '',
            ];
        }
        return $out;
    }

    private static function str( array $src, $key, $max ) {
        $val = isset( $src[ $key ] ) ? (string) $src[ $key ] : '';
        $val = trim( $val );
        return mb_substr( $val, 0, $max );
    }
}
