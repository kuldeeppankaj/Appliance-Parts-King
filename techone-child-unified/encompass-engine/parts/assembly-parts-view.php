<?php
/**
 * THEME OVERRIDE of Encompass — Assembly parts list (exploded-view right panel).
 *
 * Overrides encompass-engine/templates/parts/assembly-parts-view.php. Re-skins
 * each part as a search-style card (brand, part #, description, image, IN STOCK /
 * price, View Product) and is fully responsive — matching the unified search /
 * model-details card grid.
 *
 * IMPORTANT: the exploded-view page JS (exploded-view-assembly.php + the theme's
 * custom-script.js pagination) depends on these exact hooks, so they are kept:
 *   - #product-search      (filter input)
 *   - ul.product_list_widget
 *   - li[data-sku][data-tag]   (hotspot click matches on data-tag / data-sku)
 *   - #page-numbers, #results-info-custom  (pagination + result count)
 * Only the INNER markup of each <li> is redesigned.
 *
 * @package TechOneChildUnified
 */

defined( 'ABSPATH' ) || exit;

/** @var array $parts */
/** @var string $brand */
$parts     = isset( $parts ) && is_array( $parts ) ? $parts : array();
$brand     = isset( $brand ) ? (string) $brand : '';
$part_repo = encompass_engine()->service( \EncompassEngine\Repository\PartRepository::class );

// Resolve each unique SKU only once per assembly (part lists repeat SKUs).
$shub_parts_cache = array();

// Add-to-cart wiring (Hub UnifiedCartHandler). Same action/nonce the PDP uses.
$shub_cart_action = 'shub_add_to_cart';
$shub_cart_nonce  = function_exists( 'wp_create_nonce' ) ? wp_create_nonce( $shub_cart_action ) : '';
$shub_admin_post  = function_exists( 'admin_url' ) ? admin_url( 'admin-post.php' ) : '';
?>
<input type="text" id="product-search" class="shub-filter-input shub-explode-search" placeholder="Search by SKU / Part Number or Title">

<div class="widget woocommerce widget_products shub-explode-wrap">
	<ul class="product_list_widget shub-grid shub-explode-grid">
		<?php
		// Render ONE row per RAW assembly part (from the API), so the list always
		// matches the assembly the diagram/hotspots refer to. Enrichment (price,
		// stock, image, product URL) is best-effort: if PartRepository can't
		// resolve a SKU, we still show the part from its raw API fields and never
		// drop it. This fixes "not getting exact parts" — the old code skipped any
		// part whose enrichment lacked an image, and duplicated parts whose SKU
		// resolved to multiple products.
		foreach ( $parts as $part ) :
			$sku = (string) ( $part['Sku'] ?? '' );
			if ( '' === $sku ) {
				continue;
			}
			$tag  = (string) ( $part['Tag'] ?? '' );
			$desc = (string) ( $part['Description'] ?? '' );

			if ( ! array_key_exists( $sku, $shub_parts_cache ) ) {
				$shub_parts_cache[ $sku ] = $part_repo->parts( '', $brand, $sku );
			}
			$products = $shub_parts_cache[ $sku ];
			// Prefer the resolved product that actually matches this SKU; else the
			// first resolved product; else nothing (raw-only row).
			$product = null;
			foreach ( (array) $products as $candidate ) {
				if ( is_object( $candidate ) && method_exists( $candidate, 'partNumber' )
					&& strcasecmp( (string) $candidate->partNumber(), $sku ) === 0 ) {
					$product = $candidate;
					break;
				}
			}
			if ( null === $product && ! empty( $products ) ) {
				$product = $products[0];
			}

			// Enriched fields (fall back to raw part data / placeholder image).
			$productimg = ( $product && method_exists( $product, 'imageUrl' ) ) ? (string) $product->imageUrl() : '';
			if ( '' === $productimg ) {
				$productimg = 'https://encompass-11307.kxcdn.com/sharedImages/no_picture_t.jpg';
			}
			$price    = ( $product && method_exists( $product, 'price' ) ) ? encompass_engine_markup_price( $product->price() ) : '';
			$in_stock = ( $product && method_exists( $product, 'isInStock' ) ) ? (bool) $product->isInStock() : false;
			$mfgName  = ( $product && method_exists( $product, 'mfgName' ) ) ? (string) $product->mfgName() : (string) $brand;
			$partNo   = ( $product && method_exists( $product, 'partNumber' ) ) ? (string) $product->partNumber() : $sku;
			$basePN   = ( $product && method_exists( $product, 'basePN' ) ) ? (string) $product->basePN() : '';
			$mfgCode  = ( $product && method_exists( $product, 'mfgCode' ) ) ? (string) $product->mfgCode() : (string) $brand;

			$partSlug    = preg_replace( '/[^A-Za-z0-9\-]/', '_', $partNo );
			$product_url = home_url( '/product/' ) . rawurlencode( $mfgName ) . '/' . $partSlug . '/' . rawurlencode( $basePN ) . '/' . rawurlencode( $mfgCode );
			?>
			<li class="shub-erow" data-sku="<?php echo esc_attr( $sku ); ?>" data-tag="<?php echo esc_attr( $tag ); ?>">
				<a class="shub-erow-thumb" href="<?php echo esc_url( $product_url ); ?>">
					<img loading="lazy" src="<?php echo esc_url( $productimg ); ?>"
						alt="<?php echo esc_attr( $desc ? $desc : $sku ); ?>">
				</a>
				<div class="shub-erow-info">
					<?php if ( '' !== $tag ) : ?><span class="shub-erow-tag">#<?php echo esc_html( $tag ); ?></span><?php endif; ?>
					<a href="<?php echo esc_url( $product_url ); ?>" class="shub-erow-part"><?php echo esc_html( $sku ); ?></a>
					<div class="shub-erow-desc"><?php echo esc_html( $desc ); ?></div>
					<?php if ( $in_stock ) : ?>
						<div class="shub-erow-stock in-stock">In Stock <i class="fa fa-check-circle"></i></div>
					<?php else : ?>
						<div class="shub-erow-stock not-stock">Not In Stock</div>
					<?php endif; ?>
					<?php if ( $price ) : ?><div class="shub-erow-price">$<?php echo esc_html( $price ); ?></div><?php endif; ?>

					<?php if ( $in_stock && $price ) : ?>
						<form class="shub-erow-atc" action="<?php echo esc_url( $shub_admin_post ); ?>" method="post">
							<input type="hidden" name="action" value="<?php echo esc_attr( $shub_cart_action ); ?>">
							<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( $shub_cart_nonce ); ?>">
							<input type="hidden" name="product_id" value="<?php echo esc_attr( $partNo ); ?>">
							<input type="hidden" name="title" value="<?php echo esc_attr( $desc ? $desc : $sku ); ?>">
							<input type="hidden" name="price" value="<?php echo esc_attr( $price ); ?>">
							<input type="hidden" name="image" value="<?php echo esc_url( $productimg ); ?>">
							<input type="hidden" name="basePN" value="<?php echo esc_attr( $basePN ); ?>">
							<input type="hidden" name="mfgCode" value="<?php echo esc_attr( $mfgCode ); ?>">
							<input type="hidden" name="mfgname" value="<?php echo esc_attr( $mfgName ); ?>">
							<input type="hidden" name="description" value="<?php echo esc_attr( $desc ); ?>">
							<input type="hidden" name="quantity" value="1">
							<button type="submit" class="shub-erow-btn shub-erow-btn--cart">Add to Cart</button>
						</form>
					<?php else : ?>
						<a class="shub-erow-btn shub-erow-btn--info part-link" href="<?php echo esc_url( $product_url ); ?>">More Info</a>
					<?php endif; ?>
				</div>
			</li>
			<?php
		endforeach; ?>
	</ul>
</div>
<div class="woocommerce-pagination pagination-nav type-pagination">
	<ul class="page-numbers" id="page-numbers"></ul>
</div>
<p class="woocommerce-result-count-custom" id="results-info-custom"></p>
