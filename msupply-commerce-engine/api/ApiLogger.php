<?php
/**
 * @package MSCE
 */

namespace MSCE\Api;

use MSCE\Database\Schema;
use MSCE\Helpers\Helper;

defined( 'ABSPATH' ) || exit;

final class ApiLogger {

    const SENSITIVE_KEYS = [ 'client_secret', 'password', 'access_token', 'refresh_token', 'api_key' ];

    public static function log( array $data ) {
        global $wpdb;
        $table = Schema::table_name( 'api_logs' );

        $row = wp_parse_args( $data, [
            'request_uid'      => Helper::uuid(),
            'endpoint'         => '',
            'method'           => 'GET',
            'request_headers'  => null,
            'request_payload'  => null,
            'response_code'    => null,
            'response_payload' => null,
            'duration_ms'      => null,
            'error_message'    => null,
            'context'          => null,
            'created_at'       => current_time( 'mysql', true ),
        ] );

        if ( is_array( $row['request_headers'] ) ) {
            $row['request_headers'] = wp_json_encode( self::redact_headers( $row['request_headers'] ) );
        }

        // Debug-logging toggle: when off, drop full request/response bodies
        // from the log row. Endpoint, method, code, duration, and error
        // messages always remain — those are needed for audit + Dashboard
        // health stats regardless of verbosity.
        $debug = self::debug_logging_enabled();

        if ( is_array( $row['request_payload'] ) ) {
            $row['request_payload'] = $debug
                ? wp_json_encode( self::redact_payload( $row['request_payload'] ) )
                : null;
        } elseif ( ! $debug ) {
            $row['request_payload'] = null;
        }

        if ( is_array( $row['response_payload'] ) ) {
            $row['response_payload'] = $debug ? wp_json_encode( $row['response_payload'] ) : null;
        } elseif ( is_string( $row['response_payload'] ) ) {
            $row['response_payload'] = $debug ? self::truncate( $row['response_payload'], 65535 ) : null;
        }

        if ( is_string( $row['error_message'] ) ) {
            $row['error_message'] = self::truncate( $row['error_message'], 1000 );
        }

        $wpdb->insert( $table, $row );
        return (int) $wpdb->insert_id;
    }

    /**
     * Read the API settings debug-logging toggle. Cached per-request because
     * log() can be called many times and the option lookup has measurable
     * cost during a high-volume sync.
     */
    private static function debug_logging_enabled() {
        static $cached = null;
        if ( $cached !== null ) {
            return $cached;
        }
        $cfg    = get_option( 'msce_settings_api', [] );
        $cached = is_array( $cfg ) && ! empty( $cfg['debug_logging'] );
        return $cached;
    }

    public static function redact_headers( array $headers ) {
        $out = [];
        foreach ( $headers as $k => $v ) {
            $lk = strtolower( $k );
            if ( $lk === 'authorization' || strpos( $lk, 'token' ) !== false || strpos( $lk, 'secret' ) !== false || strpos( $lk, 'api-key' ) !== false ) {
                $out[ $k ] = '***REDACTED***';
            } else {
                $out[ $k ] = $v;
            }
        }
        return $out;
    }

    public static function redact_payload( array $payload ) {
        foreach ( self::SENSITIVE_KEYS as $sk ) {
            if ( array_key_exists( $sk, $payload ) ) {
                $payload[ $sk ] = '***REDACTED***';
            }
        }
        return $payload;
    }

    private static function truncate( $string, $length ) {
        if ( strlen( $string ) <= $length ) {
            return $string;
        }
        return substr( $string, 0, $length - 3 ) . '...';
    }
}
