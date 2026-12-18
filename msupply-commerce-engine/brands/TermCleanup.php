<?php
/**
 * @package MSCE
 */

namespace MSCE\Brands;

use MSCE\Imports\Processors\PartsProcessor;

defined( 'ABSPATH' ) || exit;

/**
 * Auto-cleanup of taxonomy terms that look like leaked CSV data.
 *
 * Runs on its own — there is no admin button. Triggered automatically from:
 *
 *   - msce_brand_sync_completed   (fires at the end of every brand sync)
 *   - msce_category_sync_completed (after category-pair pre-creation)
 *   - msce_import_completed       (belt-and-braces after every import run)
 *
 * Deletion rule (BOTH must be true):
 *
 *   1. PartsProcessor::looks_like_garbage_label($name) === true
 *      Quotes inside the name, embedded semicolons, SKU-shaped string,
 *      pure punctuation, etc.
 *
 *   2. $term->count === 0
 *      No WC product is assigned to this term. We never remove a
 *      populated term — admin can rename it manually if needed.
 */
final class TermCleanup {

    /** Wire the auto-run hooks. Called once from Plugin::boot. */
    public static function register() {
        add_action( 'msce_import_completed',       [ __CLASS__, 'sweep' ], 99 );
        add_action( 'msce_brand_sync_completed',   [ __CLASS__, 'sweep' ], 99 );
        add_action( 'msce_category_sync_completed', [ __CLASS__, 'sweep' ], 99 );
    }

    /**
     * Walk every relevant taxonomy and drop empty + garbage-named terms.
     * Returns counts so the importer can log a one-liner.
     *
     * @return array{brand:int,category:int}
     */
    public static function sweep() {
        $taxonomies = self::taxonomies();
        $deleted    = [ 'brand' => 0, 'category' => 0 ];

        foreach ( $taxonomies as $tax => $bucket ) {
            if ( ! taxonomy_exists( $tax ) ) {
                continue;
            }
            $terms = get_terms( [
                'taxonomy'   => $tax,
                'hide_empty' => false,
                'number'     => 0,
            ] );
            if ( is_wp_error( $terms ) ) {
                continue;
            }
            foreach ( $terms as $term ) {
                if ( (int) $term->count > 0 ) {
                    continue;
                }
                if ( ! PartsProcessor::looks_like_garbage_label( $term->name ) ) {
                    continue;
                }
                $result = wp_delete_term( (int) $term->term_id, $tax );
                if ( $result === true || $result === 0 ) {
                    $deleted[ $bucket ]++;
                }
            }
        }
        return $deleted;
    }

    /** Taxonomies we sweep, mapped to the diagnostic bucket they roll into. */
    private static function taxonomies() {
        $map = [
            BrandManager::taxonomy() => 'brand',
            'product_cat'            => 'category',
        ];
        // Cover stores that use WC's native brands taxonomy under a
        // different slug from the configured one.
        if ( taxonomy_exists( 'product_brand' ) && ! isset( $map['product_brand'] ) ) {
            $map['product_brand'] = 'brand';
        }
        return $map;
    }
}
