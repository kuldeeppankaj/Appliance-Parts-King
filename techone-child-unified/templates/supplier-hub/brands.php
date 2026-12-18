<?php
/**
 * Supplier Hub — Brands listing ("Browse by Manufacturers").
 *
 * PRESENTATION ONLY. Rendered by the [supplier_hub_brands] shortcode, which
 * passes $hub_data. A–Z filtering is client-side over the loaded grid. Each
 * brand links to the unified search for that brand.
 *
 * Expected $hub_data:
 *   brands  : array of [ name, logo, letter, search_url ]
 *   letters : array of present first-letters (A–Z, maybe '#')
 *   total   : int
 *
 * @package TechOneChildUnified
 */

defined( 'ABSPATH' ) || exit;

/** @var array $hub_data */
$hub_data = isset( $hub_data ) && is_array( $hub_data ) ? $hub_data : array();

$brands  = $hub_data['brands'] ?? array();
$letters = $hub_data['letters'] ?? array();
$total   = (int) ( $hub_data['total'] ?? count( $brands ) );

$alphabet = range( 'A', 'Z' );
?>
<div class="shub-brands">
	<div class="alpha-text">
		<p>Millions of parts available for same day shipping from all of our trusted brands. Browse through the companies below to find the original replacement parts you need. Find your consumer electronics, appliance, HVAC, computer and imaging products.</p>
	</div>
	<div class="shub-brands-alpha">
		<a href="#" class="shub-alpha active" data-letter="">All</a>
		<?php foreach ( $alphabet as $L ) :
			$has = in_array( $L, (array) $letters, true );
			?>
			<a href="#" class="shub-alpha<?php echo $has ? '' : ' is-empty'; ?>" data-letter="<?php echo esc_attr( $L ); ?>"><?php echo esc_html( $L ); ?></a>
		<?php endforeach; ?>
	</div>

	<h2 class="shub-brands-title">Browse by Manufacturers</h2>

	<?php if ( $total > 0 ) : ?>
		<div class="shub-brands-grid" id="shub-brands-grid">
			<?php foreach ( $brands as $b ) :
				$name = (string) ( $b['name'] ?? '' );
				?>
				<a class="shub-brand-item"
					href="<?php echo esc_url( $b['search_url'] ?? '#' ); ?>"
					data-letter="<?php echo esc_attr( $b['letter'] ?? '' ); ?>"
					title="<?php echo esc_attr( $name ); ?>">
					<?php if ( ! empty( $b['logo'] ) ) : ?>
						<img src="<?php echo esc_url( $b['logo'] ); ?>" alt="<?php echo esc_attr( $name ); ?>" loading="lazy"
							onerror="this.style.display='none';this.nextElementSibling.style.display='block';">
						<span class="shub-brand-name" style="display:none;"><?php echo esc_html( $name ); ?></span>
					<?php else : ?>
						<span class="shub-brand-name"><?php echo esc_html( $name ); ?></span>
					<?php endif; ?>
				</a>
			<?php endforeach; ?>
		</div>
		<p class="shub-brands-empty" style="display:none;">No manufacturers found for this letter.</p>
	<?php else : ?>
		<p class="shub-brands-empty">Brand data is temporarily unavailable. Please try again shortly.</p>
	<?php endif; ?>
</div>

<script>
(function () {
	var grid = document.getElementById('shub-brands-grid');
	if (!grid) { return; }
	var items = Array.prototype.slice.call(grid.querySelectorAll('.shub-brand-item'));
	var alpha = Array.prototype.slice.call(document.querySelectorAll('.shub-brands-alpha .shub-alpha'));
	var empty = document.querySelector('.shub-brands-empty');

	function filter(letter) {
		var shown = 0;
		items.forEach(function (it) {
			var match = !letter || (it.getAttribute('data-letter') || '') === letter;
			it.style.display = match ? '' : 'none';
			if (match) { shown++; }
		});
		if (empty) { empty.style.display = shown === 0 ? 'block' : 'none'; }
	}

	alpha.forEach(function (a) {
		a.addEventListener('click', function (e) {
			e.preventDefault();
			if (a.classList.contains('is-empty')) { return; }
			alpha.forEach(function (x) { x.classList.remove('active'); });
			a.classList.add('active');
			filter(a.getAttribute('data-letter') || '');
		});
	});
})();
</script>
