<?php
/**
 * WooCommerce cart/checkout integration for custom Encompass line items.
 *
 * Ports the theme's scattered cart hooks into one cohesive, gated class:
 *  - force the custom price/name onto the placeholder product;
 *  - prepend the part image and (on checkout) append the chosen symptom;
 *  - render the in-cart symptom dropdown + AJAX update;
 *  - validate live stock on cart load and quantity change;
 *  - build the checkout summary the order layer consumes.
 *
 * The checkout summary is written to the WC session and saved to order meta;
 * the order layer (OrderCreator) reads it from there.
 *
 * @package EncompassEngine
 */

namespace EncompassEngine\Cart;

use EncompassEngine\Config\Settings;
use EncompassEngine\Repository\PartRepository;

defined( 'ABSPATH' ) || exit;

class WooBridge {

	const SUMMARY_KEY    = 'encompass_cart_summary';
	const SYMPTOM_ACTION = 'encompass_update_cart_symptom';

	/** @var Settings */
	private $settings;

	/** @var PartRepository */
	private $parts;

	public function __construct( Settings $settings, PartRepository $parts ) {
		$this->settings = $settings;
		$this->parts    = $parts;
	}

	/**
	 * @return void
	 */
	public function register() {
		if ( ! $this->settings->cart_enabled() ) {
			return;
		}

		add_action( 'woocommerce_before_calculate_totals', array( $this, 'enforce_price_name' ), 20 );
		add_filter( 'woocommerce_cart_item_name', array( $this, 'filter_cart_item_name' ), 10, 3 );
		add_action( 'woocommerce_after_cart_item_name', array( $this, 'render_symptom_dropdown' ), 10, 2 );
		add_action( 'woocommerce_after_cart_item_name', array( $this, 'render_inline_error' ), 20, 2 );

		add_action( 'wp_ajax_' . self::SYMPTOM_ACTION, array( $this, 'ajax_update_symptom' ) );
		add_action( 'wp_ajax_nopriv_' . self::SYMPTOM_ACTION, array( $this, 'ajax_update_symptom' ) );
		add_action( 'wp_footer', array( $this, 'footer_scripts' ) );

		add_action( 'woocommerce_cart_loaded_from_session', array( $this, 'validate_stock_on_cart_load' ), 20 );
		add_action( 'woocommerce_after_cart_item_quantity_update', array( $this, 'validate_qty_after_update' ), 10, 4 );

		add_action( 'woocommerce_before_checkout_form', array( $this, 'build_checkout_summary' ) );
		add_action( 'woocommerce_checkout_create_order', array( $this, 'save_summary_to_order' ), 20, 2 );
	}

	/**
	 * Force the stored custom price + name onto the line's product object.
	 *
	 * @param \WC_Cart $cart Cart.
	 * @return void
	 */
	public function enforce_price_name( $cart ) {
		if ( is_admin() && ! defined( 'DOING_AJAX' ) ) {
			return;
		}
		foreach ( $cart->get_cart() as $cart_item ) {
			if ( isset( $cart_item['custom_price'] ) && isset( $cart_item['data'] ) ) {
				$cart_item['data']->set_price( (float) $cart_item['custom_price'] );
			}
			if ( isset( $cart_item['custom_name'] ) && isset( $cart_item['data'] ) ) {
				$cart_item['data']->set_name( $cart_item['custom_name'] );
			}
		}
	}

	/**
	 * Prepend the part image; on checkout, append the chosen symptom.
	 *
	 * @param string $name          Item name HTML.
	 * @param array  $cart_item     Cart item.
	 * @param string $cart_item_key Key.
	 * @return string
	 */
	public function filter_cart_item_name( $name, $cart_item, $cart_item_key ) {
		if ( is_checkout() && ! empty( $cart_item['custom_symptom'] ) ) {
			$name .= ' - ' . esc_html( $cart_item['custom_symptom'] );
		}
		if ( ! empty( $cart_item['custom_image'] ) ) {
			$img  = '<img src="' . esc_url( $cart_item['custom_image'] ) . '" alt="" style="width:60px;height:60px;margin-right:10px;vertical-align:middle;" />';
			$name = $img . $name;
		}
		return $name;
	}

	/**
	 * Symptom selector under the cart line.
	 *
	 * @param array  $cart_item     Cart item.
	 * @param string $cart_item_key Key.
	 * @return void
	 */
	public function render_symptom_dropdown( $cart_item, $cart_item_key ) {
		if ( empty( $cart_item['custom_symptoms_list'] ) || empty( $cart_item['custom_symptom_id'] ) ) {
			return;
		}
		$selected_id = $cart_item['custom_symptom_id'] ?? '';
		?>
		<div class="cart-symptom-dropdown" style="margin-top:8px;">
			<select class="symptom-select" data-cart-key="<?php echo esc_attr( $cart_item_key ); ?>">
				<?php foreach ( $cart_item['custom_symptoms_list'] as $sym ) :
					$id    = $sym['id'] ?? '';
					$label = $sym['description'] ?? '';
					?>
					<option value="<?php echo esc_attr( $id . '|' . $label ); ?>" <?php selected( $selected_id, $id ); ?>>
						<?php echo esc_html( $label ); ?>
					</option>
				<?php endforeach; ?>
			</select>
		</div>
		<?php
	}

	/**
	 * Inline per-line stock error (set by the validators).
	 *
	 * @param array  $cart_item     Cart item.
	 * @param string $cart_item_key Key.
	 * @return void
	 */
	public function render_inline_error( $cart_item, $cart_item_key ) {
		if ( empty( $cart_item['inline_error'] ) ) {
			return;
		}
		echo '<div class="apk-inline-cart-error" data-auto-hide="true">' . esc_html( $cart_item['inline_error'] ) . '</div>';
	}

	/**
	 * AJAX: update a line's symptom selection.
	 *
	 * @return void
	 */
	public function ajax_update_symptom() {
		check_ajax_referer( self::SYMPTOM_ACTION, 'nonce' );

		$cart_key   = isset( $_POST['cart_key'] ) ? sanitize_text_field( wp_unslash( $_POST['cart_key'] ) ) : '';
		$symptom_id = isset( $_POST['symptom_id'] ) ? sanitize_text_field( wp_unslash( $_POST['symptom_id'] ) ) : '';
		$symptom    = isset( $_POST['symptom'] ) ? sanitize_text_field( wp_unslash( $_POST['symptom'] ) ) : '';

		if ( '' === $cart_key || ! isset( WC()->cart->cart_contents[ $cart_key ] ) ) {
			wp_send_json_error();
		}

		$item = &WC()->cart->cart_contents[ $cart_key ];
		$item['custom_symptom_id'] = $symptom_id;
		$item['custom_symptom']    = $symptom;
		if ( isset( $item['custom_meta'] ) ) {
			$item['custom_meta']['symptom_id'] = $symptom_id;
			$item['custom_meta']['symptom']    = $symptom;
		}
		WC()->cart->set_session();

		wp_send_json_success();
	}

	/**
	 * Footer JS: symptom dropdown handler + inline-error auto-hide. Cart only.
	 *
	 * @return void
	 */
	public function footer_scripts() {
		if ( ! function_exists( 'is_cart' ) || ! is_cart() ) {
			return;
		}
		$nonce = wp_create_nonce( self::SYMPTOM_ACTION );
		?>
		<script>
		jQuery(function ($) {
			$(document).on('change', '.symptom-select', function () {
				var $s = $(this), parts = ($s.val() || '').split('|');
				$s.css('opacity', '0.5');
				$.post('<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>', {
					action: '<?php echo esc_js( self::SYMPTOM_ACTION ); ?>',
					nonce: '<?php echo esc_js( $nonce ); ?>',
					cart_key: $s.data('cart-key'),
					symptom_id: parts[0],
					symptom: parts[1]
				}).done(function () {
					$(document.body).trigger('update_checkout');
					$('.woocommerce-cart-form').load(location.href + ' .woocommerce-cart-form > *');
					$s.css('opacity', '1');
				});
			});
			$('.apk-inline-cart-error[data-auto-hide="true"]').each(function () {
				var $e = $(this);
				setTimeout(function () { $e.fadeOut(); }, 6000);
			});
		});
		</script>
		<?php
	}

	/**
	 * Remove out-of-stock lines and clamp over-stock quantities on cart load.
	 *
	 * @param \WC_Cart $cart Cart.
	 * @return void
	 */
	public function validate_stock_on_cart_load( $cart ) {
		if ( ! function_exists( 'is_cart' ) || ! is_cart() ) {
			return;
		}
		foreach ( $cart->get_cart() as $key => $cart_item ) {
			if ( empty( $cart_item['custom_meta'] ) ) {
				continue;
			}
			$meta      = $cart_item['custom_meta'];
			$available = $this->parts->live_stock( $meta['basePN'] ?? '', $meta['mfgCode'] ?? '', $meta['product_id'] ?? '' );
			$title     = $meta['title'] ?? 'Product';

			if ( $available <= 0 ) {
				$cart->remove_cart_item( $key );
				/* translators: %s: product title */
				wc_add_notice( sprintf( __( '"%s" is out of stock and has been removed from your cart.', 'encompass-engine' ), esc_html( $title ) ), 'error' );
				continue;
			}
			if ( (int) $cart_item['quantity'] > $available ) {
				$cart->set_quantity( $key, $available );
				/* translators: %d: available quantity */
				WC()->cart->cart_contents[ $key ]['inline_error'] = sprintf( __( 'Only %d units are available. Quantity updated.', 'encompass-engine' ), $available );
			}
		}
	}

	/**
	 * Re-validate stock when a quantity is changed in the cart.
	 *
	 * @param string   $cart_item_key Key.
	 * @param int      $quantity      New qty.
	 * @param int      $old_quantity  Old qty.
	 * @param \WC_Cart $cart          Cart.
	 * @return void
	 */
	public function validate_qty_after_update( $cart_item_key, $quantity, $old_quantity, $cart ) {
		if ( is_admin() ) {
			return;
		}
		$cart_item = $cart->get_cart_item( $cart_item_key );
		if ( empty( $cart_item['custom_meta'] ) ) {
			return;
		}
		$meta      = $cart_item['custom_meta'];
		$available = $this->parts->live_stock( $meta['basePN'] ?? '', $meta['mfgCode'] ?? '', $meta['product_id'] ?? '' );
		$title     = $meta['title'] ?? 'Product';

		if ( $available <= 0 ) {
			$cart->remove_cart_item( $cart_item_key );
			/* translators: %s: product title */
			wc_add_notice( sprintf( __( '"%s" is out of stock and has been removed from your cart.', 'encompass-engine' ), esc_html( $title ) ), 'error' );
			return;
		}
		if ( $quantity > $available ) {
			$cart->set_quantity( $cart_item_key, $available );
			/* translators: 1: requested qty, 2: available qty */
			WC()->cart->cart_contents[ $cart_item_key ]['inline_error'] = sprintf( __( 'You requested %1$d units, but only %2$d are available.', 'encompass-engine' ), $quantity, $available );
		} else {
			unset( WC()->cart->cart_contents[ $cart_item_key ]['inline_error'] );
		}
	}

	/**
	 * Build the checkout summary the order layer (Phase 6) consumes.
	 *
	 * @return void
	 */
	public function build_checkout_summary() {
		$cart = WC()->cart ? WC()->cart->get_cart() : array();
		if ( empty( $cart ) ) {
			return;
		}

		$summary = array();
		foreach ( $cart as $cart_item ) {
			$meta    = $cart_item['custom_meta'] ?? array();
			$symptom = $meta['symptom'] ?? ( $cart_item['custom_symptom'] ?? '' );
			$symptom_id = $meta['symptom_id'] ?? ( $cart_item['custom_symptom_id'] ?? '' );

			$title = isset( $cart_item['data'] ) ? $cart_item['data']->get_name() : ( $meta['title'] ?? '' );
			if ( ! empty( $symptom ) ) {
				$title .= ' - ' . $symptom;
			}

			$summary[] = array(
				'title'       => $title,
				'quantity'    => $cart_item['quantity'],
				'price'       => $meta['price'] ?? '',
				'partNumber'  => $meta['product_id'] ?? '',
				'basePN'      => $meta['basePN'] ?? '',
				'mfgCode'     => $meta['mfgCode'] ?? '',
				'mfgname'     => $meta['mfgname'] ?? '',
				'description' => $meta['description'] ?? '',
				'symptom'     => $symptom,
				'symptom_id'  => $symptom_id,
			);
		}

		$summary['cart_subtotal'] = wc_price( WC()->cart->get_subtotal() );
		$summary['cart_total']    = wc_price( WC()->cart->get_total( 'edit' ) );

		$chosen = WC()->session ? (array) WC()->session->get( 'chosen_shipping_methods' ) : array();
		$summary['shipping_method'] = $chosen[0] ?? 'No shipping method selected';
		$summary['shipping_price']  = wc_price( WC()->cart->get_shipping_total() );

		if ( WC()->session ) {
			WC()->session->set( self::SUMMARY_KEY, $summary );
		}
	}

	/**
	 * Persist the summary onto the order as meta.
	 *
	 * @param \WC_Order $order Order.
	 * @param array     $data  Posted checkout data.
	 * @return void
	 */
	public function save_summary_to_order( $order, $data ) {
		$summary = WC()->session ? WC()->session->get( self::SUMMARY_KEY ) : null;
		if ( ! empty( $summary ) ) {
			$order->update_meta_data( 'custom_cart_summary', wp_json_encode( $summary ) );
		}
	}
}
