<?php
/**
 * @package MSCE
 */

namespace MSCE\Zoho;

defined( 'ABSPATH' ) || exit;

/**
 * Real-time WC order → Zoho CRM Sales_Orders sync.
 *
 *   sync_one(order_id)        create-or-update; resolves contact + line items
 *   bulk_sync_recent(days)    last N days of orders for initial backfill
 *
 * Contact resolution:
 *   - Logged-in customer  → uses zoho_user_id from user_meta. Calls
 *                            ZohoContactSync::sync_user() first if missing.
 *   - Guest customer      → calls ZohoContactSync::sync_guest_from_order()
 *                            which uses the Zoho function fallback then
 *                            direct CRM if needed.
 *
 * Product resolution per line item:
 *   - First check the WC product's `zoho_product_id` postmeta.
 *   - Missing? Optionally call the deployed Zoho Function
 *     `product_details_data` (theme parity) to look up by basePN/mfgCode/SKU.
 *
 * Triggers (registered in register()):
 *   - woocommerce_thankyou                  → initial create
 *   - woocommerce_order_status_changed      → update on status change
 *   - woocommerce_update_order              → catch-all
 *   - woocommerce_payment_complete          → ensure final state synced
 */
final class ZohoOrderSync {

    const META_ZOHO_SO_ID = 'zoho_sales_order_id';

    /** @var ZohoApi */
    private $api;

    /** @var ZohoContactSync */
    private $contacts;

    public function __construct( ?ZohoApi $api = null, ?ZohoContactSync $contacts = null ) {
        $this->api      = $api      ?: new ZohoApi();
        $this->contacts = $contacts ?: new ZohoContactSync( $this->api );
    }

    public function register() {
        add_action( 'woocommerce_thankyou',              [ $this, 'on_thankyou' ], 20, 1 );
        add_action( 'woocommerce_order_status_changed', [ $this, 'on_status_changed' ], 20, 4 );
        add_action( 'woocommerce_update_order',         [ $this, 'on_update' ], 20, 1 );
        add_action( 'woocommerce_payment_complete',     [ $this, 'on_payment_complete' ], 25, 1 );
    }

    // ── hook handlers ─────────────────────────────────────────────────

    public function on_thankyou( $order_id ) {
        if ( ! self::enabled() || ! $order_id ) {
            return;
        }
        $this->sync_one( (int) $order_id );
    }

    public function on_status_changed( $order_id, $old, $new, $order ) {
        if ( ! self::enabled() ) {
            return;
        }
        $this->sync_one( (int) $order_id );
    }

    public function on_update( $order_id ) {
        if ( ! self::enabled() ) {
            return;
        }
        $this->sync_one( (int) $order_id );
    }

    public function on_payment_complete( $order_id ) {
        if ( ! self::enabled() ) {
            return;
        }
        $this->sync_one( (int) $order_id );
    }

    // ── core ──────────────────────────────────────────────────────────

    /**
     * Push one order to Zoho. PATCH when zoho_sales_order_id meta exists,
     * POST otherwise. Resolves contact + line items first.
     */
    public function sync_one( $order_id ) {
        $order_id = (int) $order_id;
        $order    = wc_get_order( $order_id );
        if ( ! $order instanceof \WC_Order ) {
            return [ 'ok' => false, 'action' => '', 'zoho_id' => '', 'error' => 'WC order not found' ];
        }

        // 1. Resolve contact ID
        $contact_id = $this->resolve_contact_id( $order );

        // 2. Build line items with Zoho product IDs where available
        $line_items = $this->build_line_items( $order );

        // 3. Build payload
        $payload = ZohoFieldMap::order_payload( $order, $contact_id, $line_items );

        // 4. Update vs create
        $zoho_id = (string) $order->get_meta( self::META_ZOHO_SO_ID );
        if ( $zoho_id !== '' ) {
            $update_payload = [
                'data' => [
                    array_merge( [ 'id' => $zoho_id ], self::updatable_fields( $payload ) ),
                ],
            ];
            $response = $this->api->patch( 'Sales_Orders/' . rawurlencode( $zoho_id ), $update_payload );
            ZohoLogger::log( [
                'entity_type'       => ZohoLogger::ENTITY_ORDER,
                'wc_id'             => $order_id,
                'zoho_id'           => $zoho_id,
                'action'            => ZohoLogger::ACTION_UPDATE,
                'status'            => $response['success'] ? ZohoLogger::STATUS_SUCCESS : ZohoLogger::STATUS_FAILED,
                'request_payload'   => $update_payload,
                'response_payload'  => $response['body'],
                'error_message'     => $response['error'],
                'duration_ms'       => $response['duration_ms'],
            ] );
            return [ 'ok' => (bool) $response['success'], 'action' => ZohoLogger::ACTION_UPDATE, 'zoho_id' => $zoho_id, 'error' => $response['error'] ];
        }

        $response = $this->api->post( 'Sales_Orders', [ 'data' => [ $payload ] ] );
        $new_id   = ZohoProductSync::extract_record_id( $response['body'] );
        if ( $response['success'] && $new_id !== '' ) {
            $order->update_meta_data( self::META_ZOHO_SO_ID, $new_id );
            $order->save();
        }
        ZohoLogger::log( [
            'entity_type'       => ZohoLogger::ENTITY_ORDER,
            'wc_id'             => $order_id,
            'zoho_id'           => $new_id,
            'action'            => ZohoLogger::ACTION_CREATE,
            'status'            => $response['success'] && $new_id !== '' ? ZohoLogger::STATUS_SUCCESS : ZohoLogger::STATUS_FAILED,
            'request_payload'   => [ 'data' => [ $payload ] ],
            'response_payload'  => $response['body'],
            'error_message'     => $response['error'],
            'duration_ms'       => $response['duration_ms'],
        ] );
        return [ 'ok' => $response['success'] && $new_id !== '', 'action' => ZohoLogger::ACTION_CREATE, 'zoho_id' => $new_id, 'error' => $response['error'] ];
    }

    public function bulk_sync_recent( $days = 30, $limit = 0 ) {
        $stats = [ 'scanned' => 0, 'synced' => 0, 'failed' => 0 ];
        $orders = wc_get_orders( [
            'limit'       => -1,
            'date_created'=> '>' . ( time() - ( max( 1, (int) $days ) * DAY_IN_SECONDS ) ),
            'return'      => 'ids',
        ] );
        if ( empty( $orders ) || is_wp_error( $orders ) ) {
            return $stats;
        }
        foreach ( $orders as $oid ) {
            $stats['scanned']++;
            $r = $this->sync_one( (int) $oid );
            if ( $r['ok'] ) { $stats['synced']++; }
            else            { $stats['failed']++; }
            if ( $limit > 0 && $stats['scanned'] >= $limit ) {
                break;
            }
        }
        return $stats;
    }

    // ── resolution helpers ────────────────────────────────────────────

    private function resolve_contact_id( \WC_Order $order ) {
        $customer_id = (int) $order->get_customer_id();

        // Logged-in path
        if ( $customer_id > 0 ) {
            $zoho_id = (string) get_user_meta( $customer_id, ZohoContactSync::META_USER_ZOHO_ID, true );
            if ( $zoho_id === '' && ZohoContactSync::enabled() ) {
                $r = $this->contacts->sync_user( $customer_id );
                $zoho_id = (string) $r['zoho_id'];
            }
            return $zoho_id;
        }

        // Guest path
        $zoho_id = (string) $order->get_meta( ZohoContactSync::META_ORDER_GUEST_ZOHO_ID );
        if ( $zoho_id === '' && ZohoContactSync::enabled() ) {
            $r = $this->contacts->sync_guest_from_order( $order );
            $zoho_id = (string) $r['zoho_id'];
        }
        return $zoho_id;
    }

    /**
     * Build a line item array suitable for ZohoFieldMap::order_payload.
     * Each line carries the Zoho product id when resolvable so the
     * Sales_Orders subform's `product` lookup actually links.
     */
    private function build_line_items( \WC_Order $order ) {
        $out = [];
        foreach ( $order->get_items() as $item ) {
            if ( ! ( $item instanceof \WC_Order_Item_Product ) ) {
                continue;
            }
            $product = $item->get_product();
            if ( ! $product instanceof \WC_Product ) {
                continue;
            }
            $sku = (string) $product->get_sku();
            $zoho_product_id = (string) get_post_meta( $product->get_id(), ZohoProductSync::META_ZOHO_ID, true );

            // Optional: fall back to Zoho Function lookup (theme parity).
            // Only fires when we have no Zoho product id AND credentials are
            // configured. Useful when the WC product isn't in Zoho yet but
            // mSupply / Encompass DOES know about it.
            if ( $zoho_product_id === '' && ZohoAuth::credentials()['functions_api_key'] !== '' ) {
                $zoho_product_id = $this->lookup_product_zoho_id_via_function(
                    (string) $product->get_meta( '_msce_base_pn' ),
                    (string) $product->get_meta( '_msce_make' ),
                    $sku
                );
                if ( $zoho_product_id !== '' ) {
                    update_post_meta( $product->get_id(), ZohoProductSync::META_ZOHO_ID, $zoho_product_id );
                }
            }

            $unit_price = (float) $item->get_total() / max( 1, (int) $item->get_quantity() );

            $out[] = [
                'product_zoho_id' => $zoho_product_id,
                'sku'             => $sku,
                'name'            => (string) $product->get_name(),
                'base_pn'         => (string) $product->get_meta( '_msce_base_pn' ),
                'mfg_code'        => (string) $product->get_meta( '_msce_make' ),
                'make_name'       => (string) $product->get_meta( '_msce_make' ),
                'qty'             => (int) $item->get_quantity(),
                'unit_price'      => $unit_price,
                'description'     => (string) wp_strip_all_tags( $product->get_short_description() ?: $product->get_description() ),
                'total'           => (float) $item->get_total(),
            ];
        }
        return $out;
    }

    private function lookup_product_zoho_id_via_function( $base_pn, $mfg_code, $part_number ) {
        $resp = $this->api->functions_get(
            'https://www.zohoapis.com/crm/v7/functions/product_details_data/actions/execute',
            [
                'basePN'     => $base_pn,
                'mfgCode'    => $mfg_code,
                'partNumber' => $part_number,
            ]
        );
        $msgs = $resp['body']['details']['userMessage'] ?? [];
        if ( ! is_array( $msgs ) ) {
            return '';
        }
        foreach ( $msgs as $item ) {
            $decoded = json_decode( (string) $item, true );
            if ( is_array( $decoded ) && isset( $decoded['id'] ) ) {
                return (string) $decoded['id'];
            }
        }
        return '';
    }

    /**
     * Fields permitted in update PATCH payload. Avoid resending fields like
     * Cart_Hash that uniquely identify the original create — Zoho will
     * sometimes 400 when you try to overwrite an immutable lookup field.
     */
    private static function updatable_fields( array $payload ) {
        $keep = [
            'Status', 'Grand_Total', 'Sub_Total', 'Discount', 'Shipping_Charge_Value',
            'Transaction_Id', 'Payment_Url', 'Description', 'Customer_Note',
            'Billing_First_Name', 'Billing_Last_Name', 'Billing_Email', 'Billing_Phone',
            'Billing_Country', 'Billing_State', 'Billing_City', 'Billing_Code',
            'Billing_Street', 'Billing_Company',
            'Shipping_First_Name', 'Shipping_Last_Name', 'Shipping_Email', 'Shipping_Phone',
            'Shipping_Country', 'Shipping_State', 'Shipping_City', 'Shipping_Code',
            'Shipping_Street', 'Shipping_Company',
            'Order_Track_Number', 'Order_Tracking_URL',
        ];
        $out = [];
        foreach ( $keep as $k ) {
            if ( array_key_exists( $k, $payload ) ) {
                $out[ $k ] = $payload[ $k ];
            }
        }
        return $out;
    }

    public static function enabled() {
        $cfg = get_option( ZohoAuth::OPTION_KEY, [] );
        if ( ! ZohoAuth::is_configured() ) {
            return false;
        }
        return ! isset( $cfg['sync_orders'] ) ? true : ! empty( $cfg['sync_orders'] );
    }
}
