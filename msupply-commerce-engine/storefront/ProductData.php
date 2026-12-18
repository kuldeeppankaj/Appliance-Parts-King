<?php
/**
 * @package MSCE
 */

namespace MSCE\Storefront;

use MSCE\Database\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * Reads one product (and what belongs to it) from the catalogue tables.
 */
final class ProductData {

    /** @return array<string,mixed>|null catalogue row with brand name/slug/logo, or null */
    public static function by_slug( $slug ) {
        return Cache::remember( 'slug:' . $slug, static function () use ( $slug ) {
            return self::by_slug_uncached( $slug );
        } );
    }

    private static function by_slug_uncached( $slug ) {
        global $wpdb;
        $p = Schema::table_name( 'cat_products' );
        $b = Schema::table_name( 'cat_brands' );
        $row = $wpdb->get_row( $wpdb->prepare(
            "SELECT p.*, b.name AS brand_name, b.slug AS brand_slug, b.logo_url AS brand_logo
             FROM {$p} p LEFT JOIN {$b} b ON b.id = p.brand_id WHERE p.slug = %s LIMIT 1",
            (string) $slug
        ), ARRAY_A );
        return $row ?: null;
    }

    /** Catalogue row by part id, or null. */
    public static function by_id( $id ) {
        global $wpdb;
        $p = Schema::table_name( 'cat_products' );
        $b = Schema::table_name( 'cat_brands' );
        $row = $wpdb->get_row( $wpdb->prepare(
            "SELECT p.*, b.name AS brand_name, b.slug AS brand_slug, b.logo_url AS brand_logo
             FROM {$p} p LEFT JOIN {$b} b ON b.id = p.brand_id WHERE p.id = %d LIMIT 1",
            (int) $id
        ), ARRAY_A );
        return $row ?: null;
    }

    /** Catalogue row by exact SKU (case-insensitive), or null. */
    public static function by_sku( $sku ) {
        global $wpdb;
        $p = Schema::table_name( 'cat_products' );
        $b = Schema::table_name( 'cat_brands' );
        $row = $wpdb->get_row( $wpdb->prepare(
            "SELECT p.*, b.name AS brand_name, b.slug AS brand_slug, b.logo_url AS brand_logo
             FROM {$p} p LEFT JOIN {$b} b ON b.id = p.brand_id WHERE p.sku = %s LIMIT 1",
            trim( (string) $sku )
        ), ARRAY_A );
        return $row ?: null;
    }

    /** Full part record (long description, alternates, flags) from msce_parts. @return array<string,mixed> */
    public static function part( $id ) {
        return Cache::remember( 'part:' . (int) $id, static function () use ( $id ) {
            return self::part_uncached( $id );
        } );
    }

    private static function part_uncached( $id ) {
        global $wpdb;
        $row = $wpdb->get_row( $wpdb->prepare(
            'SELECT `description`, `uom`, `uom_qty`, `alternate_make`, `alternate_part`, `shipmode`, `returnable`, `hazmat`, `oversize`, `vertical` FROM '
            . Schema::table_name( 'parts' ) . ' WHERE id = %d',
            (int) $id
        ), ARRAY_A );
        return is_array( $row ) ? $row : [];
    }

    /**
     * Categories of a product, primary first, then deeper before shallower.
     *
     * @return array<int,array{name:string,url:string,primary:bool,depth:int,slug:string,parent_slug:string,parent_name:string}>
     */
    public static function categories( $id ) {
        return Cache::remember( 'pcats:' . (int) $id, static function () use ( $id ) {
            return self::categories_uncached( $id );
        } );
    }

    private static function categories_uncached( $id ) {
        global $wpdb;
        $l = Schema::table_name( 'cat_product_category' );
        $c = Schema::table_name( 'cat_categories' );
        $rows = (array) $wpdb->get_results( $wpdb->prepare(
            "SELECT c.name AS name, c.slug AS slug, c.depth AS depth, l.is_primary AS prim, pc.slug AS parent_slug, pc.name AS parent_name
             FROM {$l} l INNER JOIN {$c} c ON c.id = l.category_id LEFT JOIN {$c} pc ON pc.id = c.parent_id
             WHERE l.product_id = %d ORDER BY l.is_primary DESC, c.depth DESC, c.name ASC",
            (int) $id
        ), ARRAY_A );
        $out = [];
        foreach ( $rows as $r ) {
            $out[] = [
                'name'        => (string) $r['name'],
                'slug'        => (string) $r['slug'],
                'depth'       => (int) $r['depth'],
                'primary'     => (int) $r['prim'] === 1,
                'parent_slug' => (string) ( $r['parent_slug'] ?? '' ),
                'parent_name' => (string) ( $r['parent_name'] ?? '' ),
                'url'         => Urls::category( (string) $r['slug'], (string) ( $r['parent_slug'] ?? '' ) ),
            ];
        }
        return $out;
    }
}
