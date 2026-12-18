<?php
/**
 * Name: Blog List
 **/
?>
<?php
$crop   = 800 / 870;
$width  = 420;
$height = $width * $crop;
?>
<div class="blog-content blog-list response-content">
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
