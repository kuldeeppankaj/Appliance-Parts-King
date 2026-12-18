<?php
/**
 * Bestseller Products - data (theme-side, read-only).
 *
 * Best-selling mSupply parts: either the most purchased ones (read from the WooCommerce order lines) or a hand-picked
 * list. The part details (title, price, image, stock, link) are read straight from the catalogue tables the
 * mSupply Commerce Engine plugin keeps ({prefix}msce_cat_products / msce_cat_brands). Nothing here writes to the
 * database, and nothing here needs a class of the plugin: if the tables are missing the section simply stays empty.
 *
 * Dynamic ranking: every mSupply order line carries `_shub_supplier = msupply`, `_shub_supplier_sku` (part number)
 * and `_qty`. Orders in the chosen statuses / period are grouped by part number and ranked by quantity (or number of
 * orders). Works with both order storages (HPOS and legacy posts). The result is kept for a few hours.
 *
 * @package TechOneChildUnified
 */

namespace TechOneChildUnified\Bestsellers;

defined( 'ABSPATH' ) || exit;

final class Data {

	const DEFAULT_STATUSES = array( 'wc-completed', 'wc-processing' );
	const MAX_LIMIT        = 24;

	// ------------------------------------------------------------------ options

	/**
	 * @param array<string,mixed> $o
	 * @return array<string,mixed>
	 */
	public static function normalize( array $o ) {
		$statuses = array();
		foreach ( (array) ( $o['statuses'] ?? self::DEFAULT_STATUSES ) as $s ) {
			$s = preg_replace( '/[^a-z0-9_\-]/i', '', (string) $s );
			if ( '' !== $s ) {
				$statuses[] = 0 === strpos( $s, 'wc-' ) ? $s : 'wc-' . $s;
			}
		}
		$manual = $o['manual'] ?? '';
		if ( is_array( $manual ) ) {
			$manual = implode( ',', $manual );
		}
		return array(
			'source'        => ( $o['source'] ?? 'dynamic' ) === 'manual' ? 'manual' : 'dynamic',
			'manual'        => (string) $manual,
			'limit'         => max( 1, min( self::MAX_LIMIT, (int) ( $o['limit'] ?? 4 ) ) ),
			'period_days'   => max( 0, min( 3650, (int) ( $o['period_days'] ?? 0 ) ) ),
			'statuses'      => $statuses ? $statuses : self::DEFAULT_STATUSES,
			'metric'        => ( $o['metric'] ?? 'qty' ) === 'orders' ? 'orders' : 'qty',
			'in_stock_only' => ! empty( $o['in_stock_only'] ),
			'exclude'       => self::tokens( (string) ( $o['exclude'] ?? '' ) ),
			'fill'          => ! empty( $o['fill'] ),
			'cache_hours'   => max( 0, min( 48, (int) ( $o['cache_hours'] ?? 6 ) ) ),
		);
	}

	/** @return string[] comma / line separated tokens */
	public static function tokens( $text ) {
		$out = array();
		$parts = preg_split( '/[,\r\n;]+/', (string) $text );
		foreach ( is_array( $parts ) ? $parts : array() as $t ) {
			$t = trim( $t );
			if ( '' !== $t ) {
				$out[] = $t;
			}
		}
		return $out;
	}

	// ------------------------------------------------------------------- tables

	private static function products_table() {
		global $wpdb;
		return $wpdb->prefix . 'msce_cat_products';
	}

	private static function brands_table() {
		global $wpdb;
		return $wpdb->prefix . 'msce_cat_brands';
	}

	/** Is the catalogue table there (plugin installed and built)? Remembered for the request. */
	public static function available() {
		global $wpdb;
		static $ok = null;
		if ( null === $ok || ! empty( $GLOBALS['apk_bs_recheck'] ) ) {
			$name = self::products_table();
			$ok   = $name === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $name ) ) );
		}
		return $ok;
	}

	/** Changes whenever the catalogue is rebuilt (so cached rankings never point at old rows); '' while a build runs. */
	private static function generation() {
		$st = get_option( 'msce_catalog_build', array() );
		if ( ! is_array( $st ) ) {
			return '';
		}
		$status = (string) ( $st['status'] ?? '' );
		if ( ( 'completed' !== $status && 'idle' !== $status ) || (int) ( $st['build_id'] ?? 0 ) <= 0 ) {
			return '';
		}
		return (int) $st['build_id'] . '-' . preg_replace( '/\D/', '', (string) ( $st['finished_at'] ?? '' ) );
	}

	// ---------------------------------------------------------------------- ids

	/**
	 * Catalogue part ids to show, in display order.
	 *
	 * @param array<string,mixed> $options
	 * @return int[]
	 */
	public static function ids( array $options ) {
		$o = self::normalize( $options );
		if ( ! self::available() ) {
			return array();
		}
		if ( 'manual' === $o['source'] ) {
			return self::manual_ids( $o );
		}

		$gen = self::generation();
		$key = 'apk_bs_' . md5( wp_json_encode( array( $o, $gen ) ) );
		if ( $o['cache_hours'] > 0 && '' !== $gen ) {
			$hit = get_transient( $key );
			if ( is_array( $hit ) ) {
				return $hit;
			}
		}
		$ids = self::dynamic_ids( $o );
		if ( $o['cache_hours'] > 0 && '' !== $gen ) {
			set_transient( $key, $ids, $o['cache_hours'] * HOUR_IN_SECONDS );
		}
		return $ids;
	}

	/**
	 * @param array<string,mixed> $o normalised options
	 * @return int[]
	 */
	private static function manual_ids( array $o ) {
		global $wpdb;
		$prod   = self::products_table();
		$skip   = self::resolve_tokens( $o['exclude'] );
		$tokens = self::tokens( $o['manual'] );
		$by_id  = array();
		$by_sku = array();
		foreach ( $tokens as $t ) {
			if ( 0 === stripos( $t, 'sku:' ) ) {
				$by_sku[] = trim( substr( $t, 4 ) );
			} elseif ( ctype_digit( $t ) ) {
				$by_id[]  = (int) $t;
				$by_sku[] = $t; // a number that is no part id is tried as a part number
			} else {
				$by_sku[] = $t;
			}
		}
		$id_set = array();
		if ( $by_id ) {
			foreach ( (array) $wpdb->get_col( "SELECT id FROM {$prod} WHERE id IN (" . implode( ',', array_map( 'intval', $by_id ) ) . ')' ) as $id ) {
				$id_set[ (int) $id ] = true;
			}
		}
		$sku_map = array();
		$by_sku  = array_values( array_unique( array_filter( $by_sku, 'strlen' ) ) );
		if ( $by_sku ) {
			$sql = "SELECT id, sku FROM {$prod} WHERE sku IN (" . implode( ',', array_fill( 0, count( $by_sku ), '%s' ) ) . ')';
			foreach ( (array) $wpdb->get_results( $wpdb->prepare( $sql, $by_sku ), ARRAY_A ) as $r ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				$sku_map[ strtolower( (string) $r['sku'] ) ] = (int) $r['id'];
			}
		}
		$out = array();
		foreach ( $tokens as $t ) {
			$id = 0;
			if ( 0 === stripos( $t, 'sku:' ) ) {
				$id = isset( $sku_map[ strtolower( trim( substr( $t, 4 ) ) ) ] ) ? $sku_map[ strtolower( trim( substr( $t, 4 ) ) ) ] : 0;
			} elseif ( ctype_digit( $t ) && isset( $id_set[ (int) $t ] ) ) {
				$id = (int) $t;
			} else {
				$id = isset( $sku_map[ strtolower( $t ) ] ) ? $sku_map[ strtolower( $t ) ] : 0;
			}
			if ( $id > 0 && ! isset( $skip[ $id ] ) && ! in_array( $id, $out, true ) ) {
				$out[] = $id;
			}
			if ( count( $out ) >= $o['limit'] ) {
				break;
			}
		}
		return $out;
	}

	/**
	 * @param string[] $tokens
	 * @return array<int,true> part ids (given as an id or as a part number)
	 */
	private static function resolve_tokens( array $tokens ) {
		global $wpdb;
		if ( ! $tokens ) {
			return array();
		}
		$prod = self::products_table();
		$set  = array();
		$skus = array();
		foreach ( $tokens as $t ) {
			if ( ctype_digit( $t ) ) {
				$set[ (int) $t ] = true;
			}
			$skus[] = 0 === stripos( $t, 'sku:' ) ? trim( substr( $t, 4 ) ) : $t;
		}
		$skus = array_values( array_unique( array_filter( $skus, 'strlen' ) ) );
		if ( $skus ) {
			$sql = "SELECT id FROM {$prod} WHERE sku IN (" . implode( ',', array_fill( 0, count( $skus ), '%s' ) ) . ')';
			foreach ( (array) $wpdb->get_col( $wpdb->prepare( $sql, $skus ) ) as $id ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				$set[ (int) $id ] = true;
			}
		}
		return $set;
	}

	/**
	 * @param array<string,mixed> $o normalised options
	 * @return int[]
	 */
	private static function dynamic_ids( array $o ) {
		global $wpdb;
		$prod  = self::products_table();
		$skip  = self::resolve_tokens( $o['exclude'] );
		$limit = (int) $o['limit'];
		$out   = array();

		// Ranked part numbers; ask for more than needed because some are not in the catalogue / out of stock.
		$ranked = self::ranked_skus( $o, max( 40, $limit * 6 ) );
		if ( $ranked ) {
			$skus = array_keys( $ranked );
			$sql  = "SELECT id, sku, stock_status FROM {$prod} WHERE status = 'publish' AND sku IN (" . implode( ',', array_fill( 0, count( $skus ), '%s' ) ) . ')';
			$by   = array();
			foreach ( (array) $wpdb->get_results( $wpdb->prepare( $sql, $skus ), ARRAY_A ) as $r ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				$by[ strtolower( (string) $r['sku'] ) ] = $r;
			}
			foreach ( $skus as $sku ) {
				$r = isset( $by[ strtolower( (string) $sku ) ] ) ? $by[ strtolower( (string) $sku ) ] : null;
				if ( ! $r || isset( $skip[ (int) $r['id'] ] ) ) {
					continue;
				}
				if ( $o['in_stock_only'] && 'instock' !== $r['stock_status'] ) {
					continue;
				}
				$out[] = (int) $r['id'];
				if ( count( $out ) >= $limit ) {
					break;
				}
			}
		}

		// Not enough sales yet: fill with in-stock parts from the top of the shop list.
		if ( count( $out ) < $limit && $o['fill'] ) {
			$more = (array) $wpdb->get_col( "SELECT id FROM {$prod} WHERE status = 'publish' AND stock_bucket = 0 ORDER BY title_key ASC, id ASC LIMIT " . (int) ( $limit * 3 + count( $skip ) ) );
			foreach ( $more as $id ) {
				$id = (int) $id;
				if ( ! isset( $skip[ $id ] ) && ! in_array( $id, $out, true ) ) {
					$out[] = $id;
				}
				if ( count( $out ) >= $limit ) {
					break;
				}
			}
		}
		return $out;
	}

	/**
	 * Part numbers ranked by sales.
	 *
	 * @param array<string,mixed> $o normalised options
	 * @return array<string,int> part number => score (quantity or number of orders), best first
	 */
	public static function ranked_skus( array $o, $max = 40 ) {
		global $wpdb;
		$max   = max( 1, min( 500, (int) $max ) );
		$items = $wpdb->prefix . 'woocommerce_order_items';
		$meta  = $wpdb->prefix . 'woocommerce_order_itemmeta';
		$hpos  = (bool) apply_filters( 'apk_bestsellers_use_hpos', self::hpos_enabled() );

		if ( $hpos ) {
			$join   = "INNER JOIN {$wpdb->prefix}wc_orders o ON o.id = i.order_id";
			$where  = "o.type = 'shop_order'";
			$st_col = 'o.status';
			$dt_col = 'o.date_created_gmt';
		} else {
			$join   = "INNER JOIN {$wpdb->posts} o ON o.ID = i.order_id";
			$where  = "o.post_type = 'shop_order'";
			$st_col = 'o.post_status';
			$dt_col = 'o.post_date_gmt';
		}
		$in   = implode( ',', array_fill( 0, count( $o['statuses'] ), '%s' ) );
		$args = $o['statuses'];
		$date = '';
		if ( (int) $o['period_days'] > 0 ) {
			$date   = " AND {$dt_col} >= %s";
			$args[] = gmdate( 'Y-m-d H:i:s', time() - (int) $o['period_days'] * DAY_IN_SECONDS );
		}
		$score  = 'orders' === $o['metric'] ? 'COUNT(DISTINCT i.order_id)' : 'SUM(CAST(q.meta_value AS UNSIGNED))';
		$args[] = $max;

		$sql = "SELECT sku.meta_value AS sku, {$score} AS score
				FROM {$items} i
				INNER JOIN {$meta} sku ON sku.order_item_id = i.order_item_id AND sku.meta_key = '_shub_supplier_sku'
				INNER JOIN {$meta} sup ON sup.order_item_id = i.order_item_id AND sup.meta_key = '_shub_supplier' AND sup.meta_value = 'msupply'
				INNER JOIN {$meta} q   ON q.order_item_id   = i.order_item_id AND q.meta_key   = '_qty'
				{$join}
				WHERE i.order_item_type = 'line_item' AND {$where} AND {$st_col} IN ({$in}){$date}
				GROUP BY sku.meta_value
				ORDER BY score DESC, sku.meta_value ASC
				LIMIT %d";
		$out = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A ) as $r ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			if ( (int) $r['score'] > 0 && '' !== (string) $r['sku'] ) {
				$out[ (string) $r['sku'] ] = (int) $r['score'];
			}
		}
		return $out;
	}

	/** Is WooCommerce storing orders in its own tables (HPOS)? */
	public static function hpos_enabled() {
		return class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' )
			&& \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
	}

	// --------------------------------------------------------- featured: categories

	private static function categories_table() {
		global $wpdb;
		return $wpdb->prefix . 'msce_cat_categories';
	}

	private static function links_table() {
		global $wpdb;
		return $wpdb->prefix . 'msce_cat_product_category';
	}

	/**
	 * Categories that have products, for the widget's picker: id => "Parent › Child (count)".
	 *
	 * @return array<int|string,string>
	 */
	public static function category_options() {
		global $wpdb;
		if ( ! self::available() ) {
			return array();
		}
		$c    = self::categories_table();
		$rows = (array) $wpdb->get_results(
			"SELECT c.id, c.name, c.product_count, p.name AS parent_name
			 FROM {$c} c LEFT JOIN {$c} p ON p.id = c.parent_id
			 WHERE c.product_count > 0
			 ORDER BY COALESCE(p.name, c.name) ASC, c.depth ASC, c.name ASC LIMIT 500",
			ARRAY_A
		);
		$out = array();
		foreach ( $rows as $r ) {
			$label = ( '' !== (string) $r['parent_name'] ? $r['parent_name'] . ' › ' : '' ) . $r['name'];
			$out[ (int) $r['id'] ] = $label . ' (' . number_format( (int) $r['product_count'] ) . ')';
		}
		return $out;
	}

	/**
	 * Categories by id, slug or name (a typed list), in the order given. Unknown entries are ignored.
	 *
	 * @param string[] $tokens
	 * @return array<int,array{id:int,name:string}>
	 */
	public static function resolve_categories( array $tokens ) {
		global $wpdb;
		if ( ! $tokens || ! self::available() ) {
			return array();
		}
		$c   = self::categories_table();
		$ids = array();
		$txt = array();
		foreach ( $tokens as $t ) {
			$t = trim( $t );
			if ( '' === $t ) {
				continue;
			}
			if ( ctype_digit( $t ) ) {
				$ids[] = (int) $t;
			}
			$txt[] = $t;
		}
		$by_id   = array();
		$by_text = array();
		if ( $ids ) {
			foreach ( (array) $wpdb->get_results( "SELECT id, name FROM {$c} WHERE id IN (" . implode( ',', array_map( 'intval', $ids ) ) . ')', ARRAY_A ) as $r ) {
				$by_id[ (int) $r['id'] ] = (string) $r['name'];
			}
		}
		$txt = array_values( array_unique( $txt ) );
		if ( $txt ) {
			$ph  = implode( ',', array_fill( 0, count( $txt ), '%s' ) );
			$sql = "SELECT id, name, slug FROM {$c} WHERE slug IN ({$ph}) OR name IN ({$ph})";
			foreach ( (array) $wpdb->get_results( $wpdb->prepare( $sql, array_merge( $txt, $txt ) ), ARRAY_A ) as $r ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				$by_text[ strtolower( (string) $r['slug'] ) ] = array( (int) $r['id'], (string) $r['name'] );
				$by_text[ strtolower( (string) $r['name'] ) ] = array( (int) $r['id'], (string) $r['name'] );
			}
		}
		$out = array();
		foreach ( $tokens as $t ) {
			$t   = trim( $t );
			$hit = null;
			if ( ctype_digit( $t ) && isset( $by_id[ (int) $t ] ) ) {
				$hit = array( (int) $t, $by_id[ (int) $t ] );
			} elseif ( isset( $by_text[ strtolower( $t ) ] ) ) {
				$hit = $by_text[ strtolower( $t ) ];
			}
			if ( $hit && ! isset( $out[ $hit[0] ] ) ) {
				$out[ $hit[0] ] = array( 'id' => $hit[0], 'name' => $hit[1] );
			}
		}
		return array_values( $out );
	}

	/**
	 * Featured parts: chosen by part id / part number, or taken from categories (each category separately, so a
	 * category tab can show its own parts, plus a combined "All" list).
	 *
	 * @param array<string,mixed> $options source (parts|categories), manual, categories (ids), category_text, limit, order, in_stock_only, exclude, cache_hours
	 * @return array{groups:array<int,array{id:int,name:string,ids:int[]}>,all:int[]}
	 */
	public static function featured( array $options ) {
		global $wpdb;
		$empty = array( 'groups' => array(), 'all' => array() );
		if ( ! self::available() ) {
			return $empty;
		}
		$source = 'categories' === ( $options['source'] ?? 'parts' ) ? 'categories' : 'parts';
		$limit  = max( 1, min( 60, (int) ( $options['limit'] ?? 10 ) ) );
		$order  = isset( $options['order'] ) ? (string) $options['order'] : 'default';
		if ( ! in_array( $order, array( 'default', 'price_asc', 'price_desc', 'newest' ), true ) ) {
			$order = 'default';
		}
		$hours  = max( 0, min( 48, (int) ( $options['cache_hours'] ?? 3 ) ) );

		if ( 'parts' === $source ) {
			// A hand-picked list: shown as typed (up to the limit), no categories, no tabs.
			return array( 'groups' => array(), 'all' => self::manual_ids_unlimited( (string) ( $options['manual'] ?? '' ), (string) ( $options['exclude'] ?? '' ), $limit ) );
		}

		$tokens = array();
		foreach ( (array) ( $options['categories'] ?? array() ) as $id ) {
			if ( '' !== trim( (string) $id ) ) {
				$tokens[] = (string) (int) $id;
			}
		}
		foreach ( self::tokens( (string) ( $options['category_text'] ?? '' ) ) as $t ) {
			$tokens[] = $t;
		}
		$exclude_tokens = self::tokens( (string) ( $options['exclude'] ?? '' ) );
		$stock          = ! empty( $options['in_stock_only'] );

		// The cache key uses what was typed / picked (not the resolved ids), so a cache hit needs no query at all.
		$gen = self::generation();
		$key = 'apk_fp_' . md5( wp_json_encode( array( $tokens, $limit, $order, $stock, $exclude_tokens, $gen ) ) );
		if ( $hours > 0 && '' !== $gen ) {
			$hit = get_transient( $key );
			if ( is_array( $hit ) ) {
				return $hit;
			}
		}

		$cats = self::resolve_categories( $tokens );
		if ( ! $cats ) {
			return $empty;
		}
		$exclude = self::resolve_tokens( $exclude_tokens );

		$link = self::links_table();
		$sort = array(
			'default'    => 'stock_bucket ASC, title_key ASC, product_id ASC',
			'price_asc'  => 'price ASC, product_id ASC',
			'price_desc' => 'price DESC, product_id DESC',
			'newest'     => 'product_id DESC',
		);
		$groups = array();
		foreach ( $cats as $c ) {
			$where = 'category_id = ' . (int) $c['id'] . ( $stock ? ' AND stock_bucket = 0' : '' );
			// extra rows so excluded parts do not leave the list short
			$rows = (array) $wpdb->get_col( "SELECT product_id FROM {$link} WHERE {$where} ORDER BY {$sort[$order]} LIMIT " . (int) ( $limit + count( $exclude ) ) );
			$ids  = array();
			foreach ( $rows as $id ) {
				$id = (int) $id;
				if ( ! isset( $exclude[ $id ] ) ) {
					$ids[] = $id;
				}
				if ( count( $ids ) >= $limit ) {
					break;
				}
			}
			$groups[] = array( 'id' => (int) $c['id'], 'name' => (string) $c['name'], 'ids' => $ids );
		}

		// "All": one part from each category in turn (so every category is represented), up to the limit.
		$all = array();
		for ( $i = 0; count( $all ) < $limit; $i++ ) {
			$added = false;
			foreach ( $groups as $g ) {
				if ( isset( $g['ids'][ $i ] ) ) {
					$added = true;
					if ( ! in_array( $g['ids'][ $i ], $all, true ) && count( $all ) < $limit ) {
						$all[] = $g['ids'][ $i ];
					}
				}
			}
			if ( ! $added ) {
				break;
			}
		}
		$result = array( 'groups' => $groups, 'all' => $all );
		if ( $hours > 0 && '' !== $gen ) {
			set_transient( $key, $result, $hours * HOUR_IN_SECONDS );
		}
		return $result;
	}

	/** @return int[] */
	private static function manual_ids_unlimited( $manual, $exclude, $limit ) {
		$o = self::normalize( array( 'source' => 'manual', 'manual' => $manual, 'exclude' => $exclude, 'limit' => self::MAX_LIMIT ) );
		$o['limit'] = $limit;
		return self::manual_ids( $o );
	}

	/**
	 * Cards for a list of part ids, keyed by id.
	 *
	 * @param int[] $ids
	 * @return array<int,array<string,mixed>>
	 */
	public static function cards_by_id( array $ids ) {
		global $wpdb;
		$ids = array_values( array_unique( array_map( 'intval', $ids ) ) );
		if ( ! $ids || ! self::available() ) {
			return array();
		}
		$prod = self::products_table();
		$br   = self::brands_table();
		$out  = array();
		foreach ( (array) $wpdb->get_results(
			"SELECT p.id, p.sku, p.slug, p.title, p.make, p.regular_price, p.stock_status, p.image_url, b.name AS brand_name
			 FROM {$prod} p LEFT JOIN {$br} b ON b.id = p.brand_id
			 WHERE p.id IN (" . implode( ',', $ids ) . ") AND p.status = 'publish'",
			ARRAY_A
		) as $r ) {
			$out[ (int) $r['id'] ] = self::card( $r );
		}
		return $out;
	}

	// -------------------------------------------------------------------- cards

	/**
	 * Display cards for the chosen parts.
	 *
	 * @param array<string,mixed> $options
	 * @return array<int,array<string,mixed>>
	 */
	public static function cards( array $options ) {
		global $wpdb;
		$ids = self::ids( $options );
		if ( ! $ids ) {
			return array();
		}
		$prod = self::products_table();
		$br   = self::brands_table();
		$rows = (array) $wpdb->get_results(
			"SELECT p.id, p.sku, p.slug, p.title, p.make, p.regular_price, p.stock_status, p.image_url, b.name AS brand_name
			 FROM {$prod} p LEFT JOIN {$br} b ON b.id = p.brand_id
			 WHERE p.id IN (" . implode( ',', array_map( 'intval', $ids ) ) . ") AND p.status = 'publish'",
			ARRAY_A
		);
		$by = array();
		foreach ( $rows as $r ) {
			$by[ (int) $r['id'] ] = $r;
		}
		$cards = array();
		foreach ( $ids as $id ) {
			if ( isset( $by[ $id ] ) ) {
				$cards[] = self::card( $by[ $id ] );
			}
		}
		return $cards;
	}

	/**
	 * @param array<string,mixed> $p catalogue row
	 * @return array<string,mixed>
	 */
	public static function card( array $p ) {
		$image = (string) $p['image_url'];
		if ( '' === $image && self::use_placeholder() && function_exists( 'wc_placeholder_img_src' ) ) {
			$image = (string) wc_placeholder_img_src( 'woocommerce_thumbnail' );
		}
		$price = self::price( $p['regular_price'] );
		return array(
			'id'         => (int) $p['id'],
			'sku'        => (string) $p['sku'],
			'make'       => (string) $p['make'],
			'brand'      => (string) ( isset( $p['brand_name'] ) ? $p['brand_name'] : '' ),
			'title'      => (string) $p['title'],
			'url'        => self::product_url( (string) $p['slug'] ),
			'image'      => $image,
			'price'      => $price,
			'price_html' => null === $price ? '' : ( function_exists( 'wc_price' ) ? wc_price( $price ) : '$' . number_format( $price, 2 ) ),
			'in_stock'   => 'instock' === $p['stock_status'],
		);
	}

	/** Same price the shop shows: the LIST price with the markup rules applied. */
	public static function price( $regular ) {
		if ( null === $regular || '' === $regular || (float) $regular <= 0 ) {
			return null;
		}
		$base = (float) $regular;
		if ( function_exists( 'wc_pmr_get_markup_price' ) ) {
			return (float) wc_pmr_get_markup_price( $base );
		}
		return $base;
	}

	private static function use_placeholder() {
		$g = get_option( 'msce_settings_general', array() );
		return ! is_array( $g ) || ! isset( $g['use_placeholder_for_products'] ) || ! empty( $g['use_placeholder_for_products'] );
	}

	/** Product page URL: the same /product/<slug>/ the shop uses (base from WooCommerce permalinks). */
	public static function product_url( $slug ) {
		$base = '';
		if ( function_exists( 'wc_get_permalink_structure' ) ) {
			$p    = (array) wc_get_permalink_structure();
			$base = isset( $p['product_base'] ) ? (string) $p['product_base'] : '';
		}
		$base = trim( $base, '/' );
		if ( '' === $base || false !== strpos( $base, '%' ) ) {
			$base = 'product';
		}
		return home_url( '/' . $base . '/' . $slug . '/' );
	}

	/** Shop page URL. */
	public static function shop_url() {
		if ( function_exists( 'wc_get_page_permalink' ) ) {
			$u = wc_get_page_permalink( 'shop' );
			if ( is_string( $u ) && '' !== $u ) {
				return $u;
			}
		}
		return home_url( '/shop/' );
	}
}
