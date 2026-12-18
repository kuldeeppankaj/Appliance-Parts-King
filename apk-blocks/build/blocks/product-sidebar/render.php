<?php
/**
 * Server-side render for the APK Product Sidebar block.
 *
 * Rendered by WordPress via the block.json `render` field. The following
 * variables are made available by the block renderer:
 *
 * @var array    $attributes The block attributes.
 * @var string   $content    The block default content (unused for dynamic blocks).
 * @var WP_Block $block      The block instance.
 *
 * @package APK\Blocks
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$apk_attributes = \APK\Helpers\sanitize_attributes( $attributes );

// WooCommerce is required to render products.
if ( ! \APK\Helpers\is_woocommerce_active() ) {
	return;
}

$apk_products = \APK\Helpers\get_products( $apk_attributes );

// Nothing to render: returning an empty string lets ServerSideRender show the
// "empty response" placeholder in the editor and outputs nothing on the front end.
if ( empty( $apk_products ) ) {
	return;
}

$apk_wrapper_attributes = get_block_wrapper_attributes(
	array( 'class' => 'apk-product-sidebar' )
);
?>
<div <?php echo $apk_wrapper_attributes; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>>
	<?php if ( '' !== $apk_attributes['title'] ) : ?>
		<h2 class="apk-product-sidebar__title"><?php echo esc_html( $apk_attributes['title'] ); ?></h2>
	<?php endif; ?>

	<ul class="apk-product-sidebar__list">
		<?php foreach ( $apk_products as $apk_product ) : ?>
			<?php
			$apk_permalink = get_permalink( $apk_product->get_id() );
			$apk_name      = $apk_product->get_name();
			?>
			<li class="apk-product-sidebar__item">
				<?php if ( $apk_attributes['showImage'] ) : ?>
					<a
						class="apk-product-sidebar__image-link"
						href="<?php echo esc_url( $apk_permalink ); ?>"
						aria-label="<?php echo esc_attr( $apk_name ); ?>"
					>
						<?php
						// WC_Product::get_image() returns fully escaped, size-aware markup.
						echo wp_kses_post(
							$apk_product->get_image( $apk_attributes['imageSize'] )
						);
						?>
					</a>
				<?php endif; ?>

				<div class="apk-product-sidebar__details">
					<?php if ( $apk_attributes['showTitle'] ) : ?>
						<a class="apk-product-sidebar__name" href="<?php echo esc_url( $apk_permalink ); ?>">
							<?php echo esc_html( $apk_name ); ?>
						</a>
					<?php endif; ?>

					<?php if ( $apk_attributes['showPrice'] ) : ?>
						<span class="apk-product-sidebar__price">
							<?php echo wp_kses_post( $apk_product->get_price_html() ); ?>
						</span>
					<?php endif; ?>

					<?php if ( $apk_attributes['showAddToCart'] ) : ?>
						<?php echo \APK\Helpers\render_add_to_cart( $apk_product ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
					<?php endif; ?>
				</div>
			</li>
		<?php endforeach; ?>
	</ul>
</div>
<?php
