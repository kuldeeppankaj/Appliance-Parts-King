<?php
/**
 * Name: Blog Grid
 **/
?>
<?php
$page_layout   = techone_page_layout();
$columns       = techone_get_option( 'blog_list_column', 2 );
$container     = techone_theme_option_meta(
    '_custom_metabox_theme_options',
    'main_container',
    'metabox_main_container'
);
$sidebar_width = 0;
$sidebar_space = 0;
$blog_space    = 15;
$crop          = 800 / 870;
if ( $page_layout['layout'] == 'left' || $page_layout['layout'] == 'right' ) {
    $sidebar_width = techone_get_option( 'sidebar_width', 270 );
    $sidebar_space = techone_get_option( 'sidebar_space', 30 );
}
$width  = ( $container - $sidebar_width - $sidebar_space - ( ( $columns - 1 ) * ( $blog_space * 2 ) ) ) / $columns;
$height = $width * $crop;
?>
<div class="blog-content blog-grid response-content"
     style="--blog-columns: <?php echo esc_attr( $columns ); ?>; --blog-space: <?php echo esc_attr( $blog_space ); ?>px;">
    <?php while ( have_posts() ): the_post(); ?>
        <article <?php post_class( 'post-item style-01' ); ?>>
            <div class="post-inner">
                <?php techone_post_thumbnail( $width, $height ); ?>
                <div class="post-info">
                    <?php techone_post_title(); ?>
                    <div class="post-metas">
                        <?php
                        if ( get_post_type() != 'product' ) {
                            techone_post_author();
                            techone_post_date_custom();
                        }
                        ?>
                    </div>
                    <?php techone_post_excerpt( 20 ); ?>
                    <?php techone_post_readmore(); ?>
                </div>
            </div>
        </article>
    <?php endwhile; ?>
</div>
<?php techone_post_pagination(); ?>
