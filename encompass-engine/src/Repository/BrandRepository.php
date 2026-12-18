<?php
/**
 * Brand / manufacturer lookups.
 *
 * Replaces EncompassWpData::fetch_encompass_brands(). Returns typed Brand
 * objects; results are cached in the `brands` group.
 *
 * @package EncompassEngine
 */

namespace EncompassEngine\Repository;

use EncompassEngine\Api\Client;
use EncompassEngine\Api\Endpoints;
use EncompassEngine\Cache\Cache;
use EncompassEngine\Cache\Groups;
use EncompassEngine\Model\Brand;

defined( 'ABSPATH' ) || exit;

class BrandRepository {

	/** @var Client */
	private $client;

	/** @var Cache */
	private $cache;

	public function __construct( Client $client, Cache $cache ) {
		$this->client = $client;
		$this->cache  = $cache;
	}

	/**
	 * All manufacturers.
	 *
	 * @return Brand[]
	 */
	public function all() {
		$client = $this->client;

		$manufacturers = $this->cache->remember(
			'all',
			static function () use ( $client ) {
				$response = $client->call( Endpoints::BRAND_LIST, array() );
				return $response->is_success() ? (array) $response->get( 'manufacturers', array() ) : array();
			},
			Cache::DEFAULT_TTL,
			Groups::BRANDS
		);

		return array_map(
			static function ( $row ) {
				return new Brand( is_array( $row ) ? $row : array() );
			},
			is_array( $manufacturers ) ? $manufacturers : array()
		);
	}
}
