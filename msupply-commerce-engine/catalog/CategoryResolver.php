<?php
/**
 * @package MSCE
 */

namespace MSCE\Catalog;

use MSCE\Categories\CategorySync;
use MSCE\Database\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * Finds or creates rows in the catalogue category table for a (category,
 * subcategory) pair. The whole (small) tree is held in memory for the length of
 * one builder tick.
 *
 * Slugs: when WooCommerce still has a `product_cat` term with the same name path,
 * its slug is reused so category URLs stay identical; otherwise the slug is
 * generated the way WordPress would (name -> slug; on a clash append the parent
 * slug, then a number).
 */
final class CategoryResolver {

    /** @var array<string,int> lower-cased path => id */
    private $by_path = [];

    /** @var array<string,int> slug => id */
    private $by_slug = [];

    /** @var array<int,string> id => slug */
    private $slug_of = [];

    /** @var array<string,string> lower-cased path => slug taken from the old WooCommerce tree */
    private $legacy = [];

    public function __construct() {
        global $wpdb;
        $table = Schema::table_name( 'cat_categories' );
        foreach ( (array) $wpdb->get_results( "SELECT id, parent_id, slug, path FROM {$table}", ARRAY_A ) as $r ) {
            $this->by_path[ strtolower( $r['path'] ) ] = (int) $r['id'];
            $this->by_slug[ $r['slug'] ]               = (int) $r['id'];
            $this->slug_of[ (int) $r['id'] ]           = $r['slug'];
        }
        $this->legacy = self::load_legacy_slugs();
    }

    /**
     * @return array{leaf:int,parent:int} ids (parent = 0 for a top-level category)
     */
    public function ensure( $category, $subcategory ) {
        $cat = CategorySync::normalize( $category );
        $sub = CategorySync::normalize( $subcategory );
        if ( $cat === '' && $sub !== '' ) {
            $cat = $sub; // only a subcategory was given: treat it as top level.
            $sub = '';
        }
        if ( $cat === '' ) {
            return [ 'leaf' => 0, 'parent' => 0 ];
        }
        $parent_id = $this->ensure_one( $cat, 0, $cat );
        if ( $sub === '' ) {
            return [ 'leaf' => $parent_id, 'parent' => 0 ];
        }
        $leaf_id = $this->ensure_one( $sub, $parent_id, $cat . CategorySync::PATH_SEPARATOR . $sub );
        return [ 'leaf' => $leaf_id, 'parent' => $parent_id ];
    }

    private function ensure_one( $name, $parent_id, $path ) {
        global $wpdb;
        $key = strtolower( $path );
        if ( isset( $this->by_path[ $key ] ) ) {
            return $this->by_path[ $key ];
        }
        $table = Schema::table_name( 'cat_categories' );
        $slug  = $this->unique_slug( $this->legacy[ $key ] ?? sanitize_title( $name ), $parent_id );
        $wpdb->insert( $table, [
            'parent_id'  => (int) $parent_id,
            'slug'       => $slug,
            'name'       => mb_substr( $name, 0, 191 ),
            'path'       => mb_substr( $path, 0, 400 ),
            'depth'      => $parent_id > 0 ? 1 : 0,
            'updated_at' => gmdate( 'Y-m-d H:i:s' ),
        ] );
        $id = (int) $wpdb->insert_id;
        if ( $id > 0 ) {
            $this->by_path[ $key ] = $id;
            $this->by_slug[ $slug ] = $id;
            $this->slug_of[ $id ]   = $slug;
        }
        return $id;
    }

    private function unique_slug( $slug, $parent_id ) {
        $slug = $slug !== '' ? $slug : 'category';
        if ( ! isset( $this->by_slug[ $slug ] ) ) {
            return $slug;
        }
        if ( $parent_id > 0 && isset( $this->slug_of[ $parent_id ] ) ) {
            $alt = $slug . '-' . $this->slug_of[ $parent_id ];
            if ( ! isset( $this->by_slug[ $alt ] ) ) {
                return $alt;
            }
        }
        for ( $n = 2; $n < 1000; $n++ ) {
            if ( ! isset( $this->by_slug[ $slug . '-' . $n ] ) ) {
                return $slug . '-' . $n;
            }
        }
        return $slug . '-' . wp_rand( 1000, 999999 );
    }

    /**
     * Slugs of the old WooCommerce `product_cat` terms keyed by their lower-cased
     * "Parent > Child" path. Empty when the terms no longer exist.
     *
     * @return array<string,string>
     */
    private static function load_legacy_slugs() {
        global $wpdb;
        if ( empty( $wpdb->terms ) || empty( $wpdb->term_taxonomy ) ) {
            return [];
        }
        $rows = $wpdb->get_results(
            "SELECT t.term_id AS id, t.name AS name, t.slug AS slug, tt.parent AS parent
             FROM {$wpdb->terms} t
             INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = t.term_id
             WHERE tt.taxonomy = 'product_cat'",
            ARRAY_A
        );
        if ( ! is_array( $rows ) || ! $rows ) {
            return [];
        }
        $byid = [];
        foreach ( $rows as $r ) {
            $byid[ (int) $r['id'] ] = $r;
        }
        $out = [];
        foreach ( $byid as $id => $r ) {
            $parts = [ $r['name'] ];
            $guard = 0;
            $p     = (int) $r['parent'];
            while ( $p > 0 && isset( $byid[ $p ] ) && $guard++ < 10 ) {
                array_unshift( $parts, $byid[ $p ]['name'] );
                $p = (int) $byid[ $p ]['parent'];
            }
            $key = strtolower( implode( CategorySync::PATH_SEPARATOR, array_map( 'trim', $parts ) ) );
            if ( ! isset( $out[ $key ] ) ) {
                $out[ $key ] = $r['slug'];
            }
        }
        return $out;
    }
}
