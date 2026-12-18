<?php
/**
 * Assembly / exploded-view lookups.
 *
 * Replaces EncompassWpData::get_assemblylistviewby() and
 * ::get_assembliesviewsdetails(). Both endpoints are JSON.MODEL.INFORMATION but
 * differ by `action` (listAssemblies vs viewAssembly) and REST path.
 *
 * @package EncompassEngine
 */

namespace EncompassEngine\Repository;

use EncompassEngine\Api\Client;
use EncompassEngine\Api\Endpoints;
use EncompassEngine\Cache\Cache;
use EncompassEngine\Cache\Groups;
use EncompassEngine\Model\AssemblyView;

defined( 'ABSPATH' ) || exit;

class AssemblyRepository {

	/** @var Client */
	private $client;

	/** @var Cache */
	private $cache;

	public function __construct( Client $client, Cache $cache ) {
		$this->client = $client;
		$this->cache  = $cache;
	}

	/**
	 * List the assemblies of a model's exploded view.
	 *
	 * @param string $brand_code       Manufacturer code.
	 * @param string $exploded_view_id Exploded view (parent) id.
	 * @return array Raw assembly list (the API `data` block), or [] .
	 */
	public function list_for( $brand_code, $exploded_view_id ) {
		$brand_code       = sanitize_text_field( (string) $brand_code );
		$exploded_view_id = sanitize_text_field( (string) $exploded_view_id );
		if ( '' === $brand_code || '' === $exploded_view_id ) {
			return array();
		}

		$client = $this->client;

		$data = $this->cache->remember(
			md5( $brand_code . '_' . $exploded_view_id ),
			static function () use ( $client, $brand_code, $exploded_view_id ) {
				$response = $client->call(
					Endpoints::LIST_ASSEMBLIES,
					array(
						'mfgCode'  => $brand_code,
						'parentID' => $exploded_view_id,
						'action'   => 'listAssemblies',
					)
				);
				return $response->data();
			},
			Cache::DEFAULT_TTL,
			Groups::ASSEMBLIES
		);

		return is_array( $data ) ? $data : array();
	}

	/**
	 * View one assembly (exploded diagram + part rows).
	 *
	 * @param string $brand_code       Manufacturer code.
	 * @param string $exploded_view_id Exploded view (parent) id.
	 * @param string $assembly_id      Assembly id.
	 * @return AssemblyView|null
	 */
	public function view( $brand_code, $exploded_view_id, $assembly_id ) {
		$brand_code       = sanitize_text_field( (string) $brand_code );
		$exploded_view_id = sanitize_text_field( (string) $exploded_view_id );
		$assembly_id      = sanitize_text_field( (string) $assembly_id );
		if ( '' === $brand_code || '' === $exploded_view_id || '' === $assembly_id ) {
			return null;
		}

		$client = $this->client;

		$data = $this->cache->remember(
			md5( $brand_code . '_' . $exploded_view_id . '_' . $assembly_id ),
			static function () use ( $client, $brand_code, $exploded_view_id, $assembly_id ) {
				$response = $client->call(
					Endpoints::VIEW_ASSEMBLY,
					array(
						'mfgCode'    => $brand_code,
						'parentID'   => $exploded_view_id,
						'assemblyID' => $assembly_id,
						'zoomLevel'  => 5,
						'action'     => 'viewAssembly',
					)
				);
				return $response->data();
			},
			Cache::DEFAULT_TTL,
			Groups::ASSEMBLY_DETAILS
		);

		return new AssemblyView( is_array( $data ) ? $data : array() );
	}
}
