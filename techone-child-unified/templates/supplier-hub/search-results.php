<?php
/**
 * Supplier Hub — unified search results (card-grid layout).
 *
 * PRESENTATION ONLY. Loaded by the Supplier Hub plugin's template loader with a
 * display-ready $hub_data array. Client-side filter/sort/tabs/pagination operate
 * over the loaded result set (see assets/js/storefront-search.js).
 *
 * Expected $hub_data:
 *   state, query, parts[], models[], counts{parts,models},
 *   cart_action, cart_nonce_field, home_url
 *
 * @package TechOneChildUnified
 */

defined( 'ABSPATH' ) || exit;

/** @var array $hub_data */
$hub_data = isset( $hub_data ) && is_array( $hub_data ) ? $hub_data : array();

$state    = $hub_data['state'] ?? 'empty';
$query    = (string) ( $hub_data['query'] ?? '' );
$parts    = $hub_data['parts'] ?? array();
$models   = $hub_data['models'] ?? array();
$counts   = $hub_data['counts'] ?? array( 'parts' => count( $parts ), 'models' => count( $models ) );
$home_url = $hub_data['home_url'] ?? home_url( '/' );

$total = ( (int) ( $counts['parts'] ?? 0 ) ) + ( (int) ( $counts['models'] ?? 0 ) );

get_header();
?>
<div id="content" class="container site-content sidebar-full shub-search">
	<?php if ( 'success' === $state ) : ?>

		<div class="shub-search-head">
			<h1 class="shub-search-title"><?php echo esc_html( $total ); ?> Results for "<?php echo esc_html( $query ); ?>"</h1>
			<p class="shub-search-sub">We did not find any exact matches for your search term, but here are some similar results.</p>
		</div>

		<div class="shub-search-toolbar">
			<div class="shub-tabs">
				<a href="#" class="shub-tab active" data-tab="all">All</a>
				<a href="#" class="shub-tab" data-tab="part">Parts</a>
				<a href="#" class="shub-tab" data-tab="model">Models</a>
			</div>

			<div class="shub-controls">
				<label class="shub-control">
					<span class="shub-control-label">Sort By</span>
					<select class="shub-sort">
						<option value="part_asc">Part Number: A to Z</option>
						<option value="part_desc">Part Number: Z to A</option>
						<option value="desc_asc">By Model Number</option>
					</select>
				</label>
			</div>
		</div>

		<div class="shub-filterbox">
			<input type="text" class="shub-filter-input" placeholder="Filter" aria-label="Filter results">
			<span class="shub-filter-icon"><i class="fa fa-search"></i></span>
		</div>

		<div class="shub-grid" id="shub-grid">

			<?php foreach ( $parts as $part ) :
				$pn    = (string) ( $part['partNumber'] ?? '' );
				$brand = (string) ( $part['brand'] ?? '' );
				$desc  = (string) ( $part['description'] ?? '' );
				$stock = ! empty( $part['in_stock'] );
				$hay   = strtolower( trim( $pn . ' ' . $brand . ' ' . $desc ) );
				?>
				<div class="shub-card"
					data-type="part"
					data-brand="<?php echo esc_attr( $brand ); ?>"
					data-part="<?php echo esc_attr( $pn ); ?>"
					data-desc="<?php echo esc_attr( $desc ); ?>"
					data-stock="<?php echo $stock ? '1' : '0'; ?>"
					data-parts="0"
					data-search="<?php echo esc_attr( $hay ); ?>">
					<span class="shub-card-tag">Part</span>
					<a class="shub-card-thumb" href="<?php echo esc_url( $part['product_url'] ?? '#' ); ?>">
						<img src="<?php echo esc_url( $part['partImage'] ?? '' ); ?>" alt="<?php echo esc_attr( $pn ); ?>" loading="lazy">
					</a>
					<div class="shub-card-body">
						<?php if ( '' !== $brand ) : ?><div class="shub-card-brand"><?php echo esc_html( $brand ); ?></div><?php endif; ?>
						<div class="shub-card-part"><?php echo esc_html( $pn ); ?></div>
						<div class="shub-card-desc"><?php echo esc_html( $desc ); ?></div>
					</div>
					<div class="shub-card-stock">
						<?php if ( $stock ) : ?>
							<span class="in-stock">In Stock <i class="fa fa-check-circle"></i></span>
							<?php if ( ! empty( $part['price'] ) ) : ?><div class="shub-card-price">$<?php echo esc_html( (string) $part['price'] ); ?> USD</div><?php endif; ?>
						<?php else : ?>
							<span class="not-stock">Not In Stock</span>
						<?php endif; ?>
					</div>
					<a class="shub-card-btn" href="<?php echo esc_url( $part['product_url'] ?? '#' ); ?>">View Product</a>
				</div>
			<?php endforeach; ?>

			<?php foreach ( $models as $model ) :
				$mn    = (string) ( $model['modelNumber'] ?? '' );
				$mdesc = (string) ( $model['description'] ?? '' );
				$np    = (int) ( $model['num_parts'] ?? 0 );
				$hay   = strtolower( trim( $mn . ' ' . $mdesc ) );
				?>
				<div class="shub-card"
					data-type="model"
					data-brand=""
					data-part="<?php echo esc_attr( $mn ); ?>"
					data-desc="<?php echo esc_attr( $mdesc ); ?>"
					data-stock="1"
					data-parts="<?php echo esc_attr( (string) $np ); ?>"
					data-search="<?php echo esc_attr( $hay ); ?>">
					<span class="shub-card-tag shub-tag-model">Model</span>
					<a class="shub-card-thumb" href="<?php echo esc_url( $model['model_url'] ?? '#' ); ?>">
						<img src="<?php echo esc_url( $model['modelImage'] ?? '' ); ?>" alt="<?php echo esc_attr( $mn ); ?>" loading="lazy">
					</a>
					<div class="shub-card-body">
						<div class="shub-card-part"><?php echo esc_html( $mn ); ?></div>
						<div class="shub-card-desc"><?php echo esc_html( $mdesc ); ?></div>
						<div class="shub-card-meta"><?php echo esc_html( (string) $np ); ?> parts</div>
					</div>
					<a class="shub-card-btn" href="<?php echo esc_url( $model['model_url'] ?? '#' ); ?>">View Model</a>
				</div>
			<?php endforeach; ?>

		</div>

		<div class="shub-noresults" style="display:none;">No results match your filter.</div>
		<div class="shub-pagination" id="shub-pagination"></div>

	<?php elseif ( 'empty' === $state ) : ?>
		<div class="alert alert-warning" style="margin-top:40px;">
			<strong>No Results for "<?php echo esc_html( $query ); ?>":</strong>
			<ul>
				<li>Please double check the search term and ensure it's accurate.</li>
				<li>Go back and <a href="javascript:history.back()">try again</a></li>
			</ul>
		</div>
	<?php else : ?>
		<div id="errorPopup" class="error-popup-overlay">
			<div class="error-popup-box">
				<h3 class="text-warning">⚠ Oops! Something Went Wrong</h3>
				<p>We're unable to load the results right now.</p>
				<a href="<?php echo esc_url( $home_url ); ?>" class="button mt-3">GO BACK TO HOME</a>
			</div>
		</div>
	<?php endif; ?>
</div>
<?php
get_footer();
