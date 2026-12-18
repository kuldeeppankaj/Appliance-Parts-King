<?php

declare( strict_types=1 );

namespace SupplierHub\SearchIndex;

/**
 * Finds mSupply product ids for a search term from the narrow index table,
 * replacing three of the original lookups:
 *
 *   keyword()  <- wc_get_products( 's' => term )      title / content substring, per word, newest first
 *   skuLike()  <- postmeta _sku       LIKE %term%     (oldest id first)
 *   makeLike() <- postmeta _msce_make LIKE %term%     (oldest id first)
 *
 * It only returns ids; the caller keeps loading products, checking they are
 * published and building cards with the original code.
 *
 * The SQL is deliberately portable (LIKE ... ESCAPE '!', no MySQL-only syntax) so
 * the logic can be tested offline against SQLite. All text is stored lower-cased
 * and the term is lower-cased the same way, so matching is case-insensitive
 * whatever the table collation is.
 */
final class IdFinder {

	/** @var callable(string,array<int,string>):array<int,mixed> Runs a SELECT, returns the first column. */
	private $col;

	/**
	 * @param callable(string,array<int,string>):array<int,mixed> $col        Query runner ("?" placeholders).
	 * @param string[]|null                                         $stopwords Null = WordPress' list.
	 */
	public function __construct( callable $col, private string $table, private ?array $stopwords = null ) {
		$this->col = $col;
	}

	/** Finder bound to $wpdb and the real index table. Throws if a query fails. */
	public static function forWpdb(): self {
		$runner = static function ( string $sql, array $params ): array {
			global $wpdb;
			$prepared = $params ? $wpdb->prepare( str_replace( '?', '%s', $sql ), ...$params ) : $sql;
			$rows     = $wpdb->get_col( $prepared );
			if ( '' !== (string) $wpdb->last_error ) {
				throw new \RuntimeException( 'search index query failed: ' . $wpdb->last_error );
			}

			return (array) $rows;
		};

		return new self( $runner, IndexSchema::table() );
	}

	/**
	 * Products whose title/content contain every word of the term (and none of the
	 * "-excluded" ones), newest first. May include non-published products: the caller
	 * verifies status.
	 *
	 * @return int[]
	 */
	public function keyword( string $term, int $limit ): array {
		$parsed = TermParser::parse( $term, $this->stopwords );

		$where  = array();
		$params = array();
		foreach ( $parsed['terms'] as $t ) {
			$negate = false;
			if ( '-' === substr( $t, 0, 1 ) ) {
				$negate = true;
				$t      = substr( $t, 1 );
			}
			$where[]  = 'search_text ' . ( $negate ? 'NOT LIKE' : 'LIKE' ) . " ? ESCAPE '!'";
			$params[] = '%' . self::escape( self::lower( $t ) ) . '%';
		}
		if ( ! $where ) {
			return array();
		}

		$sql = "SELECT product_id FROM {$this->table} WHERE " . implode( ' AND ', $where )
			. ' ORDER BY post_date DESC, product_id DESC LIMIT ' . max( 1, $limit );

		return array_map( 'intval', ( $this->col )( $sql, $params ) );
	}

	/** @return int[] */
	public function skuLike( string $term, int $limit ): array {
		return $this->like( 'sku_lc', $term, $limit );
	}

	/** @return int[] */
	public function makeLike( string $term, int $limit ): array {
		return $this->like( 'make_lc', $term, $limit );
	}

	/** @return int[] */
	private function like( string $column, string $term, int $limit ): array {
		$sql = "SELECT product_id FROM {$this->table} WHERE {$column} LIKE ? ESCAPE '!'"
			. ' ORDER BY product_id ASC LIMIT ' . max( 1, $limit );

		return array_map( 'intval', ( $this->col )( $sql, array( '%' . self::escape( self::lower( $term ) ) . '%' ) ) );
	}

	/** Escape LIKE wildcards with "!" (matches the ESCAPE clause above). */
	public static function escape( string $s ): string {
		return str_replace( array( '!', '%', '_' ), array( '!!', '!%', '!_' ), $s );
	}

	public static function lower( string $s ): string {
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $s, 'UTF-8' ) : strtolower( $s );
	}
}
