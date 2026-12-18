<?php
/**
 * Part / item lookups.
 *
 * Replaces EncompassWpData::get_enccompass_part_info(),
 * ::get_final_part_details() and ::get_enccompass_part_stock_live().
 *
 * Caching follows the theme's split: part information is cached (12h), but live
 * stock bypasses the cache entirely — here we additionally disable the client's
 * request-memo for stock so a prior info() call in the same request can't mask
 * a fresh stock read.
 *
 * @package EncompassEngine
 */

namespace EncompassEngine\Repository;

use EncompassEngine\Api\Client;
use EncompassEngine\Api\Endpoints;
use EncompassEngine\Cache\Cache;
use EncompassEngine\Cache\Groups;
use EncompassEngine\Model\Part;

defined( 'ABSPATH' ) || exit;

class PartRepository {

	/** @var Client */
	private $client;

	/** @var Cache */
	private $cache;

	/** @var SearchRepository */
	private $search;

	public function __construct( Client $client, Cache $cache, SearchRepository $search ) {
		$this->client = $client;
		$this->cache  = $cache;
		$this->search = $search;
	}

	/**
	 * Cached parts-information `data` block (may contain several `parts`).
	 *
	 * @param string $base_pn     Base part number.
	 * @param string $mfg_code    Manufacturer code.
	 * @param string $part_number Part number.
	 * @return array
	 */
	private function info( $base_pn, $mfg_code, $part_number, $fresh = false ) {
		$base_pn     = sanitize_text_field( (string) $base_pn );
		$mfg_code    = sanitize_text_field( (string) $mfg_code );
		$part_number = sanitize_text_field( (string) $part_number );

		if ( '' === $mfg_code || '' === $part_number ) {
			return array();
		}

		$client = $this->client;

		$data = $this->cache->remember(
			md5( $base_pn . '_' . $mfg_code . '_' . $part_number ),
			static function () use ( $client, $base_pn, $mfg_code, $part_number, $fresh ) {
				$response = $client->call(
					Endpoints::PARTS_INFORMATION,
					array(
						'basePN'           => $base_pn,
						'searchMfgCode'    => $mfg_code,
						'searchPartNumber' => $part_number,
					),
					// A "fresh" lookup (product page / cart) is critical: the circuit breaker that
					// listing rows may trip never skips it.
					$fresh ? array( 'critical' => true ) : array()
				);
				return $response->data();
			},
			Cache::DEFAULT_TTL,
			Groups::PARTS,
			$fresh
		);

		return is_array( $data ) ? $data : array();
	}

	/**
	 * The first part for the given identifiers.
	 *
	 * @param string $base_pn     Base part number.
	 * @param string $mfg_code    Manufacturer code.
	 * @param string $part_number Part number.
	 * @return Part|null
	 */
	public function find( $base_pn, $mfg_code, $part_number, $fresh = false ) {
		$data = $this->info( $base_pn, $mfg_code, $part_number, (bool) $fresh );
		if ( empty( $data['parts'][0] ) || ! is_array( $data['parts'][0] ) ) {
			return null;
		}
		return new Part( $data['parts'][0] );
	}

	/**
	 * All parts returned for the given identifiers (an info lookup can return
	 * several). Used by the assembly view, which renders every match.
	 *
	 * @param string $base_pn     Base part number.
	 * @param string $mfg_code    Manufacturer code.
	 * @param string $part_number Part number / SKU.
	 * @return Part[]
	 */
	public function parts( $base_pn, $mfg_code, $part_number ) {
		$data = $this->info( $base_pn, $mfg_code, $part_number );
		if ( empty( $data['parts'] ) || ! is_array( $data['parts'] ) ) {
			return array();
		}
		return array_map(
			static function ( $row ) {
				return new Part( is_array( $row ) ? $row : array() );
			},
			$data['parts']
		);
	}

	/**
	 * Frequently-purchased-together parts for a base part number
	 * (Encompass programName JSON.FBT).
	 *
	 * Returns the raw part rows from the API `data` block. Each row's exact
	 * shape is supplier-defined; callers normalize the fields they need.
	 *
	 * @param string $base_pn Base part number of the current PDP part.
	 * @return array<int, array<string,mixed>>
	 */
	public function frequentlyPurchased( $base_pn ) {
		$base_pn = sanitize_text_field( (string) $base_pn );
		if ( '' === $base_pn ) {
			return array();
		}

		$client = $this->client;

		$data = $this->cache->remember(
			'fbt_' . md5( $base_pn ),
			static function () use ( $client, $base_pn ) {
				$response = $client->call(
					Endpoints::FREQUENTLY_PURCHASED,
					array( 'basePN' => $base_pn )
				);
				return $response->data();
			},
			Cache::DEFAULT_TTL,
			Groups::PARTS
		);

		if ( ! is_array( $data ) ) {
			return array();
		}

		// The FBT response nests the rows under `data.fbtParts`; accept a few
		// aliases too so a future field rename doesn't silently break it.
		foreach ( array( 'fbtParts', 'parts', 'frequentlyPurchasedParts', 'items', 'results' ) as $key ) {
			if ( ! empty( $data[ $key ] ) && is_array( $data[ $key ] ) ) {
				return array_values( array_filter( $data[ $key ], 'is_array' ) );
			}
		}

		// Some APIs return the array at the top level of `data`.
		return array_values( array_filter( $data, 'is_array' ) );
	}

	/**
	 * Resolve the part to actually show/sell: if the main part is out of stock
	 * but advertises a subPart, follow it (search → info) and prefer it.
	 * Mirrors EncompassWpData::get_final_part_details().
	 *
	 * @param string $base_pn     Base part number.
	 * @param string $mfg_code    Manufacturer code.
	 * @param string $part_number Part number.
	 * @return Part|null
	 */
	public function final_part( $base_pn, $mfg_code, $part_number ) {
		// final_part() serves product pages, cart and checkout: what a customer explicitly asked
		// for. It must not be answered with a failure remembered from a listing row a moment ago.
		$main = $this->find( $base_pn, $mfg_code, $part_number, true );
		if ( ! $main ) {
			return null;
		}

		// In stock → use it.
		if ( $main->availability() > 0 ) {
			return $main;
		}

		// No replacement reference → return main even if out of stock.
		if ( ! $main->hasSubPart() ) {
			return $main;
		}

		$sub_full    = $main->subPart();
		$sub_mfg     = substr( $sub_full, 0, 3 );
		$sub_number  = substr( $sub_full, 3 );

		// Resolve the sub part's basePN via search.
		$sub_base_pn = '';
		$result      = $this->search->search( $sub_number );
		if ( $result ) {
			$parts = $result->parts();
			if ( ! empty( $parts ) ) {
				$sub_base_pn = $parts[0]->basePN();
			}
		}

		$sub = $this->find( $sub_base_pn, $sub_mfg, $sub_number, true );

		return ( $sub && $sub->exists() ) ? $sub : $main;
	}

	/**
	 * Real-time stock count (never cached).
	 *
	 * @param string $base_pn     Base part number.
	 * @param string $mfg_code    Manufacturer code.
	 * @param string $part_number Part number.
	 * @return int
	 */
	public function live_stock( $base_pn, $mfg_code, $part_number ) {
		$mfg_code    = sanitize_text_field( (string) $mfg_code );
		$part_number = sanitize_text_field( (string) $part_number );
		if ( '' === $mfg_code || '' === $part_number ) {
			return 0;
		}

		$response = $this->client->call(
			Endpoints::PARTS_INFORMATION,
			array(
				'basePN'           => sanitize_text_field( (string) $base_pn ),
				'searchMfgCode'    => $mfg_code,
				'searchPartNumber' => $part_number,
			),
			array( 'memo' => false )
		);

		$availability = $response->get( 'parts.0.availability' );
		return null === $availability ? 0 : (int) $availability;
	}
}
