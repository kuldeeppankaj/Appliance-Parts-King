<?php
/**
 * @package MSCE
 */

namespace MSCE\Brands;

defined( 'ABSPATH' ) || exit;

/**
 * Resolves supplier MAKE codes to canonical brand names.
 *
 * The defaults handle the common Appliance Parts King supplier shorthands.
 * Admins can add/override mappings via the Brands settings tab — one entry
 * per line in the form `MAKE_CODE = Canonical Name`.
 */
final class BrandAliasManager {

    /**
     * Supplier short codes → canonical brand names. Designed for the appliance
     * supplier feeds the plugin is built against. Extend or override via the
     * Brands settings textarea (one entry per line as `CODE = Brand Name`) or
     * via the msce_brand_aliases filter.
     */
    const DEFAULT_ALIASES = [
        // LG
        'L-G' => 'LG',
        'LG'  => 'LG',

        // Whirlpool group (the brand template links several sub-brand logos
        // under /brands/whi/Whirlpool so we collapse all known codes here).
        'WCI' => 'Whirlpool',
        'WHI' => 'Whirlpool',
        'WPL' => 'Whirlpool',

        // Samsung
        'SMS' => 'Samsung',
        'SAM' => 'Samsung',

        // Bosch (per /brands/bch/Bosch in the brand template)
        'BSH' => 'Bosch',
        'BCH' => 'Bosch',

        // GE / Hotpoint
        'GEH' => 'GE',
        'GE'  => 'GE',

        // Accutemp / Acer / Alto Shaam — codes inferred from the brand template
        'ATP' => 'Accutemp',
        'ACR' => 'Acer',
        'ATL' => 'Alto Shaam',
    ];

    /** @return array<string,string> */
    public static function aliases() {
        $cfg     = get_option( 'msce_settings_brands', [] );
        $custom  = isset( $cfg['aliases'] ) ? $cfg['aliases'] : [];
        $aliases = self::DEFAULT_ALIASES;

        if ( is_string( $custom ) ) {
            $custom = self::parse_textarea( $custom );
        }
        if ( is_array( $custom ) ) {
            $aliases = array_merge( $aliases, $custom );
        }

        /**
         * Filter the brand alias map.
         *
         * @param array<string,string> $aliases Map of MAKE → canonical name.
         */
        return apply_filters( 'msce_brand_aliases', $aliases );
    }

    public static function normalize( $make ) {
        $make = trim( (string) $make );
        if ( $make === '' ) {
            return '';
        }
        $aliases = self::aliases();

        if ( isset( $aliases[ $make ] ) ) {
            return $aliases[ $make ];
        }
        // Case-insensitive fallback.
        foreach ( $aliases as $key => $value ) {
            if ( strcasecmp( $key, $make ) === 0 ) {
                return $value;
            }
        }
        return $make;
    }

    public static function parse_textarea( $raw ) {
        $out = [];
        foreach ( preg_split( '/\r\n|\r|\n/', (string) $raw ) as $line ) {
            $line = trim( $line );
            if ( $line === '' || $line[0] === '#' || strpos( $line, '=' ) === false ) {
                continue;
            }
            list( $k, $v ) = array_map( 'trim', explode( '=', $line, 2 ) );
            if ( $k !== '' && $v !== '' ) {
                $out[ $k ] = $v;
            }
        }
        return $out;
    }

    public static function format_textarea( array $aliases ) {
        $lines = [];
        foreach ( $aliases as $k => $v ) {
            $lines[] = $k . ' = ' . $v;
        }
        return implode( "\n", $lines );
    }
}
