<?php
/**
 * Maps an `ee_route` request to a plugin template and renders it.
 *
 * Runs on template_redirect (only when front-end routing is enabled). The
 * template itself pulls data via the repositories and renders its own
 * header/footer, so this class stays a thin dispatcher.
 *
 * @package EncompassEngine
 */

namespace EncompassEngine\Routing;

use EncompassEngine\Config\Settings;
use EncompassEngine\Frontend\TemplateLoader;

defined( 'ABSPATH' ) || exit;

class TemplateRouter {

	/** ee_route value => template file. */
	const MAP = array(
		Rewrites::ROUTE_PRODUCT  => 'product-detail.php',
		Rewrites::ROUTE_MODEL    => 'model-details.php',
		Rewrites::ROUTE_SEARCH   => 'search-results.php',
		Rewrites::ROUTE_EXPLODED => 'exploded-view-assembly.php',
	);

	/** @var Settings */
	private $settings;

	/** @var TemplateLoader */
	private $loader;

	public function __construct( Settings $settings, TemplateLoader $loader ) {
		$this->settings = $settings;
		$this->loader   = $loader;
	}

	/**
	 * @return void
	 */
	public function register() {
		if ( ! $this->settings->frontend_enabled() ) {
			return;
		}
		add_action( 'template_redirect', array( $this, 'maybe_render' ) );
		add_filter( 'document_title_parts', array( $this, 'filter_title' ) );
		add_filter( 'pre_get_document_title', array( $this, 'override_title' ), 20 );
	}

	/**
	 * Give plugin routes a sensible <title> (otherwise WP falls back to the
	 * blog/posts page title because there's no real queried object).
	 *
	 * @param array $parts document_title_parts.
	 * @return array
	 */
	public function filter_title( $parts ) {
		$title = $this->route_title();
		if ( '' !== $title ) {
			$parts['title'] = $title;
			unset( $parts['tagline'] );
		}
		return $parts;
	}

	/**
	 * Stronger override for themes that build their own title (bypass
	 * document_title_parts). Returns '' to let WP/theme proceed normally.
	 *
	 * @param string $title Current title.
	 * @return string
	 */
	public function override_title( $title ) {
		$route_title = $this->route_title();
		if ( '' === $route_title ) {
			return $title;
		}
		$site = get_bloginfo( 'name' );
		return $site ? $route_title . ' - ' . $site : $route_title;
	}

	/**
	 * Compute a title for the current Encompass route, or '' if not one.
	 *
	 * @return string
	 */
	private function route_title() {
		$route = get_query_var( Rewrites::QUERY_VAR );
		if ( '' === $route ) {
			$route = $this->detect_legacy_route();
		}

		switch ( $route ) {
			case Rewrites::ROUTE_PRODUCT:
				$pn = (string) get_query_var( 'partNumber' );
				return $pn ? 'Part ' . $pn : 'Product Detail';
			case Rewrites::ROUTE_MODEL:
				$mn = substr( (string) get_query_var( 'model_id' ), 3 );
				return $mn ? 'Model ' . $mn : 'Model Detail';
			case Rewrites::ROUTE_SEARCH:
				$term = (string) get_query_var( 'en_search_key' );
				if ( '' === $term && isset( $_REQUEST['en_search_key'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
					$term = sanitize_text_field( wp_unslash( $_REQUEST['en_search_key'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				}
				return $term ? 'Search results for "' . $term . '"' : 'Search Results';
			case Rewrites::ROUTE_EXPLODED:
				$mn = (string) get_query_var( 'modelNumber' );
				return $mn ? 'Exploded View - ' . $mn : 'Exploded View';
		}
		return '';
	}

	/**
	 * @return void
	 */
	public function maybe_render() {
		$route = get_query_var( Rewrites::QUERY_VAR );

		// Also handle the theme's legacy page-based URLs (e.g. the search form
		// posts to /search-results/?en_search_key=…). Intercept here so the
		// plugin renders them instead of the now-disabled theme page templates.
		if ( '' === $route ) {
			$route = $this->detect_legacy_route();
		}

		if ( '' === $route || ! isset( self::MAP[ $route ] ) ) {
			return;
		}

		// It's a real, resolvable page — make sure WP doesn't flag it 404.
		status_header( 200 );
		nocache_headers();

		$rendered = $this->loader->render( self::MAP[ $route ] );
		if ( $rendered ) {
			exit;
		}
		// If a template is somehow missing, fall through to normal WP handling.
	}

	/**
	 * Infer a route from the legacy query vars the theme used, so old links /
	 * the theme search form keep working under the plugin.
	 *
	 * @return string Route key, or '' if none apply.
	 */
	private function detect_legacy_route() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		if ( '' !== (string) get_query_var( 'en_search_key' ) || isset( $_REQUEST['en_search_key'] ) ) {
			return Rewrites::ROUTE_SEARCH;
		}
		if ( '' !== (string) get_query_var( 'model_id' ) ) {
			return Rewrites::ROUTE_MODEL;
		}
		if ( '' !== (string) get_query_var( 'basePN' ) && '' !== (string) get_query_var( 'partNumber' ) ) {
			return Rewrites::ROUTE_PRODUCT;
		}
		if ( '' !== (string) get_query_var( 'explodedViewID' ) ) {
			return Rewrites::ROUTE_EXPLODED;
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		return '';
	}
}
