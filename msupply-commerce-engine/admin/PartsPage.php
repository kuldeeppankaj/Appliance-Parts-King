<?php
/**
 * @package MSCE
 */

namespace MSCE\Admin;

use MSCE\Catalog\CatalogBuilder;

defined( 'ABSPATH' ) || exit;

/**
 * "Parts" screen under the mSupply Engine menu: a read-only, paginated list of the
 * parts stored in the database, with image, so the admin can see what is there.
 */
final class PartsPage {

    const SLUG            = 'msce-parts';
    const PER_PAGE_OPTION = 'msce_parts_per_page';

    /** Registers the submenu entry; returns the page hook suffix. */
    public static function add_menu() {
        $hook = add_submenu_page(
            Admin::MENU_SLUG,
            __( 'Parts', 'msupply-commerce-engine' ),
            __( 'Parts', 'msupply-commerce-engine' ),
            Admin::CAPABILITY,
            self::SLUG,
            [ __CLASS__, 'render' ]
        );
        if ( $hook ) {
            add_action( 'load-' . $hook, [ __CLASS__, 'screen_options' ] );
        }
        add_filter( 'set_screen_option_' . self::PER_PAGE_OPTION, [ __CLASS__, 'save_screen_option' ], 10, 3 );
        return $hook;
    }

    public static function screen_options() {
        add_screen_option( 'per_page', [
            'label'   => __( 'Parts per page', 'msupply-commerce-engine' ),
            'default' => 20,
            'option'  => self::PER_PAGE_OPTION,
        ] );
    }

    public static function save_screen_option( $keep, $option, $value ) {
        return max( 1, min( 200, (int) $value ) );
    }

    public static function render() {
        if ( ! current_user_can( Admin::CAPABILITY ) ) {
            wp_die( esc_html__( 'Insufficient permissions.', 'msupply-commerce-engine' ), 403 );
        }

        $table = new PartsTable();
        $table->prepare_items();

        $totals   = get_option( CatalogBuilder::TOTALS_OPTION, [] );
        $in_shop  = is_array( $totals ) && isset( $totals['products'] ) ? (int) $totals['products'] : 0;
        $in_parts = PartsTable::total_parts();
        ?>
        <div class="wrap">
            <h1 class="wp-heading-inline"><?php esc_html_e( 'Parts', 'msupply-commerce-engine' ); ?></h1>
            <hr class="wp-header-end">

            <p class="description">
                <?php
                printf(
                    /* translators: 1: parts in database, 2: parts built into the shop catalogue */
                    esc_html__( '%1$s parts are stored in the database; %2$s are built into the shop catalogue. This list is read-only: parts come from the price file and cannot be edited here.', 'msupply-commerce-engine' ),
                    '<strong>' . esc_html( number_format_i18n( $in_parts ) ) . '</strong>',
                    '<strong>' . esc_html( number_format_i18n( $in_shop ) ) . '</strong>'
                );
                ?>
            </p>

            <?php $table->views(); ?>

            <form method="get">
                <input type="hidden" name="page" value="<?php echo esc_attr( self::SLUG ); ?>">
                <?php
                $table->search_box( __( 'Search parts', 'msupply-commerce-engine' ), 'msce-part' );
                $table->display();
                ?>
            </form>
        </div>
        <style>
            .wp-list-table.parts .column-image { width: 72px; }
            .wp-list-table.parts .column-list, .wp-list-table.parts .column-onhand { width: 90px; }
            .wp-list-table.parts .column-stock, .wp-list-table.parts .column-catalogue { width: 90px; }
            .wp-list-table.parts td { vertical-align: middle; }
        </style>
        <?php
    }
}
