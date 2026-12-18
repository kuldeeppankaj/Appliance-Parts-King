<?php
/**
 * Supplier Hub — runtime model detail view.
 *
 * PRESENTATION ONLY. Loaded by the Supplier Hub plugin's template loader,
 * which passes a display-ready $hub_data array. This view calls no supplier
 * APIs and degrades gracefully when $hub_data is empty.
 *
 * The original supplier flow had two success shapes:
 *   - a parts list (errorCode 100), and
 *   - a variation chooser (errorCode -206) when a model has multiple versions.
 * Those map to state 'success' (with parts[]) and 'variations' (with variations[]).
 *
 * Expected $hub_data:
 *   state              : 'success' | 'variations' | 'empty' | 'error'
 *   model              : [ modelNumber, description, image, brand_img,
 *                        variation_image ]
 *   parts              : array of [ product_url, partNumber, image, description,
 *                        in_stock(bool), price, cart_fields{} ]
 *   variations         : array of [ url, label ]
 *   exploded_url       : URL for the interactive exploded view (empty to hide)
 *   back_url           : fallback URL for the empty/error state
 *
 * Note: parts[] carries in_stock/price/cart_fields so the Hub can later add an
 * inline "Add to Cart" affordance; the current markup mirrors the original
 * (part number + description) and ignores those keys until that feature lands.
 *
 * @package TechOneChildUnified
 */

defined( 'ABSPATH' ) || exit;

/** @var array $hub_data */
$hub_data = isset( $hub_data ) && is_array( $hub_data ) ? $hub_data : array();

$state        = $hub_data['state'] ?? 'empty';
$model        = $hub_data['model'] ?? array();
$parts        = $hub_data['parts'] ?? array();
$variations   = $hub_data['variations'] ?? array();
$exploded_url = $hub_data['exploded_url'] ?? '';
$back_url     = $hub_data['back_url'] ?? home_url( '/' );

$model_number    = $model['modelNumber'] ?? '';
$manufacturer    = $model['manufacturer'] ?? '';
$description      = $model['description'] ?? '';
$image_url       = $model['image'] ?? '';
$brand_img       = $model['brand_img'] ?? '';
$variation_image = $model['variation_image'] ?? '';

get_header();

if ( 'success' === $state ) :
	?>
	<div id="content" class="container site-content sidebar-full">
		<div class="mt-5">
			<div class="row">
				<div class="col-md-4 text-center">
					<img src="<?php echo esc_url( $image_url ); ?>" alt="Model Image" class="img-fluid rounded shadow">
				</div>
				<div class="col-md-2 text-center"></div>
				<div class="col-md-6 model-detail-col">
					<div class="product-details">
						<h6><strong>Manufacturer</strong></h6>
						<?php if ( ! empty( $brand_img ) ) : ?>
							<img src="<?php echo esc_url( $brand_img ); ?>" alt="<?php echo esc_attr( $manufacturer ); ?>">
						<?php else : ?>
							<p><?php echo esc_html( $manufacturer ? $manufacturer : '—' ); ?></p>
						<?php endif; ?>
						<h6><strong>Model Number</strong></h6>
						<p><?php echo esc_html( $model_number ); ?></p>
						<h6><strong>Description</strong></h6>
						<p><?php echo esc_html( $description ? $description : 'No description available' ); ?></p>
						<?php if ( ! empty( $exploded_url ) ) : ?>
							<h6><strong>Interactive Exploded View</strong></h6>
							<div class="exploded-view">
								<a href="<?php echo esc_url( $exploded_url ); ?>">
									<img src="<?php echo esc_url( get_stylesheet_directory_uri() . '/assets/images/exploded-view2.png' ); ?>" class="img-fluid border rounded" alt="Exploded View">
								</a>
							</div>
						<?php endif; ?>
					</div>
				</div>
			</div>

			<div class="row mt-5">
				<div class="col-md-12">
					<h3>Parts List</h3>

					<?php if ( ! empty( $parts ) ) : ?>
						<div class="shub-filterbox">
							<input type="text" class="shub-filter-input" id="shub-model-filter" placeholder="Filter" aria-label="Filter parts">
							<span class="shub-filter-icon"><i class="fa fa-search"></i></span>
						</div>

						<div class="shub-grid" id="shub-model-grid"
							data-ajax="<?php echo esc_url( $hub_data['ajax_url'] ?? '' ); ?>"
							data-action="<?php echo esc_attr( $hub_data['status_action'] ?? '' ); ?>"
							data-nonce="<?php echo esc_attr( $hub_data['status_nonce'] ?? '' ); ?>">
							<?php foreach ( $parts as $part ) :
								$pn      = (string) ( $part['partNumber'] ?? '' );
								$brand   = (string) ( $part['brand'] ?? '' );
								$desc    = (string) ( $part['description'] ?? '' );
								$img     = (string) ( $part['image'] ?? '' );
								$url     = (string) ( $part['product_url'] ?? '#' );
								$basePN  = (string) ( $part['basePN'] ?? '' );
								$mfgCode = (string) ( $part['mfgCode'] ?? '' );
								$hay     = strtolower( trim( $pn . ' ' . $brand . ' ' . $desc ) );
								?>
								<div class="shub-card"
									data-type="part"
									data-part="<?php echo esc_attr( $pn ); ?>"
									data-base="<?php echo esc_attr( $basePN ); ?>"
									data-mfg="<?php echo esc_attr( $mfgCode ); ?>"
									data-search="<?php echo esc_attr( $hay ); ?>">
									<span class="shub-card-tag">Part</span>
									<a class="shub-card-thumb" href="<?php echo esc_url( $url ); ?>">
										<img src="<?php echo esc_url( $img ? $img : 'https://encompass-11307.kxcdn.com/sharedImages/no_picture_t.jpg' ); ?>" alt="<?php echo esc_attr( $pn ); ?>" loading="lazy">
									</a>
									<div class="shub-card-body">
										<?php if ( '' !== $brand ) : ?><div class="shub-card-brand"><?php echo esc_html( $brand ); ?></div><?php endif; ?>
										<div class="shub-card-part"><?php echo esc_html( $pn ); ?></div>
										<div class="shub-card-desc"><?php echo esc_html( $desc ); ?></div>
									</div>
									<div class="shub-card-stock" data-status="pending">
										<span class="shub-status-loading"><i class="fa fa-spinner fa-spin"></i> Checking…</span>
									</div>
									<a class="shub-card-btn" href="<?php echo esc_url( $url ); ?>">View Product</a>
								</div>
							<?php endforeach; ?>
						</div>

						<div class="shub-noresults" id="shub-model-noresults" style="display:none;">No parts match your filter.</div>
						<ul id="pagination-shub-model-grid" class="pagination shub-pagination"></ul>
					<?php else : ?>
						<p class="text-center">No parts found</p>
					<?php endif; ?>
				</div>
			</div>
		</div>
	</div>
	<?php
elseif ( 'variations' === $state ) :
	?>
	<div id="content" class="container site-content sidebar-full">
		<div class="container mt-5">
			<div class="row">
				<div class="col-md-4 text-center">
					<div class="product-details">
						<h6><strong>Manufacturer</strong></h6>
						<img src="<?php echo esc_url( $brand_img ); ?>" />
						<h6><strong>Model Number</strong></h6>
						<p><?php echo esc_html( $model_number ); ?></p>
						<h6><strong>Description</strong></h6>
						<p><?php echo esc_html( $description ? $description : 'No description available' ); ?></p>
					</div>
				</div>
				<div class="col-md-8">
					<p>This model has multiple variations. Here is an example of how to locate your Version</p>
					<img src="<?php echo esc_url( $variation_image ); ?>" alt="Model Image" class="img-fluid rounded shadow">
				</div>
			</div>
			<div class="row mt-5">
				<div class="col-md-12">
					<p class="my-3">Please choose your Version from the list below, so that we can take you to your specific list of parts for model <?php echo esc_html( $model_number ); ?>.</p>
					<div class="table-responsive">
						<table class="table table-striped table-bordered">
							<thead><tr><th>Version</th></tr></thead>
							<tbody>
								<?php if ( ! empty( $variations ) ) : ?>
									<?php foreach ( $variations as $variant ) : ?>
										<tr>
											<td>
												<a href="<?php echo esc_url( $variant['url'] ?? '#' ); ?>" class="model-link">
													<?php echo esc_html( $variant['label'] ?? '' ); ?>
												</a>
											</td>
										</tr>
									<?php endforeach; ?>
								<?php else : ?>
									<tr><td class="text-center">No variations available</td></tr>
								<?php endif; ?>
							</tbody>
						</table>
					</div>
				</div>
			</div>
		</div>
	</div>
	<?php
elseif ( 'empty' === $state ) :
	?>
	<div id="content" class="container site-content sidebar-full">
		<p class="text-center mt-5">No model ID provided.</p>
	</div>
	<?php
elseif ( 'notfound' === $state ) :
	?>
	<div id="content" class="container site-content sidebar-full">
		<div class="text-center mt-5">
			<p>We couldn't find that model<?php if ( ! empty( $hub_data['model_id'] ) ) : ?> (<strong><?php echo esc_html( (string) $hub_data['model_id'] ); ?></strong>)<?php endif; ?>.</p>
			<p>Please check the model number and try again.</p>
			<a href="<?php echo esc_url( $back_url ); ?>" class="button mt-3">GO BACK</a>
		</div>
	</div>
	<?php
else :
	?>
	<div id="content" class="container site-content sidebar-full">
		<div id="errorPopup" class="error-popup-overlay">
			<div class="error-popup-box">
				<h3 class="text-warning">&#9888; Oops! Something Went Wrong</h3>
				<p>We're unable to load this model right now.</p>
				<p><strong>Please try again in a moment.</strong></p>
				<a href="<?php echo esc_url( $back_url ); ?>" class="button mt-3">GO BACK</a>
			</div>
		</div>
	</div>
	<?php
endif;
?>
<script>
/* Model-detail parts: client-side filter + pagination (card grid), plus lazy
   price/stock fetch for the cards currently visible on the page. */
jQuery(function ($) {
	var grid = document.getElementById('shub-model-grid');
	if (!grid) { return; }

	var ajaxUrl = grid.getAttribute('data-ajax') || '';
	var action  = grid.getAttribute('data-action') || '';
	var nonce   = grid.getAttribute('data-nonce') || '';

	var PER_PAGE = 12;
	var allCards = Array.prototype.slice.call(grid.querySelectorAll('.shub-card'));
	var pagination = document.getElementById('pagination-shub-model-grid');
	var noResults  = document.getElementById('shub-model-noresults');
	var filterInput = document.getElementById('shub-model-filter');

	var filtered = allCards.slice();
	var currentPage = 1;

	function applyFilter() {
		var q = (filterInput && filterInput.value ? filterInput.value : '').toLowerCase().trim();
		filtered = allCards.filter(function (c) {
			return !q || (c.getAttribute('data-search') || '').indexOf(q) !== -1;
		});
		currentPage = 1;
		render();
	}

	function render() {
		var totalPages = Math.max(1, Math.ceil(filtered.length / PER_PAGE));
		if (currentPage > totalPages) { currentPage = totalPages; }
		var start = (currentPage - 1) * PER_PAGE, end = start + PER_PAGE;

		// Hide all, show the current page's slice.
		allCards.forEach(function (c) { c.style.display = 'none'; });
		var pageCards = filtered.slice(start, end);
		pageCards.forEach(function (c) { c.style.display = ''; });

		if (noResults) { noResults.style.display = filtered.length ? 'none' : ''; }

		buildPagination(totalPages);
		loadStatus(pageCards); // lazy price/stock for just-shown cards.
	}

	function buildPagination(totalPages) {
		if (!pagination) { return; }
		pagination.innerHTML = '';
		if (totalPages <= 1) { return; }
		var maxVisible = 5;

		function addBtn(text, page, disabled, active) {
			var li = document.createElement('li');
			var b = document.createElement('button');
			b.type = 'button';
			b.textContent = text;
			if (disabled) { b.disabled = true; }
			if (active) { b.classList.add('active'); }
			b.onclick = function () { currentPage = page; render(); window.scrollTo({ top: grid.offsetTop - 80, behavior: 'smooth' }); };
			li.appendChild(b);
			pagination.appendChild(li);
		}

		addBtn('«', 1, currentPage === 1);
		addBtn('‹', Math.max(1, currentPage - 1), currentPage === 1);
		var s = Math.max(1, currentPage - Math.floor(maxVisible / 2));
		var e = Math.min(totalPages, s + maxVisible - 1);
		s = Math.max(1, e - maxVisible + 1);
		for (var i = s; i <= e; i++) { addBtn(String(i), i, false, i === currentPage); }
		addBtn('›', Math.min(totalPages, currentPage + 1), currentPage === totalPages);
		addBtn('»', totalPages, currentPage === totalPages);
	}

	/* Fetch price/stock for the given cards that haven't loaded yet, in batches. */
	function loadStatus(cards) {
		if (!ajaxUrl || !action || !nonce) { return; }
		var pending = cards.filter(function (c) {
			var box = c.querySelector('.shub-card-stock');
			return box && box.getAttribute('data-status') === 'pending';
		});
		if (!pending.length) { return; }

		var BATCH = 12;
		for (var i = 0; i < pending.length; i += BATCH) {
			(function (chunk) {
				var payload = chunk.map(function (c) {
					return {
						partNumber: c.getAttribute('data-part') || '',
						basePN:     c.getAttribute('data-base') || '',
						mfgCode:    c.getAttribute('data-mfg') || ''
					};
				});
				// Mark as loading so we don't re-request.
				chunk.forEach(function (c) {
					var box = c.querySelector('.shub-card-stock');
					if (box) { box.setAttribute('data-status', 'loading'); }
				});

				$.post(ajaxUrl, {
					action: action,
					nonce: nonce,
					parts: JSON.stringify(payload)
				}).done(function (res) {
					var data = (res && res.data && res.data.parts) ? res.data.parts : {};
					chunk.forEach(function (c) {
						var pn = c.getAttribute('data-part') || '';
						var box = c.querySelector('.shub-card-stock');
						if (!box) { return; }
						var info = data[pn];
						box.setAttribute('data-status', 'done');
						if (info && info.in_stock) {
							var priceHtml = info.price ? '<div class="shub-card-price">$' + info.price + ' USD</div>' : '';
							box.innerHTML = '<span class="in-stock">In Stock <i class="fa fa-check-circle"></i></span>' + priceHtml;
						} else {
							box.innerHTML = '<span class="not-stock">Not In Stock</span>';
						}
					});
				}).fail(function () {
					chunk.forEach(function (c) {
						var box = c.querySelector('.shub-card-stock');
						if (box) { box.setAttribute('data-status', 'pending'); box.innerHTML = '<span class="not-stock">—</span>'; }
					});
				});
			})(pending.slice(i, i + BATCH));
		}
	}

	if (filterInput) {
		var t;
		filterInput.addEventListener('input', function () {
			clearTimeout(t);
			t = setTimeout(applyFilter, 200);
		});
	}

	render();
});
</script>
<?php

get_footer();
