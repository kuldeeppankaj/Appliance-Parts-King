<?php
/**
 * Add-to-cart endpoint.
 *
 * Replaces the theme's standalone include/encompass-cart-api.php, which ran
 * outside WordPress, wrote raw $_SESSION, and relied on a separate bridge to
 * flush items into the WooCommerce cart on the next page load.
 *
 * This handler runs inside WordPress (admin-post), loads the WC cart if needed,
 * and adds the custom line DIRECTLY to the WooCommerce cart — so there is no
 * $_SESSION and no staging buffer. Quantity de-duplication is handled by
 * WooCommerce itself: identical cart_item_data (same unique_key) hashes to the
 * same cart id and merges automatically.
 *
 * @package EncompassEngine
 */

namespace EncompassEngine\Cart;

use EncompassEngine\Config\Settings;

defined( 'ABSPATH' ) || exit;

class CartEndpoint {

	const ACTION = 'encompass_cart';
	const NONCE  = 'encompass_cart';

	/** @var Settings */
	private $settings;

	public function __construct( Settings $settings ) {
		$this->settings = $settings;
	}

	/**
	 * @return void
	 */
	public function register() {
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle' ) );
		add_action( 'admin_post_nopriv_' . self::ACTION, array( $this, 'handle' ) );
	}

	/**
	 * Handle the add-to-cart POST.
	 *
	 * @return void
	 */
	public function handle() {
		if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
			wp_safe_redirect( home_url( '/' ) );
			exit;
		}

		check_admin_referer( self::NONCE );

		// Ensure the WooCommerce cart is available in this admin-post context.
		if ( function_exists( 'wc_load_cart' ) && ( ! function_exists( 'WC' ) || null === WC()->cart ) ) {
			wc_load_cart();
		}

		if ( ! function_exists( 'WC' ) || null === WC()->cart ) {
			wp_safe_redirect( home_url( '/' ) );
			exit;
		}

		$product_id_field = isset( $_POST['product_id'] ) ? sanitize_text_field( wp_unslash( $_POST['product_id'] ) ) : '';
		$title            = isset( $_POST['title'] ) ? sanitize_text_field( wp_unslash( $_POST['title'] ) ) : '';
		$price            = isset( $_POST['price'] ) ? (float) wp_unslash( $_POST['price'] ) : 0;
		$image            = isset( $_POST['image'] ) ? esc_url_raw( wp_unslash( $_POST['image'] ) ) : '';
		$qty              = isset( $_POST['quantity'] ) ? max( 1, (int) wp_unslash( $_POST['quantity'] ) ) : 1;
		$base_pn          = isset( $_POST['basePN'] ) ? sanitize_text_field( wp_unslash( $_POST['basePN'] ) ) : '';
		$mfg_code         = isset( $_POST['mfgCode'] ) ? sanitize_text_field( wp_unslash( $_POST['mfgCode'] ) ) : '';
		$description      = isset( $_POST['description'] ) ? sanitize_text_field( wp_unslash( $_POST['description'] ) ) : '';
		$mfgname          = isset( $_POST['mfgname'] ) ? sanitize_text_field( wp_unslash( $_POST['mfgname'] ) ) : '';

		// Symptom "id|description".
		$symptom_id = '';
		$symptom    = '';
		if ( ! empty( $_POST['symptom'] ) ) {
			$raw   = sanitize_text_field( wp_unslash( $_POST['symptom'] ) );
			$parts = explode( '|', $raw );
			$symptom_id = $parts[0] ?? '';
			$symptom    = trim( $parts[1] ?? '' );
		}

		$symptoms_list = array();
		if ( ! empty( $_POST['symptoms_list'] ) ) {
			$decoded = json_decode( wp_unslash( $_POST['symptoms_list'] ), true ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			if ( is_array( $decoded ) ) {
				$symptoms_list = $decoded;
			}
		}

		if ( '' === $product_id_field || '' === $title || $price <= 0 ) {
			wc_add_notice( __( 'Invalid product.', 'encompass-engine' ), 'error' );
			wp_safe_redirect( wp_get_referer() ? wp_get_referer() : home_url( '/' ) );
			exit;
		}

		$unique_key = md5( $product_id_field . '_' . $base_pn . '_' . $symptom_id );

		$custom_data = array(
			'custom_name'          => $title,
			'custom_price'         => $price,
			'custom_image'         => $image,
			'custom_description'   => $description,
			'custom_symptom'       => $symptom,
			'custom_symptom_id'    => $symptom_id,
			'custom_symptoms_list' => $symptoms_list,
			'custom_meta'          => array(
				'product_id'    => $product_id_field,
				'title'         => $title,
				'price'         => $price,
				'image'         => $image,
				'basePN'        => $base_pn,
				'mfgCode'       => $mfg_code,
				'description'   => $description,
				'mfgname'       => $mfgname,
				'symptom'       => $symptom,
				'symptom_id'    => $symptom_id,
				'symptoms_list' => $symptoms_list,
			),
			'unique_key'           => $unique_key,
		);

		WC()->cart->add_to_cart( $this->settings->cart_product_id(), $qty, 0, array(), $custom_data );

		wp_safe_redirect( wc_get_cart_url() );
		exit;
	}
}
