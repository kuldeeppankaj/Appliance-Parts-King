<?php
/**
 * Supplier Hub — shared delivery-location box + nearest-warehouse panel.
 *
 * Used on BOTH storefronts:
 *   - Encompass PDP  (Hub template product-detail.php includes it)
 *   - mSupply PDP    (native WooCommerce page; LocationModule injects it)
 *
 * Expects $shub_pdp:
 *   basePN, mfgCode, partNumber : the product's supplier identifiers
 *   supplier                    : 'msupply' | 'encompass'
 *   nearest                     : nearest-warehouse block (or empty array)
 *
 * @package TechOneChildUnified
 */

defined( 'ABSPATH' ) || exit;

$shub_pdp = isset( $shub_pdp ) && is_array( $shub_pdp ) ? $shub_pdp : array();
$sp_base  = (string) ( $shub_pdp['basePN'] ?? '' );
$sp_mfg   = (string) ( $shub_pdp['mfgCode'] ?? '' );
$sp_part  = (string) ( $shub_pdp['partNumber'] ?? '' );
$sp_supp  = (string) ( $shub_pdp['supplier'] ?? '' );
$sp_near  = ( isset( $shub_pdp['nearest'] ) && is_array( $shub_pdp['nearest'] ) ) ? $shub_pdp['nearest'] : array();
$sp_has   = ! empty( $sp_near );
?>
<div class="shub-deliver" data-shub-delivery
	data-base-pn="<?php echo esc_attr( $sp_base ); ?>"
	data-mfg-code="<?php echo esc_attr( $sp_mfg ); ?>"
	data-part-number="<?php echo esc_attr( $sp_part ); ?>"
	data-supplier="<?php echo esc_attr( $sp_supp ); ?>">

	<div class="shub-deliver-bar">
		<span class="shub-deliver-pin" aria-hidden="true">&#128205;</span>
		<span class="shub-deliver-info">
			<span class="shub-deliver-caption">Deliver to</span>
			<span class="shub-deliver-label shub-location-label"><?php echo esc_html( $sp_near['customer_label'] ?? 'Set your location' ); ?></span>
		</span>
		<button type="button" class="shub-deliver-open">Change</button>
	</div>

	<div class="shub-deliver-panel" hidden>
		<div class="shub-deliver-panel-head">
			<h4>Select delivery address</h4>
			<button type="button" class="shub-deliver-close" aria-label="Close">&times;</button>
		</div>
		<div class="shub-place-search">
			<span class="shub-place-icon" aria-hidden="true">&#128269;</span>
			<input type="text" class="shub-place-input" autocomplete="off"
				placeholder="Search area, city, or ZIP code">
			<span class="shub-place-spinner" hidden aria-hidden="true"></span>
		</div>
		<ul class="shub-place-results" role="listbox"></ul>
		<button type="button" class="shub-geo-link">
			<span class="shub-geo-dot" aria-hidden="true">&#9678;</span> Use my current location
		</button>
		<span class="shub-place-msg" aria-live="polite"></span>
	</div>

	<div class="shub-nearest" data-shub-nearest<?php echo $sp_has ? '' : ' style="display:none;"'; ?>>
		<div class="shub-nearest-inner">
			<?php
			$cl = (string) ( $sp_near['customer_label'] ?? '' );
			if ( $sp_has ) :
				if ( ! empty( $sp_near['in_stock'] ) ) : ?>
					<span class="shub-nearest-stock in">&#10003; Item available<?php echo '' !== $cl ? ' for <strong>' . esc_html( $cl ) . '</strong>' : ' in your area'; ?></span>
					<?php if ( ! empty( $sp_near['delivery'] ) ) : ?>
						<span class="shub-nearest-delivery">Estimated delivery: <?php echo esc_html( (string) $sp_near['delivery'] ); ?></span>
					<?php endif; ?>
				<?php else : ?>
					<span class="shub-nearest-stock out">Not available<?php echo '' !== $cl ? ' for ' . esc_html( $cl ) : ' in your area'; ?></span>
				<?php endif;
			endif;
			?>
		</div>
	</div>
</div>
