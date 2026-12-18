<?php
/**
 * Shared helper functions.
 *
 * @package APK\Blocks
 */

declare( strict_types=1 );

namespace APK\Helpers;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Determine whether WooCommerce is active and loaded.
 *
 * @return bool
 */
function is_woocommerce_active(): bool {
	return class_exists( 'WooCommerce' ) && function_exists( 'wc_get_product' );
}

/**
 * Whitelisted image sizes the block may request.
 *
 * @return array<string,string> Map of size slug => human readable label.
 */
function allowed_image_sizes(): array {
	return array(
		'woocommerce_thumbnail' => __( 'WooCommerce Thumbnail', 'apk-blocks' ),
		'woocommerce_single'    => __( 'WooCommerce Single', 'apk-blocks' ),
		'thumbnail'             => __( 'Thumbnail', 'apk-blocks' ),
		'medium'                => __( 'Medium', 'apk-blocks' ),
		'large'                 => __( 'Large', 'apk-blocks' ),
		'full'                  => __( 'Full', 'apk-blocks' ),
	);
}

/**
 * Whitelisted "order by" values the block may request.
 *
 * @return array<string,string> Map of orderby slug => human readable label.
 */
function allowed_orderby(): array {
	return array(
		'date'       => __( 'Newest', 'apk-blocks' ),
		'title'      => __( 'Title', 'apk-blocks' ),
		'menu_order' => __( 'Menu order', 'apk-blocks' ),
		'price'      => __( 'Price', 'apk-blocks' ),
		'popularity' => __( 'Popularity', 'apk-blocks' ),
		'rating'     => __( 'Average rating', 'apk-blocks' ),
		'rand'       => __( 'Random', 'apk-blocks' ),
	);
}

/**
 * Normalise and sanitise the raw block attributes.
 *
 * @param array<string,mixed> $attributes Raw attributes coming from the block.
 *
 * @return array{
 *     selectionType:string,
 *     productIds:int[],
 *     categories:int[],
 *     numberOfProducts:int,
 *     orderby:string,
 *     order:string,
 *     imageSize:string,
 *     showImage:bool,
 *     showTitle:bool,
 *     showPrice:bool,
 *     showAddToCart:bool,
 *     title:string
 * }
 */
function sanitize_attributes( array $attributes ): array {
	$selection_type = isset( $attributes['selectionType'] ) && 'category' === $attributes['selectionType']
		? 'category'
		: 'manual';

	$product_ids = array();
	if ( ! empty( $attributes['productIds'] ) && is_array( $attributes['productIds'] ) ) {
		$product_ids = array_values( array_filter( array_map( 'absint', $attributes['productIds'] ) ) );
	}

	$categories = array();
	if ( ! empty( $attributes['categories'] ) && is_array( $attributes['categories'] ) ) {
		$categories = array_values( array_filter( array_map( 'absint', $attributes['categories'] ) ) );
	}

	$number = isset( $attributes['numberOfProducts'] ) ? absint( $attributes['numberOfProducts'] ) : 5;
	$number = max( 1, min( 24, $number ) );

	$orderby = isset( $attributes['orderby'] ) && array_key_exists( $attributes['orderby'], allowed_orderby() )
		? (string) $attributes['orderby']
		: 'date';

	$order = isset( $attributes['order'] ) && 'asc' === strtolower( (string) $attributes['order'] )
		? 'asc'
		: 'desc';

	$image_size = isset( $attributes['imageSize'] ) && array_key_exists( $attributes['imageSize'], allowed_image_sizes() )
		? (string) $attributes['imageSize']
		: 'woocommerce_thumbnail';

	return array(
		'selectionType'    => $selection_type,
		'productIds'       => $product_ids,
		'categories'       => $categories,
		'numberOfProducts' => $number,
		'orderby'          => $orderby,
		'order'            => $order,
		'imageSize'        => $image_size,
		'showImage'        => ! isset( $attributes['showImage'] ) || (bool) $attributes['showImage'],
		'showTitle'        => ! isset( $attributes['showTitle'] ) || (bool) $attributes['showTitle'],
		'showPrice'        => ! isset( $attributes['showPrice'] ) || (bool) $attributes['showPrice'],
		'showAddToCart'    => ! isset( $attributes['showAddToCart'] ) || (bool) $attributes['showAddToCart'],
		'title'            => isset( $attributes['title'] ) ? sanitize_text_field( (string) $attributes['title'] ) : '',
	);
}

/**
 * Build the WP_Query arguments for a set of sanitised attributes.
 *
 * @param array<string,mixed> $attributes Sanitised block attributes.
 *
 * @return array<string,mixed>
 */
function build_query_args( array $attributes ): array {
	$args = array(
		'post_type'           => 'product',
		'post_status'         => 'publish',
		'posts_per_page'      => $attributes['numberOfProducts'],
		'ignore_sticky_posts' => true,
		'no_found_rows'       => true,
	);

	// Only surface visible products in catalogue/search contexts.
	$args['tax_query'] = array(); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query

	if ( 'manual' === $attributes['selectionType'] ) {
		if ( empty( $attributes['productIds'] ) ) {
			// No products selected: force an empty result set.
			$args['post__in'] = array( 0 );
		} else {
			$args['post__in'] = $attributes['productIds'];
			$args['orderby']  = 'post__in';
			$args['posts_per_page'] = count( $attributes['productIds'] );
		}

		return $args;
	}

	// Category based selection.
	if ( ! empty( $attributes['categories'] ) ) {
		$args['tax_query'][] = array(
			'taxonomy' => 'product_cat',
			'field'    => 'term_id',
			'terms'    => $attributes['categories'],
		);
	}

	apply_ordering( $args, $attributes );

	return $args;
}

/**
 * Translate the block ordering attributes into WP_Query arguments.
 *
 * @param array<string,mixed> $args       Query args passed by reference.
 * @param array<string,mixed> $attributes Sanitised block attributes.
 *
 * @return void
 */
function apply_ordering( array &$args, array $attributes ): void {
	$orderby = $attributes['orderby'];
	$order   = strtoupper( $attributes['order'] );

	switch ( $orderby ) {
		case 'price':
			$args['orderby']  = 'meta_value_num';
			$args['meta_key'] = '_price'; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			$args['order']    = $order;
			break;

		case 'popularity':
			$args['orderby']  = 'meta_value_num';
			$args['meta_key'] = 'total_sales'; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			$args['order']    = $order;
			break;

		case 'rating':
			$args['orderby']  = 'meta_value_num';
			$args['meta_key'] = '_wc_average_rating'; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			$args['order']    = $order;
			break;

		case 'rand':
			$args['orderby'] = 'rand';
			break;

		case 'menu_order':
			$args['orderby'] = 'menu_order title';
			$args['order']   = $order;
			break;

		case 'title':
			$args['orderby'] = 'title';
			$args['order']   = $order;
			break;

		case 'date':
		default:
			$args['orderby'] = 'date';
			$args['order']   = $order;
			break;
	}
}

/**
 * Fetch the WooCommerce products described by the block attributes.
 *
 * @param array<string,mixed> $attributes Sanitised block attributes.
 *
 * @return \WC_Product[]
 */
function get_products( array $attributes ): array {
	if ( ! is_woocommerce_active() ) {
		return array();
	}

	$query = new \WP_Query( build_query_args( $attributes ) );

	$products = array();

	foreach ( $query->posts as $post ) {
		$product = wc_get_product( $post );

		if ( $product instanceof \WC_Product && $product->is_visible() ) {
			$products[] = $product;
		}
	}

	wp_reset_postdata();

	return $products;
}

/**
 * Build a WooCommerce "Add to cart" button for a product.
 *
 * Mirrors the markup of the WooCommerce loop button (including AJAX support for
 * eligible products) so it behaves consistently with the rest of the store.
 *
 * @param \WC_Product $product The product to render a button for.
 *
 * @return string Fully escaped button HTML.
 */
function render_add_to_cart( \WC_Product $product ): string {
	$supports_ajax = $product->supports( 'ajax_add_to_cart' )
		&& $product->is_purchasable()
		&& $product->is_in_stock();

	$classes = array( 'button', 'apk-product-sidebar__add-to-cart', 'product_type_' . $product->get_type() );

	if ( $supports_ajax ) {
		$classes[] = 'add_to_cart_button';
		$classes[] = 'ajax_add_to_cart';
	}

	$attributes = array(
		'href'              => $product->add_to_cart_url(),
		'data-quantity'     => '1',
		'data-product_id'   => (string) $product->get_id(),
		'data-product_sku'  => $product->get_sku(),
		'class'             => implode( ' ', array_filter( $classes ) ),
		'rel'               => 'nofollow',
		'aria-label'        => $product->add_to_cart_description(),
	);

	$attribute_html = '';
	foreach ( $attributes as $name => $value ) {
		if ( '' === $value || null === $value ) {
			continue;
		}
		$attribute_html .= sprintf( ' %s="%s"', esc_attr( $name ), esc_attr( $value ) );
	}

	return sprintf(
		'<a%1$s>%2$s</a>',
		$attribute_html,
		esc_html( $product->add_to_cart_text() )
	);
}
