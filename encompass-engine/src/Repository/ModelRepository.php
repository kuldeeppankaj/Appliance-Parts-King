<?php
/**
 * Model information lookups.
 *
 * Replaces EncompassWpData::get_model_detail_bymodelId() and
 * ::get_model_exploded_brand_for_assemblylist_bymodelId(). The model-variation
 * normalization matches the theme: '', '0' and null all mean "default"
 * (variation sent to the API as null, cached under the "default" suffix).
 *
 * @package EncompassEngine
 */

namespace EncompassEngine\Repository;

use EncompassEngine\Api\Client;
use EncompassEngine\Api\Endpoints;
use EncompassEngine\Cache\Cache;
use EncompassEngine\Cache\Groups;
use EncompassEngine\Model\ModelDetail;

defined( 'ABSPATH' ) || exit;

class ModelRepository {

	/** @var Client */
	private $client;

	/** @var Cache */
	private $cache;

	public function __construct( Client $client, Cache $cache ) {
		$this->client = $client;
		$this->cache  = $cache;
	}

	/**
	 * Full model information.
	 *
	 * @param string $model_id  Model id.
	 * @param string $variation Optional model variation.
	 * @return ModelDetail|null Null when model id is empty.
	 */
	public function find( $model_id, $variation = '' ) {
		$model_id = sanitize_text_field( trim( (string) $model_id ) );
		if ( '' === $model_id ) {
			return null;
		}

		$variation = sanitize_text_field( is_string( $variation ) ? trim( $variation ) : '' );

		// '', '0' → default (API null).
		if ( '' === $variation || '0' === $variation ) {
			$variation_for_api   = null;
			$variation_for_cache = 'default';
		} else {
			$variation_for_api   = $variation;
			$variation_for_cache = $variation;
		}

		$client = $this->client;

		$raw = $this->cache->remember(
			md5( strtolower( $model_id . '|' . $variation_for_cache ) ),
			static function () use ( $client, $model_id, $variation_for_api ) {
				// The model parts-list is the heaviest Encompass endpoint (a full
				// parts catalogue per model), so it times out more often than the
				// others under load. Give it more headroom + an extra retry to cut
				// the intermittent "unable to load this model" failures.
				return $client->call(
					Endpoints::MODEL_PART_LIST,
					array(
						'modelID'        => $model_id,
						'modelVariation' => $variation_for_api,
					),
					array(
						'timeout' => 90,
						'retries' => 3,
					)
				)->raw();
			},
			Cache::DEFAULT_TTL,
			Groups::MODEL
		);

		return new ModelDetail( is_array( $raw ) ? $raw : array() );
	}

	/**
	 * Resolve the brand code + exploded-view id used to drive assembly views.
	 * Reuses the cached model lookup rather than making a separate call.
	 *
	 * @param string $model_id Model id.
	 * @return array{brandCode:string, explodedViewID:string}|null
	 */
	public function exploded_reference( $model_id ) {
		$model_id = sanitize_text_field( trim( (string) $model_id ) );
		if ( '' === $model_id ) {
			return null;
		}

		$model = $this->find( $model_id );
		if ( ! $model || '' === $model->exploded_view_id() ) {
			return null;
		}

		return array(
			'brandCode'      => substr( $model_id, 0, 3 ),
			'explodedViewID' => $model->exploded_view_id(),
		);
	}
}
