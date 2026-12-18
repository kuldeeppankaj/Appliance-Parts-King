<?php
/**
 * Catalogue storefront: product page.
 *
 * PRESENTATION ONLY. Prints the display-ready $view built by MSCE\Storefront\ProductPage.
 * Copy to your theme as  msce/product.php  to customise. Markup and class names follow the
 * theme's single-product page (product meta under the title, price, stock, delivery box,
 * tabs, related products) so the existing CSS applies.
 *
 * Extension points (the cart module and the Supplier Hub hook in here):
 *   do_action( 'msce_catalog_pdp_location', $sku, $make, $base_pn )   delivery-location box
 *   do_action( 'msce_catalog_pdp_cart', $view )                        add-to-cart form
 *
 * @package MSCE
 */

defined( 'ABSPATH' ) || exit;

$view = isset( $GLOBALS['msce_view'] ) && is_array( $GLOBALS['msce_view'] ) ? $GLOBALS['msce_view'] : array();
if ( ! $view ) {
	return;
}
$option = static function ( $name, $default ) {
	return function_exists( 'techone_get_option' ) ? techone_get_option( $name, $default ) : $default;
};
$style   = (string) $option( 'shop_product_style', 'style-01' );
$columns = max( 1, (int) $option( 'product_loop_columns', 3 ) );
$weight_unit = function_exists( 'get_option' ) ? (string) get_option( 'woocommerce_weight_unit', '' ) : '';

get_header( 'shop' );
?>
<div id="content" class="container site-content sidebar-full product-page product-page-standard msce-storefront msce-storefront-product">

	<nav class="woocommerce-breadcrumb">
		<?php
		foreach ( $view['breadcrumbs'] as $crumb ) {
			echo '<a href="' . esc_url( $crumb[1] ) . '">' . esc_html( $crumb[0] ) . '</a><span class="delimiter"></span>';
		}
		echo esc_html( $view['title'] );
		?>
	</nav>

	<div id="primary" class="content-area">
		<main id="main" class="site-main">

			<div id="product-<?php echo (int) $view['id']; ?>" class="product type-product status-publish <?php echo $view['in_stock'] ? 'instock' : 'outofstock'; ?> purchasable product-type-simple">
				<div class="single-product-site">
					<div class="single-product-wrapper">

						<div class="woocommerce-product-gallery woocommerce-product-gallery--with-images images">
							<figure class="woocommerce-product-gallery__wrapper">
								<div class="woocommerce-product-gallery__image">
									<?php if ( '' !== $view['image'] ) : ?>
										<img class="wp-post-image attachment-woocommerce_single" src="<?php echo esc_url( $view['image'] ); ?>" alt="<?php echo esc_attr( $view['title'] ); ?>">
									<?php endif; ?>
								</div>
							</figure>
						</div>

						<div class="summary entry-summary">
							<h1 class="product_title entry-title"><?php echo esc_html( $view['title'] ); ?></h1>

							<div class="custom-product-meta">
								<?php if ( '' !== $view['sku'] ) : ?>
									<p><strong><?php esc_html_e( 'Part Number:', 'woocommerce' ); ?></strong> <?php echo esc_html( $view['sku'] ); ?></p>
								<?php endif; ?>
								<?php if ( ! empty( $view['categories'] ) ) : ?>
									<p><strong><?php esc_html_e( 'Categories:', 'woocommerce' ); ?></strong>
										<?php
										$links = array();
										foreach ( $view['categories'] as $cat ) {
											$links[] = '<a href="' . esc_url( $cat['url'] ) . '" rel="tag">' . esc_html( $cat['name'] ) . '</a>';
										}
										echo wp_kses_post( implode( ', ', $links ) );
										?>
									</p>
								<?php endif; ?>
								<?php if ( ! empty( $view['brand'] ) ) : ?>
									<div class="product-brand-row">
										<strong class="brand-label"><?php esc_html_e( 'Brands:', 'woocommerce' ); ?></strong>
										<a href="<?php echo esc_url( $view['brand']['url'] ); ?>" class="brand-link">
											<?php if ( '' !== $view['brand']['logo'] ) : ?>
												<img src="<?php echo esc_url( $view['brand']['logo'] ); ?>" alt="<?php echo esc_attr( $view['brand']['name'] ); ?>">
											<?php else : ?>
												<?php echo esc_html( $view['brand']['name'] ); ?>
											<?php endif; ?>
										</a>
									</div>
								<?php endif; ?>
							</div>

							<?php if ( class_exists( 'MSCE\Inventory\InventoryValidator' ) && \MSCE\Inventory\InventoryValidator::is_enabled() && class_exists( 'MSCE\Inventory\ProductPageDisplay' ) ) {
								( new \MSCE\Inventory\ProductPageDisplay() )->render_for( $view['sku'], $view['make'], $view['entry'] );
							} ?>

							<?php if ( '' !== $view['price_html'] ) : ?>
								<?php echo wp_kses_post( $view['price_html'] ); ?>
							<?php endif; ?>

							<?php do_action( 'msce_catalog_pdp_location', $view['sku'], $view['make'], '' ); ?>

							<?php do_action( 'msce_catalog_pdp_cart', $view ); ?>

							<?php if ( class_exists( 'MSCE\Inventory\ProductPageDisplay' ) ) { ( new \MSCE\Inventory\ProductPageDisplay() )->render_ships_via(); } ?>
						</div>
					</div>

					<div class="woocommerce-tabs wc-tabs-wrapper">
						<ul class="tabs wc-tabs" role="tablist">
							<li class="description_tab active" role="presentation"><a href="#tab-description" role="tab"><?php esc_html_e( 'Description', 'woocommerce' ); ?></a></li>
							<?php if ( $view['weight'] || '' !== $view['dimensions'] ) : ?>
								<li class="additional_information_tab" role="presentation"><a href="#tab-additional_information" role="tab"><?php esc_html_e( 'Additional information', 'woocommerce' ); ?></a></li>
							<?php endif; ?>
							<?php if ( ! empty( $view['brand'] ) ) : ?>
								<li class="brands_tab" role="presentation"><a href="#tab-brands" role="tab"><?php esc_html_e( 'Brands', 'woocommerce' ); ?> (1)</a></li>
							<?php endif; ?>
						</ul>
						<div class="woocommerce-Tabs-panel woocommerce-Tabs-panel--description panel entry-content wc-tab" id="tab-description" role="tabpanel">
							<?php echo wp_kses_post( nl2br( esc_html( $view['description'] ) ) ); ?>
						</div>
						<?php if ( $view['weight'] || '' !== $view['dimensions'] ) : ?>
							<div class="woocommerce-Tabs-panel woocommerce-Tabs-panel--additional_information panel entry-content wc-tab" id="tab-additional_information" role="tabpanel">
								<div class="product-metrics-grid">
									<?php if ( $view['weight'] ) : ?>
										<div class="metric-item">
											<span class="metric-label"><?php esc_html_e( 'Weight', 'woocommerce' ); ?></span>
											<span class="metric-value"><?php echo esc_html( rtrim( rtrim( number_format( $view['weight'], 2, '.', '' ), '0' ), '.' ) . ( '' !== $weight_unit ? ' ' . $weight_unit : '' ) ); ?></span>
										</div>
									<?php endif; ?>
									<?php if ( '' !== $view['dimensions'] ) : ?>
										<div class="metric-item">
											<span class="metric-label"><?php esc_html_e( 'Dimensions', 'woocommerce' ); ?></span>
											<span class="metric-value"><?php echo esc_html( $view['dimensions'] ); ?></span>
										</div>
									<?php endif; ?>
								</div>
							</div>
						<?php endif; ?>
						<?php if ( ! empty( $view['brand'] ) ) : ?>
							<div class="woocommerce-Tabs-panel woocommerce-Tabs-panel--brands panel entry-content wc-tab" id="tab-brands" role="tabpanel">
								<table class="msce-brand-table">
									<tbody>
										<tr>
											<td class="msce-brand-logo-cell">
												<a href="<?php echo esc_url( $view['brand']['url'] ); ?>">
													<?php if ( '' !== $view['brand']['logo'] ) : ?>
														<img src="<?php echo esc_url( $view['brand']['logo'] ); ?>" alt="<?php echo esc_attr( $view['brand']['name'] ); ?>" loading="lazy">
													<?php endif; ?>
												</a>
											</td>
											<td><a href="<?php echo esc_url( $view['brand']['url'] ); ?>"><?php echo esc_html( $view['brand']['name'] ); ?></a></td>
										</tr>
									</tbody>
								</table>
							</div>
						<?php endif; ?>
					</div>
					<script>
					(function () {
						var w = document.querySelector('.msce-storefront-product .wc-tabs-wrapper');
						if (!w) { return; }
						var tabs = w.querySelectorAll('.wc-tabs li'), panels = w.querySelectorAll('.wc-tab');
						function show(id) {
							for (var i = 0; i < panels.length; i++) { panels[i].style.display = ('#' + panels[i].id === id) ? '' : 'none'; }
							for (var j = 0; j < tabs.length; j++) { var a = tabs[j].querySelector('a'); tabs[j].className = tabs[j].className.replace(/\bactive\b/, '').trim() + (a && a.getAttribute('href') === id ? ' active' : ''); }
						}
						for (var k = 0; k < tabs.length; k++) { tabs[k].addEventListener('click', function (e) { var a = this.querySelector('a'); if (a) { e.preventDefault(); show(a.getAttribute('href')); } }); }
						show('#tab-description');
					})();
					</script>
				</div>
			</div>

			<?php
			if ( ! empty( $view['related'] ) ) :
				// Same slider the theme uses for related products (4 per row on desktop, arrows in the heading bar).
				$slider    = function_exists( 'techone_generate_carousel_products' ) ? techone_generate_carousel_products( 'woo_related' ) : array();
				$is_slider = ! empty( $slider );
				$section   = $is_slider
					? array( 'related', 'products', 'ovic-products', $slider['style'], $slider['class_added'] )
					: array( 'related', 'products', 'ovic-products', $style );
				?>
				<section class="<?php echo esc_attr( implode( ' ', $section ) ); ?>">
					<div class="ovic-heading style-01">
						<h2 class="title"><?php echo esc_html( $is_slider && ! empty( $slider['title'] ) ? $slider['title'] : __( 'Related Products', 'techone' ) ); ?></h2>
					</div>
					<?php if ( $is_slider ) : ?>
						<ul class="owl-slick products product-list-owl equal-container better-height nav-02" <?php echo esc_attr( $slider['carousel'] ); ?> style="<?php echo esc_attr( $slider['style_css'] ); ?>">
					<?php else : ?>
						<ul class="products shop-page response-content columns-4 ovic-products <?php echo esc_attr( $style ); ?>">
					<?php endif; ?>
						<?php
						foreach ( $view['related'] as $c ) {
							include __DIR__ . '/card.php';
						}
						?>
					</ul>
				</section>
			<?php endif; ?>

		</main>
	</div>
</div>
<?php
get_footer( 'shop' );
