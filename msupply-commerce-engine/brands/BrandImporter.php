<?php
/**
 * @package MSCE
 */

namespace MSCE\Brands;

use MSCE\Database\Schema;
use MSCE\Imports\Processors\PartsProcessor;

defined( 'ABSPATH' ) || exit;

/**
 * Extracts distinct MAKE values from the msce_parts staging table.
 *
 * The query is keyset-paginated by trimmed make value to support extremely
 * large supplier files without OFFSET drift.
 */
final class BrandImporter {

    /**
     * Return a page of unique MAKE values strictly greater than $after_make.
     *
     * @param string $after_make
     * @param int    $limit
     * @return string[]
     */
    public static function unique_makes_after( $after_make = '', $limit = 100 ) {
        global $wpdb;
        $table = Schema::table_name( 'parts' );
        // Over-fetch and then filter — the SQL keyset still progresses by
        // raw make value, but the page returned to the caller is post-cleaned
        // (garbage labels skipped). Without the over-fetch a page heavy on
        // garbage could shrink to zero useful results and stall the worker.
        $sql = "SELECT DISTINCT TRIM(`make`) AS m
                FROM {$table}
                WHERE `make` IS NOT NULL
                  AND TRIM(`make`) <> ''
                  AND TRIM(`make`) > %s
                ORDER BY m ASC
                LIMIT %d";
        $raw = $wpdb->get_col( $wpdb->prepare( $sql, $after_make, max( 1, (int) $limit ) * 2 ) ) ?: [];
        return self::filter_garbage( $raw );
    }

    public static function count_unique_makes() {
        // Counts post-filter. SQL DISTINCT count is slightly off (some
        // garbage rows do exist in staging) but the displayed number should
        // match what the brand sync will actually CREATE.
        return count( self::all_unique_makes() );
    }

    /** @return string[] */
    public static function all_unique_makes() {
        global $wpdb;
        $table = Schema::table_name( 'parts' );
        $raw   = $wpdb->get_col(
            "SELECT DISTINCT TRIM(`make`) AS m
             FROM {$table}
             WHERE `make` IS NOT NULL AND TRIM(`make`) <> ''
             ORDER BY m ASC"
        ) ?: [];
        return self::filter_garbage( $raw );
    }

    /**
     * Defence-in-depth filter. Even if a corrupted row sneaked into msce_parts
     * before PartsProcessor's clean_label was tightened (or via a manual SQL
     * import), garbage values are still rejected here so the brand-term
     * importer never creates terms like `BOX;HP,-,",""`, `CABLE"`, or
     * part-number-shaped strings.
     */
    private static function filter_garbage( array $rows ) {
        $out = [];
        foreach ( $rows as $r ) {
            if ( ! PartsProcessor::looks_like_garbage_label( $r ) ) {
                $out[] = $r;
            }
        }
        return $out;
    }
}
