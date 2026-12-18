<?php
/**
 * @package MSCE
 */

namespace MSCE\Storefront;

use MSCE\Database\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * XML sitemaps for the catalogue pages, which are no longer posts and so are not in Yoast's
 * sitemaps:   /msce-sitemap.xml            index
 *             /msce-sitemap-products-N.xml  25,000 products per file
 *             /msce-sitemap-categories.xml, /msce-sitemap-brands.xml
 * The files are also listed inside Yoast's sitemap index (when Yoast is active) and in robots.txt.
 */
final class Sitemap {

    const PER_FILE = 25000;

    /** @return array<int,array{0:string,1:string}> */
    public static function rewrite_rules() {
        return [
            [ '^msce-sitemap\.xml$', 'index.php?msce_sitemap=index' ],
            [ '^msce-sitemap-(products|categories|brands)(?:-([0-9]+))?\.xml$', 'index.php?msce_sitemap=$matches[1]&msce_sp=$matches[2]' ],
        ];
    }

    public static function product_files() {
        return max( 1, (int) ceil( ListingQuery::shop_total() / self::PER_FILE ) );
    }

    /** @return string[] absolute URLs of every sitemap file */
    public static function files() {
        $files = [ home_url( '/msce-sitemap-categories.xml' ), home_url( '/msce-sitemap-brands.xml' ) ];
        $n     = self::product_files();
        for ( $i = 1; $i <= $n; $i++ ) {
            $files[] = home_url( '/msce-sitemap-products-' . $i . '.xml' );
        }
        return $files;
    }

    public static function index_xml() {
        $x = '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
        foreach ( self::files() as $f ) {
            $x .= '<sitemap><loc>' . self::e( $f ) . '</loc></sitemap>' . "\n";
        }
        return $x . '</sitemapindex>';
    }

    /** @return string|null XML, or null for an unknown type / page past the last file (404) */
    public static function xml( $type, $page = 1 ) {
        global $wpdb;
        $page = max( 1, (int) $page );
        $urls = [];
        if ( $type === 'products' ) {
            if ( $page > self::product_files() ) {
                return null;
            }
            $rows = (array) $wpdb->get_results( $wpdb->prepare(
                'SELECT slug, built_at FROM ' . Schema::table_name( 'cat_products' ) . ' ORDER BY id ASC LIMIT %d OFFSET %d',
                self::PER_FILE, ( $page - 1 ) * self::PER_FILE
            ), ARRAY_A );
            foreach ( $rows as $r ) {
                $urls[] = [ Urls::product( (string) $r['slug'] ), self::date( $r['built_at'] ?? '' ) ];
            }
        } elseif ( $type === 'categories' ) {
            $c = Schema::table_name( 'cat_categories' );
            foreach ( (array) $wpdb->get_results(
                "SELECT c.slug AS slug, c.updated_at AS upd, p.slug AS parent_slug FROM {$c} c LEFT JOIN {$c} p ON p.id = c.parent_id WHERE c.product_count > 0 ORDER BY c.id ASC",
                ARRAY_A
            ) as $r ) {
                $urls[] = [ Urls::category( (string) $r['slug'], (string) ( $r['parent_slug'] ?? '' ) ), self::date( $r['upd'] ?? '' ) ];
            }
        } elseif ( $type === 'brands' ) {
            foreach ( (array) $wpdb->get_results(
                'SELECT slug, updated_at AS upd FROM ' . Schema::table_name( 'cat_brands' ) . ' WHERE product_count > 0 ORDER BY id ASC',
                ARRAY_A
            ) as $r ) {
                $urls[] = [ Urls::brand( (string) $r['slug'] ), self::date( $r['upd'] ?? '' ) ];
            }
        } else {
            return null;
        }

        $x = '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
        foreach ( $urls as $u ) {
            $x .= '<url><loc>' . self::e( $u[0] ) . '</loc>' . ( $u[1] !== '' ? '<lastmod>' . $u[1] . '</lastmod>' : '' ) . '</url>' . "\n";
        }
        return $x . '</urlset>';
    }

    /** `<sitemap>` entries for Yoast's sitemap index. */
    public static function yoast_entries() {
        $x = '';
        foreach ( self::files() as $f ) {
            $x .= '<sitemap><loc>' . self::e( $f ) . '</loc></sitemap>' . "\n";
        }
        return $x;
    }

    private static function date( $mysql ) {
        $mysql = (string) $mysql;
        return preg_match( '/^(\d{4}-\d{2}-\d{2})/', $mysql, $m ) ? $m[1] : '';
    }

    private static function e( $s ) {
        return htmlspecialchars( (string) $s, ENT_XML1 | ENT_QUOTES, 'UTF-8' );
    }
}
