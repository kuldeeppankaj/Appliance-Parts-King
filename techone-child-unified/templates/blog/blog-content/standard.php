<?php
/**
 * Name: Blog Standard
 **/
?>
<div class="blog-content blog-standard response-content">
    <?php while ( have_posts() ): the_post(); ?>
        <article <?php post_class( 'post-item style-01' ); ?>>
            <div class="post-inner">
                <?php techone_post_thumbnail_simple(); ?>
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
                    <?php techone_post_excerpt(); ?>
                    <?php techone_post_readmore(); ?>
                </div>
            </div>
        </article>
    <?php endwhile; ?>
</div>
<?php techone_post_pagination(); ?>
