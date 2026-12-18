<?php
/**
 * Front-end URL routing.
 *
 * Registers the catalogue rewrite rules + query vars. The URL patterns are kept
 * identical to the theme's (so existing links/SEO are preserved), but they
 * resolve to a plugin-owned `ee_route` query var instead of `pagename=...`,
 * which removes the dependency on hand-created WordPress pages + page templates.
 *
 * Rules are only registered when the front-end toggle is on, so the plugin
 * never competes with the theme until the team cuts over.
 *
 * @package EncompassEngine
 */

namespace EncompassEngine\Routing;

use EncompassEngine\Config\Settings;

defined( 'ABSPATH' ) || exit;

class Rewrites {

	const QUERY_VAR = 'ee_route';

	const ROUTE_PRODUCT  = 'product';
	const ROUTE_MODEL    = 'model';
	const ROUTE_SEARCH   = 'search';
	const ROUTE_EXPLODED = 'exploded';

	/** @var Settings */
	private $settings;

	public function __construct( Settings $settings ) {
		$this->settings = $settings;
	}

	/**
	 * @return void
	 */
	public function register() {
		// Query vars must always be whitelisted (cheap, harmless) so that even
		// legacy /search-results/?en_search_key=… links keep resolving.
		add_filter( 'query_vars', array( $this, 'query_vars' ) );

		// Rules only when enabled; the flush check runs either way so toggling
		// OFF also clears the previously-registered rules.
		if ( $this->settings->frontend_enabled() ) {
			add_action( 'init', array( $this, 'add_rules' ) );
		}
		add_action( 'init', array( $this, 'maybe_flush' ), 99 );
	}

	/**
	 * @param string[] $vars Query vars.
	 * @return string[]
	 */
	public function query_vars( $vars ) {
		return array_merge(
			$vars,
			array(
				self::QUERY_VAR,
				'basePN',
				'mfgName',
				'partNumber',
				'mfgCode',
				'model_id',
				'en_search_key',
				'modelNumber',
				'brandCode',
				'explodedViewID',
			)
		);
	}

	/**
	 * Register the rewrite rules. Patterns mirror the theme exactly.
	 *
	 * @return void
	 */
	public function add_rules() {
		add_rewrite_rule(
			'^product/([^/]+)/([^/]+)/([^/]+)/([^/]+)/?$',
			'index.php?' . self::QUERY_VAR . '=' . self::ROUTE_PRODUCT . '&mfgName=$matches[1]&partNumber=$matches[2]&basePN=$matches[3]&mfgCode=$matches[4]',
			'top'
		);
		add_rewrite_rule(
			'^model-detail/(.+)/?$',
			'index.php?' . self::QUERY_VAR . '=' . self::ROUTE_MODEL . '&model_id=$matches[1]',
			'top'
		);
		add_rewrite_rule(
			'^search/([^/]+)/?$',
			'index.php?' . self::QUERY_VAR . '=' . self::ROUTE_SEARCH . '&en_search_key=$matches[1]',
			'top'
		);
		add_rewrite_rule(
			'^exploded/([^/]+)/([^/]+)/([0-9]+)/?$',
			'index.php?' . self::QUERY_VAR . '=' . self::ROUTE_EXPLODED . '&modelNumber=$matches[1]&brandCode=$matches[2]&explodedViewID=$matches[3]',
			'top'
		);
	}

	/**
	 * One-shot rewrite flush after the front-end toggle changes (the flag is
	 * set by the settings screen). Runs late on init, after add_rules().
	 *
	 * @return void
	 */
	public function maybe_flush() {
		if ( get_option( 'encompass_engine_flush_needed' ) ) {
			delete_option( 'encompass_engine_flush_needed' );
			flush_rewrite_rules();
			return;
		}

		// Self-heal: when routing was enabled via a constant (no settings-toggle
		// change to set the flag), flush once if our rules aren't registered yet.
		if ( $this->settings->frontend_enabled() ) {
			$rules = get_option( 'rewrite_rules' );
			if ( is_array( $rules ) && false === strpos( wp_json_encode( $rules ), self::QUERY_VAR . '=' ) ) {
				flush_rewrite_rules();
			}
		}
	}
}
