<?php
/**
 * Catalogue storefront: shop / category / brand listing.
 *
 * PRESENTATION ONLY. Prints the display-ready $view built by MSCE\Storefront\Page; it never
 * queries anything itself. Copy this file to your theme as  msce/archive.php  to customise it.
 *
 * Layout: sort + per-page dropdowns (theme toolbar), a Filter box, then a 5-per-row card grid
 * (the same cards as the unified search results) and numbered pagination.
 *
 * @package MSCE
 * @var array $view
 */

defined( 'ABSPATH' ) || exit;

$view = isset( $GLOBALS['msce_view'] ) && is_array( $GLOBALS['msce_view'] ) ? $GLOBALS['msce_view'] : array();
if ( ! $view ) {
	return;
}

$option  = static function ( $name, $default ) {
	return function_exists( 'techone_get_option' ) ? techone_get_option( $name, $default ) : $default;
};
$columns = max( 1, (int) $option( 'product_loop_columns', 3 ) ); // sub-category tiles only.

// Keep the active listing options (sort, per page) on every link.
$keep = array();
foreach ( array( 'orderby', 'product_per_page' ) as $k ) {
	if ( isset( $_GET[ $k ] ) && '' !== $_GET[ $k ] ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$keep[ $k ] = sanitize_text_field( wp_unslash( $_GET[ $k ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	}
}
$per_options = isset( $view['per_page_options'] ) ? (array) $view['per_page_options'] : array( 12, 18, 21, 24 );

get_header( 'shop' );
?>
<div id="content" class="container site-content sidebar-full shop-page msce-storefront msce-storefront-<?php echo esc_attr( $view['kind'] ); ?>">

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

			<h1 class="page-title entry-title"><span><?php echo esc_html( $view['title'] ); ?></span></h1>
			<?php if ( '' !== $view['logo'] ) : ?>
				<div class="msce-brand-logo"><img src="<?php echo esc_url( $view['logo'] ); ?>" alt="<?php echo esc_attr( $view['title'] ); ?>" loading="lazy"></div>
			<?php endif; ?>

			<?php if ( ! empty( $view['subcategories'] ) ) : ?>
				<ul class="shop-page columns-<?php echo (int) $columns; ?> msce-subcategories">
					<?php foreach ( $view['subcategories'] as $sub ) : ?>
						<li class="product-category product">
							<a href="<?php echo esc_url( $sub['url'] ); ?>">
								<h2 class="woocommerce-loop-category__title"><?php echo esc_html( $sub['name'] ); ?> <mark class="count">(<?php echo (int) $sub['count']; ?>)</mark></h2>
							</a>
						</li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>

			<?php if ( $view['total'] > 0 ) : ?>
				<div class="shop-control shop-before-control">
					<div class="display-sort-by">
						<form class="woocommerce-ordering" method="get" action="<?php echo esc_url( $view['base_url'] ); ?>">
							<select name="orderby" class="orderby" aria-label="<?php esc_attr_e( 'Shop order', 'woocommerce' ); ?>" onchange="this.form.submit()">
								<?php foreach ( $view['sort_options'] as $value => $label ) : ?>
									<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $view['orderby'], $value ); ?>><?php echo esc_html( $label ); ?></option>
								<?php endforeach; ?>
							</select>
							<?php if ( isset( $keep['product_per_page'] ) ) : ?><input type="hidden" name="product_per_page" value="<?php echo esc_attr( $keep['product_per_page'] ); ?>"><?php endif; ?>
						</form>
					</div>
					<div class="display-per-page">
						<form class="per-page-form" method="get" action="<?php echo esc_url( $view['base_url'] ); ?>">
							<select name="product_per_page" class="option-perpage" aria-label="<?php esc_attr_e( 'Products per page', 'msupply-commerce-engine' ); ?>" onchange="this.form.submit()">
								<?php foreach ( $per_options as $n ) : ?>
									<option value="<?php echo (int) $n; ?>" <?php selected( (int) $view['per_page'], (int) $n ); ?>><?php echo esc_html( zeroise( (int) $n, 2 ) . ' ' . __( 'Per Page', 'msupply-commerce-engine' ) ); ?></option>
								<?php endforeach; ?>
							</select>
							<?php if ( isset( $keep['orderby'] ) ) : ?><input type="hidden" name="orderby" value="<?php echo esc_attr( $keep['orderby'] ); ?>"><?php endif; ?>
						</form>
					</div>
				</div>

				<p class="woocommerce-result-count"><?php echo wp_kses_post( \MSCE\Storefront\Page::result_count( $view ) ); ?></p>

				<div class="shub-filterbox">
					<input type="text" class="shub-filter-input" id="msce-filter" placeholder="<?php esc_attr_e( 'Filter', 'msupply-commerce-engine' ); ?>" aria-label="<?php esc_attr_e( 'Filter the products on this page', 'msupply-commerce-engine' ); ?>" autocomplete="off">
					<span class="shub-filter-icon"><i class="fa fa-search"></i></span>
				</div>

				<div class="shub-grid" id="shub-grid">
					<?php
					foreach ( $view['cards'] as $c ) {
						include __DIR__ . '/card-listing.php';
					}
					?>
				</div>
				<div class="shub-noresults" style="display:none;"><?php esc_html_e( 'No results match your filter.', 'msupply-commerce-engine' ); ?></div>

				<?php
				$pages = (int) $view['pages'];
				$cur   = max( 1, (int) $view['page'] );
				if ( $pages > 1 ) :
					$link  = static function ( $p ) use ( $view, $keep ) {
						return esc_url( \MSCE\Storefront\Urls::paged( $view['base_url'], $p, $keep ) );
					};
					?>
					<nav class="shub-pagination" aria-label="<?php esc_attr_e( 'Pagination', 'msupply-commerce-engine' ); ?>">
						<?php if ( $cur > 1 ) : ?>
							<a class="shub-page" href="<?php echo $link( $cur - 1 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>" rel="prev">&lsaquo; <?php esc_html_e( 'Prev', 'msupply-commerce-engine' ); ?></a>
						<?php else : ?>
							<span class="shub-page is-disabled">&lsaquo; <?php esc_html_e( 'Prev', 'msupply-commerce-engine' ); ?></span>
						<?php endif; ?>

						<?php foreach ( \MSCE\Storefront\Page::pagination_items( $cur, $pages ) as $it ) : ?>
							<?php if ( 'current' === $it['type'] ) : ?>
								<span class="shub-page active" aria-current="page"><?php echo (int) $it['n']; ?></span>
							<?php elseif ( 'dots' === $it['type'] ) : ?>
								<span class="shub-page shub-dots">&hellip;</span>
							<?php else : ?>
								<a class="shub-page" href="<?php echo $link( $it['n'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>"><?php echo (int) $it['n']; ?></a>
							<?php endif; ?>
						<?php endforeach; ?>

						<?php if ( $cur < $pages ) : ?>
							<a class="shub-page" href="<?php echo $link( $cur + 1 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>" rel="next"><?php esc_html_e( 'Next', 'msupply-commerce-engine' ); ?> &rsaquo;</a>
						<?php else : ?>
							<span class="shub-page is-disabled"><?php esc_html_e( 'Next', 'msupply-commerce-engine' ); ?> &rsaquo;</span>
						<?php endif; ?>
					</nav>
				<?php endif; ?>

				<script>
				(function () {
					var input = document.getElementById('msce-filter');
					var grid = document.getElementById('shub-grid');
					if (!input || !grid) { return; }
					var cards = Array.prototype.slice.call(grid.querySelectorAll('.shub-card'));
					var none = document.querySelector('.msce-storefront .shub-noresults');
					var timer;
					input.addEventListener('input', function () {
						clearTimeout(timer);
						timer = setTimeout(function () {
							var q = input.value.trim().toLowerCase(), shown = 0;
							cards.forEach(function (c) {
								var hit = q === '' || (c.getAttribute('data-search') || '').indexOf(q) !== -1;
								c.style.display = hit ? '' : 'none';
								if (hit) { shown++; }
							});
							if (none) { none.style.display = shown === 0 ? '' : 'none'; }
						}, 150);
					});
				})();
				</script>
			<?php else : ?>
				<p class="woocommerce-info"><?php esc_html_e( 'No products were found matching your selection.', 'woocommerce' ); ?></p>
			<?php endif; ?>

		</main>
	</div>
</div>
<?php
get_footer( 'shop' );
