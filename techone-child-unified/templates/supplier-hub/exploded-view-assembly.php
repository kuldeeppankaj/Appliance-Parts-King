<?php
/**
 * Supplier Hub — runtime exploded view / interactive assembly browser.
 *
 * PRESENTATION ONLY. Loaded by the Supplier Hub plugin's template loader,
 * which passes a display-ready $hub_data array. This view calls no supplier
 * APIs and degrades gracefully when $hub_data is empty.
 *
 * Clicking an assembly loads its parts + diagram from a REST endpoint. The
 * REST base URL and nonce are printed into a container's data-attributes
 * (rather than read from a plugin JS global) so the Hub supplies them.
 *
 * Expected $hub_data:
 *   state        : 'success' | 'empty' | 'error'
 *   assemblies   : array of [ Id, ParentName, ImageUrl, Name ] (slider items)
 *   rest_url     : REST base URL (assembly-parts is appended by the inline JS)
 *   nonce        : REST nonce (sent as X-WP-Nonce)
 *   brand        : manufacturer/brand code (posted to the endpoint)
 *   view_id      : exploded view id (posted to the endpoint)
 *   model        : model number (posted to the endpoint)
 *   back_url     : "Back" link target for the empty state
 *
 * @package TechOneChildUnified
 */

defined( 'ABSPATH' ) || exit;

/** @var array $hub_data */
$hub_data = isset( $hub_data ) && is_array( $hub_data ) ? $hub_data : array();

$state      = $hub_data['state'] ?? 'empty';
$assemblies = $hub_data['assemblies'] ?? array();
$rest_url   = $hub_data['rest_url'] ?? '';
$nonce      = $hub_data['nonce'] ?? '';
$brand      = $hub_data['brand'] ?? '';
$view_id    = $hub_data['view_id'] ?? '';
$model      = $hub_data['model'] ?? '';
$back_url   = $hub_data['back_url'] ?? home_url( '/' );

get_header( 'shop' );
?>
<div id="content" class="container site-content">
	<div id="primary" class="content-area">
		<main id="main" class="site-main" role="main">
			<?php if ( 'success' === $state && $assemblies ) : ?>
				<div class="model-page-section">
					<div class="exploded-view-assembly-container"
						data-rest-url="<?php echo esc_url( $rest_url ); ?>"
						data-nonce="<?php echo esc_attr( $nonce ); ?>"
						data-brand="<?php echo esc_attr( $brand ); ?>"
						data-view-id="<?php echo esc_attr( $view_id ); ?>"
						data-model="<?php echo esc_attr( $model ); ?>">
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
							<div class="loader-overlay" style="display:none;">
								<span class="shub-spinner" aria-label="Loading"></span>
							</div>
							<div class="vector_image_part_list_section" style="display:none;">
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
					<a class="button" href="<?php echo esc_url( $back_url ); ?>">Back</a>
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
		const $container = $(this).closest('.exploded-view-assembly-container');
		const restUrl = $container.data('rest-url') || '';
		const nonce = $container.data('nonce') || '';
		const brand = $container.data('brand') || '';
		const view_id = $container.data('view-id') || '';
		const modelNumber = $container.data('model') || '';
		const assemblyId = $(this).data('assembly-id');

		// Highlight the active assembly card.
		$('.exploded-slider .thumbnail-card').removeClass('is-active');
		$(this).closest('.thumbnail-card').addClass('is-active');

		$('.loader-overlay').show();

		$.ajax({
			url: restUrl + 'assembly-parts',
			type: 'POST',
			beforeSend: function (xhr) { xhr.setRequestHeader('X-WP-Nonce', nonce); },
			data: { assemblyId: assemblyId, modelNumber: modelNumber, brand: brand, viewId: view_id },
			success: function (data) {
				if (data && data.assembly) {
					$('#part-results').html(data.parts_html);
					jQuery(document).trigger('partsLoaded'); // custom-script.js repaginates the new list
					const assembly = data.assembly[0];
					$('.vector_image_part_list_section .assembly-heading').html(assembly ? assembly.Name : '');
					$('.vector_image_part_list_section').addClass('show').show(); // reveal (was display:none until a card is chosen)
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
	if (typeof L === 'undefined' || !ImageUrl) { return; }

	// The server-side image size can be unavailable (getimagesize needs remote
	// fetch and often fails). Fall back to the image's natural dimensions read
	// in the browser, so the diagram always renders.
	function draw(w, h) {
		if (!w || !h) { w = 1000; h = 1000; } // last-resort square

		const container = document.getElementById('map-container');
		if (!container) { return; }
		const oldMap = document.getElementById('map');
		if (oldMap) { oldMap.remove(); }
		const newMap = document.createElement('div');
		newMap.setAttribute('id', 'map');
		container.appendChild(newMap);

		var map = L.map('map', { crs: L.CRS.Simple, minZoom: -2, maxZoom: 3 });
		var bounds = [[0, 0], [h, w]];
		L.imageOverlay(ImageUrl, bounds).addTo(map);
		map.fitBounds(bounds);
		setTimeout(function () { map.invalidateSize(); map.fitBounds(bounds); }, 200);

		(hotSpotsData || []).forEach(function (hotspot) {
			if (!hotspot.TopLeft || !hotspot.BottomRight) { return; }
			const tag = hotspot.Tag;
			const centerX = (hotspot.TopLeft.X + hotspot.BottomRight.X) / 2;
			const centerY = (hotspot.TopLeft.Y + hotspot.BottomRight.Y) / 2;
			L.circle([h - centerY, centerX], { radius: 35, color: '#fcc81d', fillColor: '#fcc81d', fillOpacity: 0.6 })
				.addTo(map).bindPopup(Name + ': ' + tag)
				.on('click', function () { handleTagClick(tag); });
		});
	}

	if (image_width > 0 && image_height > 0) {
		draw(image_width, image_height);
	} else {
		var probe = new Image();
		probe.onload = function () { draw(probe.naturalWidth, probe.naturalHeight); };
		probe.onerror = function () { draw(1000, 1000); };
		probe.src = ImageUrl;
	}
}

/**
 * Filter the parts list to the clicked hotspot's part.
 * Matches the live site: find the part whose data-tag equals the hotspot tag,
 * put its SKU into the search box, and trigger the shared pagination/search
 * (custom-script.js) which filters + repaginates the list.
 */
function handleTagClick( tag ) {
	var $firstMatch = jQuery( '.product_list_widget li[data-tag="' + tag + '"]' ).first();
	if ( $firstMatch.length && $firstMatch.data( 'sku' ) ) {
		var sku = $firstMatch.data( 'sku' );
		jQuery( '#product-search' ).val( sku ).trigger( 'input' );
		jQuery( 'html, body' ).animate( { scrollTop: jQuery( '#part-results' ).offset().top - 150 }, 500 );
	}
}
</script>
