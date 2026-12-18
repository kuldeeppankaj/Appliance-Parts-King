<?php

declare( strict_types=1 );

namespace SupplierHub\Presentation;

use SupplierHub\Contracts\Dto\ProductRef;

/**
 * Owns the runtime storefront routes (Theme Phase C).
 *
 * The Hub is the single routing authority for runtime (non-WC) product pages:
 * unified search, Encompass PDP, model detail, exploded view. The Encompass
 * plugin's own front-end routing should be disabled (define
 * ENCOMPASS_ENGINE_FRONTEND=false); this Router dispatches on template_redirect
 * at an early priority so it wins regardless.
 *
 * mSupply products are native WC products and are NOT routed here — they use
 * normal WooCommerce single-product/shop templates.
 */
final class Router {

	public const QUERY_VAR = 'shub_route';

	public const ROUTE_SEARCH   = 'search';
	public const ROUTE_PRODUCT  = 'product';
	public const ROUTE_MODEL    = 'model';
	public const ROUTE_EXPLODED = 'exploded';

	/** route => view template file. */
	private const VIEW = array(
		self::ROUTE_SEARCH   => 'search-results.php',
		self::ROUTE_PRODUCT  => 'product-detail.php',
		self::ROUTE_MODEL    => 'model-details.php',
		self::ROUTE_EXPLODED => 'exploded-view-assembly.php',
	);

	private const QUERY_VARS = array(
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
	);

	public function __construct(
		private readonly TemplateLoader $loader,
		private readonly DataProvider $data,
	) {}

	public function register(): void {
		add_filter( 'query_vars', array( $this, 'queryVars' ) );
		add_action( 'init', array( $this, 'rewrites' ) );
		// Early priority (5) so the Hub dispatches before the Encompass plugin's
		// TemplateRouter (which runs at default 10) in case it is still active.
		add_action( 'template_redirect', array( $this, 'dispatch' ), 5 );
		add_shortcode( 'unified_search', array( $this, 'searchFormShortcode' ) );
		// Back-compat: the former Encompass search box shortcode maps to ours.
		add_shortcode( 'encompass_search', array( $this, 'searchFormShortcode' ) );
	}

	/**
	 * @param string[] $vars
	 * @return string[]
	 */
	public function queryVars( array $vars ): array {
		return array_merge( $vars, self::QUERY_VARS );
	}

	/** Bump when the rewrite rules below change, to trigger a one-time flush. */
	private const RULES_VERSION = '1';

	public function rewrites(): void {
		add_rewrite_rule(
			'^product/([^/]+)/([^/]+)/([^/]+)/([^/]+)/?$',
			'index.php?' . self::QUERY_VAR . '=' . self::ROUTE_PRODUCT . '&mfgName=$matches[1]&partNumber=$matches[2]&basePN=$matches[3]&mfgCode=$matches[4]',
			'top'
		);
		add_rewrite_rule(
			'^model-detail/([^/]+)/?$',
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

		// Self-healing flush: register once per rules version so the routes
		// activate without a manual "Save Permalinks" step. Runs on the first
		// request after the plugin loads (or after RULES_VERSION bumps).
		if ( get_option( 'supplier_hub_rules_version' ) !== self::RULES_VERSION ) {
			flush_rewrite_rules( false );
			update_option( 'supplier_hub_rules_version', self::RULES_VERSION, false );
		}
	}

	/**
	 * Dispatch a runtime route to its view with Hub-built data.
	 */
	public function dispatch(): void {
		$route = (string) get_query_var( self::QUERY_VAR );

		// Also honour a legacy ?en_search_key= query even without our route var,
		// so old search links keep working after cutover.
		if ( '' === $route ) {
			if ( '' !== (string) get_query_var( 'en_search_key' ) || isset( $_REQUEST['en_search_key'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				$route = self::ROUTE_SEARCH;
			} else {
				return;
			}
		}

		if ( ! isset( self::VIEW[ $route ] ) ) {
			return;
		}

		$hub_data = $this->buildData( $route );

		// These routes have no real post, so WordPress would title them with the
		// posts-page title ("Blog"). Give each page its own title before the view
		// renders the header.
		$this->registerTitle( $route, $hub_data );

		status_header( 200 );
		nocache_headers();

		$rendered = $this->loader->render( self::VIEW[ $route ], $hub_data );
		if ( $rendered ) {
			exit;
		}
		// If the view is missing, fall through to normal WP handling.
	}

	/**
	 * The page title for a route, from its already-built view data (no extra
	 * lookups). Empty string = leave WordPress' own title alone.
	 *
	 * @param array<string,mixed> $hub_data
	 */
	private function pageTitle( string $route, array $hub_data ): string {
		switch ( $route ) {
			case self::ROUTE_PRODUCT:
				$p     = (array) ( $hub_data['product'] ?? array() );
				$title = trim( (string) ( $p['partNum'] ?? '' ) . ' ' . (string) ( $p['title'] ?? '' ) );
				return '' !== $title ? $title : __( 'Product Not Found', 'supplier-hub' );

			case self::ROUTE_MODEL:
				$m      = (array) ( $hub_data['model'] ?? array() );
				$number = trim( (string) ( $m['modelNumber'] ?? '' ) );
				if ( '' === $number ) {
					return __( 'Model Not Found', 'supplier-hub' );
				}
				return sprintf(
					/* translators: %s: model number */
					__( '%s Parts & Diagrams', 'supplier-hub' ),
					$number
				);

			case self::ROUTE_SEARCH:
				$term = trim( (string) ( $hub_data['query'] ?? '' ) );
				return '' !== $term
					/* translators: %s: search term */
					? sprintf( __( 'Search results for "%s"', 'supplier-hub' ), $term )
					: __( 'Search Results', 'supplier-hub' );

			case self::ROUTE_EXPLODED:
				$model = trim( (string) ( $hub_data['model'] ?? '' ) );
				$brand = (string) ( $hub_data['brand'] ?? '' );
				// The URL carries the model id (brand prefix + model number); show the number.
				if ( '' !== $brand && 0 === strpos( $model, $brand ) && strlen( $model ) > strlen( $brand ) ) {
					$model = substr( $model, strlen( $brand ) );
				}
				return '' !== $model
					/* translators: %s: model number */
					? sprintf( __( '%s Exploded View', 'supplier-hub' ), $model )
					: __( 'Exploded View', 'supplier-hub' );
		}

		return '';
	}

	/**
	 * Apply the route's title to the document <title> and (when Yoast is active)
	 * its title / social-title filters. Runs late so it wins over SEO plugins.
	 *
	 * @param array<string,mixed> $hub_data
	 */
	private function registerTitle( string $route, array $hub_data ): void {
		$title = $this->pageTitle( $route, $hub_data );
		if ( '' === $title ) {
			return;
		}

		$site  = (string) get_bloginfo( 'name' );
		$sep   = (string) apply_filters( 'document_title_separator', '-' );
		$full  ='' !== $site ? $title . ' ' . $sep . ' ' . $site : $title;
		$whole = static fn (): string => $full;

		add_filter( 'pre_get_document_title', $whole, 99 );
		add_filter(
			'document_title_parts',
			static function ( $parts ) use ( $title, $site ) {
				$parts          = is_array( $parts ) ? $parts : array();
				$parts['title'] = $title;
				if ( '' !== $site ) {
					$parts['site'] = $site;
				}
				unset( $parts['tagline'], $parts['page'] );

				return $parts;
			},
			99
		);
		foreach ( array( 'wpseo_title', 'wpseo_opengraph_title', 'wpseo_twitter_title' ) as $hook ) {
			add_filter( $hook, $whole, 99 );
		}
	}

	/**
	 * @return array<string,mixed>
	 */
	private function buildData( string $route ): array {
		switch ( $route ) {
			case self::ROUTE_SEARCH:
				$term = (string) get_query_var( 'en_search_key' );
				if ( '' === $term && isset( $_REQUEST['en_search_key'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
					$term = sanitize_text_field( wp_unslash( (string) $_REQUEST['en_search_key'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				}
				return $this->data->searchData( $term );

			case self::ROUTE_PRODUCT:
				// Decode slash sentinels (part numbers may contain '/').
				$ref = new ProductRef(
					supplier: \SupplierHub\Contracts\SupplierKey::ENCOMPASS,
					basePN: SlugCodec::decode( (string) get_query_var( 'basePN' ) ),
					mfgCode: SlugCodec::decode( (string) get_query_var( 'mfgCode' ) ),
					partNumber: SlugCodec::decode( (string) get_query_var( 'partNumber' ) ),
				);
				return $this->data->productData( $ref );

			case self::ROUTE_MODEL:
				// Model IDs can contain slashes (e.g. "SMGLS22C300HS/ZA"); they
				// are SlugCodec-encoded in the URL so they stay a single segment.
				$modelId   = SlugCodec::decode( (string) get_query_var( 'model_id' ) );
				$variation = isset( $_GET['variation'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['variation'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				return $this->data->modelData( $modelId, $variation );

			case self::ROUTE_EXPLODED:
				// Model numbers can contain slashes (SlugCodec-encoded in the URL).
				return $this->data->explodedData(
					SlugCodec::decode( (string) get_query_var( 'modelNumber' ) ),
					SlugCodec::decode( (string) get_query_var( 'brandCode' ) ),
					(string) get_query_var( 'explodedViewID' )
				);

			default:
				return array( 'state' => 'empty' );
		}
	}

	/**
	 * [unified_search] — renders the storefront search box.
	 * Posts to /?en_search_key=... which the router resolves to the search view.
	 *
	 * @param array<string,mixed>|string $atts
	 */
	public function searchFormShortcode( $atts = array() ): string {
		$placeholder = 'Search parts by number, brand, or keyword…';
		$action      = esc_url( home_url( '/' ) );

		ob_start();
		?>
		<form role="search" method="get" class="storefront-search-form" action="<?php echo $action; ?>">
			<input type="text" name="en_search_key" class="storefront-search-input"
				placeholder="<?php echo esc_attr( $placeholder ); ?>"
				value="<?php echo esc_attr( (string) get_query_var( 'en_search_key' ) ); ?>"
				minlength="3" required>
			<button type="submit" class="storefront-search-submit">Search</button>
			<span class="search-error" style="display:none;color:#c00;"></span>
		</form>
		<?php
		return (string) ob_get_clean();
	}
}
