<?php
/**
 * @package MSCE
 */

namespace MSCE\Catalog;

use MSCE\Admin\Admin;
use MSCE\Admin\Settings\Settings;
use MSCE\Database\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * Wires the catalogue builder into WordPress:
 *  - rebuild automatically after a price import (setting, default on);
 *  - run build ticks from the plugin's own queue worker;
 *  - admin-post handlers for "Rebuild catalogue" and "Save brand logos".
 */
final class CatalogModule {

    const ACTION_REBUILD = 'msce_catalog_rebuild';
    const ACTION_LOGOS   = 'msce_brand_logos_save';
    const ACTION_TICK    = 'msce_catalog_tick';

    public function register() {
        add_action( 'msce_import_completed', [ CatalogBuilder::class, 'on_import_completed' ], 30, 2 );
        add_filter( 'msce_queue_dispatch', [ CatalogBuilder::class, 'handle_queue_task' ], 10, 3 );
        // Saving the Catalogue tab can switch the storefront on/off or change the brand base:
        // drop the stored rewrite rules so the next request regenerates them for the new state.
        add_action( 'msce_settings_saved', static function ( $tab ) {
            if ( $tab === 'catalog' ) {
                delete_option( 'rewrite_rules' );
                delete_option( 'msce_storefront_rewrite_sig' );
            }
        } );
        add_action( 'admin_post_' . self::ACTION_REBUILD, [ $this, 'handle_rebuild' ] );
        add_action( 'admin_post_' . self::ACTION_LOGOS, [ $this, 'handle_logos' ] );
        add_action( 'wp_ajax_' . self::ACTION_TICK, [ $this, 'ajax_tick' ] );
    }

    private function back( $tab, $status ) {
        wp_safe_redirect( add_query_arg(
            [ 'page' => Settings::PAGE_SLUG, 'tab' => $tab, 'msce_status' => $status ],
            admin_url( 'admin.php' )
        ) );
        exit;
    }

    public function handle_rebuild() {
        if ( ! current_user_can( Admin::CAPABILITY ) ) {
            wp_die( esc_html__( 'Insufficient permissions.', 'msupply-commerce-engine' ), 403 );
        }
        check_admin_referer( self::ACTION_REBUILD );
        CatalogBuilder::start( 'manual', ! empty( $_POST['force'] ) );
        delete_transient( 'msce_catalog_counts' );
        $this->back( 'catalog', 'started' );
    }

    /**
     * Drives the build from the Catalogue tab: each call works for a few seconds and
     * returns the progress, and the page calls again until the run is finished. This
     * makes the build independent of the queue (which only drains while an admin page
     * loads, once per 5 minutes) and shows live progress.
     */
    public function ajax_tick() {
        if ( ! current_user_can( Admin::CAPABILITY ) ) {
            wp_send_json_error( [ 'message' => __( 'Insufficient permissions.', 'msupply-commerce-engine' ) ], 403 );
        }
        check_ajax_referer( self::ACTION_TICK, 'nonce' );
        if ( function_exists( 'set_time_limit' ) ) {
            @set_time_limit( 90 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
        }
        $state = CatalogBuilder::state();
        if ( $state['status'] === 'running' ) {
            $state = CatalogBuilder::tick( 12.0 );
        }
        delete_transient( 'msce_catalog_counts' );
        $total = max( 1, (int) $state['total'] );
        wp_send_json_success( [
            'status'    => (string) $state['status'],
            'processed' => (int) $state['processed'],
            'total'     => (int) $state['total'],
            'percent'   => (int) min( 100, floor( 100 * (int) $state['processed'] / $total ) ),
            'error'     => (string) $state['error'],
        ] );
    }

    public function handle_logos() {
        if ( ! current_user_can( Admin::CAPABILITY ) ) {
            wp_die( esc_html__( 'Insufficient permissions.', 'msupply-commerce-engine' ), 403 );
        }
        check_admin_referer( self::ACTION_LOGOS );
        global $wpdb;
        $table = Schema::table_name( 'cat_brands' );
        $logos = isset( $_POST['logo'] ) && is_array( $_POST['logo'] ) ? wp_unslash( $_POST['logo'] ) : [];
        foreach ( $logos as $id => $url ) {
            $id  = (int) $id;
            $url = trim( (string) $url );
            $url = $url === '' ? '' : esc_url_raw( $url );
            if ( $id > 0 && strlen( $url ) <= 500 ) {
                $wpdb->update( $table, [ 'logo_url' => $url, 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ], [ 'id' => $id ] );
            }
        }
        $this->back( 'brands', 'saved' );
    }
}
