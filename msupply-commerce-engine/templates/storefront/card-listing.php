<?php
/**
 * One product card of the shop / category / brand listing.
 *
 * Same markup and classes as the unified search results card (theme: .shub-card), so the
 * shop looks exactly like the search results. Expects $c (card array from
 * MSCE\Storefront\Page::card).
 *
 * @package MSCE
 */

defined( 'ABSPATH' ) || exit;

$brand = (string) ( '' !== $c['make'] ? $c['make'] : $c['brand'] );
$hay   = strtolower( trim( $c['sku'] . ' ' . $brand . ' ' . $c['title'] ) );
?>
<div class="shub-card"
	data-type="part"
	data-product_id="<?php echo (int) $c['id']; ?>"
	data-stock="<?php echo $c['in_stock'] ? '1' : '0'; ?>"
	data-search="<?php echo esc_attr( $hay ); ?>">
	<span class="shub-card-tag"><?php esc_html_e( 'Part', 'msupply-commerce-engine' ); ?></span>
	<a class="shub-card-thumb" href="<?php echo esc_url( $c['url'] ); ?>">
		<?php if ( '' !== $c['image'] ) : ?>
			<img src="<?php echo esc_url( $c['image'] ); ?>" alt="<?php echo esc_attr( $c['sku'] ); ?>" loading="eager" decoding="async" fetchpriority="high">
		<?php endif; ?>
	</a>
	<div class="shub-card-body">
		<?php if ( '' !== $brand ) : ?><div class="shub-card-brand"><?php echo esc_html( $brand ); ?></div><?php endif; ?>
		<div class="shub-card-part"><?php echo esc_html( $c['sku'] ); ?></div>
		<div class="shub-card-desc"><?php echo esc_html( $c['title'] ); ?></div>
	</div>
	<div class="shub-card-stock">
		<?php if ( $c['in_stock'] ) : ?>
			<span class="in-stock"><?php esc_html_e( 'In Stock', 'msupply-commerce-engine' ); ?> <i class="fa fa-check-circle"></i></span>
			<?php if ( null !== $c['price'] ) : ?>
				<div class="shub-card-price">$<?php echo esc_html( number_format( (float) $c['price'], 2 ) ); ?> USD</div>
			<?php endif; ?>
		<?php else : ?>
			<span class="not-stock"><?php esc_html_e( 'Not In Stock', 'msupply-commerce-engine' ); ?></span>
		<?php endif; ?>
	</div>
	<a class="shub-card-btn" href="<?php echo esc_url( $c['url'] ); ?>"><?php esc_html_e( 'View Product', 'msupply-commerce-engine' ); ?></a>
</div>
