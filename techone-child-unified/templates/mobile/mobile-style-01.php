<?php
/**
 * Name:  Mobile 01
 *
 * @var $account_link
 * @var $logo_link
 * @var $page_layout
 * @var $page_template
 **/
?>
<div class="mobile-main center-logo">
    <div class="container">
        <div class="mobile-inner">
            <div class="inner-control">
                <div class="block-menu-bar">
                    <a href="javascript:void(0)" class="menu-bar menu-toggle">
                        <span class="icon ovic-icon-menu"><span class="inner"><span></span><span></span><span></span></span></span>
                    </a>
                </div>
            </div>
            <?php echo techone_get_logo(); ?>
            <div class="inner-control">
                <div class="block-minicart">
                    <?php if ( function_exists( 'techone_header_cart_link' ) ) techone_header_cart_link( false ); ?>
                </div>
            </div>
            <?php
            // Unified search (both suppliers), native fallback if Hub absent.
            if ( shortcode_exists( 'unified_search' ) ) {
                echo do_shortcode( '[unified_search]' );
            } else {
                techone_header_search();
            }
            ?>
        </div>
    </div>
</div>
<div class="mobile-fixed">
    <div class="mobile-inner">
        <a href="<?php echo esc_url( $logo_link ); ?>" class="home-page">
            <span class="icon fa fa-home"></span>
        </a>
        <a href="<?php echo esc_url( $account_link ); ?>" class="woo-user-link">
            <span class="icon fa fa-user"></span>
        </a>
        <?php if ( $page_layout['layout'] != 'full' && $page_template == '' ) : ?>
            <a href="javascript:void(0)" class="open-sidebar">
                <span class="icon fa fa-filter"></span>
            </a>
        <?php elseif ( class_exists( 'WeDevs_Dokan' ) && dokan_is_store_page() ) : ?>
            <a href="javascript:void(0)" class="open-sidebar">
                <span class="icon fa fa-filter"></span>
            </a>
        <?php else: ?>
            <?php if ( function_exists( 'techone_header_cart_link' ) ) techone_header_cart_link( false ); ?>
        <?php endif; ?>
        <a href="javascript:void(0)" class="action-to-top">
            <span class="icon main-icon-next-2"></span>
        </a>
    </div>
</div>
