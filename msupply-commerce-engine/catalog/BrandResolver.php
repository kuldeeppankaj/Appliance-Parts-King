<?php
/**
 * @package MSCE
 */

namespace MSCE\Catalog;

use MSCE\Database\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * Finds or creates rows in the catalogue brand table.
 *
 * A new brand reuses the slug (and logo) of an old WooCommerce `product_brand`
 * term with the same name when one still exists, so brand URLs and logos survive
 * the move. An existing catalogue brand is never overwritten, which keeps logos
 * set from the admin.
 */
final class BrandResolver {

    /** @var array<string,int> lower-cased name => id */
    private $by_name = [];

    /** @var array<string,int> slug => id */
    private $by_slug = [];

    /** @var array<string,array{slug:string,logo:string}> lower-cased name => old term data */
    private $legacy = [];

    public function __construct() {
        global $wpdb;
        $table = Schema::table_name( 'cat_brands' );
        foreach ( (array) $wpdb->get_results( "SELECT id, slug, name FROM {$table}", ARRAY_A ) as $r ) {
            $this->by_name[ strtolower( $r['name'] ) ] = (int) $r['id'];
            $this->by_slug[ $r['slug'] ]               = (int) $r['id'];
        }
        $this->legacy = self::load_legacy();
    }

    /** @return int brand id, 0 for an empty name */
    public function ensure( $name ) {
        global $wpdb;
        $name = trim( (string) $name );
        if ( $name === '' ) {
            return 0;
        }
        $key = strtolower( $name );
        if ( isset( $this->by_name[ $key ] ) ) {
            return $this->by_name[ $key ];
        }
        $old  = $this->legacy[ $key ] ?? null;
        $slug = $this->unique_slug( $old['slug'] ?? sanitize_title( $name ) );
        $wpdb->insert( Schema::table_name( 'cat_brands' ), [
            'slug'       => $slug,
            'name'       => mb_substr( $name, 0, 191 ),
            'logo_url'   => $old['logo'] ?? '',
            'updated_at' => gmdate( 'Y-m-d H:i:s' ),
        ] );
        $id = (int) $wpdb->insert_id;
        if ( $id > 0 ) {
            $this->by_name[ $key ]  = $id;
            $this->by_slug[ $slug ] = $id;
        }
        return $id;
    }

    private function unique_slug( $slug ) {
        $slug = $slug !== '' ? $slug : 'brand';
        if ( ! isset( $this->by_slug[ $slug ] ) ) {
            return $slug;
        }
        for ( $n = 2; $n < 1000; $n++ ) {
            if ( ! isset( $this->by_slug[ $slug . '-' . $n ] ) ) {
                return $slug . '-' . $n;
            }
        }
        return $slug . '-' . wp_rand( 1000, 999999 );
    }

    /**
     * Old WooCommerce brand terms: slug + logo URL by lower-cased name.
     * Logo = plugin meta `_msce_brand_image_url`, else the term's `thumbnail_id`
     * attachment URL. Empty when the terms no longer exist.
     *
     * @return array<string,array{slug:string,logo:string}>
     */
    private static function load_legacy() {
        global $wpdb;
        if ( empty( $wpdb->terms ) || empty( $wpdb->term_taxonomy ) || empty( $wpdb->termmeta ) ) {
            return [];
        }
        $terms = $wpdb->get_results(
            "SELECT t.term_id AS id, t.name AS name, t.slug AS slug
             FROM {$wpdb->terms} t
             INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = t.term_id
             WHERE tt.taxonomy = 'product_brand'",
            ARRAY_A
        );
        if ( ! is_array( $terms ) || ! $terms ) {
            return [];
        }
        $meta = [];
        foreach ( (array) $wpdb->get_results(
            "SELECT term_id, meta_key, meta_value FROM {$wpdb->termmeta}
             WHERE meta_key IN ('_msce_brand_image_url','thumbnail_id') AND meta_value <> ''",
            ARRAY_A
        ) as $m ) {
            $meta[ (int) $m['term_id'] ][ $m['meta_key'] ] = (string) $m['meta_value'];
        }
        $attach_ids = [];
        foreach ( $meta as $tid => $kv ) {
            if ( empty( $kv['_msce_brand_image_url'] ) && ! empty( $kv['thumbnail_id'] ) ) {
                $attach_ids[] = (int) $kv['thumbnail_id'];
            }
        }
        $guids = [];
        if ( $attach_ids ) {
            $in = implode( ',', array_map( 'intval', array_unique( $attach_ids ) ) );
            foreach ( (array) $wpdb->get_results( "SELECT ID, guid FROM {$wpdb->posts} WHERE post_type = 'attachment' AND ID IN ({$in})", ARRAY_A ) as $g ) {
                $guids[ (int) $g['ID'] ] = (string) $g['guid'];
            }
        }
        $out = [];
        foreach ( $terms as $t ) {
            $kv   = $meta[ (int) $t['id'] ] ?? [];
            $logo = $kv['_msce_brand_image_url'] ?? ( isset( $kv['thumbnail_id'] ) ? ( $guids[ (int) $kv['thumbnail_id'] ] ?? '' ) : '' );
            $key  = strtolower( trim( $t['name'] ) );
            if ( ! isset( $out[ $key ] ) ) {
                $out[ $key ] = [ 'slug' => $t['slug'], 'logo' => substr( (string) $logo, 0, 500 ) ];
            }
        }
        return $out;
    }
}
