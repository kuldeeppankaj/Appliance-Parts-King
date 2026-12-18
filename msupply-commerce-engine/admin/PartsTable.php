<?php
/**
 * @package MSCE
 */

namespace MSCE\Admin;

use MSCE\Catalog\PartMapper;
use MSCE\Database\Schema;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WP_List_Table' ) ) {
    require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * Read-only list of the parts stored in msce_parts (the price file data).
 *
 * WordPress' own list-table (same look, search box, filter, sortable headers and
 * pagination as Posts / Products). No row actions, no bulk actions, no checkboxes:
 * nothing here can edit or delete a part.
 *
 * Speed on ~7 lakh rows: the page is found with an ids-only query (index order for
 * part / make / id), then the 20 rows are loaded by primary key. The total is cached
 * for 5 minutes when there is no search or filter.
 */
class PartsTable extends \WP_List_Table {

    const TOTAL_TRANSIENT = 'msce_parts_total';

    /** @var array<int,array<string,mixed>> catalogue info per part id: category_id */
    private $cat_info = [];

    /** @var array<int,string> category id => name */
    private $cat_names = [];

    public function __construct() {
        parent::__construct( [
            'singular' => 'part',
            'plural'   => 'parts',
            'ajax'     => false,
        ] );
    }

    // ------------------------------------------------------------------ columns

    public function get_columns() {
        return [
            'image'       => __( 'Image', 'msupply-commerce-engine' ),
            'part'        => __( 'Part number', 'msupply-commerce-engine' ),
            'description' => __( 'Description', 'msupply-commerce-engine' ),
            'make'        => __( 'Brand', 'msupply-commerce-engine' ),
            'category'    => __( 'Category', 'msupply-commerce-engine' ),
            'list'        => __( 'List price', 'msupply-commerce-engine' ),
            'onhand'      => __( 'On hand', 'msupply-commerce-engine' ),
            'stock'       => __( 'Stock', 'msupply-commerce-engine' ),
            'catalogue'   => __( 'In shop', 'msupply-commerce-engine' ),
        ];
    }

    protected function get_sortable_columns() {
        return [
            'part'   => [ 'part', false ],
            'make'   => [ 'make', false ],
            'list'   => [ 'list', false ],
            'onhand' => [ 'onhand', false ],
        ];
    }

    protected function get_default_primary_column_name() {
        return 'part';
    }

    public function no_items() {
        esc_html_e( 'No parts found. Import a price file first (mSupply Engine → Settings → Import).', 'msupply-commerce-engine' );
    }

    // ------------------------------------------------------------------ filters

    /** 'in' | 'out' | '' */
    public static function stock_filter() {
        $v = isset( $_GET['stock'] ) ? sanitize_key( wp_unslash( $_GET['stock'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        return in_array( $v, [ 'in', 'out' ], true ) ? $v : '';
    }

    public static function search_term() {
        return isset( $_GET['s'] ) ? trim( (string) wp_unslash( $_GET['s'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
    }

    protected function get_views() {
        $base    = remove_query_arg( [ 'stock', 'paged' ] );
        $current = self::stock_filter();
        $views   = [];
        foreach ( [ '' => __( 'All', 'msupply-commerce-engine' ), 'in' => __( 'In stock', 'msupply-commerce-engine' ), 'out' => __( 'Out of stock', 'msupply-commerce-engine' ) ] as $key => $label ) {
            $url           = $key === '' ? $base : add_query_arg( 'stock', $key, $base );
            $views[ $key === '' ? 'all' : $key ] = sprintf(
                '<a href="%s"%s>%s</a>',
                esc_url( $url ),
                $current === $key ? ' class="current" aria-current="page"' : '',
                esc_html( $label )
            );
        }
        return $views;
    }

    /** SQL for "this part is in stock" - the same rule the shop uses (flag first, then on hand, default in stock). */
    private static function in_stock_sql() {
        $flag = "LOWER(TRIM(IFNULL(in_stock,'')))";
        return "(CASE WHEN {$flag} IN ('y','yes','1','true','t') THEN 1 WHEN {$flag} IN ('n','no','0','false','f') THEN 0 WHEN onhand IS NOT NULL THEN (CASE WHEN onhand > 0 THEN 1 ELSE 0 END) ELSE 1 END)";
    }

    /** @return string WHERE clause (never empty: "1=1" when no filter) */
    public static function where_sql() {
        global $wpdb;
        $where = [ '1=1' ];
        $term  = self::search_term();
        if ( $term !== '' ) {
            $like_prefix = $wpdb->esc_like( $term ) . '%';
            $like_any    = '%' . $wpdb->esc_like( $term ) . '%';
            $where[]     = $wpdb->prepare(
                '(`part` = %s OR `part` LIKE %s OR `make` LIKE %s OR `description` LIKE %s)',
                $term,
                $like_prefix,
                $like_prefix,
                $like_any
            );
        }
        $stock = self::stock_filter();
        if ( $stock === 'in' ) {
            $where[] = self::in_stock_sql() . ' = 1';
        } elseif ( $stock === 'out' ) {
            $where[] = self::in_stock_sql() . ' = 0';
        }
        return implode( ' AND ', $where );
    }

    protected function extra_tablenav( $which ) {
        if ( $which !== 'top' ) {
            return;
        }
        ?>
        <div class="alignleft actions">
            <select name="stock" id="msce-parts-stock">
                <option value=""><?php esc_html_e( 'All stock levels', 'msupply-commerce-engine' ); ?></option>
                <option value="in" <?php selected( self::stock_filter(), 'in' ); ?>><?php esc_html_e( 'In stock', 'msupply-commerce-engine' ); ?></option>
                <option value="out" <?php selected( self::stock_filter(), 'out' ); ?>><?php esc_html_e( 'Out of stock', 'msupply-commerce-engine' ); ?></option>
            </select>
            <?php submit_button( __( 'Filter', 'msupply-commerce-engine' ), '', 'filter_action', false ); ?>
        </div>
        <?php
    }

    // -------------------------------------------------------------------- data

    /** Total parts in msce_parts (cached 5 min). */
    public static function total_parts() {
        global $wpdb;
        $n = get_transient( self::TOTAL_TRANSIENT );
        if ( $n === false ) {
            $n = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Schema::table_name( 'parts' ) );
            set_transient( self::TOTAL_TRANSIENT, $n, 5 * MINUTE_IN_SECONDS );
        }
        return (int) $n;
    }

    public function prepare_items() {
        global $wpdb;
        $parts = Schema::table_name( 'parts' );

        $per_page = max( 1, min( 200, (int) $this->get_items_per_page( PartsPage::PER_PAGE_OPTION, 20 ) ) );
        $page     = max( 1, (int) $this->get_pagenum() );

        $where    = self::where_sql();
        $filtered = $where !== '1=1';
        $total    = $filtered
            ? (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$parts} WHERE {$where}" )
            : self::total_parts();

        $orderby_in = isset( $_GET['orderby'] ) ? sanitize_key( wp_unslash( $_GET['orderby'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $map        = [ 'part' => '`part`', 'make' => '`make`', 'list' => '`list`', 'onhand' => '`onhand`' ];
        $col        = isset( $map[ $orderby_in ] ) ? $map[ $orderby_in ] : '`part`';
        $dir        = ( isset( $_GET['order'] ) && strtolower( (string) $_GET['order'] ) === 'desc' ) ? 'DESC' : 'ASC'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $offset     = ( $page - 1 ) * $per_page;

        // 1) ids of this page only, 2) the rows by primary key.
        $ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare(
            "SELECT id FROM {$parts} WHERE {$where} ORDER BY {$col} {$dir}, id ASC LIMIT %d OFFSET %d",
            $per_page,
            $offset
        ) ) );

        $items = [];
        if ( $ids ) {
            $by = [];
            foreach ( (array) $wpdb->get_results(
                "SELECT id, `part`, `make`, description, `list`, onhand, in_stock, url FROM {$parts} WHERE id IN (" . implode( ',', $ids ) . ')',
                ARRAY_A
            ) as $r ) {
                $by[ (int) $r['id'] ] = $r;
            }
            foreach ( $ids as $id ) {
                if ( isset( $by[ $id ] ) ) {
                    $items[] = $by[ $id ];
                }
            }
            $this->load_catalogue_info( $ids );
        }
        $this->items = $items;

        $this->set_pagination_args( [
            'total_items' => $total,
            'per_page'    => $per_page,
            'total_pages' => (int) ceil( $total / $per_page ),
        ] );
        $this->_column_headers = [ $this->get_columns(), [], $this->get_sortable_columns(), $this->get_default_primary_column_name() ];
    }

    /** Which of these parts are in the shop catalogue, and their main category. */
    private function load_catalogue_info( array $ids ) {
        global $wpdb;
        $this->cat_info = [];
        foreach ( (array) $wpdb->get_results(
            'SELECT id, category_id FROM ' . Schema::table_name( 'cat_products' ) . ' WHERE id IN (' . implode( ',', array_map( 'intval', $ids ) ) . ')',
            ARRAY_A
        ) as $r ) {
            $this->cat_info[ (int) $r['id'] ] = (int) $r['category_id'];
        }
        $need = array_values( array_unique( array_filter( array_values( $this->cat_info ) ) ) );
        if ( $need ) {
            foreach ( (array) $wpdb->get_results(
                'SELECT id, name FROM ' . Schema::table_name( 'cat_categories' ) . ' WHERE id IN (' . implode( ',', $need ) . ')',
                ARRAY_A
            ) as $c ) {
                $this->cat_names[ (int) $c['id'] ] = (string) $c['name'];
            }
        }
    }

    // ---------------------------------------------------------------- rendering

    public function column_image( $item ) {
        $url = PartMapper::image_url( $item['url'] );
        if ( $url === '' ) {
            return '<span class="dashicons dashicons-format-image" style="color:#c3c4c7;font-size:36px;width:36px;height:36px" aria-hidden="true"></span>';
        }
        return '<img src="' . esc_url( $url ) . '" alt="" loading="lazy" referrerpolicy="no-referrer" style="width:56px;height:56px;object-fit:contain;background:#fff;border:1px solid #dcdcde;border-radius:3px">';
    }

    public function column_part( $item ) {
        return '<strong>' . esc_html( (string) $item['part'] ) . '</strong>';
    }

    public function column_description( $item ) {
        $d = trim( (string) $item['description'] );
        if ( $d === '' ) {
            return '<span aria-hidden="true">—</span>';
        }
        $short = function_exists( 'mb_strimwidth' ) ? mb_strimwidth( $d, 0, 140, '…' ) : substr( $d, 0, 140 );
        return '<span title="' . esc_attr( $d ) . '">' . esc_html( $short ) . '</span>';
    }

    public function column_make( $item ) {
        $m = trim( (string) $item['make'] );
        return $m === '' ? '<span aria-hidden="true">—</span>' : esc_html( $m );
    }

    public function column_category( $item ) {
        $id  = (int) $item['id'];
        $cid = isset( $this->cat_info[ $id ] ) ? $this->cat_info[ $id ] : 0;
        if ( $cid > 0 && isset( $this->cat_names[ $cid ] ) ) {
            return esc_html( $this->cat_names[ $cid ] );
        }
        return '<span aria-hidden="true">—</span>';
    }

    public function column_list( $item ) {
        if ( $item['list'] === null || $item['list'] === '' ) {
            return '<span aria-hidden="true">—</span>';
        }
        return esc_html( '$' . number_format_i18n( (float) $item['list'], 2 ) );
    }

    public function column_onhand( $item ) {
        $n = PartMapper::int_or_null( $item['onhand'] );
        return $n === null ? '<span aria-hidden="true">—</span>' : esc_html( number_format_i18n( $n ) );
    }

    public function column_stock( $item ) {
        $status = PartMapper::stock_status( PartMapper::int_or_null( $item['onhand'] ), $item['in_stock'] );
        return $status === 'instock'
            ? '<span style="color:#00a32a;font-weight:600">' . esc_html__( 'In stock', 'msupply-commerce-engine' ) . '</span>'
            : '<span style="color:#b32d2e;font-weight:600">' . esc_html__( 'Out of stock', 'msupply-commerce-engine' ) . '</span>';
    }

    public function column_catalogue( $item ) {
        return isset( $this->cat_info[ (int) $item['id'] ] )
            ? '<span class="dashicons dashicons-yes-alt" style="color:#00a32a" title="' . esc_attr__( 'Built into the shop catalogue', 'msupply-commerce-engine' ) . '"></span>'
            : '<span class="dashicons dashicons-minus" style="color:#a7aaad" title="' . esc_attr__( 'Not built into the shop catalogue yet', 'msupply-commerce-engine' ) . '"></span>';
    }

    public function column_default( $item, $column_name ) {
        return isset( $item[ $column_name ] ) ? esc_html( (string) $item[ $column_name ] ) : '';
    }

    /** No checkbox column and no bulk actions: this list is read-only. */
    protected function get_bulk_actions() {
        return [];
    }
}
