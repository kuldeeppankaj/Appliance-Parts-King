<?php
/**
 * Shown (HTTP 503, never cached) when the catalogue database could not answer in time.
 *
 * @package MSCE
 */

defined( 'ABSPATH' ) || exit;

get_header( 'shop' );
?>
<div id="content" class="container site-content sidebar-full shop-page msce-storefront msce-storefront-busy">
	<div id="primary" class="content-area">
		<main id="main" class="site-main">
			<p class="woocommerce-info"><?php esc_html_e( 'The catalogue is very busy right now. Please try again in a moment.', 'msupply-commerce-engine' ); ?></p>
		</main>
	</div>
</div>
<?php
get_footer( 'shop' );
