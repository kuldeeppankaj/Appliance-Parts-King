<?php

declare( strict_types=1 );

namespace SupplierHub\Zoho;

/**
 * Zoho configuration + OAuth token management (Hub-owned, shared by ALL Zoho
 * modules: contacts, products, orders).
 *
 * Credentials live in the Hub's own option (`supplier_hub_zoho`); the secrets
 * (client_secret, refresh_token) are encrypted at rest via ZohoCrypto. The
 * access token is minted from the refresh token and cached (with a 5-minute
 * expiry buffer), refreshed on demand — mirroring the proven legacy flow.
 */
final class ZohoConfig {

	public const OPTION_KEY = 'supplier_hub_zoho';

	private const TOKEN_OPT  = 'shub_zoho_access_token';
	private const EXPIRY_OPT = 'shub_zoho_token_expiry';

	/** Keys stored encrypted at rest. */
	private const SECRET_KEYS = array( 'client_secret', 'refresh_token', 'functions_api_key' );

	private const DEFAULTS = array(
		'enabled'            => 0,
		'sync_contacts'      => 1,
		'client_id'          => '',
		'client_secret'      => '',
		'refresh_token'      => '',
		'token_endpoint'     => 'https://accounts.zoho.com/oauth/v2/token',
		'api_endpoint'       => 'https://www.zohoapis.com/crm/v7/',
		// apikey (zapikey) + Function URLs (contact + Encompass product).
		'functions_api_key'  => '',
		'fn_contact_url'     => 'https://www.zohoapis.com/crm/v7/functions/contact_creation_based_on_site/actions/execute',
		'fn_encompass_product_url' => 'https://www.zohoapis.com/crm/v7/functions/product_details_data/actions/execute',
	);

	/**
	 * Full config with secrets decrypted.
	 *
	 * @return array<string,mixed>
	 */
	public static function all(): array {
		$cfg = get_option( self::OPTION_KEY, array() );
		if ( ! is_array( $cfg ) ) {
			$cfg = array();
		}
		$out = array_merge( self::DEFAULTS, $cfg );
		foreach ( self::SECRET_KEYS as $k ) {
			$out[ $k ] = '' !== (string) ( $cfg[ $k ] ?? '' ) ? ZohoCrypto::decrypt( (string) $cfg[ $k ] ) : '';
		}
		return $out;
	}

	/** @return mixed */
	public static function get( string $key, $default = '' ) {
		$all = self::all();
		return $all[ $key ] ?? $default;
	}

	public static function enabled(): bool {
		return (bool) self::get( 'enabled', 0 );
	}

	public static function syncContacts(): bool {
		return self::enabled() && (bool) self::get( 'sync_contacts', 1 );
	}

	/** Functions apikey (zapikey) for apikey-authed Zoho Functions. */
	public static function apiKey(): string {
		return (string) self::get( 'functions_api_key', '' );
	}

	/** CRM REST base URL, guaranteed to end with a slash. */
	public static function apiBase(): string {
		return rtrim( (string) self::get( 'api_endpoint', self::DEFAULTS['api_endpoint'] ), '/' ) . '/';
	}

	public static function isConfigured(): bool {
		return '' !== (string) self::get( 'client_id' )
			&& '' !== (string) self::get( 'client_secret' )
			&& '' !== (string) self::get( 'refresh_token' );
	}

	/**
	 * Save posted settings. Secret fields left blank keep the stored value.
	 *
	 * @param array<string,mixed> $input
	 */
	public static function save( array $input ): void {
		$existing = get_option( self::OPTION_KEY, array() );
		$existing = is_array( $existing ) ? $existing : array();

		$out = array(
			'enabled'        => empty( $input['enabled'] ) ? 0 : 1,
			'sync_contacts'  => empty( $input['sync_contacts'] ) ? 0 : 1,
			'client_id'      => sanitize_text_field( (string) ( $input['client_id'] ?? '' ) ),
			'token_endpoint' => esc_url_raw( (string) ( $input['token_endpoint'] ?? self::DEFAULTS['token_endpoint'] ) ),
			'api_endpoint'   => esc_url_raw( (string) ( $input['api_endpoint'] ?? self::DEFAULTS['api_endpoint'] ) ),
			'fn_contact_url' => esc_url_raw( (string) ( $input['fn_contact_url'] ?? self::DEFAULTS['fn_contact_url'] ) ),
			'fn_encompass_product_url' => esc_url_raw( (string) ( $input['fn_encompass_product_url'] ?? self::DEFAULTS['fn_encompass_product_url'] ) ),
		);

		foreach ( self::SECRET_KEYS as $k ) {
			$new = (string) ( $input[ $k ] ?? '' );
			$out[ $k ] = '' !== $new ? ZohoCrypto::encrypt( $new ) : (string) ( $existing[ $k ] ?? '' );
		}

		update_option( self::OPTION_KEY, $out, false );

		// Force a token refresh on the next call.
		delete_option( self::TOKEN_OPT );
		delete_option( self::EXPIRY_OPT );
	}

	/**
	 * A valid OAuth access token (cached; refreshed when missing/near expiry).
	 * Returns '' when OAuth isn't configured or the refresh fails.
	 */
	public static function accessToken(): string {
		$token  = (string) get_option( self::TOKEN_OPT, '' );
		$expiry = (int) get_option( self::EXPIRY_OPT, 0 );
		if ( '' !== $token && $expiry > ( time() + 300 ) ) {
			return $token;
		}
		return self::refreshToken();
	}

	/** Force-mint a new access token from the refresh token. */
	public static function refreshToken(): string {
		$cfg = self::all();
		if ( ! self::isConfigured() ) {
			return '';
		}

		$response = wp_remote_post(
			(string) $cfg['token_endpoint'],
			array(
				'timeout' => 30,
				'body'    => array(
					'grant_type'    => 'refresh_token',
					'client_id'     => $cfg['client_id'],
					'client_secret' => $cfg['client_secret'],
					'refresh_token' => $cfg['refresh_token'],
				),
			)
		);
		if ( is_wp_error( $response ) ) {
			return '';
		}
		$body  = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		$token = is_array( $body ) ? (string) ( $body['access_token'] ?? '' ) : '';
		if ( '' === $token ) {
			return '';
		}
		$expires_in = is_array( $body ) ? (int) ( $body['expires_in'] ?? 3600 ) : 3600;
		update_option( self::TOKEN_OPT, $token, false );
		update_option( self::EXPIRY_OPT, time() + $expires_in, false );
		return $token;
	}
}
