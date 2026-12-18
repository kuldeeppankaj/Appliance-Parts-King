<?php
/**
 * @package MSCE
 */

namespace MSCE\Categories;

defined( 'ABSPATH' ) || exit;

/**
 * Keyword → category mapping used when supplier CATEGORY/SUBCATEGORY are empty.
 *
 * Rules are checked in declared order — first match wins. Order from most
 * specific to least specific (e.g. "dishwasher" before "washer") so substring-style
 * overlaps don't fire the wrong rule.
 *
 * Matching uses Unicode word boundaries so "washer" doesn't match "dishwasher".
 * To match multi-word phrases, list them as separate keywords on the same rule
 * (the alphanumeric word-boundary regex still applies, but the phrase must appear
 * verbatim somewhere in the haystack).
 *
 * Extension paths:
 *   1. Admin: Settings → Categories → Rules textarea (one rule per line in the
 *      form `keyword, keyword, ... => Parent > Child`).
 *   2. Code: add_filter( 'msce_category_rules', fn($rules) => $rules + [...] );
 */
final class CategoryRules {

    /** @var array<int,array{keywords:string[],parent:string,child:string}>|null */
    private static $cache = null;

    const DEFAULT_RULES = [
        // Most-specific first so "dish washer" hits the dishwasher rule before the washer rule.
        [ 'keywords' => [ 'dishwasher', 'dish washer', 'dishwashing' ], 'parent' => 'Appliances',         'child' => 'Dishwashers' ],
        [ 'keywords' => [ 'washing machine', 'laundry washer', 'washer' ], 'parent' => 'Appliances',      'child' => 'Washers' ],
        [ 'keywords' => [ 'clothes dryer', 'dryer' ],                  'parent' => 'Appliances',         'child' => 'Dryers' ],
        [ 'keywords' => [ 'microwave oven', 'microwave' ],             'parent' => 'Kitchen Appliances', 'child' => 'Microwaves' ],
        [ 'keywords' => [ 'refrigerator', 'fridge', 'freezer', 'ice maker', 'icemaker' ], 'parent' => 'Appliances', 'child' => 'Refrigeration' ],
        [ 'keywords' => [ 'cooktop', 'stovetop', 'range', 'stove', 'oven' ], 'parent' => 'Appliances',   'child' => 'Cooking' ],
        [ 'keywords' => [ 'garbage disposal', 'disposal' ],            'parent' => 'Kitchen Appliances', 'child' => 'Garbage Disposals' ],
        [ 'keywords' => [ 'range hood', 'exhaust hood', 'vent hood', 'hood' ], 'parent' => 'Appliances', 'child' => 'Ventilation' ],
        [ 'keywords' => [ 'water heater', 'hot water tank' ],          'parent' => 'Appliances',         'child' => 'Water Heaters' ],
        [ 'keywords' => [ 'air conditioner', 'a/c unit', 'hvac' ],     'parent' => 'Appliances',         'child' => 'HVAC' ],
        [ 'keywords' => [ 'vacuum cleaner', 'vacuum' ],                'parent' => 'Appliances',         'child' => 'Vacuums' ],
        [ 'keywords' => [ 'coffee maker', 'espresso' ],                'parent' => 'Kitchen Appliances', 'child' => 'Coffee' ],
        [ 'keywords' => [ 'blender', 'food processor', 'mixer' ],      'parent' => 'Kitchen Appliances', 'child' => 'Small Appliances' ],
        [ 'keywords' => [ 'toaster' ],                                 'parent' => 'Kitchen Appliances', 'child' => 'Small Appliances' ],
    ];

    /**
     * @return array<int,array{keywords:string[],parent:string,child:string}>
     */
    public static function all() {
        if ( self::$cache !== null ) {
            return self::$cache;
        }

        $cfg = get_option( 'msce_settings_categories', [] );
        $raw = is_array( $cfg ) && isset( $cfg['rules'] ) ? (string) $cfg['rules'] : '';
        $custom = $raw !== '' ? self::parse_textarea( $raw ) : [];

        // Custom rules take precedence (declared earlier wins on first-match).
        $rules = array_merge( $custom, self::DEFAULT_RULES );

        /**
         * @param array<int,array{keywords:string[],parent:string,child:string}> $rules
         */
        $rules = apply_filters( 'msce_category_rules', $rules );

        self::$cache = $rules;
        return $rules;
    }

    /**
     * Find the first rule whose keyword appears (as a whole word) in the haystack.
     *
     * @return array{keywords:string[],parent:string,child:string}|null
     */
    public static function match( $haystack ) {
        $haystack = trim( strtolower( (string) $haystack ) );
        if ( $haystack === '' ) {
            return null;
        }
        foreach ( self::all() as $rule ) {
            foreach ( $rule['keywords'] as $keyword ) {
                $kw = strtolower( trim( (string) $keyword ) );
                if ( $kw === '' ) {
                    continue;
                }
                // Word-boundary match so "washer" can't fire on "dishwasher".
                $pattern = '/(?<![A-Za-z0-9])' . preg_quote( $kw, '/' ) . '(?![A-Za-z0-9])/u';
                if ( preg_match( $pattern, $haystack ) ) {
                    return $rule;
                }
            }
        }
        return null;
    }

    /**
     * Every rule that matches the haystack (not just the first), in rule order,
     * de-duplicated by parent|child, capped at $max. Same whole-word matching as
     * match(). This is what lets one product belong to several categories.
     *
     * @return array<int,array{keywords:string[],parent:string,child:string}>
     */
    public static function match_all( $haystack, $max = 3 ) {
        $haystack = trim( strtolower( (string) $haystack ) );
        $max      = max( 1, (int) $max );
        if ( $haystack === '' ) {
            return [];
        }
        $found = [];
        $seen  = [];
        foreach ( self::all() as $rule ) {
            $key = strtolower( $rule['parent'] . '|' . ( $rule['child'] ?? '' ) );
            if ( isset( $seen[ $key ] ) ) {
                continue;
            }
            foreach ( $rule['keywords'] as $keyword ) {
                $kw = strtolower( trim( (string) $keyword ) );
                if ( $kw === '' ) {
                    continue;
                }
                $pattern = '/(?<![A-Za-z0-9])' . preg_quote( $kw, '/' ) . '(?![A-Za-z0-9])/u';
                if ( preg_match( $pattern, $haystack ) ) {
                    $seen[ $key ] = true;
                    $found[]      = $rule;
                    break;
                }
            }
            if ( count( $found ) >= $max ) {
                break;
            }
        }
        return $found;
    }

    public static function clear_cache() {
        self::$cache = null;
    }

    public static function parse_textarea( $raw ) {
        $rules = [];
        foreach ( preg_split( '/\r\n|\r|\n/', (string) $raw ) as $line ) {
            $line = trim( $line );
            if ( $line === '' || $line[0] === '#' || strpos( $line, '=>' ) === false ) {
                continue;
            }
            list( $kw_part, $path_part ) = array_map( 'trim', explode( '=>', $line, 2 ) );

            if ( strpos( $path_part, '>' ) === false ) {
                $parent = $path_part;
                $child  = '';
            } else {
                list( $parent, $child ) = array_map( 'trim', explode( '>', $path_part, 2 ) );
            }

            $keywords = array_filter( array_map( 'trim', explode( ',', $kw_part ) ) );
            if ( empty( $keywords ) || $parent === '' ) {
                continue;
            }
            $rules[] = [
                'keywords' => array_values( $keywords ),
                'parent'   => $parent,
                'child'    => $child,
            ];
        }
        return $rules;
    }

    public static function format_textarea( array $rules ) {
        $lines = [];
        foreach ( $rules as $rule ) {
            $kws  = implode( ', ', $rule['keywords'] );
            $path = $rule['parent'];
            if ( ! empty( $rule['child'] ) ) {
                $path .= ' > ' . $rule['child'];
            }
            $lines[] = $kws . ' => ' . $path;
        }
        return implode( "\n", $lines );
    }
}
