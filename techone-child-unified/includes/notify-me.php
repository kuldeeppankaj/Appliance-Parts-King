<?php

// Shop Page
add_action('woocommerce_after_shop_loop_item', 'custom_notify_me_button_shop', 1);

function custom_notify_me_button_shop() {
    global $product;

    if (!$product->is_in_stock()) {

        echo '<a href="javascript:void(0);" 
                class="button notify-me-btn"
                data-product-id="' . $product->get_id() . '"
                data-product-name="' . esc_attr($product->get_name()) . '">
                Notify Me
              </a>';
    }
}

// Single Product Page
add_action('woocommerce_single_product_summary', 'custom_notify_me_button_single', 15);

function custom_notify_me_button_single() {
    global $product;

    if (!$product->is_in_stock()) {

        echo '<a href="javascript:void(0);" 
                class="button notify-me-btn"
                data-product-id="' . $product->get_id() . '"
                data-product-name="' . esc_attr($product->get_name()) . '">
                Notify Me When Available
              </a>';
    }
}

add_action('wp_footer', 'apk_notify_me_popup');

function apk_notify_me_popup() {
    ?>
    
    <div id="notify-me-popup" style="display:none;">
        <div class="notify-me-overlay"></div>

        <div class="notify-me-modal">
            <button type="button" class="notify-close">&times;</button>

            <h3 class="notify-heading">Notify Me When Available</h3>

            <div class="notify-product-name"></div>

            <p class="notify-instruction">
                Enter your email address and we'll notify you when this item is back in stock.
            </p>

            <form id="notify-me-form">

                <input type="hidden" name="product_id" id="notify-product-id">

                <input
                    type="email"
                    name="email"
                    id="notify-email"
                    placeholder="Enter your email address"
                    required
                >

                <button type="submit">
                    Notify Me
                </button>

            </form>

            <div class="notify-message"></div>

        </div>
    </div>

    <?php
}

function apk_notify_me_create_table() {

    // dbDelta() used to run on EVERY request (loads wp-admin/includes/upgrade.php and
    // issues SHOW TABLES / DESCRIBE / SHOW INDEX). Run it once and remember that the
    // table is in place. Delete the option `apk_notify_me_db_v` to force a re-check;
    // define APK_PERF_REQUEST_QUERIES as false to restore the old every-request run.
    $once = ! defined( 'APK_PERF_REQUEST_QUERIES' ) || (bool) APK_PERF_REQUEST_QUERIES;
    if ( $once && '1' === (string) get_option( 'apk_notify_me_db_v' ) ) {
        return;
    }

    global $wpdb;

    $table_name = $wpdb->prefix . 'notify_me_subscribers';

    $charset_collate = $wpdb->get_charset_collate();

    $sql = "CREATE TABLE IF NOT EXISTS $table_name (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        product_id BIGINT UNSIGNED NOT NULL,
        email VARCHAR(255) NOT NULL,
        is_notified TINYINT(1) DEFAULT 0,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        KEY product_id (product_id),
        KEY email (email)
    ) $charset_collate;";

    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    dbDelta($sql);

    if ( $once ) {
        update_option( 'apk_notify_me_db_v', '1', true );
    }
}

add_action('init', 'apk_notify_me_create_table');

add_action('wp_ajax_apk_notify_me', 'apk_notify_me_submit');
add_action('wp_ajax_nopriv_apk_notify_me', 'apk_notify_me_submit');

function apk_notify_me_submit() {

    global $wpdb;

    $product_id = absint($_POST['product_id'] ?? 0);
    $email      = sanitize_email($_POST['email'] ?? '');

    if (!$product_id || !is_email($email)) {
        wp_send_json_error([
            'message' => 'Please enter a valid email address.'
        ]);
    }

    $table = $wpdb->prefix . 'notify_me_subscribers';

    // Existing row dhoondo (uski notified state ke saath)
    $existing = $wpdb->get_row($wpdb->prepare(
        "SELECT id, is_notified FROM $table WHERE product_id = %d AND email = %s",
        $product_id,
        $email
    ));

    if ($existing) {

        if ((int) $existing->is_notified === 0) {
            // Pehle se active subscription pending hai => sach me duplicate
            wp_send_json_error([
                'message' => 'You are already subscribed for this product.'
            ]);
        }

        // Purani notified row hai => reset karke dobara active karo
        $wpdb->update(
            $table,
            array(
                'is_notified' => 0,
                'created_at'  => current_time('mysql'),
            ),
            array('id' => $existing->id),
            array('%d', '%s'),
            array('%d')
        );

        wp_send_json_success([
            'message' => 'Thanks! We will notify you again when this product is back in stock.'
        ]);
    }

    // Bilkul nayi subscription
    $wpdb->insert(
        $table,
        array(
            'product_id'  => $product_id,
            'email'       => $email,
            'is_notified' => 0,
        ),
        array('%d', '%s', '%d')
    );

    wp_send_json_success([
        'message' => 'Thanks for your patience! We are working hard to restock this item and will let you know as soon as it is back in stock.'
    ]);
}

add_action('wp_footer', function () {
?>
<script>

window.notifyMeAjax = {
    ajax_url: '<?php echo admin_url('admin-ajax.php'); ?>'
};

</script>
<?php
});


/**
 * Back-in-stock notifications
 * NOTE: pehle file me jo purana version hai use HATA do — ise replace karo, add mat karo.
 */
add_action('woocommerce_product_set_stock',          'apk_notify_from_product_obj');
add_action('woocommerce_variation_set_stock',        'apk_notify_from_product_obj');
add_action('woocommerce_product_set_stock_status',   'apk_notify_from_status', 10, 3);
add_action('woocommerce_variation_set_stock_status', 'apk_notify_from_status', 10, 3);

// quantity hooks => WC_Product aata hai
function apk_notify_from_product_obj($product) {
    if (!$product instanceof WC_Product) {
        $product = wc_get_product($product);
    }
    apk_send_back_in_stock_notifications($product);
}

// status hooks => ($product_id, $status, $product) aata hai
function apk_notify_from_status($product_id, $status, $product = null) {
    if ('instock' !== $status) {
        return;
    }
    if (!$product instanceof WC_Product) {
        $product = wc_get_product($product_id);
    }
    apk_send_back_in_stock_notifications($product);
}

function apk_send_back_in_stock_notifications($product) {
   
    if (!$product instanceof WC_Product) {
        return;
    }
    global $wpdb;

    // Sirf REAL stock par bhejo (backorder-only par nahi)
    if ($product->managing_stock()) {
        $qty = $product->get_stock_quantity();
        if ($qty === null || $qty <= 0) {
            return;
        }
    } elseif ($product->get_stock_status() !== 'instock') {
        return;
    }

    $product_id = $product->get_id();
    $table = $wpdb->prefix . 'notify_me_subscribers';

    $subscribers = $wpdb->get_results($wpdb->prepare(
        "SELECT * FROM {$table} WHERE product_id = %d AND is_notified = 0",
        $product_id
    ));
   
    if (empty($subscribers)) {
        return;
    }

    $product_name = $product->get_name();
    $product_url  = get_permalink($product_id);
    $headers = array('Content-Type: text/html; charset=UTF-8');

    foreach ($subscribers as $subscriber) {
        $email = sanitize_email($subscriber->email);
        if (!is_email($email)) {
            continue;
        }

        $subject = sprintf('%s is Back in Stock', $product_name);
        $message = '<!DOCTYPE html>
            <html>
            <head>
            <meta charset="utf-8">
            <title>Appliance Parts King</title>
            </head>

            <body style="background:#f6f6f6; padding:30px; margin:0px; font-family:Arial, Helvetica, sans-serif;">

            <table width="650" cellpadding="0" cellspacing="0" align="center" border="0" style="background: #ffffff;">
                <tr>
                    <td style="border-top:2px solid #ffffff; background:#ffffff; padding:80px 40px; text-align:center;" align="center">
                        <a href="https://stagingwp.appliancepartsking.com/" style="text-decoration:none;">
                            <img
                                src="https://stagingwp.appliancepartsking.com/wp-content/uploads/2026/06/Transparent-01-scaled-1-2.png"
                                alt="Appliance Parts King"
                                style="display:block; margin:0 auto; max-width:100%; height: 100px; border:0;"
                            >
                        </a>
                    </td>
                </tr>
                <tr>
                    <td height="20"></td>
                </tr>
                <tr>
                    <td>
                        <table cellpadding="0" cellspacing="0" border="0" width="100%" align="center" style="padding: 0px 15px; border-bottom: 2px solid #f6f6f6">
                            <tr>
                                <td height="5"></td>
                            </tr>
                            <tr>
                                <td height="20"></td>
                            </tr>
                        </table>
                    </td>
                </tr>

                <tr>
                    <td height="20"></td>
                </tr>

                <tr>
                    <td>
                        <table cellspacing="0" cellpadding="0" border="0" width="100%" align="center" style="padding: 0px 15px 20px;">
                            <tr>
                                <td style="font-family:Arial, Helvetica, sans-serif; font-size: 20px; font-weight:bold; color: #1e154c; padding-bottom:15px;">
                                    Good News!
                                </td>
                            </tr>
                            <tr>
                                <td style="font-family:Arial, Helvetica, sans-serif; font-size: 15px; line-height:1.6; color: #555555; padding-bottom:20px;">
                                    The product you requested is now back in stock. Grab it before it sells out again!
                                </td>
                            </tr>
                            <tr>
                                <td style="font-family:Arial, Helvetica, sans-serif; font-size: 18px; font-weight:bold; color: #1e154c; padding-bottom:25px;">
                                    ' . esc_html($product_name) . '
                                </td>
                            </tr>
                            <tr>
                                <td>
                                    <a href="' . esc_url($product_url) . '"
                                    style="background:#fab006; color:#ffffff; text-decoration:none; padding:14px 36px; font-size:15px; font-weight:bold; display:inline-block; font-family:Arial, Helvetica, sans-serif;">
                                        View Product
                                    </a>
                                </td>
                            </tr>
                        </table>
                    </td>
                </tr>

                <tr>
                    <td height="20"></td>
                </tr>

                <tr>
                    <td align="center">
                        <table cellpadding="0" cellspacing="0" width="100%" border="0" align="center" bgcolor="#fab006" style="padding: 15px;">
                            <tr>
                                <td align="center" style="color: #ffffff; font-size: 14px; font-family:Arial, Helvetica, sans-serif;">
                                    &copy; 2026 <a href="https://stagingwp.appliancepartsking.com/" style="color:#ffffff; text-decoration:underline;">Appliance Parts King Website.</a> All Rights Reserved.
                                </td>
                            </tr>
                        </table>
                    </td>
                </tr>

            </table>

            </body>
            </html>';

        $sent = wp_mail($email, $subject, $message, $headers);


        if ($sent) {
            $wpdb->update(
                $table,
                array('is_notified' => 1),
                array('id' => $subscriber->id),
                array('%d'),
                array('%d')
            );
        }
    }
}