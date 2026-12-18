<?php
/**
 * Front-end asset enqueueing for plugin-owned routes.
 *
 * Loads scripts/styles only on the engine's routes, and localizes the REST base
 * + a nonce the JS uses to call our endpoints. Replaces the theme's scattered
 * wp_enqueue_scripts blocks for these pages.
 *
 * @package EncompassEngine
 */

namespace EncompassEngine\Frontend;

use EncompassEngine\Config\Settings;
use EncompassEngine\Rest\RestController;
use EncompassEngine\Routing\Rewrites;

defined( 'ABSPATH' ) || exit;

class Assets {

	/** @var Settings */
	private $settings;

	public function __construct( Settings $settings ) {
		$this->settings = $settings;
	}

	/**
	 * @return void
	 */
	public function register() {
		if ( ! $this->settings->frontend_enabled() ) {
			return;
		}
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	/**
	 * @return void
	 */
	public function enqueue() {
		$route = get_query_var( Rewrites::QUERY_VAR );
		if ( '' === $route ) {
			return;
		}

		wp_enqueue_style(
			'encompass-engine',
			ENCOMPASS_ENGINE_URL . 'assets/css/frontend.css',
			array(),
			ENCOMPASS_ENGINE_VERSION
		);

		wp_enqueue_script(
			'encompass-engine',
			ENCOMPASS_ENGINE_URL . 'assets/js/encompass-engine.js',
			array( 'jquery' ),
			ENCOMPASS_ENGINE_VERSION,
			true
		);

		wp_localize_script(
			'encompass-engine',
			'EncompassEngine',
			array(
				'restUrl'  => esc_url_raw( rest_url( RestController::NAMESPACE_V1 . '/' ) ),
				'nonce'    => wp_create_nonce( 'wp_rest' ),
				'homeUrl'  => esc_url_raw( home_url( '/' ) ),
				'ajaxUrl'  => esc_url_raw( admin_url( 'admin-ajax.php' ) ),
			)
		);

		// The exploded view needs the mapping + carousel libraries.
		if ( Rewrites::ROUTE_EXPLODED === $route ) {
			wp_enqueue_style( 'leaflet', 'https://unpkg.com/leaflet@1.9.4/dist/leaflet.css', array(), '1.9.4' );
			wp_enqueue_script( 'leaflet', 'https://unpkg.com/leaflet@1.9.4/dist/leaflet.js', array(), '1.9.4', true );

			wp_enqueue_style( 'slick', 'https://cdn.jsdelivr.net/npm/slick-carousel@1.8.1/slick/slick.css', array(), '1.8.1' );
			wp_enqueue_style( 'slick-theme', 'https://cdn.jsdelivr.net/npm/slick-carousel@1.8.1/slick/slick-theme.css', array(), '1.8.1' );
			wp_enqueue_script( 'slick', 'https://cdn.jsdelivr.net/npm/slick-carousel@1.8.1/slick/slick.min.js', array( 'jquery' ), '1.8.1', true );
		}
	}
}
