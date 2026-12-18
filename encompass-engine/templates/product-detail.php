<?php
/**
 * Encompass — Product detail (PDP).
 *
 * Ported from the theme's templates-parts/encompass-product-detail.php.
 * Data source swapped from `new EncompassWpData()` to PartRepository; markup
 * via encompass_engine_markup_price(). Markup/dimension formatting stays here
 * (view concern), exactly as before.
 *
 * Override: copy to {your-theme}/encompass-engine/product-detail.php
 *
 * @package EncompassEngine
 */

defined( 'ABSPATH' ) || exit;

get_header();

$basePN     = get_query_var( 'basePN' );
$mfgName    = get_query_var( 'mfgName' );
$partNumber = get_query_var( 'partNumber' );
$mfgCode    = get_query_var( 'mfgCode' );

$part_obj = encompass_engine()->service( \EncompassEngine\Repository\PartRepository::class )
	->final_part( $basePN, $mfgCode, $partNumber );
$part = $part_obj ? $part_obj->raw() : array();

$image       = ! empty( $part['smallImageURL'] ) ? $part['smallImageURL'] : 'https://encompass-11307.kxcdn.com/sharedImages/no_picture_t.jpg';
$brand_img   = 'https://encompass-11307.kxcdn.com/sharedImages/manufacturerLogos/' . strtolower( (string) $mfgCode ) . '.png';
$title       = $part['partDescription'] ?? '';
$basePN      = $part['basePN'] ?? '';
$mfgCode     = $part['mfgCode'] ?? '';
$description = $part['detailedPartDescription'] ?? '';
$orignal_price = $part['partPrice'] ?? 0;

$price = encompass_engine_markup_price( $orignal_price );
$availabilityLocations = $part['availabilityByLocation'] ?? array();
$availability = $part['availability'] ?? '0';
$partNum = $part['partNumber'] ?? '';
$partNum = preg_replace( '/[^A-Za-z0-9\-]/', '_', $partNum );
$weight  = $part['weight'] ?? '';

/** Dimensions (stored in thousandths of an inch). */
$length = isset( $part['length'] ) ? floatval( $part['length'] ) / 1000 : '';
$width  = isset( $part['width'] ) ? floatval( $part['width'] ) / 1000 : '';
$height = isset( $part['height'] ) ? floatval( $part['height'] ) / 1000 : '';
if ( '' !== $length ) {
	$length = rtrim( rtrim( number_format( $length, 2 ), '0' ), '.' ) . '"';
}
if ( '' !== $width ) {
	$width = rtrim( rtrim( number_format( $width, 2 ), '0' ), '.' ) . '"';
}
if ( '' !== $height ) {
	$height = rtrim( rtrim( number_format( $height, 2 ), '0' ), '.' ) . '"';
}
$dimensions = implode( ' x ', array_filter( array( $length, $width, $height ) ) );

$brandName        = $part['mfgName'] ?? '';
$compatibleModels = $part['compatibleModels'] ?? array();
$symtoms          = $part['symptoms'] ?? array();
?>
<div id="content" class="container site-content sidebar-full">
	<div class="">
		<div class="product-detail-page">
			<div class="page-layout">
				<div class="main-content">
					<div class="product-page">
						<div class="product-image">
							<img src="<?php echo esc_url( $image ); ?>" alt="<?php echo esc_attr( $title ); ?>">
						</div>
						<div class="product-details">
							<h3 class="product-title"><?php echo esc_html( $partNum ); ?> <?php echo esc_html( $title ); ?></h3>
							<div class="part-number">
								<p>Brand: <?php echo esc_html( ucfirst( $brandName ) ); ?></p>
								<p>Part Number: <?php echo esc_html( $partNum ); ?></p>
							</div>
							<?php if ( $price ) : ?>
								<div class="product-price">$<?php echo esc_html( $price ); ?></div>
							<?php endif; ?>
							<?php if ( $availabilityLocations ) : ?>
								<div class="availability-panel">
									<div class="availability-header" onclick="toggleAvailabilityPanel(this)">
										<span class="checkmark">&#10003;</span>
										<span class="status-text">In Stock</span>
										<span class="arrow">&#9660;</span>
									</div>
									<div class="availability-content" style="display:none;">
										<h4>Availability By Location</h4>
										<div class="locations-grid">
											<?php foreach ( $availabilityLocations as $location ) : ?>
												<div class="location-item">
													<span class="location-name"><?php echo esc_html( $location['city'] . ', ' . $location['state'] ); ?></span>
													<span class="location-available"><?php echo esc_html( $location['available'] > 0 ? $location['available'] : 'No' ); ?></span>
												</div>
											<?php endforeach; ?>
										</div>
									</div>
								</div>
							<?php endif; ?>

							<?php if ( $availability >= 1 ) : ?>
								<?php if ( ! empty( $price ) ) : ?>
									<div class="qty-add">
										<form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post">
											<input type="hidden" name="action" value="<?php echo esc_attr( \EncompassEngine\Cart\CartEndpoint::ACTION ); ?>">
											<?php wp_nonce_field( \EncompassEngine\Cart\CartEndpoint::NONCE ); ?>
											<div class="product-symtoms">
												<?php if ( $symtoms ) : ?>
													<div class="form-group">
														<label>Select Symptoms</label>
														<select name="symptom" class="form-select">
															<option value="">Select Symptom</option>
															<?php foreach ( $symtoms as $symtom ) : ?>
																<option value="<?php echo esc_attr( $symtom['id'] . '|' . $symtom['description'] ); ?>">
																	<?php echo esc_html( $symtom['description'] ); ?>
																</option>
															<?php endforeach; ?>
														</select>
													</div>
												<?php endif; ?>
											</div>

											<input type="hidden" name="product_id" value="<?php echo esc_attr( $partNum ); ?>">
											<input type="hidden" name="title" value="<?php echo esc_attr( $title ); ?>">
											<input type="hidden" name="price" value="<?php echo esc_attr( $price ? $price : 0 ); ?>">
											<input type="hidden" name="image" value="<?php echo esc_url( $image ); ?>">
											<input type="hidden" name="basePN" value="<?php echo esc_attr( $basePN ); ?>">
											<input type="hidden" name="mfgCode" value="<?php echo esc_attr( $mfgCode ); ?>">
											<input type="hidden" name="description" value="<?php echo esc_attr( $description ); ?>">
											<input type="hidden" name="mfgname" value="<?php echo esc_attr( $mfgName ); ?>">
											<input type="hidden" name="symptoms_list" value='<?php echo esc_attr( wp_json_encode( $symtoms ) ); ?>'>

											<div class="availability">
												<span>
													<?php if ( ! empty( $availability ) && (int) $availability > 0 ) : ?>
														Availability: <?php echo esc_html( $availability ); ?> in stock
													<?php else : ?>
														<span style="color: red; font-weight: 600;">Out of Stock</span>
													<?php endif; ?>
												</span>
											</div>

											<input type="number" id="qty-<?php echo esc_attr( $partNum ); ?>" name="quantity"
												class="qty-input" value="1" min="1" max="<?php echo esc_attr( $availability ); ?>"
												oninput="validateMaxQty(this, <?php echo (int) $availability; ?>)">

											<button type="submit" class="button">ADD TO CART</button>
											<div id="qty-msg-<?php echo esc_attr( $partNum ); ?>" class="qty-msg"></div>
										</form>
									</div>
								<?php endif; ?>
							<?php else : ?>
								<div class="availability">
									<span><span style="color: red; font-weight: 600;">Out of Stock</span></span>
								</div>
							<?php endif; ?>

							<div class="social-share">
								<?php
								$current_url = ( ( isset( $_SERVER['HTTPS'] ) && 'on' === $_SERVER['HTTPS'] ) ? 'https' : 'http' )
									. '://' . wp_unslash( $_SERVER['HTTP_HOST'] ?? '' ) . wp_unslash( $_SERVER['REQUEST_URI'] ?? '' );
								?>
								<a href="https://twitter.com/intent/tweet?url=<?php echo rawurlencode( $current_url ); ?>" target="_blank" class="button"><i class="fa-brands fa-x-twitter"></i> Twitter</a>
								<a href="https://www.facebook.com/sharer/sharer.php?u=<?php echo rawurlencode( $current_url ); ?>" target="_blank" class="button"><i class="fa-brands fa-facebook"></i> Facebook</a>
							</div>
						</div>
					</div>

					<div class="product-detail-tab">
						<div class="tabs">
							<ul class="tabs-nav">
								<li class="active" data-tab="desc"><a href="#desc">Description</a></li>
								<li data-tab="info"><a href="#info">Additional Information</a></li>
								<li data-tab="brands"><a href="#brands">Brands</a></li>
								<li data-tab="models"><a href="#models">Compatible Models (<?php echo count( $compatibleModels ); ?>)</a></li>
							</ul>

							<div class="tab-content active" id="desc">
								<p><?php echo wp_kses_post( $description ); ?></p>
							</div>

							<div class="tab-content" id="info">
								<div class="product-metrics-grid">
									<div class="metric-item">
										<span class="metric-label">Weight</span>
										<span class="metric-value"><?php echo esc_html( $weight ); ?> lbs</span>
									</div>
									<div class="metric-item">
										<span class="metric-label">Dimensions</span>
										<span class="metric-value"><?php echo esc_html( $dimensions ); ?></span>
									</div>
								</div>
							</div>

							<div class="tab-content" id="brands">
								<div class="brand-item text-left">
									<a href="<?php echo esc_url( home_url( '/search/' . rawurlencode( $brandName ) ) ); ?>" class="brand-link" title="<?php echo esc_attr( $brandName ); ?>">
										<img src="<?php echo esc_url( $brand_img ); ?>" />
									</a>
								</div>
							</div>

							<div class="tab-content" id="models">
								<?php if ( $compatibleModels ) : ?>
									<div class="product-tab-brands">
										<?php foreach ( $compatibleModels as $model ) : ?>
											<div class="brand-item">
												<h3 class="term-name">
													<a href="<?php echo esc_url( home_url( '/model-detail/' . $model['id'] ) ); ?>" class="brand-link"><?php echo esc_html( $model['model'] ); ?></a>
												</h3>
											</div>
										<?php endforeach; ?>
									</div>
								<?php else : ?>
									<p>No Model available.</p>
								<?php endif; ?>
							</div>
						</div>
					</div>
				</div>

				<div class="sidebar">
					<div class="sidebar-box"><h4>FREE SHIPPING &amp; RETURN</h4><p>Free shipping on all orders over $100</p></div>
					<div class="sidebar-box"><h4>MONEY BACK GUARANTEE</h4><p>100% money back guarantee</p></div>
					<div class="sidebar-box"><h4>ONLINE SUPPORT 24/7</h4><p>Online support available 24/7</p></div>
				</div>
			</div>
		</div>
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
</script>
<?php
get_footer();
