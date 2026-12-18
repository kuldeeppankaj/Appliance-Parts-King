<?php
/**
 * One product card (shared by the listing and the related-products block).
 * Expects $c (card array from MSCE\Storefront\Page::card) and $style (theme product style).
 *
 * @package MSCE
 */

defined( 'ABSPATH' ) || exit;
?>
<li data-product_id="<?php echo (int) $c['id']; ?>" class="product-item <?php echo esc_attr( $style ); ?> product type-product status-publish <?php echo $c['in_stock'] ? 'instock' : 'outofstock'; ?> purchasable product-type-simple">
	<div class="product-inner product-<?php echo esc_attr( $style ); ?> cart-tooltip-top">
		<div class="product-thumb">
			<?php if ( ! $c['in_stock'] ) : ?>
				<div class="product-labels"><span class="out-of-stock product-label"><span class="text"><?php esc_html_e( 'NOT IN STOCK', 'msupply-commerce-engine' ); ?></span></span></div>
			<?php endif; ?>
			<div class="thumb-wrapper">
				<a class="thumb-link hover- woocommerce-product-gallery__image" href="<?php echo esc_url( $c['url'] ); ?>">
					<figure class="primary-thumb">
						<?php if ( '' !== $c['image'] ) : ?>
							<img class="wp-post-image attachment-woocommerce_thumbnail" src="<?php echo esc_url( $c['image'] ); ?>" alt="<?php echo esc_attr( $c['title'] ); ?>" loading="lazy">
						<?php endif; ?>
					</figure>
				</a>
			</div>
		</div>
		<div class="product-info equal-elem">
			<h2 class="product-title"><a href="<?php echo esc_url( $c['url'] ); ?>"><?php echo esc_html( $c['title'] ); ?></a></h2>
			<?php echo wp_kses_post( $c['price_html'] ); ?>
		</div>
		<div class="group-button tooltip-wrap tooltip-top">
			<a href="<?php echo esc_url( $c['url'] ); ?>" class="button product_type_simple"><?php esc_html_e( 'View product', 'msupply-commerce-engine' ); ?></a>
		</div>
	</div>
</li>
