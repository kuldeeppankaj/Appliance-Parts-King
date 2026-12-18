<?php
while ( have_posts() ): the_post(); ?>
    <article id="post-<?php the_ID(); ?>" <?php post_class( 'post-item post-single' ); ?>>
        <div class="post-inner">
            <?php if ( has_post_thumbnail() ) : ?>
                <div class="post-thumb">
                    <?php the_post_thumbnail( 'full' ); ?>
                </div>
            <?php endif; ?>
            <?php
            techone_post_title( false );
            ?>
            <?php if ( !isset( $_GET['elementor-preview'] ) ) : ?>
                <div class="post-metas">
                    <?php
                    if ( get_post_type() != 'product' ) {
                        techone_post_author();
                        techone_get_term_list( 'category', esc_html__( 'Post in:', 'techone' ) );
                        techone_post_date_custom();
                    }
                    ?>
                </div>
            <?php endif; ?>
            <?php
            techone_post_content();
            techone_get_term_list( 'post_tag', esc_html__( 'Tags:', 'techone' ) );
            techone_post_share();
            techone_author_info();
            ?>
        </div>
        <?php
        /*If comments are open or we have at least one comment, load up the comment template.*/
        if ( comments_open() || get_comments_number() ) comments_template();
        ?>
    </article>
<?php endwhile;