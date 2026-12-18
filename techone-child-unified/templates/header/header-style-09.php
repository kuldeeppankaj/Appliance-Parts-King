<?php
/**
 * Name: Header 09
 **/
?>
<?php
$header_submenu   = techone_theme_option_meta(
    '_custom_metabox_theme_options',
    'header_submenu',
    'metabox_header_submenu'
);
$header_submenu_2 = techone_theme_option_meta(
    '_custom_metabox_theme_options',
    'header_submenu_2',
    'metabox_header_submenu_2'
);
$header_social    = techone_theme_option_meta(
    '_custom_metabox_theme_options',
    'header_social',
    'metabox_header_social'
);
?>
<header id="header" class="header style-08 style-09">
    <?php if ( !empty( $header_submenu ) || !empty( $header_submenu_2 ) || !empty( $header_social ) ): ?>
        <div class="header-section header-top">
            <div class="container">
                <div class="header-inner">
                    <div class="header-start">
                        <?php techone_header_submenu( 'header_submenu' ); ?>
                    </div>
                    <div class="header-end">
                        <?php techone_header_submenu( 'header_submenu_2' ); ?>
                        <?php techone_header_social(); ?>
                    </div>
                </div>
            </div>
        </div>
    <?php endif; ?>
    <div class="header-section header-mid">
        <div class="container">
            <div class="header-inner">
                <?php echo techone_get_logo(); ?>
                <div class="header-end">
                    <?php techone_header_search(); ?>
                    <?php techone_header_info(); ?>
                </div>
            </div>
        </div>
    </div>
    <div class="header-section header-bot header-sticky light">
        <div class="container">
            <div class="header-inner megamenu-wrap">
                <?php techone_vertical_menu(); ?>
                <?php techone_header_menu_bar(); ?>
                <div class="box-header-nav">
                    <?php techone_primary_menu(); ?>
                </div>
                <div class="header-control">
                    <div class="inner-control">
                        <?php
                        if ( function_exists( 'techone_header_wishlist' ) ) techone_header_wishlist();
                        if ( function_exists( 'techone_header_mini_cart' ) ) techone_header_mini_cart();
                        ?>
                    </div>
                </div>
            </div>
        </div>
    </div>
</header>
