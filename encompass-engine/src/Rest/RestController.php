<?php
/**
 * REST endpoints under /wp-json/encompass/v1.
 *
 * Replaces the theme's admin-ajax handlers (check_part_stock,
 * load_exploded_assembly_parts) with namespaced, argument-validated routes that
 * delegate to the repositories. Endpoints are read-only catalogue lookups, so
 * they are public (the theme exposed the same data via wp_ajax_nopriv).
 *
 * @package EncompassEngine
 */

namespace EncompassEngine\Rest;

use EncompassEngine\Frontend\TemplateLoader;
use EncompassEngine\Repository\AssemblyRepository;
use EncompassEngine\Repository\PartRepository;

defined( 'ABSPATH' ) || exit;

class RestController {

	const NAMESPACE_V1 = 'encompass/v1';

	/** @var PartRepository */
	private $parts;

	/** @var AssemblyRepository */
	private $assemblies;

	/** @var TemplateLoader */
	private $loader;

	public function __construct( PartRepository $parts, AssemblyRepository $assemblies, TemplateLoader $loader ) {
		$this->parts      = $parts;
		$this->assemblies = $assemblies;
		$this->loader     = $loader;
	}

	/**
	 * @return void
	 */
	public function register() {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * @return void
	 */
	public function register_routes() {
		register_rest_route(
			self::NAMESPACE_V1,
			'/stock',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'permission_callback' => '__return_true',
				'callback'            => array( $this, 'stock' ),
				'args'                => array(
					'basePN'     => array( 'sanitize_callback' => 'sanitize_text_field', 'default' => '' ),
					'mfgCode'    => array( 'required' => true, 'sanitize_callback' => 'sanitize_text_field' ),
					'partNumber' => array( 'required' => true, 'sanitize_callback' => 'sanitize_text_field' ),
					'live'       => array( 'sanitize_callback' => 'rest_sanitize_boolean', 'default' => false ),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE_V1,
			'/assembly-parts',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'permission_callback' => '__return_true',
				'callback'            => array( $this, 'assembly_parts' ),
				'args'                => array(
					'brand'      => array( 'required' => true, 'sanitize_callback' => 'sanitize_text_field' ),
					'viewId'     => array( 'required' => true, 'sanitize_callback' => 'sanitize_text_field' ),
					'assemblyId' => array( 'required' => true, 'sanitize_callback' => 'sanitize_text_field' ),
				),
			)
		);
	}

	/**
	 * Stock + price for a part.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function stock( $request ) {
		$base_pn     = (string) $request['basePN'];
		$mfg_code    = (string) $request['mfgCode'];
		$part_number = (string) $request['partNumber'];

		if ( $request['live'] ) {
			return rest_ensure_response(
				array(
					'availability' => $this->parts->live_stock( $base_pn, $mfg_code, $part_number ),
				)
			);
		}

		$part = $this->parts->find( $base_pn, $mfg_code, $part_number );
		if ( ! $part ) {
			return rest_ensure_response( array( 'availability' => 0, 'price' => 0, 'found' => false ) );
		}

		return rest_ensure_response(
			array(
				'found'        => true,
				'availability' => $part->availability(),
				'inStock'      => $part->isInStock(),
				'price'        => $part->price(),
				'partNumber'   => $part->partNumber(),
			)
		);
	}

	/**
	 * Render one assembly's parts (HTML) + diagram metadata.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function assembly_parts( $request ) {
		$brand       = (string) $request['brand'];
		$view_id     = (string) $request['viewId'];
		$assembly_id = (string) $request['assemblyId'];

		$view = $this->assemblies->view( $brand, $view_id, $assembly_id );
		if ( ! $view || ! $view->exists() ) {
			return new \WP_REST_Response( array( 'message' => 'Assembly and parts not found' ), 404 );
		}

		$assembly          = $view->assembly();
		$assembly['brand'] = $brand;

		ob_start();
		$this->loader->render(
			'parts/assembly-parts-view.php',
			array(
				'parts' => $view->parts(),
				'brand' => $brand,
			)
		);
		$parts_html = ob_get_clean();

		$image_url = $view->image_url();

		// NOTE: we no longer call getimagesize() on the remote diagram URL — it
		// was a synchronous full-image fetch that dominated the response time.
		// The front-end reads the image's natural dimensions in the browser
		// (see call_leaflet_map's fallback), so 0/0 here is expected and fine.
		return rest_ensure_response(
			array(
				'assembly'     => array( $assembly ), // Keep the [0] shape the JS expects.
				'parts_html'   => $parts_html,
				'image_width'  => 0,
				'image_height' => 0,
				'ImageUrl'     => $image_url,
			)
		);
	}
}
