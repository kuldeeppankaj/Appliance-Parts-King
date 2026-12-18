<?php
/**
 *
 * Name: Product Style 01
 * Shortcode: true
 * Theme Option: true
 **/
?>

<?php
global $product;
$functions = array(
    array( 'remove_action', 'woocommerce_after_shop_loop_item_title', 'woocommerce_template_loop_rating', 5 ),
    array( 'add_action', 'woocommerce_shop_loop_item_title', 'woocommerce_template_loop_rating', 5 ),
);
techone_add_action( $functions );

?>
    <div class="product-inner product-style-01 cart-tooltip-top">
        <?php
        /**
         * woocommerce_before_shop_loop_item hook.
         *
         * @removed woocommerce_template_loop_product_link_open - 10
         */
        do_action( 'woocommerce_before_shop_loop_item' );
        ?>
        <div class="product-thumb ">
            <?php
            /**
             * woocommerce_before_shop_loop_item_title hook.
             *
             * @hooked woocommerce_show_product_loop_sale_flash - 10
             * @hooked woocommerce_template_loop_product_thumbnail - 10
             */
            do_action( 'woocommerce_before_shop_loop_item_title' );
            ?>
            <?php if ( !techone_is_mobile( true ) ) :
                do_action( 'ds_techone_function_shop_loop_item_quickview' );
            endif; ?>
        </div>
        <div class="product-info equal-elem">
            <?php
            /**
             * woocommerce_shop_loop_item_title hook.
             *
             * @hooked woocommerce_template_loop_product_title - 10
             */
            do_action( 'woocommerce_shop_loop_item_title' );
            ?>
            <?php
            /**
             * woocommerce_after_shop_loop_item_title hook.
             *
             * @hooked woocommerce_template_loop_rating - 5
             * @hooked woocommerce_template_loop_price - 10
             */
            do_action( 'woocommerce_after_shop_loop_item_title' );
            ?>
        </div>
        <?php if ( !techone_is_mobile( true ) ) : ?>
            <div class="group-button tooltip-wrap tooltip-top">
                <?php
                /**
                 * woocommerce_after_shop_loop_item hook.
                 *
                 * @removed woocommerce_template_loop_product_link_close - 5
                 * @hooked woocommerce_template_loop_add_to_cart - 10
                 */
                do_action( 'woocommerce_after_shop_loop_item' );
                do_action( 'techone_function_shop_loop_item_compare' );
                do_action( 'techone_function_shop_loop_item_wishlist' );

                
                ?>
            </div>
        <?php endif; ?>
    </div>
<?php
techone_add_action( $functions, true );