<?php
/**
 * Symmetric encryption for secrets at rest.
 *
 * Encrypts the Encompass credentials before they are stored in the options
 * table, so a DB dump alone does not leak them. The key is derived from the
 * site's WordPress salts (wp-config.php), which never live in the database —
 * so the ciphertext is useless without the filesystem too.
 *
 * Prefers libsodium (authenticated XChaCha20-Poly1305); falls back to OpenSSL
 * AES-256-CBC + HMAC. Values are tagged with a version marker so plaintext
 * (e.g. legacy values) and future formats are distinguishable.
 *
 * @package EncompassEngine
 */

namespace EncompassEngine\Support;

defined( 'ABSPATH' ) || exit;

class Encryptor {

	const PREFIX_SODIUM = 'es1:'; // sodium secretbox
	const PREFIX_OPENSSL = 'eo1:'; // openssl + hmac

	/**
	 * Encrypt a value. Returns a tagged, base64 string safe for DB storage.
	 *
	 * @param string $plaintext Value to encrypt.
	 * @return string
	 */
	public function encrypt( $plaintext ) {
		$plaintext = (string) $plaintext;
		if ( '' === $plaintext ) {
			return '';
		}

		if ( $this->has_sodium() ) {
			$key    = $this->key( SODIUM_CRYPTO_SECRETBOX_KEYBYTES );
			$nonce  = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
			$cipher = sodium_crypto_secretbox( $plaintext, $nonce, $key );
			sodium_memzero( $key );
			return self::PREFIX_SODIUM . base64_encode( $nonce . $cipher );
		}

		// OpenSSL fallback.
		$key    = $this->key( 32 );
		$iv     = random_bytes( 16 );
		$cipher = openssl_encrypt( $plaintext, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv );
		$hmac   = hash_hmac( 'sha256', $iv . $cipher, $key, true );
		return self::PREFIX_OPENSSL . base64_encode( $iv . $hmac . $cipher );
	}

	/**
	 * Decrypt a tagged value. Untagged input is returned as-is (treated as
	 * legacy plaintext) so migrating existing settings is seamless.
	 *
	 * @param string $value Stored value.
	 * @return string Decrypted plaintext, or '' on failure.
	 */
	public function decrypt( $value ) {
		$value = (string) $value;
		if ( '' === $value ) {
			return '';
		}

		if ( 0 === strpos( $value, self::PREFIX_SODIUM ) ) {
			if ( ! $this->has_sodium() ) {
				return '';
			}
			$raw = base64_decode( substr( $value, strlen( self::PREFIX_SODIUM ) ), true );
			if ( false === $raw || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
				return '';
			}
			$nonce     = substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
			$cipher    = substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
			$key       = $this->key( SODIUM_CRYPTO_SECRETBOX_KEYBYTES );
			$plaintext = sodium_crypto_secretbox_open( $cipher, $nonce, $key );
			sodium_memzero( $key );
			return false === $plaintext ? '' : $plaintext;
		}

		if ( 0 === strpos( $value, self::PREFIX_OPENSSL ) ) {
			$raw = base64_decode( substr( $value, strlen( self::PREFIX_OPENSSL ) ), true );
			if ( false === $raw || strlen( $raw ) <= 48 ) {
				return '';
			}
			$iv     = substr( $raw, 0, 16 );
			$hmac   = substr( $raw, 16, 32 );
			$cipher = substr( $raw, 48 );
			$key    = $this->key( 32 );
			$calc   = hash_hmac( 'sha256', $iv . $cipher, $key, true );
			if ( ! hash_equals( $hmac, $calc ) ) {
				return ''; // Tampered or wrong key.
			}
			$plaintext = openssl_decrypt( $cipher, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv );
			return false === $plaintext ? '' : $plaintext;
		}

		// Untagged → legacy plaintext.
		return $value;
	}

	/**
	 * Whether a value is already in encrypted (tagged) form.
	 *
	 * @param string $value Value.
	 * @return bool
	 */
	public function is_encrypted( $value ) {
		return 0 === strpos( (string) $value, self::PREFIX_SODIUM )
			|| 0 === strpos( (string) $value, self::PREFIX_OPENSSL );
	}

	private function has_sodium() {
		return function_exists( 'sodium_crypto_secretbox' ) && defined( 'SODIUM_CRYPTO_SECRETBOX_KEYBYTES' );
	}

	/**
	 * Derive a binary key of the requested length from the site salts.
	 *
	 * @param int $length Bytes.
	 * @return string
	 */
	private function key( $length ) {
		// wp_salt() combines the auth keys/salts from wp-config.php.
		$material = wp_salt( 'auth' ) . wp_salt( 'secure_auth' );
		return hash_hkdf( 'sha256', $material, $length, 'encompass-engine-secret' );
	}
}
