<?php
/**
 * Registers the Elementor widgets "Bestseller Products" and "Featured Products". Does nothing when Elementor is
 * not active.
 *
 * @package TechOneChildUnified
 */

namespace TechOneChildUnified\Bestsellers;

defined( 'ABSPATH' ) || exit;

final class Module {

	const STYLE_HANDLE          = 'apk-bestsellers';
	const FEATURED_STYLE_HANDLE = 'apk-featured';
	const FEATURED_SCRIPT       = 'apk-featured';

	/**
	 * @param string|null $elementor_version Elementor version (tests pass one; normally read from Elementor).
	 */
	public static function register( $elementor_version = null ) {
		if ( null === $elementor_version ) {
			$elementor_version = defined( 'ELEMENTOR_VERSION' ) ? (string) ELEMENTOR_VERSION : '';
		}
		add_action( 'elementor/elements/categories_registered', array( __CLASS__, 'category' ) );
		add_action( 'elementor/widgets/register', array( __CLASS__, 'widgets' ) );                 // Elementor 3.5+.
		// The old action was deprecated in Elementor 3.5 and hooking it prints a deprecation notice (which breaks the
		// editor's AJAX answers when WP_DEBUG shows notices): only hook it for Elementor older than 3.5.
		if ( '' !== $elementor_version && version_compare( $elementor_version, '3.5.0', '<' ) ) {
			add_action( 'elementor/widgets/widgets_registered', array( __CLASS__, 'widgets_legacy' ) );
		}
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'styles' ), 5 );
		add_action( 'elementor/editor/after_enqueue_styles', array( __CLASS__, 'styles' ) );
		add_action( 'elementor/preview/enqueue_styles', array( __CLASS__, 'styles' ) );
	}

	public static function category( $manager ) {
		if ( is_object( $manager ) && method_exists( $manager, 'add_category' ) ) {
			$manager->add_category(
				'apk',
				array(
					'title' => __( 'Appliance Parts King', 'techone' ),
					'icon'  => 'fa fa-plug',
				)
			);
		}
	}

	/** @return object[] the widget objects (loads the widget classes, which need Elementor). */
	private static function widget_objects() {
		$out = array();
		// Each widget is created on its own: a problem in one must never take the other (or the editor) down.
		try {
			require_once __DIR__ . '/class-widget.php';
			$out[] = new Widget();
		} catch ( \Throwable $e ) {
			self::log( 'Bestseller widget not loaded: ' . $e->getMessage() );
		}
		// Kill switch: define( 'APK_DISABLE_FEATURED_WIDGET', true ); in wp-config.php (or the filter) hides the slider widget.
		if ( ! ( defined( 'APK_DISABLE_FEATURED_WIDGET' ) && APK_DISABLE_FEATURED_WIDGET ) && apply_filters( 'apk_featured_widget_enabled', true ) ) {
			try {
				require_once __DIR__ . '/class-featured-widget.php';
				$out[] = new Featured_Widget();
			} catch ( \Throwable $e ) {
				self::log( 'Featured widget not loaded: ' . $e->getMessage() );
			}
		}
		return $out;
	}

	/** @param object $widgets Elementor widgets manager. */
	public static function widgets( $widgets ) {
		if ( ! class_exists( '\Elementor\Widget_Base' ) || ! is_object( $widgets ) || ! method_exists( $widgets, 'register' ) ) {
			return;
		}
		self::styles();
		foreach ( self::widget_objects() as $w ) {
			$widgets->register( $w );
		}
	}

	/** Elementor older than 3.5. */
	public static function widgets_legacy( $widgets ) {
		if ( ! class_exists( '\Elementor\Widget_Base' ) || ! is_object( $widgets ) || did_action( 'elementor/widgets/register' ) || ! method_exists( $widgets, 'register_widget_type' ) ) {
			return;
		}
		self::styles();
		foreach ( self::widget_objects() as $w ) {
			$widgets->register_widget_type( $w );
		}
	}

	private static function log( $msg ) {
		if ( function_exists( 'error_log' ) ) {
			error_log( '[apk-widgets] ' . $msg ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		}
	}

	/** The widgets' stylesheets and the slider script (Elementor loads them only on pages that use the widget). */
	public static function styles() {
		$ver = wp_get_theme()->get( 'Version' );
		$uri = get_stylesheet_directory_uri();
		if ( ! wp_style_is( self::STYLE_HANDLE, 'registered' ) ) {
			wp_register_style( self::STYLE_HANDLE, $uri . '/assets/css/bestsellers.css', array(), $ver );
		}
		if ( ! wp_style_is( self::FEATURED_STYLE_HANDLE, 'registered' ) ) {
			wp_register_style( self::FEATURED_STYLE_HANDLE, $uri . '/assets/css/featured.css', array(), $ver );
		}
		if ( function_exists( 'wp_script_is' ) && ! wp_script_is( self::FEATURED_SCRIPT, 'registered' ) ) {
			wp_register_script( self::FEATURED_SCRIPT, $uri . '/assets/js/featured.js', array(), $ver, true );
		}
	}
}
