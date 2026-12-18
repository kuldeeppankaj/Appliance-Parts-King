<?php
/**
 * @package MSCE
 */

namespace MSCE\Categories;

use MSCE\Database\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * Category settings + supplier category extraction.
 *
 * This class used to create WooCommerce `product_cat` terms and keep a
 * path => term_id map. That WooCommerce mapping was removed: categories now come
 * from msce_parts and the keyword rules (see CategoryRules / CategoryClassifier)
 * and are written to the catalogue tables, not to WooCommerce taxonomies.
 *
 * What stays here:
 *   - the saved settings (keyword rules, fallback path, naming option);
 *   - name normalisation;
 *   - extraction of the distinct (category, subcategory) pairs from msce_parts.
 */
final class CategorySync {

    const PATH_SEPARATOR = ' > ';

    /**
     * Merge stored option with built-in defaults so a fresh install (where the
     * Categories tab was never saved) still has the classifier and fallback on.
     *
     * @return array<string,mixed>
     */
    public static function settings() {
        return wp_parse_args( get_option( 'msce_settings_categories', [] ), self::default_settings() );
    }

    public static function default_settings() {
        return [
            'title_case'        => 0,
            'enable_classifier' => 1,
            'enable_fallback'   => 1,
            'fallback_parent'   => 'Parts',
            'fallback_child'    => 'Uncategorized Parts',
            'rules'             => '',
            // How many keyword categories one product may get (1 = old "first match wins").
            'max_categories'    => 3,
        ];
    }

    /** Clamped 1..10. */
    public static function max_categories() {
        $s = self::settings();
        return max( 1, min( 10, (int) ( $s['max_categories'] ?? 3 ) ) );
    }

    /**
     * Strip extra whitespace and collapse runs of spaces. Optionally title-case
     * (default off so acronyms like "GE" / "HVAC" aren't mangled). Empty input
     * stays empty so the caller can detect missing values.
     */
    public static function normalize( $name ) {
        $name = trim( (string) $name );
        if ( $name === '' ) {
            return '';
        }
        $name = preg_replace( '/\s+/', ' ', $name );

        $s = self::settings();
        if ( ! empty( $s['title_case'] ) ) {
            $name = mb_convert_case( $name, MB_CASE_TITLE, 'UTF-8' );
        }
        return $name;
    }

    /**
     * Distinct (category, subcategory) pairs from staging. Empty/whitespace-only
     * rows are filtered out — pairs where at least one column is non-empty are kept.
     *
     * @return array<int,array{category:string,subcategory:string}>
     */
    public static function extract_distinct_pairs() {
        global $wpdb;
        $table = Schema::table_name( 'parts' );
        $raw   = $wpdb->get_results(
            "SELECT DISTINCT
                    TRIM( COALESCE(`category`, '') )    AS category,
                    TRIM( COALESCE(`subcategory`, '') ) AS subcategory
             FROM {$table}
             WHERE TRIM( COALESCE(`category`, '') )    <> ''
                OR TRIM( COALESCE(`subcategory`, '') ) <> ''
             ORDER BY category, subcategory",
            ARRAY_A
        ) ?: [];
        // Defence-in-depth: drop pairs where either side looks like garbage
        // (description fragment, part number, embedded quotes). Even if a
        // row sneaked into msce_parts pre-fix, it can't become a category.
        $clean = [];
        foreach ( $raw as $pair ) {
            $cat = (string) ( $pair['category']    ?? '' );
            $sub = (string) ( $pair['subcategory'] ?? '' );
            if ( $cat !== '' && \MSCE\Imports\Processors\PartsProcessor::looks_like_garbage_label( $cat ) ) {
                $cat = '';
            }
            if ( $sub !== '' && \MSCE\Imports\Processors\PartsProcessor::looks_like_garbage_label( $sub ) ) {
                $sub = '';
            }
            if ( $cat === '' && $sub === '' ) {
                continue;
            }
            $clean[] = [ 'category' => $cat, 'subcategory' => $sub ];
        }
        return $clean;
    }

    public static function count_distinct_pairs() {
        return count( self::extract_distinct_pairs() );
    }
}
