<?php
/**
 * Encompass — Assembly parts list (rendered into the exploded view via REST).
 *
 * Ported from templates-parts/assembly-parts-view.php. Receives $parts (the
 * assembly's Parts rows) and $brand (manufacturer code) via the TemplateLoader
 * context. Resolves each SKU's full info through PartRepository (cached).
 *
 * Override: copy to {your-theme}/encompass-engine/parts/assembly-parts-view.php
 *
 * @package EncompassEngine
 */

defined( 'ABSPATH' ) || exit;

/** @var array $parts */
/** @var string $brand */
$parts     = isset( $parts ) && is_array( $parts ) ? $parts : array();
$brand     = isset( $brand ) ? (string) $brand : '';
$part_repo = encompass_engine()->service( \EncompassEngine\Repository\PartRepository::class );

// Resolve each unique SKU only once per assembly. Assembly part lists repeat the
// same SKU many times (e.g. one part used at several tag positions); without
// this each duplicate fired its own lookup, multiplying the response time.
$shub_parts_cache = array();
?>
<input type="text" id="product-search" placeholder="Search by SKU/Parts Number or Title">

<div class="widget woocommerce widget_products">
	<ul class="product_list_widget">
		<?php foreach ( $parts as $part ) :
			$sku = $part['Sku'] ?? '';
			if ( '' === $sku ) {
				continue;
			}
			if ( ! array_key_exists( $sku, $shub_parts_cache ) ) {
				$shub_parts_cache[ $sku ] = $part_repo->parts( '', $brand, $sku );
			}
			$products = $shub_parts_cache[ $sku ];
			foreach ( $products as $product ) :
				$productimg = $product->imageUrl();
				if ( empty( $productimg ) ) {
					continue;
				}
				$price      = encompass_engine_markup_price( $product->price() );
				$mfgName    = $product->mfgName();
				$partNumber = preg_replace( '/[^A-Za-z0-9\-]/', '_', $product->partNumber() );
				$basePN     = $product->basePN();
				$mfgCode    = $product->mfgCode();
				$product_url = home_url( '/product/' ) . $mfgName . '/' . $partNumber . '/' . $basePN . '/' . $mfgCode;
				?>
				<li data-sku="<?php echo esc_attr( $sku ); ?>" data-tag="<?php echo esc_attr( $part['Tag'] ?? '' ); ?>">
					<img loading="lazy" width="400" height="400" src="<?php echo esc_url( $productimg ); ?>"
						class="attachment-woocommerce_thumbnail size-woocommerce_thumbnail wp-post-image"
						alt="<?php echo esc_attr( $part['Description'] ?? 'Part Image' ); ?>">
					<span class="product-title"><?php echo esc_html( $part['Description'] ?? '' ); ?></span>
					<div class="star-rating-wrap">
						<span class="part-number">Part Number : <?php echo esc_html( $sku ); ?></span>
					</div>
					<?php if ( $price ) : ?>
						<ins>$<?php echo esc_html( $price ); ?></ins>
						<a href="<?php echo esc_url( $product_url ); ?>" class="part-link">
							<button type="button" class="btn btn-dark">More Info</button>
						</a>
					<?php endif; ?>
				</li>
				<?php
			endforeach;
		endforeach; ?>
	</ul>
</div>
<div class="woocommerce-pagination pagination-nav type-pagination">
	<ul class="page-numbers" id="page-numbers"></ul>
</div>
<p class="woocommerce-result-count-custom" id="results-info-custom"></p>
