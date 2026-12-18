<?php
/**
 * TechOne Child (Unified) theme functions.
 *
 * Single storefront skin for both mSupply and Encompass. PRESENTATION ONLY —
 * supplier logic lives in the Supplier Hub plugin. To override a parent
 * template, copy the file from the techone theme into a matching path inside
 * this folder — WordPress will load the child copy automatically.
 *
 * Runtime (non-WC) product views live in templates/supplier-hub/ and are
 * loaded by the Supplier Hub plugin (Theme Phase C). This file must not call
 * supplier APIs.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

if ( ! function_exists( 'techone_child_enqueue_styles' ) ) {
    function techone_child_enqueue_styles() {
        $parent_handle = 'techone';
        $version       = wp_get_theme()->get( 'Version' );
        $uri           = get_stylesheet_directory_uri();

        // --- Core child styles ---
        wp_enqueue_style(
            'techone-child-style',
            $uri . '/style.css',
            array( $parent_handle ),
            $version
        );

        wp_enqueue_style(
            'techone-custom-style',
            $uri . '/assets/css/custom-design.css',
            array( 'techone-child-style' ),
            $version
        );

        // --- Storefront presentational styles (from the former Encompass skin) ---
        // Presentation only; the runtime views under templates/supplier-hub/ use these.
        wp_enqueue_style( 'shub-bootstrap', $uri . '/assets/css/bootstrap.min.css', array(), $version );
        wp_enqueue_style( 'shub-scrollbar', $uri . '/assets/css/jquery.mCustomScrollbar.css', array(), $version );
        wp_enqueue_style( 'shub-storefront', $uri . '/assets/css/storefront-custom.css', array( 'techone-child-style' ), $version );
        wp_enqueue_style( 'shub-custom-style', $uri . '/assets/css/custom-style.css', array( 'techone-child-style' ), $version );

        // --- Scripts ---
        wp_enqueue_script(
            'techone-custom-script',
            $uri . '/assets/js/custom-script.js',
            array( 'jquery' ),
            $version,
            true // Load in footer
        );

        wp_enqueue_script(
            'shub-scrollbar',
            $uri . '/assets/js/jquery.mCustomScrollbar.concat.min.js',
            array( 'jquery' ),
            $version,
            true
        );

        // Storefront search results: table init + pagination.
        // Loaded on the Hub search/model routes (and legacy en_search_key URLs).
        $is_search_route = ( 'search' === get_query_var( 'shub_route' ) )
            || ( 'model' === get_query_var( 'shub_route' ) )
            || ( '' !== (string) get_query_var( 'en_search_key' ) )
            || isset( $_REQUEST['en_search_key'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended

        if ( $is_search_route ) {
            wp_enqueue_script(
                'shub-storefront-search',
                $uri . '/assets/js/storefront-search.js',
                array( 'jquery' ),
                $version,
                true
            );
        }

        // Exploded-view page needs Leaflet (image map) + Slick (assembly slider).
        // The Encompass plugin only enqueues these when its own front-end routing
        // is enabled — which is off (Hub owns routing) — so we load them here.
        if ( 'exploded' === get_query_var( 'shub_route' ) ) {
            wp_enqueue_style( 'leaflet', 'https://unpkg.com/leaflet@1.9.4/dist/leaflet.css', array(), '1.9.4' );
            wp_enqueue_script( 'leaflet', 'https://unpkg.com/leaflet@1.9.4/dist/leaflet.js', array(), '1.9.4', true );
            wp_enqueue_style( 'slick', 'https://cdn.jsdelivr.net/npm/slick-carousel@1.8.1/slick/slick.css', array(), '1.8.1' );
            wp_enqueue_style( 'slick-theme', 'https://cdn.jsdelivr.net/npm/slick-carousel@1.8.1/slick/slick-theme.css', array(), '1.8.1' );
            wp_enqueue_script( 'slick', 'https://cdn.jsdelivr.net/npm/slick-carousel@1.8.1/slick/slick.min.js', array( 'jquery' ), '1.8.1', true );
        }
    }
}
add_action( 'wp_enqueue_scripts', 'techone_child_enqueue_styles', 40 );

/**
 * Shipping Information Block - Kuldeep
 *
 * NOTE: this callback swap wins over the additional-information.php template
 * for the "Additional information" tab body (it replaces the tab callback).
 * Both use the same cm->inch convention as get_us_style_product_dimensions()
 * above, so the two code paths agree. Preserved as-is to avoid changing the
 * live mSupply product page.
 */
/**
 * Custom Additional Information Tab Content
 */
add_filter( 'woocommerce_product_tabs', 'apk_custom_additional_info_tab', 98 );

function apk_custom_additional_info_tab( $tabs ) {

    if ( isset( $tabs['additional_information'] ) ) {
        $tabs['additional_information']['callback'] = 'apk_additional_info_content';
    }

    return $tabs;
}

function apk_additional_info_content() {

    global $product;

    $weight = $product->get_weight();
    $length = (float) $product->get_length();
    $width  = (float) $product->get_width();
    $height = (float) $product->get_height();

    // Convert cm to inches
    $length_in = $length ? round( $length / 2.54 ) : 0;
    $width_in  = $width ? round( $width / 2.54 ) : 0;
    $height_in = $height ? round( $height / 2.54 ) : 0;

    ?>
    
    <h3>Shipping Information</h3>

    <table class="shop_attributes additional-info">

        <?php if ( $weight ) : ?>
            <tr>
                <th>Estimated Weight</th>
                <td><?php echo esc_html( $weight ); ?> lb.</td>
            </tr>
        <?php endif; ?>

        <tr>
            <th>Dimensions</th>
            <td>
                <?php
                echo esc_html(
                    $length_in . '" x ' .
                    $width_in . '" x ' .
                    $height_in . '"'
                );
                ?>
            </td>
        </tr>

    </table>

    <?php
}

/**
 * US-style product dimensions helper.
 *
 * Defined ONCE here (was previously duplicated / dangling across the two child
 * themes). Used by woocommerce/single-product/tabs/additional-information.php.
 *
 * Native WooCommerce products (mSupply) store dimensions in the store's
 * configured unit (cm on this site) — we convert cm -> inches to match the
 * existing live behaviour. Encompass runtime parts store thousandths-of-inch
 * and are rendered by their own view (templates/supplier-hub/product-detail.php),
 * so they do NOT flow through this helper.
 */
if ( ! function_exists( 'get_us_style_product_dimensions' ) ) {
    function get_us_style_product_dimensions( $product_id ) {
        $product = wc_get_product( $product_id );
        if ( ! $product ) {
            return '';
        }

        $length = (float) $product->get_length();
        $width  = (float) $product->get_width();
        $height = (float) $product->get_height();

        if ( ! $length && ! $width && ! $height ) {
            return '';
        }

        // cm -> inches (matches the live mSupply "Shipping Information" output).
        $to_in = static function ( $cm ) {
            return $cm ? round( $cm / 2.54 ) . '"' : '0"';
        };

        return sprintf( '%s x %s x %s', $to_in( $length ), $to_in( $width ), $to_in( $height ) );
    }
}

/**
 * Remove default WooCommerce product meta.
 */
remove_action( 'woocommerce_single_product_summary', 'woocommerce_template_single_meta', 40 );

/**
 * Display SKU, Categories and Brands below the product title.
 */
add_action( 'woocommerce_single_product_summary', 'apk_custom_product_meta_below_title', 15);

function apk_custom_product_meta_below_title() {
    global $product;

    if ( ! $product ) {
        return;
    }

    echo '<div class="custom-product-meta">';

    // SKU
    if ( $product->get_sku() ) {
        echo '<p><strong>Part Number:</strong> ' . esc_html( $product->get_sku() ) . '</p>';
    }

    // Categories (clickable)
    $categories = wc_get_product_category_list( $product->get_id(), ', ' );

    if ( $categories ) {
        echo '<p><strong>Categories:</strong> ' . $categories . '</p>';
    }

    // Brands (clickable)
    // Change 'product_brand' to your actual brand taxonomy if needed.
    $brands = get_the_terms( $product->get_id(), 'product_brand' );

    if ( ! empty( $brands ) && ! is_wp_error( $brands ) ) {

        echo '<div class="product-brand-row">';
            echo '<strong class="brand-label">Brands:</strong>';

            foreach ( $brands as $brand ) {

                $image_id  = get_term_meta( $brand->term_id, 'thumbnail_id', true );
                $brand_url = get_term_link( $brand );

                echo '<a href="' . esc_url( $brand_url ) . '" class="brand-link">';

                if ( $image_id ) {
                    echo wp_get_attachment_image(
                        $image_id,
                        'full',
                        false,
                        array(
                            'alt' => $brand->name,
                        )
                    );
                } else {
                    echo esc_html( $brand->name );
                }

                echo '</a>';
            }

        echo '</div>';
    }

    echo '</div>';
}

/**
 * Append "USD" after WooCommerce prices.
*/
add_filter( 'woocommerce_get_price_html', 'apk_add_usd_after_price', 100, 2 );

function apk_add_usd_after_price( $price, $product ) {

    if ( empty( $price ) ) {
        return $price;
    }

    return $price . ' <span class="price-currency">USD</span>';
}

/**Notify users of out of stock */
require_once get_stylesheet_directory() . '/includes/notify-me.php';

/** Checkout validation: phone/ZIP format + Stripe Express Checkout gate. */
require_once get_stylesheet_directory() . '/includes/checkout-validation.php';

/** Checkout login/register: inline register form + stay-on-checkout redirect. */
require_once get_stylesheet_directory() . '/includes/checkout-auth.php';

/** Shipping: show only Free shipping when it qualifies (>= $100), else flat rate. */
require_once get_stylesheet_directory() . '/includes/shipping-rates.php';

/** Checkout billing-address Google Places autocomplete + single-address (no shipping). */
require_once get_stylesheet_directory() . '/includes/checkout-address.php';

/** Disable all WooCommerce ORDER emails (order notifications handled by Zoho). */
require_once get_stylesheet_directory() . '/includes/disable-order-emails.php';

// Customer "Cancel Order" button + handler (My Account) → fires the Hub cancel module.
require_once get_stylesheet_directory() . '/includes/order-cancel-button.php';

// Elementor widget "Bestseller Products" (most purchased / chosen parts). Theme-side only: it reads the catalogue
// tables and the orders from the database; loads its widget class only when Elementor is active.
require_once get_stylesheet_directory() . '/includes/bestsellers.php';


/**
 * Allow SVG uploads in WordPress.
 */
function allow_svg_uploads( $mimes ) {
    $mimes['svg'] = 'image/svg+xml';
    $mimes['svgz'] = 'image/svg+xml';
    return $mimes;
}
add_filter( 'upload_mimes', 'allow_svg_uploads' );

/**
 * Add custom fields to WooCommerce registration form and validate them.
 */
// 1. ADD FIELDS
  
add_action( 'woocommerce_register_form_start', 'bbloomer_add_name_woo_account_registration' );
  
function bbloomer_add_name_woo_account_registration() { ?>

    <p class="form-row form-row-first">
        <label for="reg_billing_first_name"><?php _e( 'First name', 'woocommerce' ); ?> <span
                class="required">*</span></label>
        <input type="text" class="input-text" name="billing_first_name" id="reg_billing_first_name"
            value="<?php if ( ! empty( $_POST['billing_first_name'] ) ) esc_attr_e( $_POST['billing_first_name'] ); ?>" />
    </p>
    <p class="form-row form-row-last">
        <label for="reg_billing_last_name"><?php _e( 'Last name', 'woocommerce' ); ?> <span
                class="required">*</span></label>
        <input type="text" class="input-text" name="billing_last_name" id="reg_billing_last_name"
            value="<?php if ( ! empty( $_POST['billing_last_name'] ) ) esc_attr_e( $_POST['billing_last_name'] ); ?>" />
    </p>
    <div class="clear"></div>

    <?php
}  

// 2. VALIDATE FIELDS  
add_filter( 'woocommerce_registration_errors', 'bbloomer_validate_name_fields', 10, 3 );
  
function bbloomer_validate_name_fields( $errors, $username, $email ) {
    if ( isset( $_POST['billing_first_name'] ) && empty( $_POST['billing_first_name'] ) ) {
        $errors->add( 'billing_first_name_error', __( 'First name is required!', 'woocommerce' ) );
    }
    if ( isset( $_POST['billing_last_name'] ) && empty( $_POST['billing_last_name'] ) ) {
        $errors->add( 'billing_last_name_error', __( 'Last name is required!.', 'woocommerce' ) );
    }
    return $errors;
}  

// 3. SAVE FIELDSwoocommerce_created_customer  
add_action( 'woocommerce_created_customer', 'bbloomer_save_name_fields' );
  
function bbloomer_save_name_fields( $customer_id ) {
    if ( isset( $_POST['billing_first_name'] ) ) {
        update_user_meta( $customer_id, 'billing_first_name', sanitize_text_field( $_POST['billing_first_name'] ) );
        update_user_meta( $customer_id, 'first_name', sanitize_text_field($_POST['billing_first_name']) );
    }
    if ( isset( $_POST['billing_last_name'] ) ) {
        update_user_meta( $customer_id, 'billing_last_name', sanitize_text_field( $_POST['billing_last_name'] ) );
        update_user_meta( $customer_id, 'last_name', sanitize_text_field($_POST['billing_last_name']) );
    }
  
}
// Add Confirm Password field on My Account > Register form
add_action('woocommerce_register_form', 'add_confirm_password_field');
function add_confirm_password_field() { ?>
    <p class="form-row form-row-wide">
        <label for="reg_confirm_password"><?php esc_html_e('Confirm password', 'woocommerce'); ?>&nbsp;<span
                class="required">*</span></label>
        <span class="password-input"><input type="password" class="input-text" name="confirm_password" id="reg_confirm_password" autocomplete="off" />
        <button type="button" class="show-password-input" aria-label="Show password" aria-describedby="reg_password"></button></span>
    </p>
    <?php
}

// Validate Confirm Password field
add_action('woocommerce_register_post', 'validate_confirm_password_field', 10, 3);
function validate_confirm_password_field($username, $email, $validation_errors) {
    if (isset($_POST['password']) && isset($_POST['confirm_password'])) {
        if ($_POST['password'] !== $_POST['confirm_password']) {
            $validation_errors->add('password_mismatch', __('Passwords do not match.', 'woocommerce'));
        }
    }
    return $validation_errors;
}

// Replace #logout placeholder with actual logout URL in menu items
add_filter('walker_nav_menu_start_el', 'replace_logout_placeholder', 10, 4);
function replace_logout_placeholder($item_output, $item, $depth, $args) {
    if (is_user_logged_in() && strpos($item_output, '#logout') !== false) {
        $logout_url = wp_logout_url(home_url());
        $item_output = str_replace('#logout', esc_url($logout_url), $item_output);
    }
    return $item_output;
}

//make required of phone field from billing add.
// High priority (99) so this runs AFTER WooCommerce core and other plugins that
// may reset the phone field to optional.
add_filter( 'woocommerce_checkout_fields', 'custom_billing_phone_required', 99 );

function custom_billing_phone_required( $fields ) {

    if ( isset( $fields['billing']['billing_phone'] ) ) {
        $fields['billing']['billing_phone']['required'] = true;
        $fields['billing']['billing_phone']['label']    = 'Phone';
        // Drop the "(optional)" suffix WooCommerce appends to non-required fields.
        unset( $fields['billing']['billing_phone']['custom_attributes']['optional'] );
    }

    return $fields;
}

// Also enforce required at the lower-level billing-fields filter — the classic
// woocommerce_checkout_fields filter alone can be re-overridden depending on the
// theme/plugin load order and how the phone field is rendered.
add_filter( 'woocommerce_billing_fields', 'custom_billing_phone_required_billing', 99 );

function custom_billing_phone_required_billing( $fields ) {

    if ( isset( $fields['billing_phone'] ) ) {
        $fields['billing_phone']['required'] = true;
        $fields['billing_phone']['label']    = 'Phone';
    }

    return $fields;
}

/**
 * Change WooCommerce loop "Sold Out" badge
 */
add_filter( 'gettext', 'shub_rename_sold_out_badge', 20, 3 );
function shub_rename_sold_out_badge( $translated, $text, $domain ) {
	if ( 'techone' !== $domain ) {
		return $translated;
	}
	if ( 'Sold Out' === $text || 'Sold out' === $text ) {
		return __( 'NOT IN STOCK', 'techone' );
	}
	return $translated;
}

/**
 * Shortcode: [current_year]
 * Returns the current year dynamically.
 */
function custom_current_year_shortcode() {
    return date( 'Y' );
}
add_shortcode( 'current_year', 'custom_current_year_shortcode' );

/**
 * Add chatbot script to footer
 */
function add_chatbot_script() {
    ?>
    <script>window.$zoho=window.$zoho || {};$zoho.salesiq=$zoho.salesiq||{ready:function(){}}</script><script id="zsiqscript" src="https://salesiq.zohopublic.com/widget?wc=siq7ac25319bf77918fe68b4a9f92ed431b12492b3d507f103c17910592b27d1231" defer></script>
    <?php
}
add_action( 'wp_footer', 'add_chatbot_script' );


/**
 * Add Google Site Verification and Google Tag Manager scripts to the head section.
 */
function custom_add_google_scripts_to_head() {
    ?>
    <!-- Google Site Verification -->
    <meta name="google-site-verification" content="mGfkAOrmzdejKDmm5f0D1wXEYI4U3iRfHnAI3uHcAMY" />

    <!-- Google Tag / Analytics Script -->
   <script async src="https://www.googletagmanager.com/gtm.js?id=G-ETBGG1NPP6"></script> <script>   window.dataLayer = window.dataLayer || [];   function gtag(){dataLayer.push(arguments);}   gtag('js', new Date()); </script>

    <script>
        window.dataLayer = window.dataLayer || [];
        function gtag() {
            dataLayer.push(arguments);
        }
        gtag('js', new Date());
    </script>
    <?php
}
add_action('wp_head', 'custom_add_google_scripts_to_head', 1);
