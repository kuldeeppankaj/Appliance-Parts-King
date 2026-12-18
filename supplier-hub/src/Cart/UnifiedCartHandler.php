<?php

declare( strict_types=1 );

namespace SupplierHub\Cart;

use SupplierHub\Contracts\SupplierKey;
use SupplierHub\Flag\SupplierFlag;
use SupplierHub\Support\Logger;
use SupplierHub\Support\Settings;

/**
 * Hub-owned add-to-cart for runtime (Encompass) products (SOW Module 4).
 *
 * mSupply parts are native WC products and use WooCommerce's own add-to-cart.
 * Encompass parts have no WC product, so they are added to the native WC cart
 * attached to a placeholder product, with all display + identity data stored as
 * cart-item meta. This handler owns that flow end-to-end (no dependency on the
 * Encompass plugin's CartEndpoint), stamping the supplier flag at add time.
 *
 * The cart line's name/price/image are rendered by CartLineRenderer.
 */
final class UnifiedCartHandler {

	/** admin-post action + nonce for the Hub add-to-cart. */
	public const ACTION = 'shub_add_to_cart';

	public function __construct(
		private readonly Settings $settings,
		private readonly Logger $logger,
	) {}

	/** @var CatalogLine|null */
	private ?CatalogLine $catalog = null;

	/** The catalogue-part helper (mSupply parts without a WooCommerce product). */
	public function catalog(): CatalogLine {
		return $this->catalog ??= new CatalogLine( $this );
	}

	public function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle' ) );
		add_action( 'admin_post_nopriv_' . self::ACTION, array( $this, 'handle' ) );
		// Also accept AJAX (FBT multi-add posts via fetch()).
		add_action( 'wp_ajax_' . self::ACTION, array( $this, 'handleAjax' ) );
		add_action( 'wp_ajax_nopriv_' . self::ACTION, array( $this, 'handleAjax' ) );

		// ALWAYS-ON: the placeholder product is a stand-in for many runtime
		// parts, so many cart lines legitimately share its product id. Stop WC's
		// stock / sold-individually validation from treating those as "too many"
		// and silently removing the extra lines on cart load — the real cause of
		// "only one Encompass line stays in the cart".
		add_filter( 'woocommerce_product_is_in_stock', array( $this, 'placeholderInStock' ), 99, 2 );
		add_filter( 'woocommerce_product_backorders_allowed', array( $this, 'placeholderBackorders' ), 99, 2 );
		add_filter( 'woocommerce_cart_item_quantity', array( $this, 'placeholderQtyInput' ), 5, 3 );
		add_filter( 'woocommerce_get_cart_item_from_session', array( $this, 'markPlaceholderQtyOk' ), 5, 2 );
	}

	/** Placeholder always validates as in stock. */
	public function placeholderInStock( $in_stock, $product = null ) {
		return $this->isPlaceholder( $product ) ? true : $in_stock;
	}

	/** Placeholder allows backorders (belt-and-braces for stock checks). */
	public function placeholderBackorders( $allowed, $product_id = 0 ) {
		return ( (int) $product_id === $this->placeholderId() ) ? true : $allowed;
	}

	/**
	 * Ensure the placeholder product object on each restored line reports
	 * unlimited stock so WC's check_cart_items() never removes "excess" lines.
	 *
	 * @param array<string,mixed> $cart_item
	 * @param array<string,mixed> $values
	 * @return array<string,mixed>
	 */
	public function markPlaceholderQtyOk( array $cart_item, array $values ): array {
		if ( isset( $cart_item['data'] ) && $this->isPlaceholder( $cart_item['data'] ) ) {
			// A runtime line — force its product object to behave as always-buyable.
			$product = $cart_item['data'];
			if ( is_object( $product ) ) {
				if ( method_exists( $product, 'set_stock_status' ) ) {
					$product->set_stock_status( 'instock' );
				}
				if ( method_exists( $product, 'set_manage_stock' ) ) {
					$product->set_manage_stock( false );
				}
				if ( method_exists( $product, 'set_sold_individually' ) ) {
					$product->set_sold_individually( false );
				}
			}
		}

		return $cart_item;
	}

	/** No-op passthrough kept for clarity/future qty tweaks. */
	public function placeholderQtyInput( $html, $cart_item_key, $cart_item ) {
		return $html;
	}

	private function isPlaceholder( $product ): bool {
		return is_object( $product ) && method_exists( $product, 'get_id' )
			&& (int) $product->get_id() === $this->placeholderId();
	}

	/**
	 * Resolve the placeholder product id: Hub setting → Encompass plugin
	 * setting → 1831730.
	 */
	public function placeholderId(): int {
		$id = (int) $this->settings->get( 'placeholder_product_id', 0 );
		if ( $id > 0 ) {
			return $id;
		}

		if ( function_exists( 'encompass_engine' ) ) {
			try {
				$enc = encompass_engine()->service( \EncompassEngine\Config\Settings::class );
				if ( is_object( $enc ) && method_exists( $enc, 'cart_product_id' ) ) {
					$id = (int) $enc->cart_product_id();
				}
			} catch ( \Throwable $e ) {
				$id = 0;
			}
		}

		return $id > 0 ? $id : 1831730;
	}

	/**
	 * Standard (form POST) handler — redirects to the cart.
	 */
	public function handle(): void {
		$added = $this->addFromRequest();

		$redirect = $added && function_exists( 'wc_get_cart_url' ) ? wc_get_cart_url() : home_url( '/' );
		if ( ! $added && isset( $_POST[ CatalogLine::FORM_FIELD ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked in addFromRequest()
			// Catalogue product page: go back to it and say why nothing was added.
			if ( function_exists( 'wc_add_notice' ) ) {
				wc_add_notice( __( 'Sorry, this item could not be added to your cart.', 'supplier-hub' ), 'error' );
			}
			$back     = wp_get_referer();
			$redirect = $back ? $back : home_url( '/' );
		}
		wp_safe_redirect( $redirect );
		exit;
	}

	/**
	 * AJAX handler (FBT multi-add) — returns JSON, no redirect.
	 */
	public function handleAjax(): void {
		$added = $this->addFromRequest();
		wp_send_json( array( 'added' => $added ) );
	}

	/**
	 * Add one runtime line to the WC cart from the current request.
	 *
	 * @return bool True when a line was added.
	 */
	private function addFromRequest(): bool {
		if ( ! check_ajax_referer( self::ACTION, '_wpnonce', false ) && ! check_admin_referer( self::ACTION ) ) {
			return false;
		}

		if ( ! $this->ensureCart() ) {
			$this->logger->warning( 'Unified cart: WC cart unavailable' );
			return false;
		}

		$req = wp_unslash( $_POST ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

		// mSupply part from the MSCE catalogue (no WooCommerce product): the form posts only the part id
		// and quantity; identity and price are rebuilt server-side from the catalogue.
		if ( isset( $req[ CatalogLine::FORM_FIELD ] ) ) {
			$data = $this->catalog()->cartData( (int) $req[ CatalogLine::FORM_FIELD ] );
			if ( null === $data ) {
				$this->logger->warning( 'Unified cart: catalogue part not found / no price', array( 'part' => $req[ CatalogLine::FORM_FIELD ] ) );
				return false;
			}
			$qty = isset( $req['quantity'] ) ? max( 1, (int) $req['quantity'] ) : 1;

			return $this->addToWcCart( $qty, $data, (string) ( $data[ CatalogLine::KEY ]['sku'] ?? '' ) );
		}

		$part_number = isset( $req['product_id'] ) ? sanitize_text_field( (string) $req['product_id'] ) : '';
		$title       = isset( $req['title'] ) ? sanitize_text_field( (string) $req['title'] ) : '';
		$price       = isset( $req['price'] ) ? (float) $req['price'] : 0.0;
		$image       = isset( $req['image'] ) ? esc_url_raw( (string) $req['image'] ) : '';
		$qty         = isset( $req['quantity'] ) ? max( 1, (int) $req['quantity'] ) : 1;
		$base_pn     = isset( $req['basePN'] ) ? sanitize_text_field( (string) $req['basePN'] ) : '';
		$mfg_code    = isset( $req['mfgCode'] ) ? sanitize_text_field( (string) $req['mfgCode'] ) : '';
		$description = isset( $req['description'] ) ? sanitize_text_field( (string) $req['description'] ) : '';
		$mfgname     = isset( $req['mfgname'] ) ? sanitize_text_field( (string) $req['mfgname'] ) : '';

		// Symptom "id|description".
		$symptom_id = '';
		$symptom    = '';
		if ( ! empty( $req['symptom'] ) ) {
			$parts      = explode( '|', sanitize_text_field( (string) $req['symptom'] ) );
			$symptom_id = $parts[0] ?? '';
			$symptom    = trim( $parts[1] ?? '' );
		}

		if ( '' === $part_number || '' === $title ) {
			$this->logger->warning( 'Unified cart: missing part/title', array( 'part' => $part_number ) );
			return false;
		}

		// A card that does not carry the part image (search / list cards) would leave the mini-cart, cart and checkout
		// with the placeholder picture: look the image up once, here, and keep it on the line.
		$image = $this->encompassImage( $image, $base_pn, $mfg_code, $part_number );

		$cart_item_data = array(
			// Display + identity data consumed by CartLineRenderer / order line.
			'shub_name'        => $title,
			'shub_price'       => $price,
			'shub_image'       => $image,
			'shub_description' => $description,
			'shub_symptom'     => $symptom,
			'shub_symptom_id'  => $symptom_id,
			'custom_meta'      => array(
				'product_id' => $part_number,
				'title'      => $title,
				'price'      => $price,
				'image'      => $image,
				'basePN'     => $base_pn,
				'mfgCode'    => $mfg_code,
				'description'=> $description,
				'mfgname'    => $mfgname,
				'symptom'    => $symptom,
				'symptom_id' => $symptom_id,
			),
			// Distinct lines per part/symptom merge naturally.
			'shub_unique'      => md5( $part_number . '_' . $base_pn . '_' . $symptom_id ),
		);

		// Stamp the supplier flag at add time (Encompass for runtime parts).
		$cart_item_data = SupplierFlag::stampCartItem( $cart_item_data, SupplierKey::ENCOMPASS );

		// Each runtime part is a distinct cart line even though they all share the
		// placeholder product id — guarantee a unique cart-item key so a second
		// Encompass part (or adding when the cart already has items) is never
		// treated as a duplicate/merge of an existing line.
		if ( empty( $cart_item_data['unique_key'] ) ) {
			$cart_item_data['unique_key'] = $cart_item_data['shub_unique'];
		}

		return $this->addToWcCart( $qty, $cart_item_data, $part_number );
	}

	/**
	 * The part image for an Encompass line: the posted one when it is a real picture, otherwise the one from the
	 * supplier's (cached) part record. Never fails the add: on any problem the posted value is kept.
	 */
	private function encompassImage( string $posted, string $basePN, string $mfgCode, string $partNumber ): string {
		$isReal = static fn ( string $u ): bool => '' !== $u && false === stripos( $u, 'no_picture' );
		if ( $isReal( $posted ) || '' === $mfgCode || '' === $partNumber ) {
			return $posted;
		}

		/**
		 * Let a site or test supply the image without calling the supplier.
		 *
		 * @param string|null $image    Image URL, or null to use the Encompass lookup.
		 * @param string      $basePN
		 * @param string      $mfgCode
		 * @param string      $partNumber
		 */
		$found = apply_filters( 'supplier_hub_cart_encompass_image', null, $basePN, $mfgCode, $partNumber );
		if ( null === $found ) {
			try {
				$adapter = new \SupplierHub\Suppliers\EncompassAdapter( $this->logger );
				$product = $adapter->getProduct( \SupplierHub\Contracts\Dto\ProductRef::forEncompass( $basePN, $mfgCode, $partNumber ) );
				$found   = $product ? (string) ( $product->imageUrl ?? '' ) : '';
			} catch ( \Throwable $e ) {
				$this->logger->warning( 'Unified cart: image lookup failed', array( 'part' => $partNumber, 'err' => $e->getMessage() ) );
				$found = '';
			}
		}
		$found = esc_url_raw( (string) $found );

		return $isReal( $found ) ? $found : $posted;
	}
	/**
	 * Add one line (placeholder product + the given cart-item data) to the WC cart.
	 *
	 * @param array<string,mixed> $cart_item_data
	 */
	private function addToWcCart( int $qty, array $cart_item_data, string $part_number ): bool {
		$placeholder = $this->placeholderId();
		if ( $placeholder <= 0 || ! function_exists( 'wc_get_product' ) || ! wc_get_product( $placeholder ) ) {
			$this->logger->error( 'Unified cart: placeholder product missing', array( 'id' => $placeholder ) );
			return false;
		}

		// The placeholder is a stand-in, not a real inventory item. Bypass WC's
		// stock / sold-individually / purchasable validation for it so adds never
		// fail based on the placeholder's own product config or cart state.
		$this->relaxPlaceholderValidation( $placeholder );

		$count_before = WC()->cart->get_cart_contents_count();
		$key          = WC()->cart->add_to_cart( $placeholder, $qty, 0, array(), $cart_item_data );
		$count_after  = WC()->cart->get_cart_contents_count();

		$this->restorePlaceholderValidation();

		$ok = false !== $key && '' !== (string) $key;

		// Diagnostic: record exactly what happened so we can see WHY a 2nd
		// Encompass line fails to appear (merge vs reject vs removed).
		$this->logger->info(
			'Unified cart add',
			array(
				'part'         => $part_number,
				'placeholder'  => $placeholder,
				'unique_key'   => $cart_item_data['unique_key'] ?? '',
				'add_returned' => $ok ? (string) $key : 'FALSE',
				'count_before' => $count_before,
				'count_after'  => $count_after,
				'lines_after'  => count( WC()->cart->get_cart() ),
			)
		);

		return $ok;
	}

	/** @var array<int,callable> */
	private array $relaxHooks = array();

	/**
	 * Temporarily force the placeholder product to validate as purchasable +
	 * in-stock during add_to_cart, and skip WC's "already in cart" / stock
	 * quantity checks for it.
	 */
	private function relaxPlaceholderValidation( int $placeholder ): void {
		$this->relaxHooks = array(
			'woocommerce_add_to_cart_validation' => static function ( $passed, $product_id ) use ( $placeholder ) {
				return ( (int) $product_id === $placeholder ) ? true : $passed;
			},
			'woocommerce_is_purchasable'         => static function ( $purchasable, $product ) use ( $placeholder ) {
				return ( is_object( $product ) && (int) $product->get_id() === $placeholder ) ? true : $purchasable;
			},
			'woocommerce_product_is_in_stock'    => static function ( $in_stock, $product = null ) use ( $placeholder ) {
				return ( is_object( $product ) && (int) $product->get_id() === $placeholder ) ? true : $in_stock;
			},
			'woocommerce_product_sold_individually' => static function ( $sold, $product = null ) use ( $placeholder ) {
				return ( is_object( $product ) && (int) $product->get_id() === $placeholder ) ? false : $sold;
			},
		);

		add_filter( 'woocommerce_add_to_cart_validation', $this->relaxHooks['woocommerce_add_to_cart_validation'], 99, 2 );
		add_filter( 'woocommerce_is_purchasable', $this->relaxHooks['woocommerce_is_purchasable'], 99, 2 );
		add_filter( 'woocommerce_product_is_in_stock', $this->relaxHooks['woocommerce_product_is_in_stock'], 99, 2 );
		add_filter( 'woocommerce_product_sold_individually', $this->relaxHooks['woocommerce_product_sold_individually'], 99, 2 );
	}

	private function restorePlaceholderValidation(): void {
		foreach ( $this->relaxHooks as $hook => $cb ) {
			remove_filter( $hook, $cb, 99 );
		}
		$this->relaxHooks = array();
	}

	private function ensureCart(): bool {
		if ( function_exists( 'wc_load_cart' ) && ( ! function_exists( 'WC' ) || null === WC()->cart ) ) {
			wc_load_cart();
		}

		return function_exists( 'WC' ) && null !== WC()->cart;
	}
}
