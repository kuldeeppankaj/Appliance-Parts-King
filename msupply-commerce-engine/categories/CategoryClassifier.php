<?php
/**
 * @package MSCE
 */

namespace MSCE\Categories;

defined( 'ABSPATH' ) || exit;

/**
 * Three-tier category resolver.
 *
 *   1. Supplier-provided fields (CATEGORY / SUBCATEGORY)
 *   2. Keyword rule match on DESCRIPTION + NAME + MAKE
 *   3. Configurable fallback (default "Parts > Uncategorized Parts")
 *
 * Returns the chosen `category` + `subcategory` strings plus the `source`
 * indicator so the caller (CategorySync, logger, dashboard stats) can attribute
 * each assignment to its tier.
 */
final class CategoryClassifier {

    const SOURCE_SUPPLIER = 'supplier';
    const SOURCE_KEYWORD  = 'keyword';
    const SOURCE_FALLBACK = 'fallback';
    const SOURCE_NONE     = 'none';

    /**
     * Values that suppliers commonly put into CATEGORY/SUBCATEGORY when there's
     * no real value — they should never become categories.
     */
    const PLACEHOLDER_VALUES = [ '-', '--', '---', 'n', 'y', 'na', 'n/a', 'none', 'null', 'tbd', 'unknown', 'undefined', '0' ];

    /**
     * @return array{category:string,subcategory:string,source:string,matched_keywords?:string[]}
     */
    public static function classify( array $row ) {
        // Tier 1 — supplier fields, but only when they actually carry meaning.
        // Y/N flags, single characters and placeholder tokens (which routinely
        // appear in supplier CATEGORY/SUBCATEGORY columns when the supplier has
        // no real classification) are treated as if the field were empty.
        $category    = self::meaningful( $row['category']    ?? '' );
        $subcategory = self::meaningful( $row['subcategory'] ?? '' );
        if ( $category !== '' || $subcategory !== '' ) {
            return [
                'category'    => $category,
                'subcategory' => $subcategory,
                'source'      => self::SOURCE_SUPPLIER,
            ];
        }

        $settings = CategorySync::settings();

        // Tier 2 — keyword rules.
        if ( ! empty( $settings['enable_classifier'] ) ) {
            $haystack = self::haystack( $row );
            $match    = CategoryRules::match( $haystack );
            if ( $match ) {
                return [
                    'category'         => $match['parent'],
                    'subcategory'     => $match['child'] ?? '',
                    'source'          => self::SOURCE_KEYWORD,
                    'matched_keywords'=> $match['keywords'],
                ];
            }
        }

        // Tier 3 — fallback.
        if ( ! empty( $settings['enable_fallback'] ) ) {
            return [
                'category'    => (string) ( $settings['fallback_parent'] ?? 'Parts' ),
                'subcategory' => (string) ( $settings['fallback_child']  ?? 'Uncategorized Parts' ),
                'source'      => self::SOURCE_FALLBACK,
            ];
        }

        return [ 'category' => '', 'subcategory' => '', 'source' => self::SOURCE_NONE ];
    }

    /**
     * Multi-category version of classify(): same three tiers, but the keyword
     * tier returns EVERY matching rule (up to $max, in rule order) instead of the
     * first one. Supplier-provided categories and the fallback still return a
     * single entry, exactly as in classify(). With $max = 1 the result equals
     * classify().
     *
     * @return array<int,array{category:string,subcategory:string,source:string}>
     */
    public static function classify_all( array $row, $max = 3 ) {
        $category    = self::meaningful( $row['category']    ?? '' );
        $subcategory = self::meaningful( $row['subcategory'] ?? '' );
        if ( $category !== '' || $subcategory !== '' ) {
            return [ [ 'category' => $category, 'subcategory' => $subcategory, 'source' => self::SOURCE_SUPPLIER ] ];
        }

        $settings = CategorySync::settings();

        if ( ! empty( $settings['enable_classifier'] ) ) {
            $out = [];
            foreach ( CategoryRules::match_all( self::haystack( $row ), $max ) as $rule ) {
                $out[] = [ 'category' => $rule['parent'], 'subcategory' => $rule['child'] ?? '', 'source' => self::SOURCE_KEYWORD ];
            }
            if ( $out ) {
                return $out;
            }
        }

        if ( ! empty( $settings['enable_fallback'] ) ) {
            return [ [
                'category'    => (string) ( $settings['fallback_parent'] ?? 'Parts' ),
                'subcategory' => (string) ( $settings['fallback_child']  ?? 'Uncategorized Parts' ),
                'source'      => self::SOURCE_FALLBACK,
            ] ];
        }

        return [];
    }

    /**
     * Return the trimmed value when it's likely a real category name,
     * or an empty string when it's an obvious placeholder. Used to decide
     * whether tier 1 (supplier data) gets to short-circuit the classifier.
     */
    private static function meaningful( $value ) {
        $value = trim( (string) $value );
        if ( $value === '' ) {
            return '';
        }
        if ( mb_strlen( $value ) === 1 ) {
            return '';
        }
        if ( in_array( strtolower( $value ), self::PLACEHOLDER_VALUES, true ) ) {
            return '';
        }
        return $value;
    }

    /**
     * Build the text body the classifier searches. Lowercases here so the rule
     * matcher doesn't have to re-lowercase per keyword.
     */
    private static function haystack( array $row ) {
        $parts = [];
        foreach ( [ 'description', 'name', 'make', 'category', 'subcategory', 'vertical' ] as $field ) {
            if ( isset( $row[ $field ] ) && $row[ $field ] !== '' ) {
                $parts[] = (string) $row[ $field ];
            }
        }
        return strtolower( implode( ' ', $parts ) );
    }
}
