<?php
/**
 * Supplier Hub — assembly parts sub-view (rendered into the exploded view via REST).
 *
 * PRESENTATION ONLY / PARTIAL. Injected into the exploded-view page over REST,
 * so it has NO get_header()/get_footer() wrappers. Loaded by the Supplier Hub
 * plugin, which passes a display-ready $hub_data array of already-resolved
 * parts. This view calls no supplier APIs and degrades gracefully when empty.
 *
 * Expected $hub_data:
 *   parts   : array of [ product_url, sku, tag, price, image, title ]
 *   brand   : manufacturer/brand code (kept for context; not printed directly)
 *
 * The data-tag / data-sku hotspot attributes must stay — the exploded view's
 * Leaflet hotspot click handler matches on them.
 *
 * @package TechOneChildUnified
 */

defined( 'ABSPATH' ) || exit;

/** @var array $hub_data */
$hub_data = isset( $hub_data ) && is_array( $hub_data ) ? $hub_data : array();

$parts = $hub_data['parts'] ?? array();
$brand = $hub_data['brand'] ?? '';
?>
<input type="text" id="product-search" placeholder="Search by SKU/Parts Number or Title">

<div class="widget woocommerce widget_products">
	<ul class="product_list_widget">
		<?php foreach ( $parts as $part ) :
			$sku = $part['sku'] ?? '';
			if ( '' === $sku ) {
				continue;
			}
			$image       = $part['image'] ?? '';
			if ( '' === $image ) {
				continue;
			}
			$price       = $part['price'] ?? '';
			$title       = $part['title'] ?? '';
			$tag         = $part['tag'] ?? '';
			$product_url = $part['product_url'] ?? '#';
			?>
			<li data-sku="<?php echo esc_attr( $sku ); ?>" data-tag="<?php echo esc_attr( $tag ); ?>">
				<img loading="lazy" width="400" height="400" src="<?php echo esc_url( $image ); ?>"
					class="attachment-woocommerce_thumbnail size-woocommerce_thumbnail wp-post-image"
					alt="<?php echo esc_attr( $title ? $title : 'Part Image' ); ?>">
				<span class="product-title"><?php echo esc_html( $title ); ?></span>
				<div class="star-rating-wrap">
					<span class="part-number">Part Number : <?php echo esc_html( $sku ); ?></span>
				</div>
				<?php if ( $price ) : ?>
					<ins>$<?php echo esc_html( (string) $price ); ?></ins>
					<a href="<?php echo esc_url( $product_url ); ?>" class="part-link">
						<button type="button" class="btn btn-dark">More Info</button>
					</a>
				<?php endif; ?>
			</li>
			<?php
		endforeach; ?>
	</ul>
</div>
<div class="woocommerce-pagination pagination-nav type-pagination">
	<ul class="page-numbers" id="page-numbers"></ul>
</div>
<p class="woocommerce-result-count-custom" id="results-info-custom"></p>
