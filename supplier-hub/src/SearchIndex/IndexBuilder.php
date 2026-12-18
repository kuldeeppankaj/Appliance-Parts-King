<?php

declare( strict_types=1 );

namespace SupplierHub\SearchIndex;

/**
 * Builds and maintains the mSupply search index. READ-ONLY with respect to
 * everything that exists: it reads posts + postmeta and writes only to the new
 * index table. The price-file import, FastWooSync and product data are not touched.
 *
 * Domain: every product post except auto-drafts — trashed / draft / private ones
 * INCLUDED on purpose. The original SKU / brand lookups apply their LIMIT before the
 * "is it published?" check, so non-published products use up result slots; keeping
 * them in the index (and filtering by status at query time, as the original does)
 * keeps the two paths returning the same products.
 *
 * Freshness:
 *   - first build: resumable backfill by product-id ranges (CLI, or a few seconds
 *     per scheduled tick until done);
 *   - new products (ids above the highest indexed id) are picked up every tick and
 *     right after an import finishes;
 *   - a product saved / trashed / restored in WordPress is re-read at once and a
 *     deleted one leaves the index;
 *   - a rolling refresh re-reads a window of ids each tick, so changes made by raw SQL
 *     (the import) are eventually reflected and removed products leave the index.
 */
final class IndexBuilder {

	public const TICK_HOOK = 'shub_msidx_tick';
	public const GROUP     = 'supplier-hub';

	/** Characters of title + content kept for matching. */
	public const TEXT_MAX = 600;

	/** Product-id window per backfill chunk, and per rolling-refresh step. */
	private const CHUNK        = 5000;
	private const REFRESH_SPAN = 20000;
	private const REPLACE_ROWS = 400;

	/**
	 * Pure mapping from a posts/postmeta row to an index row.
	 *
	 * @param array<string,mixed> $r ID, post_title, post_content, post_date, sku, make
	 * @return array{0:int,1:string,2:string,3:string,4:string,5:bool} id, sku_lc, make_lc, search_text, post_date, truncated
	 */
	public static function rowFromPost( array $r ): array {
		$text      = IdFinder::lower( (string) ( $r['post_title'] ?? '' ) ) . "\n" . IdFinder::lower( (string) ( $r['post_content'] ?? '' ) );
		$truncated = self::len( $text ) > self::TEXT_MAX;
		if ( $truncated ) {
			$text = self::cut( $text, self::TEXT_MAX );
		}

		return array(
			(int) $r['ID'],
			self::cut( IdFinder::lower( trim( (string) ( $r['sku'] ?? '' ) ) ), 120 ),
			self::cut( IdFinder::lower( trim( (string) ( $r['make'] ?? '' ) ) ), 160 ),
			$text,
			(string) ( $r['post_date'] ?? '1970-01-01 00:00:00' ),
			$truncated,
		);
	}

	private static function len( string $s ): int {
		return function_exists( 'mb_strlen' ) ? mb_strlen( $s, 'UTF-8' ) : strlen( $s );
	}

	private static function cut( string $s, int $n ): string {
		return function_exists( 'mb_substr' ) ? mb_substr( $s, 0, $n, 'UTF-8' ) : substr( $s, 0, $n );
	}

	public static function maxProductId(): int {
		global $wpdb;

		return (int) $wpdb->get_var( "SELECT MAX(ID) FROM {$wpdb->posts} WHERE post_type = 'product'" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	public static function maxIndexedId(): int {
		global $wpdb;
		$t = IndexSchema::table();

		return (int) $wpdb->get_var( "SELECT MAX(product_id) FROM {$t}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * (Re)index every product whose id is in [from, to] and drop index rows for ids
	 * in that window that no longer exist as a (non-trashed) product.
	 *
	 * @return array{rows:int,deleted:int,truncated:int}
	 */
	public static function buildRange( int $from, int $to ): array {
		global $wpdb;
		$t = IndexSchema::table();

		$posts = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.ID, p.post_title, p.post_content, p.post_date, sk.meta_value AS sku, mk.meta_value AS make
				 FROM {$wpdb->posts} p
				 LEFT JOIN {$wpdb->postmeta} sk ON sk.post_id = p.ID AND sk.meta_key = '_sku'
				 LEFT JOIN {$wpdb->postmeta} mk ON mk.post_id = p.ID AND mk.meta_key = '_msce_make'
				 WHERE p.post_type = 'product' AND p.post_status <> 'auto-draft'
				   AND p.ID BETWEEN %d AND %d",
				$from,
				$to
			),
			ARRAY_A
		);

		$seen      = array();
		$rows      = array();
		$truncated = 0;
		foreach ( (array) $posts as $r ) {
			$row = self::rowFromPost( $r );
			if ( $row[5] ) {
				++$truncated;
			}
			$seen[ $row[0] ] = true;
			$rows[ $row[0] ] = $row; // duplicate meta rows collapse to one.
		}

		foreach ( array_chunk( array_values( $rows ), self::REPLACE_ROWS ) as $chunk ) {
			$ph   = array();
			$vals = array();
			foreach ( $chunk as $row ) {
				$ph[]   = '(%d,%s,%s,%s,%s)';
				$vals[] = $row[0];
				$vals[] = $row[1];
				$vals[] = $row[2];
				$vals[] = $row[3];
				$vals[] = $row[4];
			}
			$wpdb->query( $wpdb->prepare( "REPLACE INTO {$t} (product_id, sku_lc, make_lc, search_text, post_date) VALUES " . implode( ',', $ph ), $vals ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}

		$indexed = $wpdb->get_col( $wpdb->prepare( "SELECT product_id FROM {$t} WHERE product_id BETWEEN %d AND %d", $from, $to ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$stale   = array_values( array_filter( array_map( 'intval', (array) $indexed ), static fn ( $id ) => ! isset( $seen[ $id ] ) ) );
		foreach ( array_chunk( $stale, 500 ) as $chunk ) {
			$wpdb->query( "DELETE FROM {$t} WHERE product_id IN (" . implode( ',', array_map( 'intval', $chunk ) ) . ')' ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}

		return array( 'rows' => count( $rows ), 'deleted' => count( $stale ), 'truncated' => $truncated );
	}

	/**
	 * First full build, resumable. Stops after $budgetSeconds (0 = run to the end).
	 *
	 * @param callable|null $progress fn( int $cursor, int $max, array $totals ): void
	 * @return array{complete:bool,rows:int,truncated:int,cursor:int,max:int}
	 */
	public static function backfill( int $budgetSeconds = 0, ?callable $progress = null ): array {
		$state  = IndexMode::state();
		$cursor = (int) ( $state['cursor'] ?? 0 );
		$max    = self::maxProductId();
		$start  = microtime( true );
		$rows   = 0;
		$trunc  = 0;

		while ( $cursor <= $max ) {
			$to  = $cursor + self::CHUNK - 1;
			$r   = self::buildRange( $cursor, $to );
			$rows  += $r['rows'];
			$trunc += $r['truncated'];
			$cursor = $to + 1;

			$state['cursor']    = $cursor;
			$state['rows_done'] = (int) ( $state['rows_done'] ?? 0 ) + $r['rows'];
			$state['truncated'] = (int) ( $state['truncated'] ?? 0 ) + $r['truncated'];
			IndexMode::saveState( $state );

			if ( null !== $progress ) {
				$progress( min( $cursor, $max ), $max, array( 'rows' => $rows, 'truncated' => $trunc ) );
			}
			if ( $budgetSeconds > 0 && ( microtime( true ) - $start ) >= $budgetSeconds ) {
				break;
			}
		}

		$complete = $cursor > $max;
		if ( $complete ) {
			$state['complete']       = true;
			$state['built_at']       = time();
			$state['refresh_cursor'] = 0;
			IndexMode::saveState( $state );
		}

		return array( 'complete' => $complete, 'rows' => $rows, 'truncated' => $trunc, 'cursor' => $cursor, 'max' => $max );
	}

	/** Scheduled step: finish the first build, else index new products and refresh a window of ids. */
	public static function tick( int $budgetSeconds = 25 ): void {
		$state = IndexMode::state();
		if ( empty( $state ) ) {
			return;
		}
		$start = microtime( true );

		if ( empty( $state['complete'] ) ) {
			self::backfill( $budgetSeconds );

			return;
		}

		// 1. New products: everything above the highest indexed id.
		$max     = self::maxProductId();
		$indexed = self::maxIndexedId();
		while ( $indexed < $max && ( microtime( true ) - $start ) < $budgetSeconds ) {
			$to = $indexed + self::CHUNK;
			self::buildRange( $indexed + 1, $to );
			$indexed = $to;
		}

		// 2. Rolling refresh of the next window of ids (wraps at the top).
		if ( ( microtime( true ) - $start ) < $budgetSeconds ) {
			$state  = IndexMode::state();
			$rc     = (int) ( $state['refresh_cursor'] ?? 0 );
			$span   = self::REFRESH_SPAN;
			$to     = $rc + $span - 1;
			self::buildRange( $rc, $to );
			$state['refresh_cursor'] = $to >= $max ? 0 : $to + 1;
			$state['refreshed_at']   = time();
			IndexMode::saveState( $state );
		}
	}

	/** WordPress-side: a product was saved / restored. */
	public static function upsertOne( int $id ): void {
		if ( $id > 0 && ! empty( IndexMode::state() ) ) {
			self::buildRange( $id, $id );
		}
	}

	/** WordPress-side: a product was trashed / deleted. */
	public static function deleteOne( int $id ): void {
		global $wpdb;
		if ( $id > 0 && ! empty( IndexMode::state() ) ) {
			$t = IndexSchema::table();
			$wpdb->delete( $t, array( 'product_id' => $id ), array( '%d' ) );
		}
	}

	/** @return array<string,mixed> */
	public static function status(): array {
		global $wpdb;
		$t = IndexSchema::table();

		$state = IndexMode::state();
		$out   = array(
			'mode_configured' => IndexMode::configured(),
			'mode_effective'  => IndexMode::effective(),
			'table_exists'    => IndexSchema::exists(),
			'state'           => $state,
		);
		if ( $out['table_exists'] ) {
			$out['index_rows']    = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$out['product_posts'] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'product' AND post_status <> 'auto-draft'" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$out['coverage_pct']  = $out['product_posts'] > 0 ? round( 100 * $out['index_rows'] / $out['product_posts'], 3 ) : 0.0;
		}

		return $out;
	}
}
