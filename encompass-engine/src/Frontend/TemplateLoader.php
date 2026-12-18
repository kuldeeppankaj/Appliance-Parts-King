<?php
/**
 * Theme-overridable template locator/renderer.
 *
 * Resolution order (most specific wins):
 *   1. {stylesheet}/encompass-engine/{name}        (child theme override)
 *   2. {template}/encompass-engine/{name}           (parent theme override)
 *   3. {plugin}/templates/{name}                    (shipped default)
 *
 * So the plugin works standalone, yet the theme can re-skin any screen by
 * dropping a file under `encompass-engine/` in its directory. Templates call
 * get_header()/get_footer() themselves (header/footer is legitimately theme
 * territory and some screens use the 'shop' variant).
 *
 * @package EncompassEngine
 */

namespace EncompassEngine\Frontend;

defined( 'ABSPATH' ) || exit;

class TemplateLoader {

	const THEME_SUBDIR = 'encompass-engine';

	/**
	 * Locate a template file by relative name (e.g. 'product-detail.php').
	 *
	 * @param string $name Relative template path.
	 * @return string Absolute path, or '' if not found.
	 */
	public function locate( $name ) {
		$name = ltrim( $name, '/' );

		$theme = locate_template( array( self::THEME_SUBDIR . '/' . $name ) );
		if ( $theme ) {
			return $theme;
		}

		$plugin = ENCOMPASS_ENGINE_PATH . 'templates/' . $name;
		return is_readable( $plugin ) ? $plugin : '';
	}

	/**
	 * Render a template, exposing $context keys as variables within it.
	 *
	 * @param string $name    Relative template path.
	 * @param array  $context Variables to extract into template scope.
	 * @return bool True if a template was found and rendered.
	 */
	public function render( $name, array $context = array() ) {
		$file = $this->locate( $name );
		if ( '' === $file ) {
			return false;
		}

		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract
		extract( $context, EXTR_SKIP );
		include $file;
		return true;
	}
}
