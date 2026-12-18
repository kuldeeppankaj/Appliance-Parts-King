<?php

declare( strict_types=1 );

namespace SupplierHub\Cart;

/**
 * Renders runtime (Encompass) cart lines in the native WC cart (SOW Module 4).
 *
 * Runtime parts ride a placeholder WC product, so their real name, price, and
 * image live in cart-item meta (set by UnifiedCartHandler). This class projects
 * that meta onto the cart line — replacing the Encompass plugin's WooBridge, but
 * Hub-owned and always active (no cart_enabled gate).
 *
 * mSupply lines are real WC products and are left untouched.
 */
final class CartLineRenderer {

	/**
	 * Product objects of runtime lines whose price was already set to the final,
	 * marked-up customer price (object => price). Weak: entries vanish with the cart.
	 *
	 * @var \WeakMap<\WC_Product,float>|null
	 */
	private static ?\WeakMap $fixedPrice = null;

	public function register(): void {
		add_action( 'woocommerce_before_calculate_totals', array( $this, 'applyPrice' ), 20 );
		// Totals are restored from the session on ordinary page loads (no recalculation),
		// so the mini-cart would otherwise read the placeholder product's $0 price.
		add_action( 'woocommerce_cart_loaded_from_session', array( $this, 'applyPrice' ), 20 );
		// After the markup plugin's own price filter (priority 100): a runtime line's
		// price is ALREADY marked up, so it must not be marked up a second time.
		add_filter( 'woocommerce_product_get_price', array( $this, 'keepFixedPrice' ), 110, 2 );
		add_filter( 'woocommerce_cart_item_name', array( $this, 'lineName' ), 10, 3 );
		add_filter( 'woocommerce_cart_item_thumbnail', array( $this, 'lineThumb' ), 10, 3 );
		add_filter( 'woocommerce_cart_item_permalink', array( $this, 'linePermalink' ), 10, 3 );
	}

	/**
	 * Force each runtime line's price to the stored custom price.
	 *
	 * @param \WC_Cart|mixed $cart
	 */
	public function applyPrice( $cart ): void {
		if ( is_admin() && ! wp_doing_ajax() ) {
			return;
		}
		if ( ! is_object( $cart ) || ! method_exists( $cart, 'get_cart' ) ) {
			return;
		}

		foreach ( $cart->get_cart() as $item ) {
			if ( ! isset( $item['data'] ) || ! is_object( $item['data'] ) ) {
				continue;
			}
			$price = (float) $this->field( $item, 'price' );
			if ( $price > 0 ) {
				$item['data']->set_price( $price );
				if ( $item['data'] instanceof \WC_Product ) {
					self::$fixedPrice ??= new \WeakMap();
					self::$fixedPrice[ $item['data'] ] = $price;
				}
			}
		}
	}

	/**
	 * Return a runtime line's stored (already marked-up) price untouched.
	 *
	 * The shared markup filter on `woocommerce_product_get_price` would otherwise
	 * mark the stored price up again on every get_price() — double markup in the
	 * cart, mini-cart, checkout and order totals.
	 *
	 * @param mixed $price
	 * @param mixed $product
	 * @return mixed
	 */
	public function keepFixedPrice( $price, $product = null ) {
		if ( null !== self::$fixedPrice && $product instanceof \WC_Product && isset( self::$fixedPrice[ $product ] ) ) {
			return (string) self::$fixedPrice[ $product ];
		}

		return $price;
	}

	/**
	 * Resolve a runtime-line field from any of the known meta shapes:
	 *   Hub (shub_*), legacy Encompass plugin (custom_*), or custom_meta[].
	 *
	 * @param array<string,mixed> $item
	 * @param string              $field name|price|image|description
	 * @return string
	 */
	private function field( array $item, string $field ): string {
		$map = array(
			'name'        => array( 'shub_name', 'custom_name' ),
			'price'       => array( 'shub_price', 'custom_price' ),
			'image'       => array( 'shub_image', 'custom_image' ),
			'description' => array( 'shub_description', 'custom_description' ),
		);

		foreach ( $map[ $field ] ?? array() as $key ) {
			if ( isset( $item[ $key ] ) && '' !== (string) $item[ $key ] ) {
				return (string) $item[ $key ];
			}
		}

		// Fall back to custom_meta[] (title/price/image/description).
		$meta = is_array( $item['custom_meta'] ?? null ) ? $item['custom_meta'] : array();
		$metaKey = 'name' === $field ? 'title' : $field;
		if ( isset( $meta[ $metaKey ] ) && '' !== (string) $meta[ $metaKey ] ) {
			return (string) $meta[ $metaKey ];
		}

		return '';
	}

	/**
	 * Is this a runtime (Encompass-style) cart line the Hub should re-render?
	 *
	 * @param array<string,mixed> $item
	 */
	private function isRuntimeLine( array $item ): bool {
		return '' !== $this->field( $item, 'name' )
			|| ( isset( $item['custom_meta'] ) && is_array( $item['custom_meta'] ) );
	}

	/**
	 * Replace the placeholder product name with the runtime part name (+ image).
	 *
	 * @param string               $name
	 * @param array<string,mixed>  $cart_item
	 * @param string               $cart_item_key
	 * @return string
	 */
	public function lineName( $name, $cart_item, $cart_item_key ) {
		$partName = $this->field( $cart_item, 'name' );
		if ( '' === $partName ) {
			return $name; // Not a runtime line (e.g. native mSupply product).
		}

		$out = esc_html( $partName );

		$meta = is_array( $cart_item['custom_meta'] ?? null ) ? $cart_item['custom_meta'] : array();
		if ( ! empty( $meta['product_id'] ) ) {
			$out .= '<br><small class="shub-cart-pn">' . esc_html__( 'Part #', 'supplier-hub' ) . ' ' . esc_html( (string) $meta['product_id'] ) . '</small>';
		}
		$symptom = $cart_item['shub_symptom'] ?? ( $cart_item['custom_symptom'] ?? '' );
		if ( ! empty( $symptom ) ) {
			$out .= '<br><small class="shub-cart-symptom">' . esc_html( (string) $symptom ) . '</small>';
		}

		return $out;
	}

	/**
	 * Use the runtime part image as the cart-line thumbnail.
	 *
	 * @param string              $thumb
	 * @param array<string,mixed> $cart_item
	 * @param string              $cart_item_key
	 * @return string
	 */
	public function lineThumb( $thumb, $cart_item, $cart_item_key ) {
		$img = $this->field( $cart_item, 'image' );
		if ( '' === $img ) {
			return $thumb;
		}

		return '<img src="' . esc_url( $img ) . '" alt="" style="max-width:64px;height:auto;" />';
	}

	/**
	 * Runtime parts have no WC permalink — suppress the placeholder link.
	 *
	 * @param string              $permalink
	 * @param array<string,mixed> $cart_item
	 * @param string              $cart_item_key
	 * @return string
	 */
	public function linePermalink( $permalink, $cart_item, $cart_item_key ) {
		if ( $this->isRuntimeLine( $cart_item ) ) {
			return '';
		}

		return $permalink;
	}
}
