<?php
/**
 * Additional Information tab
 *
 * This template can be overridden by copying it to yourtheme/woocommerce/single-product/tabs/additional-information.php.
 *
 * HOWEVER, on occasion WooCommerce will need to update template files and you
 * (the theme developer) will need to copy the new files to your theme to
 * maintain compatibility. We try to do this as little as possible, but it does
 * happen. When this occurs the version of the template file will be bumped and
 * the readme will list any important changes.
 *
 * @see     https://woocommerce.com/document/template-structure/
 * @package WooCommerce\Templates
 * @version 3.0.0
 */

defined( 'ABSPATH' ) || exit;

global $product;

$heading = apply_filters( 'woocommerce_product_additional_information_heading', __( 'Additional information', 'woocommerce' ) );
$weight = $product->get_weight();
$dimensions = get_us_style_product_dimensions( $product->get_id() );


if ( empty( $weight ) && empty( $dimensions ) ) {
    return; // Nothing to display
}
?>

<?php if ( $heading ) : ?>
	<h2><?php echo esc_html( $heading ); ?></h2>
<?php endif; ?>
<div class="product-metrics-grid">
    <?php if ( $weight ) : ?>
        <div class="metric-item">
            <span class="metric-label"><?php esc_html_e( 'Weight', 'woocommerce' ); ?></span>
            <span class="metric-value"><?php echo esc_html( $weight . ' ' . get_option( 'woocommerce_weight_unit' ) ); ?></span>
        </div>
    <?php endif; ?>

    <?php if ( $dimensions ) : ?>
        <div class="metric-item">
            <span class="metric-label"><?php esc_html_e( 'Dimensions', 'woocommerce' ); ?></span>
            <span class="metric-value"><?php echo esc_html( $dimensions ); ?></span>
        </div>
    <?php endif; ?>
</div>

<?php //do_action( 'woocommerce_product_additional_information', $product ); ?>
