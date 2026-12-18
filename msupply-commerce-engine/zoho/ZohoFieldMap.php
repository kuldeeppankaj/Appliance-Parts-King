<?php
/**
 * @package MSCE
 */

namespace MSCE\Zoho;

defined( 'ABSPATH' ) || exit;

/**
 * Converts WordPress / WooCommerce entities into the JSON payload Zoho's
 * CRM v2 endpoints expect.
 *
 * Three entity builders:
 *
 *   ::product_payload( WC_Product $product )
 *     → array shaped for /Products endpoint
 *
 *   ::contact_payload_from_user( WP_User $user )
 *     → array shaped for /Contacts endpoint, populated from WC's billing /
 *       shipping postmeta on the user record
 *
 *   ::contact_payload_from_order( WC_Order $order )
 *     → same shape as above but pulled from the order's billing + shipping
 *       (used for guest checkouts where there's no WP_User)
 *
 *   ::order_payload( WC_Order $order, $contact_id, array $line_items )
 *     → array shaped for /Sales_Orders endpoint
 *
 * All three payload builders run through a `msce_zoho_*_payload` filter
 * before return so a site can tweak fields without forking the plugin.
 */
final class ZohoFieldMap {

    // ── PRODUCTS ───────────────────────────────────────────────────────

    public static function product_payload( \WC_Product $product ) {
        $product_id = (int) $product->get_id();

        // Brand info (multi-term)
        $brand_info = [];
        if ( taxonomy_exists( 'product_brand' ) ) {
            $terms = wp_get_post_terms( $product_id, 'product_brand' );
            if ( ! is_wp_error( $terms ) ) {
                foreach ( $terms as $t ) {
                    $brand_info[] = [
                        'Product_Brand_Name' => $t->name,
                        'Product_Brand_Slug' => $t->slug,
                        'Product_Brand_Id'   => (string) $t->term_id,
                    ];
                }
            }
        }

        // Gallery
        $images = [];
        $featured = wp_get_attachment_url( $product->get_image_id() );
        if ( $featured ) {
            $images[] = [ 'Image_Url' => $featured, 'Image_Name' => basename( $featured ) ];
        }
        foreach ( (array) $product->get_gallery_image_ids() as $att_id ) {
            $url = wp_get_attachment_url( $att_id );
            if ( $url ) {
                $images[] = [ 'Image_Url' => $url, 'Image_Name' => basename( $url ) ];
            }
        }

        $backorders = (string) get_post_meta( $product_id, '_backorders', true );
        $backorders = $backorders === 'no' ? false : true;

        $payload = [
            'Website_Product_Id'        => (string) $product_id,
            'Permalink'                 => $product->get_permalink(),
            'Parent_Id'                 => (string) $product->get_parent_id(),
            'Sale_Price'                => (float) get_post_meta( $product_id, '_sale_price',    true ),
            'Unit_Price'                => (float) get_post_meta( $product_id, '_price',         true ),
            'Regular_Price'             => (float) get_post_meta( $product_id, '_regular_price', true ),
            'Markup_Price'              => round( (float) $product->get_price(), 2 ),
            'Status'                    => $product->get_status(),
            'Product_Active'            => $product->get_status() === 'publish',
            'Product_Name'              => $product->get_name(),
            'Product_Code'              => $product->get_sku(),
            'Slug'                      => $product->get_slug(),
            'Product_Category'          => wp_strip_all_tags( wc_get_product_category_list( $product_id ) ),
            'Product_Brand_Information' => $brand_info,
            'Total_Sales'               => (int) $product->get_total_sales(),
            'Rating_Count'              => (int) $product->get_rating_count(),
            'Average_Rating'            => (float) $product->get_average_rating(),
            'Purchase_Note'             => (string) $product->get_purchase_note(),
            'Short_Description'         => (string) $product->get_short_description(),
            'Description'               => (string) $product->get_description(),
            'Featured'                  => (bool) $product->is_featured(),
            'Type'                      => $product->get_type(),
            'Usage_Unit'                => 'Box',
            'Weight'                    => (float) $product->get_weight(),
            'Length'                    => (float) $product->get_length(),
            'Width'                     => (float) $product->get_width(),
            'Height'                    => (float) $product->get_height(),
            'Qty_in_Stock'              => (int) $product->get_stock_quantity(),
            'Manage_Stock'              => (bool) $product->get_manage_stock(),
            'Backorders'                => (bool) $backorders,
            'Purchasable'               => (bool) $product->is_purchasable(),
            'Taxable'                   => (bool) $product->is_taxable(),
            'Catalog_Visibility'        => $product->get_catalog_visibility(),
            'Reorder_Level'             => 0,
            'Qty_in_Demand'             => 0,
            'Multi_Line'                => $featured ? '<img src="' . esc_url( $featured ) . '">' : '',
            'Image_Information'         => $images,
        ];
        return (array) apply_filters( 'msce_zoho_product_payload', $payload, $product );
    }

    // ── CONTACTS ───────────────────────────────────────────────────────

    public static function contact_payload_from_user( \WP_User $user ) {
        $user_id = (int) $user->ID;
        $g = static function ( $key ) use ( $user_id ) {
            return (string) get_user_meta( $user_id, $key, true );
        };

        $billing_street  = trim( $g( 'billing_address_1' )  . ' ' . $g( 'billing_address_2' ) );
        $shipping_street = trim( $g( 'shipping_address_1' ) . ' ' . $g( 'shipping_address_2' ) );

        $payload = [
            'Email'              => (string) $user->user_email,
            'Username'           => (string) $user->user_login,
            'First_Name'         => (string) $user->first_name,
            'Last_Name'          => (string) $user->last_name,
            'Full_Name'          => trim( (string) $user->first_name . ' ' . $user->last_name ),
            'Role'               => ! empty( $user->roles ) ? (string) $user->roles[0] : 'Customer',

            'Billing_First_Name' => $g( 'billing_first_name' ),
            'Billing_Last_Name'  => $g( 'billing_last_name' ),
            'Billing_Email'      => $g( 'billing_email' ),
            'Billing_Country'    => $g( 'billing_country' ),
            'Billing_State'      => $g( 'billing_state' ),
            'Billing_City'       => $g( 'billing_city' ),
            'Billing_Zip'        => $g( 'billing_postcode' ),
            'Billing_Street'     => $billing_street,
            'Billing_Phone'      => $g( 'billing_phone' ),

            'Shipping_First_Name'=> $g( 'shipping_first_name' ),
            'Shipping_Last_Name' => $g( 'shipping_last_name' ),
            'Shipping_Email'     => $g( 'shipping_email' ) ?: $g( 'billing_email' ),
            'Shipping_Phone'     => $g( 'shipping_phone' ),
            'Shipping_Country'   => $g( 'shipping_country' ),
            'Shipping_State'     => $g( 'shipping_state' ),
            'Shipping_City'      => $g( 'shipping_city' ),
            'Shipping_Zip'       => $g( 'shipping_postcode' ),
            'Shipping_Street'    => $shipping_street,

            'Website_User_Id'    => (string) $user_id,
        ];
        return (array) apply_filters( 'msce_zoho_contact_payload_from_user', $payload, $user );
    }

    public static function contact_payload_from_order( \WC_Order $order ) {
        $bill = $order->get_address( 'billing' );
        $ship = $order->get_address( 'shipping' );
        if ( empty( $ship['address_1'] ) ) {
            $ship = $bill; // checkout without "different shipping"
        }
        $billing_street  = trim( ( $bill['address_1'] ?? '' ) . ' ' . ( $bill['address_2'] ?? '' ) );
        $shipping_street = trim( ( $ship['address_1'] ?? '' ) . ' ' . ( $ship['address_2'] ?? '' ) );

        $payload = [
            'Email'              => (string) ( $bill['email']      ?? '' ),
            'Username'           => trim( ( $bill['first_name']    ?? '' ) . ' ' . ( $bill['last_name'] ?? '' ) ),
            'First_Name'         => (string) ( $bill['first_name'] ?? '' ),
            'Last_Name'          => (string) ( $bill['last_name']  ?? '' ),
            'Full_Name'          => trim( ( $bill['first_name']    ?? '' ) . ' ' . ( $bill['last_name'] ?? '' ) ),
            'Role'               => 'Customer',

            'Billing_First_Name' => (string) ( $bill['first_name'] ?? '' ),
            'Billing_Last_Name'  => (string) ( $bill['last_name']  ?? '' ),
            'Billing_Email'      => (string) ( $bill['email']      ?? '' ),
            'Billing_Country'    => (string) ( $bill['country']    ?? '' ),
            'Billing_State'      => (string) ( $bill['state']      ?? '' ),
            'Billing_City'       => (string) ( $bill['city']       ?? '' ),
            'Billing_Zip'        => (string) ( $bill['postcode']   ?? '' ),
            'Billing_Street'     => $billing_street,
            'Billing_Phone'      => (string) ( $bill['phone']      ?? '' ),

            'Shipping_First_Name'=> (string) ( $ship['first_name'] ?? '' ),
            'Shipping_Last_Name' => (string) ( $ship['last_name']  ?? '' ),
            'Shipping_Email'     => (string) ( $bill['email']      ?? '' ),
            'Shipping_Phone'     => (string) ( $ship['phone']      ?? $bill['phone'] ?? '' ),
            'Shipping_Country'   => (string) ( $ship['country']    ?? '' ),
            'Shipping_State'     => (string) ( $ship['state']      ?? '' ),
            'Shipping_City'      => (string) ( $ship['city']       ?? '' ),
            'Shipping_Zip'       => (string) ( $ship['postcode']   ?? '' ),
            'Shipping_Street'    => $shipping_street,

            'Description'        => 'Guest checkout — created from order #' . $order->get_order_number(),
        ];
        return (array) apply_filters( 'msce_zoho_contact_payload_from_order', $payload, $order );
    }

    // ── ORDERS ─────────────────────────────────────────────────────────

    /**
     * Build Sales_Orders payload from a WC_Order.
     *
     * @param int|null $contact_id  Zoho contact ID to associate with the order
     * @param array    $line_items  array of arrays: ['product_zoho_id', 'sku', 'name', 'mfg_code', 'base_pn', 'qty', 'unit_price', 'description', 'total']
     */
    public static function order_payload( \WC_Order $order, $contact_id, array $line_items ) {
        $bill = $order->get_address( 'billing' );
        $ship = $order->get_address( 'shipping' );

        $product_details = [];
        $cart_hash_seed  = '';
        foreach ( $line_items as $li ) {
            $entry = [
                'product' => [
                    'Product_Code' => (string) ( $li['sku']  ?? '' ),
                    'name'         => (string) ( $li['name'] ?? '' ),
                ],
                'basePN'              => (string) ( $li['base_pn']    ?? '' ),
                'mfgname'             => (string) ( $li['make_name']  ?? '' ),
                'mfgCode'             => (string) ( $li['mfg_code']   ?? '' ),
                'quantity'            => (int)    ( $li['qty']        ?? 1 ),
                'list_price'          => (float)  ( $li['unit_price'] ?? 0 ),
                'unit_price'          => (float)  ( $li['unit_price'] ?? 0 ),
                'product_description' => (string) ( $li['description']?? '' ),
                'total'               => (float)  ( $li['total']      ?? 0 ),
            ];
            // Optional: attach Zoho product id when we resolved one.
            if ( ! empty( $li['product_zoho_id'] ) ) {
                $entry['product']['id'] = (string) $li['product_zoho_id'];
            }
            $product_details[] = $entry;
            $cart_hash_seed .= $entry['product']['Product_Code'] . $entry['quantity'] . $entry['total'];
        }
        $cart_hash = md5( $cart_hash_seed );

        $shipping_total = (float) $order->get_shipping_total() + (float) $order->get_shipping_tax();
        $payment_url    = method_exists( $order, 'get_checkout_payment_url' ) ? $order->get_checkout_payment_url( true ) : '';

        $payload = [
            'Purchase_Order_Id'    => (string) $order->get_order_number(),
            'Parent_Id'            => (string) $order->get_parent_id(),
            'number'               => (int) $order->get_order_number(),
            'Version'              => 'v.2.0',
            'Subject'              => (string) $order->get_order_key(),
            'Order_Key'            => (string) $order->get_order_key(),
            'Status'               => (string) $order->get_status(),
            'Grand_Total'          => (float) $order->get_total(),
            'Sub_Total'            => (float) $order->get_subtotal(),
            'Discount'             => (float) $order->get_total_discount(),
            'Shipping_Charge_Value'=> (float) $shipping_total,
            'Cart_Hash'            => $cart_hash,
            'Transaction_Id'       => (string) $order->get_transaction_id(),
            'Customer_Ip_Address'  => (string) $order->get_customer_ip_address(),
            'Payment_Method'       => (string) $order->get_payment_method(),
            'Payment_Method_Title' => (string) $order->get_payment_method_title(),
            'Payment_Url'          => (string) $payment_url,
            'Description'          => (string) $order->get_customer_note(),
            'Customer_Note'        => (string) $order->get_customer_note(),

            'Billing_First_Name'   => (string) ( $bill['first_name'] ?? '' ),
            'Billing_Last_Name'    => (string) ( $bill['last_name']  ?? '' ),
            'Billing_Email'        => (string) ( $bill['email']      ?? $order->get_billing_email() ),
            'Billing_Phone'        => (string) ( $bill['phone']      ?? '' ),
            'Billing_Country'      => (string) ( $bill['country']    ?? '' ),
            'Billing_State'        => (string) ( $bill['state']      ?? '' ),
            'Billing_City'         => (string) ( $bill['city']       ?? '' ),
            'Billing_Code'         => (string) ( $bill['postcode']   ?? '' ),
            'Billing_Street'       => (string) ( $bill['address_1']  ?? '' ),
            'Billing_Company'      => (string) ( $bill['company']    ?? '' ),

            'Shipping_First_Name'  => (string) ( $ship['first_name'] ?? '' ),
            'Shipping_Last_Name'   => (string) ( $ship['last_name']  ?? '' ),
            'Shipping_Email'       => (string) $order->get_billing_email(),
            'Shipping_Phone'       => (string) ( $ship['phone']      ?? '' ),
            'Shipping_Country'     => (string) ( $ship['country']    ?? '' ),
            'Shipping_State'       => (string) ( $ship['state']      ?? '' ),
            'Shipping_City'        => (string) ( $ship['city']       ?? '' ),
            'Shipping_Code'        => (string) ( $ship['postcode']   ?? '' ),
            'Shipping_Street'      => (string) ( $ship['address_1']  ?? '' ),
            'Shipping_Company'     => (string) ( $ship['company']    ?? '' ),

            'Customer_Id'          => (string) $contact_id,
            'Contact_Name'         => $contact_id ? [
                'id'   => (string) $contact_id,
                'name' => trim( ( $bill['first_name'] ?? '' ) . ' ' . ( $bill['last_name'] ?? '' ) ),
            ] : null,

            'Product_Details'      => $product_details,
            'orchestration'        => false,
        ];

        // mSupply tracking — surface to Zoho when available.
        $tracking = (string) $order->get_meta( '_msce_msupply_tracking_numbers' );
        $tracking_link = (string) $order->get_meta( '_encompass_tracking_link' );
        if ( $tracking !== '' ) {
            $payload['Order_Track_Number'] = $tracking;
        }
        if ( $tracking_link !== '' ) {
            $payload['Order_Tracking_URL'] = $tracking_link;
        }
        return (array) apply_filters( 'msce_zoho_order_payload', $payload, $order, $line_items );
    }
}
