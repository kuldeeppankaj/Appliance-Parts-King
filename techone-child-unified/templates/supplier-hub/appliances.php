<?php
/**
 * Supplier Hub — "Shop Appliance Parts" home widget.
 *
 * PRESENTATION ONLY. Rendered by the [supplier_hub_appliances] shortcode, which
 * passes $hub_data. A static category grid; each tile links to the unified
 * search for that appliance keyword. Images live in this theme's
 * assets/images/homeappliance/ folder.
 *
 * Expected $hub_data:
 *   items      : array of [ label, image (filename), search_url ]
 *   brands_url : URL for the "See All Brand Parts" button
 *
 * @package TechOneChildUnified
 */

defined( 'ABSPATH' ) || exit;

/** @var array $hub_data */
$hub_data = isset( $hub_data ) && is_array( $hub_data ) ? $hub_data : array();

$items      = $hub_data['items'] ?? array();
$brands_url = $hub_data['brands_url'] ?? home_url( '/by-brands/' );
$image_base = get_stylesheet_directory_uri() . '/assets/images/homeappliance/';
?>
<section class="featured-appliances" aria-labelledby="appliance-section-title">
	<h2 id="appliance-section-title">Shop Appliance Parts</h2>

	<div class="intro-text">
		<p>
			Repair parts, troubleshooting how-to videos, and repair instructions — simply enter your appliance model
			number in the search to find everything you need.
			We only sell <strong>OEM (Original Equipment Manufacturer)</strong> parts, ensuring quality replacements at
			wholesale prices.
		</p>
	</div>

	<div class="appliance-grid">
		<?php foreach ( $items as $item ) :
			$label = (string) ( $item['label'] ?? '' );
			$image = (string) ( $item['image'] ?? '' );
			if ( '' === $label ) {
				continue;
			}
			?>
			<div class="grid-item">
				<a href="<?php echo esc_url( $item['search_url'] ?? '#' ); ?>" target="_blank" rel="noopener noreferrer">
					<img class="grid-item-image" loading="lazy"
						src="<?php echo esc_url( $image_base . $image ); ?>"
						alt="<?php echo esc_attr( $label ); ?>">
					<span class="grid-item-name"><?php echo esc_html( $label ); ?> Parts</span>
				</a>
			</div>
		<?php endforeach; ?>
	</div>

	<div class="see-all">
		<a href="<?php echo esc_url( $brands_url ); ?>" class="button" target="_blank" rel="noopener noreferrer">See All Brand Parts →</a>
	</div>
</section>
