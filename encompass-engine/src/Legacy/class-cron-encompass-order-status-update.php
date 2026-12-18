<?php
Class CronEncompass_OrderStatusUpdate{
    private $username;
    private $password;
    private $getOrderstatus;
    private $customer_number;
    private $customer_password;
    public function __construct() {
        $this->username   = ENCOMPASS_USERNAME;
        $this->password   = ENCOMPASS_PASSWORD;
        $this->customer_number   = 307510;
        $this->customer_password = "King123!";
        $this->getOrderstatus   = 'https://encompass.com/restfulservice/orderStatus';
    }


    private function api_request($program_name, $data, $url) {
        $body = json_encode([
            'settings' => [
                'jsonUser'          => $this->username,
                'jsonPassword'      => $this->password,                
                "customerNumber"    => $this->customer_number,
                "customerPassword"  => $this->customer_password,
                'programName'  => $program_name
            ],
            'data' => $data
        ]);

        

        $response = wp_remote_post($url, [
            'headers' => ['Content-Type' => 'application/json'],
            'body'    => $body,
            'timeout' => 1000
        ]);

        if (is_wp_error($response)) {
            error_log("API error ($program_name): " . $response->get_error_message());
            return [];
        }

        return json_decode(wp_remote_retrieve_body($response), true);
    }
    
    public function getOrderStatusFromEncompass($order_id) {
        $data = [
            'referenceNumber' => (string) $order_id
        ];

        $response = $this->api_request('JSON.ORDER.STATUS', $data, $this->getOrderstatus);
        return $response;
    }


    public function saveTrackingToOrder($order, $order_records) {

        if (empty($order_records['data']['records'])) {
            return;
        }

        foreach ($order_records['data']['records'] as $record) {
            if (!empty($record['parts']) && is_array($record['parts'])) {
                foreach ($record['parts'] as $part) {
                    if (!empty($part['outboundTrackings']) && is_array($part['outboundTrackings'])) {
                        foreach ($part['outboundTrackings'] as $tracking) {
                            $tracking_number = $tracking['trackingNumber'] ?? '';
                            $tracking_link   = $tracking['link'] ?? '';
                            if (!empty($tracking_number)) {
                                // save tracking number
                                $order->update_meta_data(
                                    '_encompass_tracking_number',
                                    $tracking_number
                                );

                                // save tracking link
                                $order->update_meta_data(
                                    '_encompass_tracking_link',
                                    $tracking_link
                                );
                            }
                        }
                    }
                }
            }
        }
        // save order meta
        $order->save();
    }
}
