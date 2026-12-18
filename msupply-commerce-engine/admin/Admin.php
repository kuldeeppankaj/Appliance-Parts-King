<?php
/**
 * @package MSCE
 */

namespace MSCE\Admin;

use MSCE\Admin\Settings\ApiConsole;
use MSCE\Admin\Settings\RefreshToken;
use MSCE\Admin\Settings\ShippingMethodsAjax;
use MSCE\Admin\Settings\RevealToken;
use MSCE\Admin\Settings\Settings;
use MSCE\Admin\Settings\TestConnection;
use MSCE\Imports\FileValidator;
use MSCE\Imports\UploadHandler;

defined( 'ABSPATH' ) || exit;

final class Admin {

    const CAPABILITY = 'manage_woocommerce';
    const MENU_SLUG  = 'msce-dashboard';

    /** @var Settings|null */
    private $settings;

    /** @var TestConnection|null */
    private $test_connection;

    /** @var RefreshToken|null */
    private $refresh_token;

    /** @var RevealToken|null */
    private $reveal_token;

    /** @var ApiConsole|null */
    private $api_console;

    /** @var ShippingMethodsAjax|null */
    private $shipping_methods_ajax;

    /** @var UploadHandler|null */
    private $upload_handler;

    public function register() {
        $this->settings              = new Settings();
        $this->test_connection       = new TestConnection();
        $this->refresh_token         = new RefreshToken();
        $this->reveal_token          = new RevealToken();
        $this->api_console           = new ApiConsole();
        $this->shipping_methods_ajax = new ShippingMethodsAjax();
        $this->upload_handler        = new UploadHandler();

        $this->settings->register();
        $this->test_connection->register();
        $this->refresh_token->register();
        $this->reveal_token->register();
        $this->api_console->register();
        $this->shipping_methods_ajax->register();
        $this->upload_handler->register();

        add_action( 'admin_menu', [ $this, 'register_menu' ] );
        add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_assets' ] );
        add_action( 'admin_notices', [ $this, 'maybe_render_notices' ] );
    }

    public function settings() {
        return $this->settings;
    }

    public function register_menu() {
        add_menu_page(
            __( 'mSupply Engine', 'msupply-commerce-engine' ),
            __( 'mSupply Engine', 'msupply-commerce-engine' ),
            self::CAPABILITY,
            self::MENU_SLUG,
            [ Dashboard::class, 'render' ],
            'dashicons-database-view',
            56
        );

        add_submenu_page(
            self::MENU_SLUG,
            __( 'Dashboard', 'msupply-commerce-engine' ),
            __( 'Dashboard', 'msupply-commerce-engine' ),
            self::CAPABILITY,
            self::MENU_SLUG,
            [ Dashboard::class, 'render' ]
        );

        // Read-only list of the stored parts (with image, search, filter, pagination).
        PartsPage::add_menu();

        add_submenu_page(
            self::MENU_SLUG,
            __( 'Settings', 'msupply-commerce-engine' ),
            __( 'Settings', 'msupply-commerce-engine' ),
            self::CAPABILITY,
            Settings::PAGE_SLUG,
            [ $this->settings, 'render' ]
        );

        add_submenu_page(
            self::MENU_SLUG,
            __( 'System Health', 'msupply-commerce-engine' ),
            __( 'System Health', 'msupply-commerce-engine' ),
            self::CAPABILITY,
            'msce-system-health',
            [ SystemHealth::class, 'render' ]
        );
    }

    public function enqueue_assets( $hook ) {
        if ( ! is_string( $hook ) || strpos( $hook, 'msce' ) === false ) {
            return;
        }

        wp_enqueue_style(
            'msce-admin',
            MSCE_URL . 'assets/css/admin.css',
            [],
            MSCE_VERSION
        );

        wp_enqueue_script(
            'msce-admin',
            MSCE_URL . 'assets/js/admin.js',
            [ 'jquery' ],
            MSCE_VERSION,
            true
        );

        wp_localize_script( 'msce-admin', 'mscePhase2', [
            'ajaxUrl' => admin_url( 'admin-ajax.php' ),
            'i18n'    => [
                'testing' => __( 'Testing connection…', 'msupply-commerce-engine' ),
                'failed'  => __( 'Connection failed', 'msupply-commerce-engine' ),
                'success' => __( 'Connection successful', 'msupply-commerce-engine' ),
            ],
        ] );

        wp_localize_script( 'msce-admin', 'msceImports', [
            'ajaxUrl'    => admin_url( 'admin-ajax.php' ),
            'chunkSize'  => 1024 * 1024,
            'maxBytes'   => FileValidator::file_size_limit_mb() * 1024 * 1024,
            'pollMs'     => 800,
            'extensions' => array_values( FileValidator::allowed_extensions() ),
            'actions'    => [
                'chunk'      => UploadHandler::ACTION_CHUNK,
                'finalize'   => UploadHandler::ACTION_FINALIZE,
                'status'     => UploadHandler::ACTION_STATUS,
                'runBatch'   => UploadHandler::ACTION_RUN_BATCH,
                'cancel'     => UploadHandler::ACTION_CANCEL,
                'tailCli'    => UploadHandler::ACTION_TAIL_CLI,
            ],
            'i18n'       => [
                'preparing'      => __( 'Preparing upload…', 'msupply-commerce-engine' ),
                'uploading'      => __( 'Uploading file…', 'msupply-commerce-engine' ),
                'validating'     => __( 'Validating file…', 'msupply-commerce-engine' ),
                'processing'     => __( 'Importing rows…', 'msupply-commerce-engine' ),
                'completed'      => __( 'Import completed', 'msupply-commerce-engine' ),
                'failed'         => __( 'Import failed', 'msupply-commerce-engine' ),
                'cancelled'      => __( 'Cancelled', 'msupply-commerce-engine' ),
                'too_large'      => __( 'File exceeds maximum size.', 'msupply-commerce-engine' ),
                'bad_ext'        => __( 'Unsupported file type.', 'msupply-commerce-engine' ),
                'confirm_cancel' => __( 'Cancel this run?', 'msupply-commerce-engine' ),
            ],
        ] );
    }

    public function maybe_render_notices() {
        if ( ! current_user_can( self::CAPABILITY ) ) {
            return;
        }
        if ( ! class_exists( 'WooCommerce' ) ) {
            echo '<div class="notice notice-error"><p>';
            echo esc_html__( 'mSupply Commerce Engine requires WooCommerce. Please install and activate WooCommerce.', 'msupply-commerce-engine' );
            echo '</p></div>';
        }
    }
}
