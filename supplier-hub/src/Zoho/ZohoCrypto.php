<?php

declare( strict_types=1 );

namespace SupplierHub\Zoho;

/**
 * Small symmetric crypto helper for Zoho secrets at rest.
 *
 * AES-256-CBC keyed off the WordPress salts. Values are stored with a short
 * prefix so encrypt()/decrypt() are idempotent and a plaintext (or legacy)
 * value round-trips safely. Falls back to base64 if OpenSSL is unavailable.
 */
final class ZohoCrypto {

	private const PREFIX = 'shubz1:';
	private const CIPHER = 'aes-256-cbc';

	private static function key(): string {
		$salt = defined( 'AUTH_KEY' ) ? AUTH_KEY : 'shub-fallback-key';
		return hash( 'sha256', 'supplier-hub-zoho|' . $salt, true );
	}

	public static function encrypt( string $plain ): string {
		if ( '' === $plain ) {
			return '';
		}
		if ( ! function_exists( 'openssl_encrypt' ) ) {
			return self::PREFIX . 'b64:' . base64_encode( $plain );
		}
		$iv     = openssl_random_pseudo_bytes( (int) openssl_cipher_iv_length( self::CIPHER ) );
		$cipher = openssl_encrypt( $plain, self::CIPHER, self::key(), OPENSSL_RAW_DATA, $iv );
		if ( false === $cipher ) {
			return self::PREFIX . 'b64:' . base64_encode( $plain );
		}
		return self::PREFIX . base64_encode( $iv . $cipher );
	}

	public static function decrypt( string $stored ): string {
		if ( '' === $stored || 0 !== strpos( $stored, self::PREFIX ) ) {
			return $stored; // plaintext / legacy — return as-is.
		}
		$payload = substr( $stored, strlen( self::PREFIX ) );

		if ( 0 === strpos( $payload, 'b64:' ) ) {
			return (string) base64_decode( substr( $payload, 4 ), true );
		}
		if ( ! function_exists( 'openssl_decrypt' ) ) {
			return '';
		}
		$raw     = base64_decode( $payload, true );
		$iv_len  = (int) openssl_cipher_iv_length( self::CIPHER );
		if ( false === $raw || strlen( $raw ) <= $iv_len ) {
			return '';
		}
		$iv     = substr( $raw, 0, $iv_len );
		$cipher = substr( $raw, $iv_len );
		$plain  = openssl_decrypt( $cipher, self::CIPHER, self::key(), OPENSSL_RAW_DATA, $iv );
		return false === $plain ? '' : $plain;
	}
}
