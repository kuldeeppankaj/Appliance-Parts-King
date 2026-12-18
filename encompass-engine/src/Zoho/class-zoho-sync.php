<?php
if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly
}


class Zoho_Syncing_Order_Contact {
    private $namespace = 'zoho/v2';
    private $client_id = '1000.6I9NCQ34OAZR4OV6152IY43PIVRVRO';
    private $client_secret = '1b0eb54cf060484383de4251d11abac6e2cd7e72c7';
    private $token_endpoint = 'https://accounts.zoho.com/oauth/v2/token';
    private $api_endpoint = 'https://www.zohoapis.com/crm/v2/';
    private $refresh_token = '1000.a3bf224f79aa40abc39472cc5c96e5d7.583260d9a879f0218dfe6915e79357e4';
    
    public function __construct() {
        add_action('rest_api_init', array($this, 'register_routes'));
        // Hook into new order creation
        add_action('woocommerce_thankyou', [ $this, 'createSalesOrder' ], 10, 1);
    

    }

    public function register_routes() {
        // Route for searching contacts
        register_rest_route($this->namespace, '/contacts/search', array(
            'methods' => 'GET',
            'callback' => array($this, 'search_contacts'),
            'permission_callback' => array($this, 'check_authentication'),
        ));

        // Route for creating contacts
        register_rest_route($this->namespace, '/contacts', array(
            'methods' => 'POST',
            'callback' => array($this, 'create_contact'),
            'permission_callback' => array($this, 'check_authentication'),
            
        ));

        // Route for creating order
        register_rest_route($this->namespace, '/orders', array(
            'methods' => 'POST',
            'callback' => array($this, 'createSalesOrder'),
            'permission_callback' => array($this, 'check_authentication'),            
        ));
        

    }

    private function make_refresh_token_request() {
        $args = array(
            'body' => array(
                'grant_type' => 'refresh_token',
                'client_id' => $this->client_id,
                'client_secret' => $this->client_secret,
                'refresh_token' => $this->refresh_token
            ),
            'timeout' => 10000,
        );

        $response = wp_remote_post($this->token_endpoint, $args);
        
        if (is_wp_error($response)) {
            return new WP_Error('request_failed', $response->get_error_message(), array('status' => 500));
        }

        $refresh_response = json_decode(wp_remote_retrieve_body($response), true);
        
        if (isset($refresh_response['access_token'])) {
            $this->store_access_token($refresh_response['access_token']);
            // Store expiration time (typically 1 hour = 3600 seconds)
            $this->store_token_expiry(time() + 3600);
            return $refresh_response['access_token'];
        }
        
        return new WP_Error('refresh_failed', $refresh_response['error'] ?? 'Failed to refresh token', array('status' => 401));
    }
    private function get_appliance_users_data($user_id){
        $user = get_userdata($user_id);
        if (!$user) {
            return []; // Return empty array if user not found
        }
        $billing_address = get_user_meta($user_id, 'billing_address_1', true)  ?: '';
        $billing_address .= get_user_meta($user_id, 'billing_address_2', true)  ?: '';

        $shipping_address = get_user_meta($user_id, 'shipping_address_1', true)  ?: '';
        $shipping_address .= get_user_meta($user_id, 'shipping_address_2', true)  ?: '';
        $fullname  = $user->first_name ?: '';
        $fullname  .= $user->last_name ?: '';
        return array(
            'Email' => $user->user_email ?: '',
            'Username' => $user->user_login ?: '',
            'First_Name' => $user->first_name ?: '',
            'Last_Name' => $user->last_name ?: '',
            'Full_Name' => $fullname ?: '',
            'Role' => !empty($user->roles) ? $user->roles[0] : 'Customer',
            'Billing_First_Name' => get_user_meta($user_id, 'billing_first_name', true) ?: '',
            'Billing_Last_Name' => get_user_meta($user_id, 'billing_last_name', true) ?: '',
            'Billing_Email' => get_user_meta($user_id, 'billing_email', true) ?: '',
            'Billing_Country' => get_user_meta($user_id, 'billing_country', true) ?: '',
            'Billing_State' => get_user_meta($user_id, 'billing_state', true) ?: '',
            'Billing_City' => get_user_meta($user_id, 'billing_city', true) ?: '',
            'Billing_Zip' => get_user_meta($user_id, 'billing_postcode', true) ?: '',
            'Billing_Street' => $billing_address ?: '',
            'Billing_Phone' => get_user_meta($user_id, 'billing_phone', true) ?: '',

            'Shipping_First_Name' => get_user_meta($user_id, 'shipping_first_name', true) ?: '',
            'Shipping_Last_Name' => get_user_meta($user_id, 'shipping_last_name', true) ?: '',
            'Shipping_Email' => get_user_meta($user_id, 'shipping_email', true) ?: '',
            'Shipping_Phone' => get_user_meta($user_id, 'shipping_phone', true) ?: '',
            'Shipping_Phone' => get_user_meta($user_id, 'Shipping_phone', true) ?: '',
            'Shipping_Country' => get_user_meta($user_id, 'shipping_country', true) ?: '',
            'Shipping_State' => get_user_meta($user_id, 'shipping_state', true) ?: '',
            'Shipping_City' => get_user_meta($user_id, 'shipping_city', true) ?: '',
            'Shipping_Zip' => get_user_meta($user_id, 'shipping_postcode', true) ?: '',
            'Shipping_Street' => $shipping_address ?: '',
            'Modified_Time' => get_user_meta($user_id, 'modified_time', true) ?: '',
        );
    }  
    public function create_contact($user_id) {

       $get_appliance_users_data = $this->get_appliance_users_data($user_id);
        if($get_appliance_users_data){
            $zoho_user_id = get_user_meta($user_id, 'zoho_user_id', true);
        
            if($zoho_user_id){
                $search_contacts = $this->search_contacts($zoho_user_id);
                if($search_contacts && isset($search_contacts['data']) && count($search_contacts['data']) > 0) {
                     $user_details = $search_contacts['data'][0];
                     
                     $update_user_response = $this->update_existing_user($zoho_user_id, $get_appliance_users_data);
                     if (isset($update_user_response['data'][0]['status']) && $update_user_response['data'][0]['status'] === 'success') {
                        error_log("User details updated successfully in Zoho. user_id: " . $user_id. " and zoho_user_id: " . $zoho_user_id);
                      } 
                     
                } else {
                    $user_response = $this->create_new_user($get_appliance_users_data);
                     if ($user_response['data'][0]['status'] === 'success') {
                        $recordId = $user_response['data'][0]['details']['id'];
                        error_log("User details create successfully in Zoho. user_id: " . $user_id. " and zoho_user_id: " . $zoho_user_id);

                        update_user_meta($user_id, 'zoho_user_id', $recordId);
                    }
                }
            } else {
                $user_response = $this->create_new_user($get_appliance_users_data);
                // Check if status is success
                if ($user_response['data'][0]['status'] === 'success') {
                    $recordId = $user_response['data'][0]['details']['id'];
                    error_log("User details create successfully in Zoho. user_id: " . $user_id. " and zoho_user_id: " . $zoho_user_id);

                    update_user_meta($user_id, 'zoho_user_id', $recordId);
                }
            }
            
        }
        
    }        
    public function update_existing_user($zoho_user_id,$get_appliance_users_data){
         $access_token = $this->get_valid_access_token();
        if (is_wp_error($access_token)) {
            return $access_token;
        }
        $contact_data = array(
            'data' => array(
                $get_appliance_users_data
            )
        );

       

        $args = array(
            'method'  => 'PUT', // <-- Specify PUT here
            'headers' => array(
                'Authorization' => 'Zoho-oauthtoken ' . $access_token,
                'Content-Type'  => 'application/json',
            ),
            'body'    => json_encode($contact_data),
            'timeout' => 10000,
        );

        $url = $this->api_endpoint . 'Contacts/' . urlencode($zoho_user_id);
        $response = wp_remote_request($url, $args); // Use wp_remote_request instead of wp_remote_post

        if (wp_remote_retrieve_response_code($response) == 401) {
            // Token might be expired, try refreshing
            $access_token = $this->make_refresh_token_request();
            if (is_wp_error($access_token)) {
                return $access_token;
            }

            // Retry with new token
            $args['headers']['Authorization'] = 'Zoho-oauthtoken ' . $access_token;
            $response = wp_remote_post($url, $args);
        }

        if (is_wp_error($response)) {
            return new WP_Error('request_failed', $response->get_error_message(), array('status' => 500));
        }

        return json_decode(wp_remote_retrieve_body($response), true);
    }
    public function create_new_user($get_appliance_users_data){
         $access_token = $this->get_valid_access_token();
         
        if (is_wp_error($access_token)) {
            return $access_token;
        }
        $contact_data = array(
            'data' => array(
                $get_appliance_users_data
            )
        );
        
        $args = array(
            'headers' => array(
                'Authorization' => 'Zoho-oauthtoken ' . $access_token,
                'Content-Type' => 'application/json'
            ),
            'body' => json_encode($contact_data),
            'timeout' => 10000,
        );

        $url = $this->api_endpoint . 'Contacts';
        $response = wp_remote_post($url, $args);
        
       

        if (wp_remote_retrieve_response_code($response) == 401) {
            // Token might be expired, try refreshing
            $access_token = $this->make_refresh_token_request();
            if (is_wp_error($access_token)) {
                return $access_token;
            }

            // Retry with new token
            $args['headers']['Authorization'] = 'Zoho-oauthtoken ' . $access_token;
            $response = wp_remote_post($url, $args);
        }

        if (is_wp_error($response)) {
            return new WP_Error('request_failed', $response->get_error_message(), array('status' => 500));
        }

        return json_decode(wp_remote_retrieve_body($response), true);
    }
    public function search_contacts($zoho_user_id) {
        
        if (empty($zoho_user_id)) {
            return new WP_Error('invalid_request', 'Email parameter is required', array('status' => 400));
        }

        $access_token = $this->get_valid_access_token();
        if (is_wp_error($access_token)) {
            return $access_token;
        }

        $args = array(
            'headers' => array(
                'Authorization' => 'Zoho-oauthtoken ' . $access_token,
            ),
            'timeout' => 10000,
        );

        $url = $this->api_endpoint . 'Contacts/' . urlencode($zoho_user_id);
        $response = wp_remote_get($url, $args);

        if (wp_remote_retrieve_response_code($response) == 401) {
            // Token might be expired, try refreshing
            $access_token = $this->make_refresh_token_request();
            if (is_wp_error($access_token)) {
                return $access_token;
            }

            // Retry with new token
            $args['headers']['Authorization'] = 'Zoho-oauthtoken ' . $access_token;
            $response = wp_remote_get($url, $args);
        }

        if (is_wp_error($response)) {
            return new WP_Error('request_failed', $response->get_error_message(), array('status' => 500));
        }

        return json_decode(wp_remote_retrieve_body($response), true);
    }
    //post order data in zoho
    public function getOrderData($order_id) {
        
       /* GET CUSTOM CART DATA FROM ORDER META */
        $order = wc_get_order($order_id);
        $items_summary = $order->get_meta('custom_cart_summary');
        if (!empty($items_summary)) {
            $items_summary = json_decode($items_summary, true);
        }

        if (empty($items_summary)) {
            $items_summary = [];
        }
        
        
        if (!$order) return [];

        $billing_address  = $order->get_address('billing');
        $shipping_address = $order->get_address('shipping');
        $customer_id      = $order->get_customer_id();
    
        if (empty($customer_id) || $customer_id == 0) {
            $zoho_contact_id = $this->createOrUpdateZohoContact($order_id, $billing_address, $shipping_address);
        } else {
           
            $get_appliance_users_data = $this->get_appliance_users_data($customer_id);

            if ($get_appliance_users_data) {
                $zoho_user_id = get_user_meta($customer_id, 'zoho_user_id', true);
            } else {
                $zoho_contact_id = $this->createOrUpdateZohoContact($order_id, $billing_address, $shipping_address);
            }

            
        }
        
        $contact_id = (!empty($zoho_user_id)) ? $zoho_user_id : $zoho_contact_id;
        $ordered_items = [];
        foreach ($items_summary as $item) {
            if (!is_array($item)) continue;

            // Fetch product data from Zoho Function API
            $product_data = $this->fetchZohoProductData($item['basePN'], $item['mfgCode'], $item['partNumber']);
            $ordered_items[] = [
                'product' => [                    
                    'Product_Code' => $item['partNumber'] ?? '',
                    'name'         => $item['title'] ?? '',
                    'id' =>         isset($product_data) ? (int) $product_data : 0,
                ],
        
                'basePN'       => $item['basePN'] ?? '',
                'mfgname'      => $item['mfgname'] ?? '',
                'mfgCode'      => $item['mfgCode'] ?? '',                
                
                'quantity'            => ($item['quantity'] ?? 1),                
                'list_price'          => floatval($item['price'] ?? 0),
                'unit_price'          => floatval($item['price'] ?? 0),
                'product_description' => $item['description'] ?? '',
                'total'               => floatval($item['price'] ?? 0),
            ];
             
        }
       
        error_log("Ordered items for order_id {$order_id}: " . print_r($ordered_items, true));

        $cart_hash_data = '';
        foreach ($ordered_items as $item) {
            $cart_hash_data .= $item['product']['Product_Code'] . $item['quantity'] . $item['total'];
        }
        $cart_hash = md5($cart_hash_data);

        
        $payment_url = $order->get_checkout_payment_url(true);
        $shipping_total = $order->get_shipping_total();
        $shipping_tax   = $order->get_shipping_tax();
        $shipping_charge = $shipping_total + $shipping_tax;
        
       
        $order_data = [
                'Purchase_Order_Id'    => $order->get_order_number() ?: '',
                'Customer_No'          => null,
                'Parent_Id'            => $order->get_parent_id() ?: '',
                'number'               => $order->get_order_number() ?: 0,
                'Version'              => 'v.2.0',
                'Billing_Country'      => $billing_address['country'] ?? '',
                'Customer_Ip_Address'  => $order->get_customer_ip_address() ?? '',
                'Grand_Total'          => floatval($order->get_total()),
                'Billing_Street'       => $billing_address['address_1'] ?? '',
                'Shipping_Company'     => $shipping_address['company'] ?? '',
                'Billing_Code'         => $billing_address['postcode'] ?? '',
                'Payment_Method_Title' => $order->get_payment_method_title() ?? '',
                'Payment_Method'       => $order->get_payment_method() ?? '',
                'Product_Details'      => $ordered_items,
                'Billing_Phone'        => $billing_address['phone'] ?? '',
                'Shipping_City'        => $shipping_address['city'] ?? '',
                'Shipping_Country'     => $shipping_address['country'] ?? '',
                'Order_Key'            => $order->get_order_key() ?? '',
                'Shipping_Code'        => $shipping_address['postcode'] ?? '',
                'Billing_City'         => $billing_address['city'] ?? '',
                'Billing_Email'        => $billing_address['email'] ?? $order->get_billing_email(),
                'Shipping_Street'      => $shipping_address['address_1'] ?? '',
                'Description'          => $order->get_customer_note() ?? '',
                'Discount'             => floatval($order->get_total_discount()),
                'Shipping_Phone'       => $shipping_address['phone'] ?? '',
                'Shipping_State'       => $shipping_address['state'] ?? '',
                'Billing_Last_Name'    => $billing_address['last_name'] ?? '',
                'Shipping_First_Name'  => $shipping_address['first_name'] ?? '',
                'Shipping_Last_Name'   => $shipping_address['last_name'] ?? '',
                'Customer_Id'          => $contact_id,
                'Cart_Hash'            => $cart_hash,
                'Transaction_Id'       => $order->get_transaction_id() ?? '',
                'Sub_Total'            => floatval($order->get_subtotal()),
                'Shipping_Charge_Value'  => floatval($shipping_charge),
                'Payment_Url'          => $payment_url,
                'Billing_Company'      => $billing_address['company'] ?? '',
                'Subject'              => $order->get_order_key(),
                'orchestration'        => false,
                'Contact_Name' => [
                    'name' => trim(($billing_address['first_name'] ?? '') . ' ' . ($billing_address['last_name'] ?? '')),
                    'id'   => $contact_id
                ],
                'Billing_First_Name' => $billing_address['first_name'] ?? '',
                'Shipping_Email'     => $order->get_billing_email() ?? '',
                'Billing_State'      => $billing_address['state'] ?? '',
                'Customer_Note'      => $order->get_customer_note() ?? '',
                'Status'             => $order->get_status()
        ];
        
        return json_encode($order_data, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    }

    private function createOrUpdateZohoContact($order_id, $billing, $shipping) {
        $apiKey = '1003.3c29674ce3ad353edebffa9ff03608ec.975a90d18c274ba21e4830a44788f66d';
        $url = "https://www.zohoapis.com/crm/v7/functions/contact_creation_based_on_site/actions/execute";

        $params = [
            'auth_type' => 'apikey',
            'zapikey'   => $apiKey,
            'Email' => $billing['email'] ?? '',
            'Username' => ($billing['first_name'] ?? '') . ' ' . ($billing['last_name'] ?? ''),
            'First_Name' => $billing['first_name'] ?? '',
            'Last_Name' => $billing['last_name'] ?? '',
            'Full_Name' => trim(($billing['first_name'] ?? '') . ' ' . ($billing['last_name'] ?? '')),
            'Billing_First_Name' => $billing['first_name'] ?? '',
            'Billing_Last_Name' => $billing['last_name'] ?? '',
            'Billing_Email' => $billing['email'] ?? '',
            'Billing_Phone' => $billing['phone'] ?? '',
            'Billing_Street' => $billing['address_1'] ?? '',
            'Billing_City' => $billing['city'] ?? '',
            'Billing_State' => $billing['state'] ?? '',
            'Billing_Country' => $billing['country'] ?? '',
            'Billing_Zip' => $billing['postcode'] ?? '',
            'Shipping_First_Name' => $shipping['first_name'] ?? '',
            'Shipping_Last_Name' => $shipping['last_name'] ?? '',
            'Shipping_Email' => $billing['email'] ?? '',
            'Shipping_Phone' => $shipping['phone'] ?? '',
            'Shipping_Street' => $shipping['address_1'] ?? '',
            'Shipping_City' => $shipping['city'] ?? '',
            'Shipping_State' => $shipping['state'] ?? '',
            'Shipping_Country' => $shipping['country'] ?? '',
            'Shipping_Zip' => $shipping['postcode'] ?? '',
            'Role' => 'Customer',
            'Description' => 'Website order contact creation',
        ];

        $url .= '?' . http_build_query($params);
        $response = wp_remote_get($url, ['timeout' => 1000]);
        
        if (is_wp_error($response)) {
            error_log("Zoho Contact API Error (Order {$order_id}): " . $response->get_error_message());
            return null;
        }

        $body = json_decode(wp_remote_retrieve_body($response), true);
        $zoho_contact_id = $body['details']['output'] ?? $body['details']['output']  ?? null;
       
        if ($zoho_contact_id) {
            update_post_meta($order_id, 'zoho_user_id', $zoho_contact_id);
            error_log("Zoho Contact ID {$zoho_contact_id} saved for Order #{$order_id}");
        } else {
            error_log("Failed to get Zoho Contact ID for Order #{$order_id}. Response: " . json_encode($body));
        }

        return $zoho_contact_id;
    }

    private function fetchZohoProductData($basePN, $mfgCode, $partNumber) {
        $apiKey = '1003.3c29674ce3ad353edebffa9ff03608ec.975a90d18c274ba21e4830a44788f66d';
        $url = "https://www.zohoapis.com/crm/v7/functions/product_details_data/actions/execute";

        $params = [
            'auth_type' => 'apikey',
            'zapikey'   => $apiKey,
            'basePN'    => $basePN,
            'mfgCode'   => $mfgCode,
            'partNumber'=> $partNumber
        ];
        error_log("Fetching Zoho Product Data for partNumber: {$partNumber}, basePN: {$basePN}, mfgCode: {$mfgCode}");
        $url .= '?' . http_build_query($params);
        $response = wp_remote_get($url, ['timeout' => 1000]);
        error_log("Zoho Product API Response for partNumber {$partNumber}: " . print_r($response, true));
        if (is_wp_error($response)) {
            error_log("Zoho Product API Error: " . $response->get_error_message());
            return null;
        }
        
        $body = wp_remote_retrieve_body($response);
        $data = json_decode($body, true);
        $zohoproduct_id = null;
        $userMessage = $data['details']['userMessage'];
        foreach ($userMessage as $item) {
            // check if it's JSON
            $decoded = json_decode($item, true);
            if (json_last_error() === JSON_ERROR_NONE && isset($decoded['Modified_Time'])) {
                // found the correct object
                $zohoproduct_id = $decoded['id'] ?? null;
                break;
            }
        }

        if (isset($zohoproduct_id)) {
            return $zohoproduct_id; 
        }

        return null; 
    }

    public function createSalesOrder($order_id) {
        $order = wc_get_order( $order_id );        
        $order_data = $this->getOrderData($order_id);
        $access_token = $this->get_valid_access_token();
        if (is_wp_error($access_token)) {
            error_log('Failed to get valid access token for order_id: ' . $order_id . ': ' . $access_token->get_error_message());
            return;
        }

        if (empty($order_data)) {
            error_log("Order data not found or invalid for order_id: " . $order_id);
            return;
        }

       $order_payload = json_decode($order_data, true);
        
        $purchase_order_id = $order_payload['Purchase_Order_Id'];
        if (empty($purchase_order_id)) {
            error_log("No Purchase Order Id found for order_id: " . $order_id);
            return;
        }
        // Search for existing sales order
        $zoho_sales_order_id = $order->get_meta('zoho_sales_order_id');      

        if ($zoho_sales_order_id) {
            $update_orders = $this->updateSalesOrder($zoho_sales_order_id,$order_payload);
            return;

        } else {
           
            $order_data = array(
                'data' => array(
                    $order_payload
                )
            );
            
            $args = array(
                'headers' => array(
                    'Authorization' => 'Zoho-oauthtoken ' . $access_token,
                    'Content-Type' => 'application/json'
                ),
                'body' => json_encode($order_data),
                'timeout' => 10000,
            );
            
            
            $api_url = $this->api_endpoint . 'Sales_Orders';
            $response = wp_remote_post($api_url, $args);
            error_log("Zoho Sales Order API Response for order_id " . $order_id . ": " . print_r($response, true));
            if (wp_remote_retrieve_response_code($response) == 401) {
                // Token might be expired, try refreshing
                $access_token = $this->make_refresh_token_request();
                if (is_wp_error($access_token)) {
                    error_log('Token refresh failed for order_id: ' . $order_id . ': ' . $access_token->get_error_message());
                    return;
                }

                // Retry with new token
                $args['headers']['Authorization'] = 'Zoho-oauthtoken ' . $access_token;
                $response = wp_remote_post($api_url, $args);
            }
        
            if (is_wp_error($response)) {
                error_log('Zoho API Error for order_id ' . $order_id . ': ' . $response->get_error_message());
                return;
            }

            $body = json_decode(wp_remote_retrieve_body($response), true);
            if (isset($body['data'][0]['status']) && $body['data'][0]['status'] === 'success') {
                $recordId = $body['data'][0]['details']['id'];
               
                if ( $order ) {
                    $order->update_meta_data( 'zoho_sales_order_id', $recordId );
                    $order->save(); // Don't forget this
                }
                //error_log("Existing sales order found for purchase_order_id: $purchase_order_id, zoho_id: $zoho_sales_order_id. Updating instead of creating.");

               // error_log("Sales Order created successfully in Zoho. order_id: $order_id");
            } else {
                error_log('Zoho API Response for order_id ' . $order_id . ': ' . json_encode($body));
            }
        }
        
    }

    public function handle_new_order($order_id) {
        error_log('handle_new_order called for order_id: ' . $order_id);
        // Trigger createSalesOrder when a new order is created
        $this->createSalesOrder($order_id);
    }

    // update order details in the zoho

    public function updateSalesOrder($zoho_sales_order_id,$order_data) {
        $order_id = $order_data['Purchase_Order_Id'];
        error_log('updateSalesOrder called for order_id: ' . $order_id);
        $access_token = $this->get_valid_access_token();
        if (is_wp_error($access_token)) {
            error_log('Failed to get valid access token for order_id: ' . $order_id . ': ' . $access_token->get_error_message());
            return;
        }

        if (empty($order_data)) {
            error_log("Order data not found or invalid for order_id: " . $order_id);
            return;
        }

        $order_payload = $order_data;
        $purchase_order_id = $order_payload['Purchase_Order_Id']; // WooCommerce order number
        if (empty($purchase_order_id)) {
            error_log("No Purchase Order Id found for order_id: " . $order_id);
            return;
        }

        if (empty($zoho_sales_order_id)) {
            error_log("No Zoho sales order found for purchase_order_id: " . $purchase_order_id);
            return;
        }
        // Get tracking from order meta
        $order = wc_get_order($order_id);
        $tracking_number = $order->get_meta('_encompass_tracking_number', true);
        $tracking_link   = $order->get_meta('_encompass_tracking_link', true);
        $returnAddress = $order->get_meta('_wrm_return_address');

        if (is_string($returnAddress)) {
            $returnAddress = json_decode($returnAddress, true);
        }

        $returnAddressString = '';

        if (is_array($returnAddress)) {
            $returnAddressString = implode(', ', array_filter([
                $returnAddress['name'] ?? '',
                $returnAddress['address1'] ?? '',
                $returnAddress['address2'] ?? '',
                $returnAddress['city'] ?? '',
                $returnAddress['state'] ?? '',
                $returnAddress['zipCode'] ?? '',
                $returnAddress['country'] ?? '',
            ]));
        }
        // Prepare payload for update
        $update_payload = [
            'data' => [
                [
                    'id' => $zoho_sales_order_id,
                    'Status' => $order_payload['Status'],
                    'Shipping_First_Name' => $order_payload['Shipping_First_Name'] ?: '',
                    'Shipping_Last_Name' => $order_payload['Shipping_Last_Name'] ?: '',
                    'Shipping_City' => $order_payload['Shipping_City'],
                    'Shipping_Country' => $order_payload['Shipping_Country'],
                    'Shipping_Street' => $order_payload['Shipping_Street'],
                    'Shipping_Code' => $order_payload['Shipping_Code'],
                    'Shipping_State' => $order_payload['Shipping_State'],
                    'Shipping_Phone' => $order_payload['Shipping_Phone'],
                    'Customer_Note' => $order_payload['Customer_Note'],
                    'Grand_Total' => $order_payload['Grand_Total'],
                    'Payment_Url' => $order_payload['Payment_Url'],
                    'Billing_First_Name' => $order_payload['Billing_First_Name'],
                    'Billing_Last_Name' => $order_payload['Billing_Last_Name'],
                    'Billing_Street' => $order_payload['Billing_Street'],
                    'Billing_City' => $order_payload['Billing_City'],
                    'Billing_State' => $order_payload['Billing_State'],
                    'Billing_Country' => $order_payload['Billing_Country'],
                    'Billing_Code' => $order_payload['Billing_Code'],
                    'Billing_Phone' => $order_payload['Billing_Phone'],
                    'Billing_Email' => $order_payload['Billing_Email'],
                    'Order_Track_Number'     => $tracking_number ?: '',
                    'Order_Tracking_URL'       => $tracking_link ?: '',                    
                    'Admin_Reject_Reason' => $order->get_meta('_wrm_rejection_reason') ?? '',
                    'RMA_Number' => $order->get_meta('_wrm_rma_number') ?? '',
                    'Return_Address' => $returnAddressString ? $returnAddressString : '',

                ]
            ]
        ];
        $args = [
            'headers' => [
                'Authorization' => 'Zoho-oauthtoken ' . $access_token,
                'Content-Type' => 'application/json'
            ],
            'body' => json_encode($update_payload),
            'timeout' => 10000,
            'method' => 'PATCH'
        ];


        $api_url = $this->api_endpoint . 'Sales_Orders/' . $zoho_sales_order_id;
        $response = wp_remote_request($api_url, $args);
        if (is_wp_error($response)) {
            error_log('Zoho API Error for order_id ' . $order_id . ': ' . $response->get_error_message());
            return;
        }

        if (wp_remote_retrieve_response_code($response) == 401) {
            $access_token = $this->make_refresh_token_request();
            if (is_wp_error($access_token)) {
                error_log('Token refresh failed for order_id: ' . $order_id . ': ' . $access_token->get_error_message());
                return;
            }
            $args['headers']['Authorization'] = 'Zoho-oauthtoken ' . $access_token;
            $response = wp_remote_request($api_url, $args);
        }

        $body = json_decode(wp_remote_retrieve_body($response), true);
        if (isset($body['data'][0]['status']) && $body['data'][0]['status'] === 'success') {
            //error_log("Sales Order updated successfully in Zoho. order_id: $order_id, zoho_id: $zoho_sales_order_id, purchase_order_id: $purchase_order_id");
        } else {
            error_log('Zoho API Response for order_id ' . $order_id . ': ' . json_encode($body));
        }
    }
    
    public function check_authentication(WP_REST_Request $request) {
        $auth_header = $request->get_header('authorization');
        if (!$auth_header || !preg_match('/Zoho-oauthtoken\s+(\S+)/', $auth_header, $matches)) {
            return new WP_Error('unauthorized', 'Invalid or missing authorization header', array('status' => 401));
        }
        
        $this->store_access_token($matches[1]);
        $this->store_token_expiry(time() + 3600); // Assume 1 hour validity
        return true;
    }

    private function store_access_token($token) {
        update_option('zoho_access_token', $token);
    }

    private function store_token_expiry($expiry_time) {
        update_option('zoho_token_expiry', $expiry_time);
    }

    private function get_valid_access_token() {
        $expiry_time = get_option('zoho_token_expiry', 0);
        $access_token = get_option('zoho_access_token', false);

        // Check if token exists and is not expired (with 5-minute buffer)
        if ($access_token && $expiry_time > (time() + 300)) {
            return $access_token;
        }

        // Token is expired or doesn't exist, refresh it
        $new_token = $this->make_refresh_token_request();
        return $new_token;
    }

    

}
// Instantiation is controlled by EncompassEngine\Zoho\ZohoModule (the theme
// previously auto-instantiated here). Intentionally left un-instantiated.
?>