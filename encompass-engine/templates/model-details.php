<?php
/**
 * Encompass — Model detail.
 *
 * Ported from templates-parts/encompass-model-details.php. Data via
 * ModelRepository + SearchRepository. errorCode 100 = parts list;
 * -206 = the model has multiple variations to choose from.
 *
 * Override: copy to {your-theme}/encompass-engine/model-details.php
 *
 * @package EncompassEngine
 */

defined( 'ABSPATH' ) || exit;

get_header();

$model_id       = get_query_var( 'model_id' );
$modelVariation = isset( $_GET['variation'] ) ? sanitize_text_field( wp_unslash( $_GET['variation'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
$modelNumber    = substr( (string) $model_id, 3 );

if ( ! $model_id ) {
	echo '<p class="text-center mt-5">No model ID provided.</p>';
	get_footer();
	return;
}

$model_repo  = encompass_engine()->service( \EncompassEngine\Repository\ModelRepository::class );
$search_repo = encompass_engine()->service( \EncompassEngine\Repository\SearchRepository::class );

$model_obj     = $model_repo->find( $model_id, $modelVariation );
$search         = $search_repo->search( $modelNumber );
$modelesdetail  = $search ? $search->models() : array();
$modeldescription = $modelesdetail[0]['description'] ?? '';
$data           = $model_obj ? $model_obj->data() : array();

if ( $model_obj && $model_obj->is_success() ) :
	$imageUrl = $data['smallImageURL'] ?? '';
	$params   = array();
	parse_str( (string) wp_parse_url( $imageUrl, PHP_URL_QUERY ), $params );
	$mfgCode   = $params['mfgCode'] ?? '';
	$brand_img = 'https://encompass-11307.kxcdn.com/sharedImages/manufacturerLogos/' . strtolower( $mfgCode ) . '.png';
	if ( '/sharedImages/no_picture_t.jpg' === $imageUrl || '' === $imageUrl ) {
		$imageUrl = 'https://encompass-11307.kxcdn.com/sharedImages/no_picture_t.jpg';
	}
	?>
	<div id="content" class="container site-content sidebar-full">
		<div class="mt-5">
			<div class="row">
				<div class="col-md-4 text-center">
					<img src="<?php echo esc_url( $imageUrl ); ?>" alt="Model Image" class="img-fluid rounded shadow">
				</div>
				<div class="col-md-2 text-center"></div>
				<div class="col-md-6 model-detail-col">
					<div class="product-details">
						<h6><strong>Manufacturer</strong></h6>
						<img src="<?php echo esc_url( $brand_img ); ?>">
						<h6><strong>Model Number</strong></h6>
						<p><?php echo esc_html( $modelNumber ); ?></p>
						<h6><strong>Description</strong></h6>
						<p><?php echo esc_html( $modeldescription ? $modeldescription : 'No description available' ); ?></p>
						<?php if ( ! empty( $data['explodedViewID'] ) ) :
							$ev_modelNumber  = $modelesdetail[0]['modelNumber'] ?? $modelNumber;
							$ev_brandCode    = $modelesdetail[0]['mfgCode'] ?? '';
							$explodedViewID  = $data['explodedViewID'];
							$explodedviewurl = home_url( '/exploded/' ) . $ev_modelNumber . '/' . $ev_brandCode . '/' . $explodedViewID;
							?>
							<h6><strong>Interactive Exploded View</strong></h6>
							<div class="exploded-view">
								<a href="<?php echo esc_url( $explodedviewurl ); ?>">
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
					<div class="table-responsive">
						<table id="parts-table" class="table table-striped table-bordered">
							<thead><tr><th>Part Number</th><th>Description</th></tr></thead>
							<tbody>
								<?php if ( ! empty( $data['parts'] ) ) : ?>
									<?php foreach ( $data['parts'] as $part ) :
										$partNumber = preg_replace( '/[^A-Za-z0-9\-]/', '_', (string) ( $part['partNumber'] ?? '' ) );
										$basePN     = $part['basePN'] ?? '';
										$mfgname    = $part['mfgName'] ?? '';
										$pMfgCode   = $part['mfgCode'] ?? '';
										$partDescription = $part['partDescription'] ?? '';
										$product_url = home_url( '/product/' ) . $mfgname . '/' . $partNumber . '/' . $basePN . '/' . $pMfgCode;
										?>
										<tr>
											<td>
												<a href="<?php echo esc_url( $product_url ); ?>" class="part-link" data-part="<?php echo esc_attr( $partNumber ); ?>">
													<?php if ( ! empty( $part['smallImageURL'] ) ) : ?><img src="<?php echo esc_url( $part['smallImageURL'] ); ?>" width="50" alt="<?php echo esc_attr( $partNumber ); ?>"><?php endif; ?>
													<?php echo esc_html( $partNumber ); ?>
												</a>
											</td>
											<td><?php echo esc_html( $mfgname . ' ' . $partDescription ); ?></td>
										</tr>
									<?php endforeach; ?>
								<?php else : ?>
									<tr><td colspan="2" class="text-center">No parts found</td></tr>
								<?php endif; ?>
							</tbody>
						</table>
					</div>
				</div>
			</div>
			<div id="pagination-parts-table" class="pagination"></div>
		</div>
	</div>
	<?php
elseif ( $model_obj && $model_obj->has_variations() ) :
	$variations = $model_obj->variations();
	$imageUrl   = $model_obj->small_image_url();
	$params     = array();
	parse_str( (string) wp_parse_url( $imageUrl, PHP_URL_QUERY ), $params );
	$mfgCode   = $params['mfgCode'] ?? '';
	$brand_img = 'https://encompass-11307.kxcdn.com/sharedImages/manufacturerLogos/' . strtolower( $mfgCode ) . '.png';
	?>
	<div id="content" class="container site-content sidebar-full">
		<div class="container mt-5">
			<div class="row">
				<div class="col-md-4 text-center">
					<div class="product-details">
						<h6><strong>Manufacturer</strong></h6>
						<img src="<?php echo esc_url( $brand_img ); ?>" />
						<h6><strong>Model Number</strong></h6>
						<p><?php echo esc_html( $modelNumber ); ?></p>
						<h6><strong>Description</strong></h6>
						<p><?php echo esc_html( $modeldescription ? $modeldescription : 'No description available' ); ?></p>
					</div>
				</div>
				<div class="col-md-8">
					<p>This model has multiple variations. Here is an example of how to locate your Version</p>
					<img src="<?php echo esc_url( $model_obj->variation_image() ); ?>" alt="Model Image" class="img-fluid rounded shadow">
				</div>
			</div>
			<div class="row mt-5">
				<div class="col-md-12">
					<p class="my-3">Please choose your Version from the list below, so that we can take you to your specific list of parts for model <?php echo esc_html( $modelNumber ); ?>.</p>
					<div class="table-responsive">
						<table class="table table-striped table-bordered">
							<thead><tr><th>Version</th></tr></thead>
							<tbody>
								<?php if ( ! empty( $variations ) ) : ?>
									<?php foreach ( $variations as $variant ) : ?>
										<tr>
											<td>
												<a href="<?php echo esc_url( add_query_arg( array( 'model_id' => $model_id, 'variation' => $variant ), home_url( '/model-detail/' ) ) ); ?>" class="model-link">
													<?php echo esc_html( $modelNumber . ' - ' . $variant ); ?>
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
endif;

get_footer();
