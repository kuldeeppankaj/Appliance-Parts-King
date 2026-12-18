<?php
/**
 * Name: Header 01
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
<header id="header" class="header style-01">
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
                    <?php
                    // Unified search (both suppliers). Falls back to the native
                    // parent-theme search if the Supplier Hub shortcode is absent.
                    if ( shortcode_exists( 'unified_search' ) ) {
                        echo do_shortcode( '[unified_search]' );
                    } else {
                        techone_header_search();
                    }
                    ?>
                    <?php techone_header_info(); ?>
                    <div class="header-control">
                        <div class="inner-control">
                            <?php
                            if ( function_exists( 'techone_header_mini_cart' ) ) techone_header_mini_cart();
                            ?>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
    <div class="header-section header-bot header-sticky">
        <div class="container">
            <div class="header-inner megamenu-wrap">
                <?php techone_vertical_menu(); ?>
                <?php techone_header_menu_bar(); ?>
                <div class="box-header-nav">
                    <?php techone_primary_menu(); ?>
                </div>
            </div>
        </div>
    </div>
</header>
