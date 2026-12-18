<?php
/**
 * @package MSCE
 */

namespace MSCE\Admin\Settings;

use MSCE\Admin\Admin;

defined( 'ABSPATH' ) || exit;

final class Settings {

    const PAGE_SLUG    = 'msce-settings';
    const NONCE_ACTION = 'msce_save_settings';
    const SAVE_ACTION  = 'msce_save_settings';

    /** @var array<string,AbstractTab> */
    private $tabs = [];

    public function register() {
        $this->register_tabs();
        add_action( 'admin_post_' . self::SAVE_ACTION, [ $this, 'handle_save' ] );
    }

    public function register_tabs() {
        $tabs = [
            new Tabs\GeneralTab(),
            new Tabs\ApiTab(),
            new Tabs\ImportTab(),
            new Tabs\BrandsTab(),
            new Tabs\CategoriesTab(),
            new Tabs\CatalogTab(),
            new Tabs\InventoryTab(),
            new Tabs\ShippingTab(),
            new Tabs\OrdersTab(),
        ];

        $tabs = apply_filters( 'msce_settings_tabs', $tabs );

        foreach ( $tabs as $tab ) {
            if ( $tab instanceof AbstractTab ) {
                $this->tabs[ $tab->slug() ] = $tab;
            }
        }
    }

    /** @return array<string,AbstractTab> */
    public function tabs() {
        return $this->tabs;
    }

    public function render() {
        if ( ! current_user_can( Admin::CAPABILITY ) ) {
            wp_die( esc_html__( 'You do not have permission to view this page.', 'msupply-commerce-engine' ) );
        }

        $current = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : '';
        if ( ! isset( $this->tabs[ $current ] ) ) {
            $current = (string) array_key_first( $this->tabs );
        }

        $tab    = $this->tabs[ $current ];
        $values = $tab->get_values();
        $tabs   = $this->tabs;

        include MSCE_PATH . 'templates/admin/settings.php';
    }

    public function handle_save() {
        if ( ! current_user_can( Admin::CAPABILITY ) ) {
            wp_die( esc_html__( 'Insufficient permissions.', 'msupply-commerce-engine' ), 403 );
        }

        check_admin_referer( self::NONCE_ACTION );

        $slug = isset( $_POST['tab'] ) ? sanitize_key( wp_unslash( $_POST['tab'] ) ) : '';
        if ( ! isset( $this->tabs[ $slug ] ) ) {
            wp_die( esc_html__( 'Invalid settings tab.', 'msupply-commerce-engine' ), 400 );
        }

        $tab   = $this->tabs[ $slug ];
        $raw   = isset( $_POST['msce'] ) && is_array( $_POST['msce'] ) ? wp_unslash( $_POST['msce'] ) : [];
        $clean = $tab->sanitize( $raw );

        update_option( $tab->option_key(), $clean, false );

        do_action( 'msce_settings_saved', $slug, $clean );

        wp_safe_redirect( add_query_arg(
            [
                'page'        => self::PAGE_SLUG,
                'tab'         => $slug,
                'msce_status' => 'saved',
            ],
            admin_url( 'admin.php' )
        ) );
        exit;
    }
}
