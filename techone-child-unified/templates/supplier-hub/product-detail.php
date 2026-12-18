<?php
/**
 * Supplier Hub — runtime product detail (PDP) view.
 *
 * PRESENTATION ONLY. Loaded by the Supplier Hub plugin's template loader,
 * which passes a display-ready $hub_data array. This view calls no supplier
 * APIs and degrades gracefully when $hub_data is empty.
 *
 * Expected $hub_data:
 *   state              : 'success' | 'empty' | 'error'
 *   product            : [ partNum, title, brand, price, image, brand_img,
 *                        description, weight, dimensions, availability(int),
 *                        availability_locations[] (each [ city, state, available ]),
 *                        symptoms[] (each [ id, description ]),
 *                        compatible_models[] (each [ id, model ]),
 *                        frequently_bought[] (each [ partNumber, title, image,
 *                        price, availability, in_stock, product_url, cart_fields ]) ]
 *   cart_action        : admin-post action name (from Hub)
 *   cart_nonce_field   : pre-rendered nonce field HTML (from Hub)
 *   cart_fields        : hidden cart fields { product_id, title, price, image,
 *                        basePN, mfgCode, description, mfgname, symptoms_list }
 *   home_url           : fallback URL for the error "go home" button
 *   share_url          : pre-built absolute URL for social share buttons
 *
 * @package TechOneChildUnified
 */

defined( 'ABSPATH' ) || exit;

/** @var array $hub_data */
$hub_data = isset( $hub_data ) && is_array( $hub_data ) ? $hub_data : array();

$state       = $hub_data['state'] ?? 'empty';
$product     = $hub_data['product'] ?? array();
$cart_action = $hub_data['cart_action'] ?? '';
$nonce_field = $hub_data['cart_nonce_field'] ?? '';
$cart_nonce  = $hub_data['cart_nonce'] ?? '';
$ajax_url    = $hub_data['ajax_url'] ?? '';
$cart_fields = $hub_data['cart_fields'] ?? array();
$home_url    = $hub_data['home_url'] ?? home_url( '/' );

$part_num          = $product['partNum'] ?? '';
$title             = $product['title'] ?? '';
$brand_name        = $product['brand'] ?? '';
$price             = $product['price'] ?? '';
$image             = $product['image'] ?? '';
$brand_img         = $product['brand_img'] ?? '';
$description       = $product['description'] ?? '';
$weight            = $product['weight'] ?? '';
$dimensions        = $product['dimensions'] ?? '';
$eta_display       = $product['eta_display'];
$availability      = (int) ( $product['availability'] ?? 0 );
$availability_locs = $product['availability_locations'] ?? array();
$nearest           = $product['nearest'] ?? array(); // Module 5C nearest-warehouse block.
$symptoms          = $product['symptoms'] ?? array();
$compatible_models = $product['compatible_models'] ?? array();

/**
 * Build the share URL. The Hub can pass a pre-built share_url; otherwise fall
 * back to the current request URL (constructed safely).
 */
$share_url = $hub_data['share_url'] ?? (
	( ( isset( $_SERVER['HTTPS'] ) && 'on' === $_SERVER['HTTPS'] ) ? 'https' : 'http' )
	. '://' . wp_unslash( $_SERVER['HTTP_HOST'] ?? '' ) . wp_unslash( $_SERVER['REQUEST_URI'] ?? '' )
);

get_header();
?>
<div id="content" class="container site-content sidebar-full">
	<div class="">
		<?php if ( 'success' === $state ) : ?>
		<div class="product-detail-page">
			<div class="page-layout">
				<div class="main-content">
					<div class="product-page">
						<div class="product-image">
							<img src="<?php echo esc_url( $image ); ?>" alt="<?php echo esc_attr( $title ); ?>">
						</div>
						<div class="product-details">
							<h3 class="product-title"><?php echo esc_html( $part_num ); ?> <?php echo esc_html( $title ); ?></h3>
							<div class="part-number">
								<p>Brand: <?php echo esc_html( ucfirst( $brand_name ) ); ?></p>
								<p>Part Number: <?php echo esc_html( $part_num ); ?></p>
							</div>
							<?php if ( $price ) : ?>
								<div class="product-price">$<?php echo esc_html( (string) $price ); ?></div>
							<?php endif; ?>

							<?php
							// Module 5: "check price & stock near you" ZIP input. The
							// partial's JS self-disables when the location feature is
							// off (window.ShubLocationApi absent), so it's safe to
							// always include here.
							$shub_pdp = array(
								'basePN'     => (string) ( $cart_fields['basePN'] ?? '' ),
								'mfgCode'    => (string) ( $cart_fields['mfgCode'] ?? '' ),
								'partNumber' => (string) ( $cart_fields['product_id'] ?? $part_num ),
								'supplier'   => 'encompass',
								'nearest'    => $nearest,
							);
							$shub_delivery_partial = get_stylesheet_directory() . '/templates/supplier-hub/delivery-location.php';
							if ( is_readable( $shub_delivery_partial ) ) {
								include $shub_delivery_partial;
							}
							?>

							<?php if ( $availability_locs ) : ?>
								<div class="availability-panel">
									<div class="availability-header" onclick="toggleAvailabilityPanel(this)">
										<span class="checkmark">&#10003;</span>
										<span class="status-text">In Stock</span>
										<span class="arrow">&#9660;</span>
									</div>
									<div class="availability-content" style="display:none;">
										<h4>Availability By Location</h4>
										<div class="locations-grid">
											<?php foreach ( $availability_locs as $location ) : ?>
												<div class="location-item">
													<span class="location-name"><?php echo esc_html( ( $location['city'] ?? '' ) . ', ' . ( $location['state'] ?? '' ) ); ?></span>
													<span class="location-available"><?php echo esc_html( ( isset( $location['available'] ) && $location['available'] > 0 ) ? $location['available'] : 'No' ); ?></span>
												</div>
											<?php endforeach; ?>
										</div>
									</div>
								</div>
							<?php endif; ?>

							<?php if ( $availability >= 1 ) : ?>
								<?php if ( ! empty( $price ) && '' !== $cart_action ) : ?>
									<div class="qty-add">
										<form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post">
											<input type="hidden" name="action" value="<?php echo esc_attr( $cart_action ); ?>">
											<?php echo $nonce_field; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- pre-rendered by Hub ?>
											<div class="product-symtoms">
												<?php if ( $symptoms ) : ?>
													<div class="form-group">
														<label>Select Symptoms</label>
														<select name="symptom" class="form-select">
															<option value="">Select Symptom</option>
															<?php foreach ( $symptoms as $symptom ) : ?>
																<option value="<?php echo esc_attr( ( $symptom['id'] ?? '' ) . '|' . ( $symptom['description'] ?? '' ) ); ?>">
																	<?php echo esc_html( $symptom['description'] ?? '' ); ?>
																</option>
															<?php endforeach; ?>
														</select>
													</div>
												<?php endif; ?>
											</div>

											<?php foreach ( (array) $cart_fields as $fname => $fval ) : ?>
												<input type="hidden" name="<?php echo esc_attr( $fname ); ?>" value="<?php echo esc_attr( (string) $fval ); ?>">
											<?php endforeach; ?>

											<div class="availability">
												<span>
													<?php if ( $availability > 0 ) : ?>
														Availability: <?php echo esc_html( (string) $availability ); ?> in stock
													<?php else : ?>
														<span style="color: red; font-weight: 600;">Out of Stock</span>
													<?php endif; ?>
												</span>
											</div>

											<input type="number" id="qty-<?php echo esc_attr( $part_num ); ?>" name="quantity"
												class="qty-input" value="1" min="1" max="<?php echo esc_attr( (string) $availability ); ?>"
												oninput="validateMaxQty(this, <?php echo (int) $availability; ?>)">

											<button type="submit" class="button">ADD TO CART</button>
											<div id="qty-msg-<?php echo esc_attr( $part_num ); ?>" class="qty-msg"></div>
										</form>
									</div>
								<?php endif; ?>
							<?php else : ?>
								<?php // Out of stock: still show symptoms AND the out-of-stock status. ?>
									<?php
									// Backorder offer (Hub Backorder module). Null when the module is off / the
									// part isn't backorderable — then the plain out-of-stock view below is used.
									$backorder = apply_filters( 'shub_backorder_offer', null, $hub_data );
									?>
									<?php if ( is_array( $backorder ) && '' !== $cart_action ) : ?>
										<div class="qty-add">
											<form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post">
												<input type="hidden" name="action" value="<?php echo esc_attr( $cart_action ); ?>">
												<?php echo $nonce_field; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- pre-rendered by Hub ?>
												<?php if ( $symptoms ) : ?>
													<div class="product-symtoms">
														<div class="form-group">
															<label>Select Symptoms</label>
															<select name="symptom" class="form-select">
																<option value="">Select Symptom</option>
																<?php foreach ( $symptoms as $symptom ) : ?>
																	<option value="<?php echo esc_attr( ( $symptom['id'] ?? '' ) . '|' . ( $symptom['description'] ?? '' ) ); ?>">
																		<?php echo esc_html( $symptom['description'] ?? '' ); ?>
																	</option>
																<?php endforeach; ?>
															</select>
														</div>
													</div>
												<?php endif; ?>

												<?php foreach ( (array) $cart_fields as $fname => $fval ) : ?>
													<input type="hidden" name="<?php echo esc_attr( $fname ); ?>" value="<?php echo esc_attr( (string) $fval ); ?>">
												<?php endforeach; ?>
												<input type="hidden" name="shub_backorder" value="1">
												<input type="hidden" name="shub_eta" value="<?php echo esc_attr( '' !== ( $backorder['eta_txt'] ?? '' ) ? $backorder['eta_txt'] : ( $backorder['eta'] ?? '' ) ); ?>">

												<div class="shub-oos-banner">
													<span class="shub-oos-text">
														<?php
														echo esc_html( (string) ( $backorder['message'] ?? '' ) );
														if ( '' !== ( $backorder['eta_txt'] ?? '' ) ) {
															/* translators: %s: estimated ship date + days */
															echo ' ' . esc_html( sprintf( __( 'Estimated ship date: %s', 'techone' ), $backorder['eta_txt'] ) );
														}
														?>
													</span>
												</div>

												<input type="number" id="qty-<?php echo esc_attr( $part_num ); ?>" name="quantity" class="qty-input" value="1" min="1">
												<button type="submit" class="button">ADD TO CART</button>
											</form>
										</div>
									<?php else : ?>
								<?php if ( $symptoms ) : ?>
									<div class="product-symtoms">
										<div class="form-group">
											<label>Select Symptoms</label>
											<select name="symptom" class="form-select">
												<option value="">Select Symptom</option>
												<?php foreach ( $symptoms as $symptom ) : ?>
													<option value="<?php echo esc_attr( ( $symptom['id'] ?? '' ) . '|' . ( $symptom['description'] ?? '' ) ); ?>">
														<?php echo esc_html( $symptom['description'] ?? '' ); ?>
													</option>
												<?php endforeach; ?>
											</select>
										</div>
									</div>
								<?php endif; ?>

								<?php
								$is_no_longer_available = (
									! empty( $product['eta'] ) &&
									stripos( trim( (string) $product['eta'] ), 'No Longer Available' ) !== false &&
									empty( $eta_display )
								);
								?>

								<div class="shub-oos-banner">
									<span class="shub-oos-icon" aria-hidden="true">
										<svg width="26" height="26" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
											<path d="M12 3L1.5 21h21L12 3z" stroke="#caa300" stroke-width="1.8" stroke-linejoin="round"/>
											<line x1="12" y1="10" x2="12" y2="14.5" stroke="#caa300" stroke-width="1.8" stroke-linecap="round"/>
											<circle cx="12" cy="17.5" r="1.1" fill="#caa300"/>
										</svg>
									</span>

									<span class="shub-oos-text">
										<?php
										if ( $is_no_longer_available ) {
											esc_html_e( 'This item is currently out of stock. no longer available', 'techone' );
										} elseif ( '' !== $eta_display ) {
											printf(
												esc_html__( 'This item is currently out of stock. %s', 'techone' ),
												esc_html( $eta_display )
											);
										} else {
											esc_html_e( 'This item is currently out of stock.', 'techone' );
										}
										?>
									</span>
								</div>

								<?php if ( $is_no_longer_available ) : ?>
									<div class="shub-unavailable-banner">
										<span class="shub-unavailable-icon" aria-hidden="true">&times;</span>
										<span class="shub-unavailable-text">no longer available - 004</span>
									</div>
								<?php endif; ?>


									<?php endif; // end plain out-of-stock view (no backorder offer) ?>
							<?php endif; ?>

							<div class="social-share">
								<?php
								// Use the same social-share renderer as the WooCommerce PDP
								// (parent-theme techone_product_share -> ovic_share_button),
								// so the Encompass PDP matches the WC product page.
								if ( function_exists( 'techone_product_share' ) ) {
									techone_product_share();
								} elseif ( function_exists( 'ovic_share_button' ) ) {
									ovic_share_button();
								}
								?>
							</div>
						</div>
					</div>

					<div class="product-detail-tab">
						<div class="tabs">
							<ul class="tabs-nav">
								<li class="active" data-tab="desc"><a href="#desc">Description</a></li>
								<li data-tab="info"><a href="#info">Additional Information</a></li>
								<li data-tab="brands"><a href="#brands">Brands</a></li>
								<li data-tab="models"><a href="#models">Compatible Models (<?php echo count( (array) $compatible_models ); ?>)</a></li>
							</ul>

							<div class="tab-content active" id="desc">
								<p><?php echo wp_kses_post( $description ); ?></p>
							</div>

							<div class="tab-content" id="info">
								<div class="product-metrics-grid">
									<div class="metric-item">
										<span class="metric-label">Weight</span>
										<span class="metric-value"><?php echo esc_html( (string) $weight ); ?> lbs</span>
									</div>
									<div class="metric-item">
										<span class="metric-label">Dimensions</span>
										<span class="metric-value"><?php echo esc_html( $dimensions ); ?></span>
									</div>
									<?php if ( '' !== $eta_display ) : ?>
										<div class="metric-item">
											<span class="metric-label"><?php esc_html_e( 'Estimated Ship Date', 'techone' ); ?></span>
											<span class="metric-value"><?php echo esc_html( $eta_display ); ?></span>
										</div>
									<?php endif; ?>
								</div>
							</div>

							<div class="tab-content" id="brands">
								<div class="brand-item text-left">
									<a href="<?php echo esc_url( home_url( '/search/' . rawurlencode( $brand_name ) ) ); ?>" class="brand-link" title="<?php echo esc_attr( $brand_name ); ?>">
										<img src="<?php echo esc_url( $brand_img ); ?>" />
									</a>
								</div>
							</div>

							<div class="tab-content" id="models">
								<?php if ( $compatible_models ) : ?>
									<div class="compatible-models-grid">
										<?php foreach ( $compatible_models as $model ) : ?>
											<?php
											// A model id can contain a slash ("SMGRF263BEAEBC/CL"); SlugCodec keeps it one
											// URL segment (a raw %2F would 404 at the web server).
											$model_id_raw  = (string) ( $model['id'] ?? '' );
											$model_id_slug = class_exists( '\SupplierHub\Presentation\SlugCodec' )
												? \SupplierHub\Presentation\SlugCodec::encode( $model_id_raw )
												: rawurlencode( $model_id_raw );
											?>
											<a class="compatible-model" href="<?php echo esc_url( home_url( '/model-detail/' . $model_id_slug ) ); ?>">
												<?php echo esc_html( $model['model'] ?? '' ); ?>
											</a>
										<?php endforeach; ?>
									</div>
								<?php else : ?>
									<p>No Model available.</p>
								<?php endif; ?>
							</div>
						</div>
					</div>

					<?php
					$frequently_bought = $product['frequently_bought'] ?? array();
					if ( ! empty( $frequently_bought ) ) :
					?>
					<div class="fbt-section">
						<h3 class="fbt-title">Frequently Bought Together</h3>
						<div class="fbt-items">
							<?php foreach ( $frequently_bought as $i => $fb ) :
								$fb_price  = (string) ( $fb['price'] ?? '' );
								$in_stock  = ! empty( $fb['in_stock'] );
								$fields    = (array) ( $fb['cart_fields'] ?? array() );
								$fields_js = wp_json_encode( array_merge( $fields, array( 'action' => $cart_action, 'quantity' => 1, '_wpnonce' => $cart_nonce ) ) );
								?>
								<div class="fbt-item<?php echo $in_stock ? '' : ' fbt-oos'; ?>">
									<label class="fbt-check">
										<input type="checkbox" class="fbt-checkbox"
											<?php echo $in_stock ? 'checked' : 'disabled'; ?>
											data-price="<?php echo esc_attr( $fb_price ); ?>"
											data-cart='<?php echo esc_attr( (string) $fields_js ); ?>'>
										<span class="fbt-check-box"></span>
									</label>
									<a href="<?php echo esc_url( $fb['product_url'] ?? '#' ); ?>" class="fbt-thumb">
										<img src="<?php echo esc_url( $fb['image'] ?? '' ); ?>" alt="<?php echo esc_attr( $fb['partNumber'] ?? '' ); ?>">
									</a>
									<a href="<?php echo esc_url( $fb['product_url'] ?? '#' ); ?>" class="fbt-name">
										<?php echo esc_html( trim( ( $fb['partNumber'] ?? '' ) . ' ' . ( $fb['title'] ?? '' ) ) ); ?>
									</a>
									<?php if ( '' !== $fb_price ) : ?>
										<div class="fbt-price">$<?php echo esc_html( $fb_price ); ?> USD</div>
									<?php endif; ?>
									<div class="fbt-stock">
										<?php if ( $in_stock ) : ?>
											<?php echo esc_html( (string) ( $fb['availability'] ?? 0 ) ); ?> Items Available in Stock
										<?php else : ?>
											<span class="fbt-oos-label">Not Available</span>
										<?php endif; ?>
									</div>
								</div>
								<?php if ( $i < count( $frequently_bought ) - 1 ) : ?>
									<span class="fbt-plus">+</span>
								<?php endif; ?>
							<?php endforeach; ?>
						</div>

						<div class="fbt-summary">
							<div class="fbt-total">Total price:<br><strong class="fbt-total-value">$0.00 USD</strong></div>
							<button type="button" class="button fbt-add-selected"
								data-cart-url="<?php echo esc_url( $ajax_url ? $ajax_url : admin_url( 'admin-ajax.php' ) ); ?>">Add Selected Items to Cart</button>
						</div>
					</div>
					<?php endif; ?>
				</div>

				<aside class="sidebar widget-area" role="complementary">
					<?php
					// Render the SAME shop widgets as the WooCommerce PDP sidebar
					// (New Arrivals, Recently Viewed, etc.). The site owner manages
					// these in Appearance > Widgets under "Product Sidebar".
					if ( is_active_sidebar( 'product-widget-area' ) ) {
						dynamic_sidebar( 'product-widget-area' );
					} 
					?>
				</aside>
			</div>
		</div>
		<?php elseif ( 'empty' === $state ) : ?>
			<div class="alert alert-warning" style="margin-top:50px;">
				<strong>Product not found. </strong>
				<ul>
					<li>Go back and <a href="javascript:history.back()">try again</a></li>
				</ul>
			</div>
		<?php else : ?>
			<div id="errorPopup" class="error-popup-overlay">
				<div class="error-popup-box">
					<h3 class="text-warning">&#9888; Oops! Something Went Wrong</h3>
					<p>We're unable to load this product right now.</p>
					<p><strong>Please try again in a moment.</strong></p>
					<a href="<?php echo esc_url( $home_url ); ?>" class="button mt-3">GO BACK TO HOME</a>
				</div>
			</div>
		<?php endif; ?>
	</div>
</div>

<script>
const tabs = document.querySelectorAll('.tabs-nav li');
const contents = document.querySelectorAll('.tab-content');
tabs.forEach(tab => {
	tab.addEventListener('click', function (e) {
		e.preventDefault();
		tabs.forEach(t => t.classList.remove('active'));
		contents.forEach(c => c.classList.remove('active'));
		this.classList.add('active');
		document.getElementById(this.getAttribute('data-tab')).classList.add('active');
	});
});
if (tabs[0]) { tabs[0].classList.add('active'); }
if (contents[0]) { contents[0].classList.add('active'); }
function toggleAvailabilityPanel(header) {
	const content = header.nextElementSibling;
	const arrow = header.querySelector('.arrow');
	if (content.style.display === 'none' || content.style.display === '') {
		content.style.display = 'block';
		arrow.style.transform = 'rotate(180deg)';
	} else {
		content.style.display = 'none';
		arrow.style.transform = 'rotate(0deg)';
	}
}
function validateMaxQty(input, max) {
	const msgDiv = document.getElementById('qty-msg-' + input.id.split('-')[1]);
	const val = parseInt(input.value);
	if (val > max) { input.value = max; msgDiv.textContent = `Only ${max} item(s) available in stock.`; }
	else if (val < 1) { input.value = 1; msgDiv.textContent = ''; }
	else { msgDiv.textContent = ''; }
}

/* Frequently Bought Together: running total + multi-add via AJAX loop over the
   existing single-item cart endpoint, then redirect to the cart. */
(function () {
	const section = document.querySelector('.fbt-section');
	if (!section) { return; }

	const totalEl = section.querySelector('.fbt-total-value');
	const addBtn  = section.querySelector('.fbt-add-selected');
	const cartUrl = addBtn ? addBtn.getAttribute('data-cart-url') : '';

	function checked() { return Array.prototype.slice.call(section.querySelectorAll('.fbt-checkbox:checked')); }

	function recalc() {
		let total = 0;
		checked().forEach(function (cb) { total += parseFloat(cb.getAttribute('data-price') || '0') || 0; });
		if (totalEl) { totalEl.textContent = '$' + total.toFixed(2) + ' USD'; }
	}

	section.addEventListener('change', function (e) {
		if (e.target && e.target.classList.contains('fbt-checkbox')) { recalc(); }
	});
	recalc();

	if (addBtn) {
		addBtn.addEventListener('click', function () {
			const items = checked().map(function (cb) {
				try { return JSON.parse(cb.getAttribute('data-cart') || '{}'); } catch (e) { return null; }
			}).filter(Boolean);

			if (!items.length) { alert('Please select at least one item.'); return; }

			addBtn.disabled = true;
			const original = addBtn.textContent;
			addBtn.textContent = 'Adding…';

			// Post each selected part to the existing cart endpoint in sequence.
			const post = function (data) {
				const fd = new FormData();
				Object.keys(data).forEach(function (k) { fd.append(k, data[k]); });
				return fetch(cartUrl, { method: 'POST', body: fd, credentials: 'same-origin' });
			};

			(function next(i) {
				if (i >= items.length) {
					window.location.href = '<?php echo esc_js( function_exists( 'wc_get_cart_url' ) ? wc_get_cart_url() : home_url( '/cart/' ) ); ?>';
					return;
				}
				post(items[i]).then(function () { next(i + 1); }).catch(function () { next(i + 1); });
			})(0);
		});
	}
})();
</script>

<?php
// The delivery box + nearest-warehouse panel are rendered by the shared
// delivery-location.php partial and driven by the Hub's location.js.
get_footer();
