<?php
/**
 * Main plugin loader / orchestrator.
 *
 * @package WC_Product_Markup_Rules
 */

declare( strict_types=1 );

namespace WC_Product_Markup_Rules;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Plugin
 *
 * Singleton responsible for booting the plugin, checking dependencies
 * and wiring together the admin settings and WooCommerce hooks.
 */
final class Plugin {

	/**
	 * Single shared instance.
	 *
	 * @var Plugin|null
	 */
	private static ?Plugin $instance = null;

	/**
	 * Admin settings handler.
	 *
	 * @var Admin_Settings|null
	 */
	private ?Admin_Settings $admin = null;

	/**
	 * WooCommerce hooks handler.
	 *
	 * @var Hooks|null
	 */
	private ?Hooks $hooks = null;

	/**
	 * Private constructor to enforce the singleton pattern.
	 */
	private function __construct() {}

	/**
	 * Retrieve the shared plugin instance.
	 *
	 * @return Plugin
	 */
	public static function instance(): Plugin {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Initialize the plugin.
	 *
	 * Loads the text domain, verifies the WooCommerce dependency and
	 * registers the admin + front-end functionality.
	 *
	 * @return void
	 */
	public function init(): void {
		add_action( 'init', array( $this, 'load_textdomain' ) );

		// Declare HPOS (High-Performance Order Storage) compatibility.
		add_action( 'before_woocommerce_init', array( $this, 'declare_hpos_compatibility' ) );

		if ( ! $this->is_woocommerce_active() ) {
			add_action( 'admin_notices', array( $this, 'woocommerce_missing_notice' ) );

			return;
		}

		// Admin settings (only needed in the dashboard).
		if ( is_admin() ) {
			$this->admin = new Admin_Settings();
			$this->admin->register();
		}

		// Price markup hooks (front-end + AJAX).
		$this->hooks = new Hooks();
		$this->hooks->register();
	}

	/**
	 * Load the plugin translations.
	 *
	 * @return void
	 */
	public function load_textdomain(): void {
		load_plugin_textdomain(
			'wc-product-markup-rules',
			false,
			dirname( plugin_basename( WC_PMR_FILE ) ) . '/languages'
		);
	}

	/**
	 * Declare compatibility with WooCommerce High-Performance Order Storage.
	 *
	 * @return void
	 */
	public function declare_hpos_compatibility(): void {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
				'custom_order_tables',
				WC_PMR_FILE,
				true
			);
		}
	}

	/**
	 * Determine whether WooCommerce is installed and active.
	 *
	 * @return bool
	 */
	public function is_woocommerce_active(): bool {
		return class_exists( 'WooCommerce' );
	}

	/**
	 * Render an admin notice when WooCommerce is missing.
	 *
	 * @return void
	 */
	public function woocommerce_missing_notice(): void {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}

		printf(
			'<div class="notice notice-error"><p>%s</p></div>',
			esc_html__(
				'WooCommerce Product Markup Rules requires WooCommerce to be installed and active.',
				'wc-product-markup-rules'
			)
		);
	}

	/**
	 * Activation routine.
	 *
	 * Refuses activation when WooCommerce is not installed/active, then
	 * creates the default settings only when they do not already exist
	 * so existing configuration is never overwritten.
	 *
	 * @return void
	 */
	public static function activate(): void {
		// Hard dependency: do not allow activation without WooCommerce.
		if ( ! class_exists( 'WooCommerce' ) ) {
			// Roll back this activation.
			if ( isset( $_GET['plugin'] ) ) {
				deactivate_plugins( plugin_basename( WC_PMR_FILE ) );
			}

			wp_die(
				esc_html__(
					'WooCommerce Product Markup Rules requires WooCommerce to be installed and active. Please install and activate WooCommerce first.',
					'wc-product-markup-rules'
				),
				esc_html__( 'Plugin dependency check', 'wc-product-markup-rules' ),
				array(
					'back_link' => true,
				)
			);
		}

		$existing = get_option( WC_PMR_OPTION, null );

		if ( null === $existing ) {
			add_option( WC_PMR_OPTION, Markup_Calculator::get_default_settings() );
		}
	}
}
