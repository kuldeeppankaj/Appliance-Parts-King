<?php
/**
 * Encompass — Search results.
 *
 * Ported from templates-parts/encompass-search-results.php. Data via
 * SearchRepository + PartRepository. Per-row price/stock is still resolved
 * server-side but now through the shared cache (no more uncached N+1 file
 * lookups). Client pagination is handled by assets/js/encompass-engine.js.
 *
 * Override: copy to {your-theme}/encompass-engine/search-results.php
 *
 * @package EncompassEngine
 */

defined( 'ABSPATH' ) || exit;

get_header();

$searchkey = get_query_var( 'en_search_key' );
if ( '' === $searchkey && isset( $_REQUEST['en_search_key'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	$searchkey = sanitize_text_field( wp_unslash( $_REQUEST['en_search_key'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
}

$part_repo = encompass_engine()->service( \EncompassEngine\Repository\PartRepository::class );
$result    = encompass_engine()->service( \EncompassEngine\Repository\SearchRepository::class )->search( $searchkey );
?>
<div id="content" class="container site-content sidebar-full">
	<div class="">
		<div class="encompass-results">
			<?php if ( $result && $result->is_success() ) : ?>
				<div class="results-data" style="padding-top: 50px;">

					<?php $parts = $result->parts(); ?>
					<?php if ( ! empty( $parts ) ) : ?>
						<div class="row">
							<div class="col-md-12">
								<h4>Parts Results (<?php echo esc_html( $result->number_of_parts() ); ?>)</h4>
								<table id="parts-table" class="table table-striped table-bordered">
									<thead>
										<tr><th>Part Number</th><th>Description</th><th>Availability</th></tr>
									</thead>
									<tbody>
										<?php foreach ( $parts as $part_dto ) :
											$row        = $part_dto->raw();
											$partNumber = preg_replace( '/[^A-Za-z0-9\-]/', '_', (string) ( $row['partNumber'] ?? '' ) );
											$basePN     = $row['basePN'] ?? '';
											$mfgCode    = $row['mfgCode'] ?? '';
											$mfgname    = $row['mfgName'] ?? '';
											$partDesc   = $row['description'] ?? '';
											$partImage  = $row['partImage'] ?? '';

											$product_url = home_url( '/product/' ) . $mfgname . '/' . $partNumber . '/' . $basePN . '/' . $mfgCode;

											// Resolve price/stock (cached) for this row.
											$info  = $part_repo->find( $basePN, $mfgCode, $partNumber );
											$stock = $info ? $info->availability() : 0;
											$price = $info ? encompass_engine_markup_price( $info->price() ) : 0;
											$title = $info ? $info->description() : '';
											$image = ( $info && $info->imageUrl() ) ? $info->imageUrl() : 'https://encompass-11307.kxcdn.com/sharedImages/no_picture_t.jpg';
											$detaild_description = $info ? $info->detailedDescription() : '';
											$brandname = $info ? $info->mfgName() : $mfgname;
											$partNum   = $info ? $info->partNumber() : $partNumber;
											?>
											<tr>
												<td>
													<a href="<?php echo esc_url( $product_url ); ?>" class="part-link" data-checked="false">
														<?php if ( $partImage ) : ?><img src="<?php echo esc_url( $partImage ); ?>" width="50" alt="<?php echo esc_attr( $partNumber ); ?>"><?php endif; ?><?php echo esc_html( $partNumber ); ?>
													</a>
												</td>
												<td><?php echo esc_html( $mfgname . ' ' . $partDesc ); ?></td>
												<td class="stock-column">
													<?php if ( $stock > 0 ) : ?>
														<span>In Stock</span>
														<i class="far fa-check-circle fa-lg" style="color:green;" title="In stock"></i><br>
														<b>$<?php echo esc_html( $price ); ?></b><br>
														<form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post">
															<input type="hidden" name="action" value="<?php echo esc_attr( \EncompassEngine\Cart\CartEndpoint::ACTION ); ?>">
															<?php wp_nonce_field( \EncompassEngine\Cart\CartEndpoint::NONCE ); ?>
															<input type="hidden" name="product_id" value="<?php echo esc_attr( $partNum ); ?>">
															<input type="hidden" name="title" value="<?php echo esc_attr( $title ); ?>">
															<input type="hidden" name="price" value="<?php echo esc_attr( $price ); ?>">
															<input type="hidden" name="image" value="<?php echo esc_url( $image ); ?>">
															<input type="hidden" name="basePN" value="<?php echo esc_attr( $basePN ); ?>">
															<input type="hidden" name="mfgCode" value="<?php echo esc_attr( $mfgCode ); ?>">
															<input type="hidden" name="description" value="<?php echo esc_attr( $detaild_description ); ?>">
															<input type="hidden" name="mfgname" value="<?php echo esc_attr( $brandname ); ?>">
															<input type="hidden" name="quantity" value="1">
															<button type="submit" class="btn btn-sm btn-outline-primary">Add to Cart <span><i class="fa fa-shopping-cart" title="Add To Cart"></i></span></button>
														</form>
													<?php else : ?>
														<strong>Not Available</strong>
													<?php endif; ?>
												</td>
											</tr>
										<?php endforeach; ?>
									</tbody>
								</table>
							</div>
							<div class="col-md-12"><div id="pagination-parts-table" class="pagination"></div></div>
						</div>
					<?php endif; ?>

					<?php $models = $result->models(); ?>
					<?php if ( ! empty( $models ) ) : ?>
						<div class="row">
							<div class="col-md-12">
								<h4>Models Results (<?php echo esc_html( $result->number_of_models() ); ?>)</h4>
								<table id="models-table" class="table table-striped table-bordered">
									<thead>
										<tr><th>Model Number</th><th>Description</th><th># of Parts</th></tr>
									</thead>
									<tbody>
										<?php foreach ( $models as $model ) :
											$modelID     = $model['modelID'] ?? '';
											$modelNumber = $model['modelNumber'] ?? '';
											$mdescription = $model['description'] ?? '';
											$numParts    = $model['numberOfParts'] ?? '';
											$modelImage  = $model['modelImage'] ?? '';
											?>
											<tr>
												<td>
													<a href="<?php echo esc_url( home_url( '/model-detail/' . $modelID ) ); ?>" class="model-link">
														<?php if ( $modelImage ) : ?><img src="<?php echo esc_url( $modelImage ); ?>" width="50" alt="<?php echo esc_attr( $modelNumber ); ?>"><?php endif; ?>
														<?php echo esc_html( $modelNumber ); ?>
													</a>
												</td>
												<td><?php echo esc_html( $mdescription ); ?></td>
												<td><?php echo esc_html( $numParts ); ?></td>
											</tr>
										<?php endforeach; ?>
									</tbody>
								</table>
							</div>
							<div class="col-md-12"><div id="pagination-models-table" class="pagination"></div></div>
						</div>
					<?php endif; ?>
				</div>
			<?php elseif ( $result && $result->has_no_results() ) : ?>
				<div class="alert alert-warning">
					<strong>No Results: </strong>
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
						<p><strong>Please try again in a moment.</strong></p>
						<button id="goHomeBtn" class="button mt-3">GO BACK TO HOME</button>
					</div>
				</div>
			<?php endif; ?>
		</div>
	</div>
</div>
<script>
document.addEventListener('DOMContentLoaded', function () {
	const goHome = document.getElementById('goHomeBtn');
	if (goHome) {
		goHome.addEventListener('click', function () {
			window.location.href = (window.EncompassEngine && EncompassEngine.homeUrl) ? EncompassEngine.homeUrl : '/';
		});
	}
});
</script>
<?php
get_footer();
