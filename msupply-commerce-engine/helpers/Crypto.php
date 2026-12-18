<?php
/**
 * @package MSCE
 */

namespace MSCE\Helpers;

defined( 'ABSPATH' ) || exit;

final class Crypto {

    const VERSION_SODIUM  = 'v1';
    const VERSION_OPENSSL = 'v0';
    const SALT_OPTION     = 'msce_crypto_salt';

    public static function encrypt( $plain ) {
        if ( $plain === '' || $plain === null ) {
            return '';
        }
        $plain = (string) $plain;

        if ( function_exists( 'sodium_crypto_secretbox' ) ) {
            $key    = self::derive_key( SODIUM_CRYPTO_SECRETBOX_KEYBYTES );
            $nonce  = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
            $cipher = sodium_crypto_secretbox( $plain, $nonce, $key );
            return self::VERSION_SODIUM . ':' . base64_encode( $nonce . $cipher );
        }

        $key    = self::derive_key( 32 );
        $iv     = random_bytes( 16 );
        $cipher = openssl_encrypt( $plain, 'AES-256-CBC', $key, OPENSSL_RAW_DATA, $iv );
        $hmac   = hash_hmac( 'sha256', $iv . $cipher, $key, true );
        return self::VERSION_OPENSSL . ':' . base64_encode( $iv . $hmac . $cipher );
    }

    public static function decrypt( $token ) {
        if ( $token === '' || $token === null ) {
            return '';
        }
        $token = (string) $token;
        if ( strpos( $token, ':' ) === false ) {
            return '';
        }

        list( $version, $payload ) = explode( ':', $token, 2 );
        $raw = base64_decode( $payload, true );
        if ( $raw === false ) {
            return '';
        }

        if ( $version === self::VERSION_SODIUM && function_exists( 'sodium_crypto_secretbox_open' ) ) {
            $key    = self::derive_key( SODIUM_CRYPTO_SECRETBOX_KEYBYTES );
            $nonce  = substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
            $cipher = substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
            $plain  = sodium_crypto_secretbox_open( $cipher, $nonce, $key );
            return $plain === false ? '' : $plain;
        }

        if ( $version === self::VERSION_OPENSSL ) {
            $key      = self::derive_key( 32 );
            $iv       = substr( $raw, 0, 16 );
            $hmac     = substr( $raw, 16, 32 );
            $cipher   = substr( $raw, 48 );
            $expected = hash_hmac( 'sha256', $iv . $cipher, $key, true );
            if ( ! hash_equals( $expected, $hmac ) ) {
                return '';
            }
            $plain = openssl_decrypt( $cipher, 'AES-256-CBC', $key, OPENSSL_RAW_DATA, $iv );
            return $plain === false ? '' : $plain;
        }

        return '';
    }

    /** Display helper — masks all but the last $visible chars. */
    public static function mask( $value, $visible = 4 ) {
        $value = (string) $value;
        $len   = strlen( $value );
        if ( $len === 0 ) {
            return '';
        }
        if ( $len <= $visible ) {
            return str_repeat( '•', $len );
        }
        return str_repeat( '•', min( 12, $len - $visible ) ) . substr( $value, -$visible );
    }

    private static function derive_key( $length ) {
        $auth = ( defined( 'AUTH_KEY' ) && AUTH_KEY && AUTH_KEY !== 'put your unique phrase here' ) ? AUTH_KEY : '';
        $salt = self::salt();
        return substr( hash( 'sha256', 'msce|' . $auth . '|' . $salt, true ), 0, $length );
    }

    private static function salt() {
        $salt = get_option( self::SALT_OPTION );
        if ( ! $salt ) {
            try {
                $salt = bin2hex( random_bytes( 32 ) );
            } catch ( \Exception $e ) {
                $salt = wp_generate_password( 64, true, true );
            }
            add_option( self::SALT_OPTION, $salt, '', 'no' );
        }
        return $salt;
    }
}
