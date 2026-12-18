<?php
/**
 * @package MSCE
 */

namespace MSCE\Helpers;

use MSCE\Database\Schema;

defined( 'ABSPATH' ) || exit;

final class Helper {

    public static function table( $key ) {
        return Schema::table_name( $key );
    }

    public static function uuid() {
        return function_exists( 'wp_generate_uuid4' ) ? wp_generate_uuid4() : self::polyfill_uuid();
    }

    public static function log( $message, array $context = [] ) {
        if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
            $line = '[mSupply Commerce Engine] ' . $message;
            if ( ! empty( $context ) ) {
                $line .= ' ' . wp_json_encode( $context );
            }
            error_log( $line );
        }
    }

    public static function bytes_to_mb( $bytes ) {
        return round( ( (int) $bytes ) / 1024 / 1024, 2 );
    }

    private static function polyfill_uuid() {
        $data    = random_bytes( 16 );
        $data[6] = chr( ord( $data[6] ) & 0x0f | 0x40 );
        $data[8] = chr( ord( $data[8] ) & 0x3f | 0x80 );
        return vsprintf( '%s%s-%s-%s-%s-%s%s%s', str_split( bin2hex( $data ), 4 ) );
    }
}
