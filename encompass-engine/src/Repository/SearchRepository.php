<?php
/**
 * Catalogue search.
 *
 * Replaces EncompassWpData::get_encompass_search_data(). Nonce verification is
 * intentionally NOT here — it belongs at the request boundary (the REST/AJAX
 * controller in Phase 4). Repositories are pure data access.
 *
 * @package EncompassEngine
 */

namespace EncompassEngine\Repository;

use EncompassEngine\Api\Client;
use EncompassEngine\Api\Endpoints;
use EncompassEngine\Cache\Cache;
use EncompassEngine\Cache\Groups;
use EncompassEngine\Model\SearchResult;

defined( 'ABSPATH' ) || exit;

class SearchRepository {

	/** @var Client */
	private $client;

	/** @var Cache */
	private $cache;

	public function __construct( Client $client, Cache $cache ) {
		$this->client = $client;
		$this->cache  = $cache;
	}

	/**
	 * Search parts + models by term.
	 *
	 * @param string $term Search term.
	 * @return SearchResult|null Null when the term is empty.
	 */
	public function search( $term ) {
		$term = sanitize_text_field( (string) $term );
		if ( '' === $term ) {
			return null;
		}

		$client = $this->client;

		$raw = $this->cache->remember(
			md5( strtolower( $term ) ),
			static function () use ( $client, $term ) {
				return $client->call( Endpoints::SEARCH, array( 'searchTerm' => $term ) )->raw();
			},
			Cache::DEFAULT_TTL,
			Groups::SEARCH
		);

		return new SearchResult( is_array( $raw ) ? $raw : array() );
	}
}
