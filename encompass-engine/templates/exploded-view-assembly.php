<?php
/**
 * Encompass — Exploded view / interactive assembly.
 *
 * Ported from templates-parts/exploded-view-assembly.php. Assembly list via
 * AssemblyRepository; clicking an assembly loads its parts + diagram from the
 * REST endpoint (encompass/v1/assembly-parts) instead of admin-ajax.
 *
 * Override: copy to {your-theme}/encompass-engine/exploded-view-assembly.php
 *
 * @package EncompassEngine
 */

defined( 'ABSPATH' ) || exit;

get_header( 'shop' );

$modelNumber    = get_query_var( 'modelNumber' );
$brandCode      = get_query_var( 'brandCode' );
$explodedViewID = get_query_var( 'explodedViewID' );
$mode_id        = $brandCode . $modelNumber;

$list       = encompass_engine()->service( \EncompassEngine\Repository\AssemblyRepository::class )->list_for( $brandCode, $explodedViewID );
$assemblies = $list['assemblies'] ?? array();
?>
<div id="content" class="container site-content">
	<div id="primary" class="content-area">
		<main id="main" class="site-main" role="main">
			<?php if ( $assemblies ) : ?>
				<div class="model-page-section">
					<div class="exploded-view-assembly-container">
						<div class="">
							<div class="row mb-4 align-items-center">
								<div class="col-md-12">
									<div class="brand-image"></div>
									<h2 class="exploded-heading">How to navigate the exploded view</h2>
									<ol class="instruction-list">
										<li>Choose an assembly.</li>
										<li>Click on your desired part.</li>
										<li>Your part will be displayed in the part list.</li>
									</ol>
								</div>
							</div>
							<div class="row mb-4 assembly-list">
								<div class="col-md-12">
									<div class="exploded-slider slick-slider">
										<?php foreach ( $assemblies as $assembly ) : ?>
											<div class="thumbnail-card">
												<a href="#" data-assembly-id="<?php echo esc_attr( $assembly['Id'] ?? '' ); ?>" data-assembly-parentname="<?php echo esc_attr( $assembly['ParentName'] ?? '' ); ?>" class="assembly-link">
													<img src="<?php echo esc_url( $assembly['ImageUrl'] ?? '' ); ?>" alt="">
													<p><?php echo esc_html( $assembly['Name'] ?? '' ); ?></p>
												</a>
											</div>
										<?php endforeach; ?>
									</div>
								</div>
							</div>
							<div class="loader-container"></div>
							<div class="vector_image_part_list_section">
								<div class="row mb-4 assembly-details">
									<div class="col-md-12"><h2 class="assembly-heading"></h2></div>
									<div class="col-md-6">
										<div class="wrap-image-map dragarea" id="map-container"><div id="map"></div></div>
									</div>
									<div class="col-md-6">
										<div id="part-results" class="part-results"></div>
									</div>
								</div>
							</div>
						</div>
					</div>
				</div>
			<?php else : ?>
				<section class="error-404 not-found">
					<h2 class="subtitle">OOPS, EXPLODED ASSEMBLIES NOT FOUND</h2>
					<p class="desc">We are very sorry for the inconvenience.<br>It looks like there are no exploded assemblies.</p>
					<a class="button" href="<?php echo esc_url( home_url( '/model-detail/' . $mode_id ) ); ?>">Back</a>
				</section>
			<?php endif; ?>
		</main>
	</div>
</div>
<?php get_footer( 'shop' ); ?>
<script>
jQuery(document).ready(function ($) {
	if ($.fn.slick) {
		$('.exploded-slider').slick({ slidesToShow: 5, slidesToScroll: 1, infinite: false, arrows: true, responsive: [{ breakpoint: 768, settings: { slidesToShow: 2 } }] });
	}

	$('.exploded-slider').on('click', '.assembly-link', function (e) {
		e.preventDefault();
		const brand = '<?php echo esc_js( $brandCode ); ?>';
		const view_id = '<?php echo esc_js( $explodedViewID ); ?>';
		const assemblyId = $(this).data('assembly-id');
		const modelNumber = '<?php echo esc_js( $modelNumber ); ?>';

		$('.loader-overlay').show();

		$.ajax({
			url: EncompassEngine.restUrl + 'assembly-parts',
			type: 'POST',
			beforeSend: function (xhr) { xhr.setRequestHeader('X-WP-Nonce', EncompassEngine.nonce); },
			data: { assemblyId: assemblyId, modelNumber: modelNumber, brand: brand, viewId: view_id },
			success: function (data) {
				if (data && data.assembly) {
					$('#part-results').html(data.parts_html);
					jQuery(document).trigger('partsLoaded');
					const assembly = data.assembly[0];
					$('.vector_image_part_list_section .assembly-heading').html(assembly ? assembly.Name : '');
					$('.vector_image_part_list_section').addClass('show');
					if (assembly && assembly.ImageUrl) {
						call_leaflet_map(assembly.ImageUrl, data.image_width, data.image_height, assembly.HotSpots || [], assembly.Name);
						jQuery('html, body').animate({ scrollTop: jQuery('.vector_image_part_list_section').offset().top - 100 }, 500);
					}
				}
				$('.loader-overlay').hide();
			},
			error: function () { $('.loader-overlay').hide(); alert('Something went wrong.'); }
		});
	});
});

function call_leaflet_map(ImageUrl, image_width, image_height, hotSpotsData, Name) {
	if (typeof L === 'undefined') { return; }
	const oldMap = document.getElementById('map');
	if (oldMap) { oldMap.remove(); }
	const newMap = document.createElement('div');
	newMap.setAttribute('id', 'map');
	document.getElementById('map-container').appendChild(newMap);

	var map = L.map('map', { crs: L.CRS.Simple, minZoom: -1, maxZoom: 2 });
	var bounds = [[0, 0], [image_height, image_width]];
	L.imageOverlay(ImageUrl, bounds).addTo(map);
	map.fitBounds(bounds);

	(hotSpotsData || []).forEach(function (hotspot) {
		const tag = hotspot.Tag;
		const centerX = (hotspot.TopLeft.X + hotspot.BottomRight.X) / 2;
		const centerY = (hotspot.TopLeft.Y + hotspot.BottomRight.Y) / 2;
		const leafletY = image_height - centerY;
		const leafletX = centerX;
		L.circle([leafletY, leafletX], { radius: 35, color: '#fcc81d', fillColor: '#fcc81d', fillOpacity: 0.6 })
			.addTo(map).bindPopup(Name + ': ' + tag)
			.on('click', function () { handleTagClick(tag); });
	});
}

function handleTagClick(tag) {
	const $firstMatch = jQuery('.product_list_widget li[data-tag="' + tag + '"]').first();
	if ($firstMatch.length && $firstMatch.data('sku')) {
		jQuery('.product_list_widget li').hide();
		const sku = $firstMatch.data('sku');
		jQuery('#product-search').val(sku).trigger('input');
		$firstMatch.show();
		jQuery('html, body').animate({ scrollTop: jQuery('#part-results').offset().top - 150 }, 500);
	}
}
</script>
