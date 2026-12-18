<?php

declare( strict_types=1 );

namespace SupplierHub\Presentation;

/**
 * Locates and renders Supplier Hub runtime view templates (Theme Phase C).
 *
 * Resolution order (child-theme override aware, WooCommerce-style):
 *   1. {stylesheet}/templates/supplier-hub/{name}
 *   2. {template}/templates/supplier-hub/{name}   (parent theme)
 *   3. plugin bundled fallback: {plugin}/templates/supplier-hub/{name}
 *
 * A single $hub_data array is passed into the view scope. Views never fetch
 * their own data (that is the DataProvider's job).
 */
final class TemplateLoader {

	private const THEME_SUBDIR = 'templates/supplier-hub/';

	/**
	 * Render a template with data. Echoes output.
	 *
	 * @param string              $name     e.g. 'search-results.php'
	 * @param array<string,mixed> $hub_data Data for the view.
	 * @return bool True if a template was found and rendered.
	 */
	public function render( string $name, array $hub_data = array() ): bool {
		$file = $this->locate( $name );
		if ( null === $file ) {
			return false;
		}

		// Expose $hub_data to the included view.
		( static function ( string $__file, array $hub_data ): void {
			include $__file;
		} )( $file, $hub_data );

		return true;
	}

	/**
	 * Capture a template's output as a string (used for REST partials).
	 *
	 * @param array<string,mixed> $hub_data
	 */
	public function capture( string $name, array $hub_data = array() ): string {
		ob_start();
		$ok = $this->render( $name, $hub_data );

		$out = (string) ob_get_clean();

		return $ok ? $out : '';
	}

	/**
	 * Resolve a template name to a readable file path, or null.
	 */
	public function locate( string $name ): ?string {
		$name       = ltrim( $name, '/' );
		$candidates = array(
			trailingslashit( get_stylesheet_directory() ) . self::THEME_SUBDIR . $name,
			trailingslashit( get_template_directory() ) . self::THEME_SUBDIR . $name,
			trailingslashit( SUPPLIER_HUB_PATH ) . self::THEME_SUBDIR . $name,
		);

		/**
		 * Filter the template candidate list.
		 *
		 * @param string[] $candidates
		 * @param string   $name
		 */
		$candidates = apply_filters( 'supplier_hub_template_candidates', $candidates, $name );

		foreach ( $candidates as $file ) {
			if ( is_string( $file ) && is_readable( $file ) ) {
				return $file;
			}
		}

		return null;
	}
}
