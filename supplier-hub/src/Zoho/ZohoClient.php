<?php

declare( strict_types=1 );

namespace SupplierHub\Zoho;

/**
 * Zoho CRM REST client (OAuth Bearer) — shared by all Zoho modules.
 *
 * Thin wrapper over the CRM REST API (v7 by default). Handles the Bearer
 * header, a one-shot 401 → token-refresh → retry (mirroring the legacy flow),
 * and a normalized return shape so callers don't repeat boilerplate.
 *
 * Return shape:
 *   { success, code, body, raw, error, request_url, duration_ms }
 */
final class ZohoClient {

	public function get( string $path, array $query = array() ): array {
		return $this->request( 'GET', $path, null, $query );
	}

	/**
	 * GET a Zoho Function authenticated with an apikey (auth_type=apikey&zapikey).
	 * $url is the full execute URL; $params are appended as query args. No OAuth
	 * scope is required for apikey Functions (avoids OAUTH_SCOPE_MISMATCH).
	 *
	 * @param array<string,mixed> $params
	 * @return array{success:bool,code:int,body:mixed,raw:string,error:string,request_url:string,duration_ms:int}
	 */
	public function functionGet( string $url, array $params = array() ): array {
		if ( '' === $url ) {
			return $this->fail( 'no function URL configured' );
		}
		$apikey = ZohoConfig::apiKey();
		if ( '' === $apikey ) {
			return $this->fail( 'no Functions API key (zapikey) set in Zoho settings' );
		}

		$request_url = add_query_arg(
			array_merge(
				array(
					'auth_type' => 'apikey',
					'zapikey'   => $apikey,
				),
				$params
			),
			$url
		);

		$debug = self::debugOn();
		if ( $debug ) {
			// Never log the full zapikey value — only a fingerprint to compare with Zoho.
			error_log( '[shub-zoho] functionGet (apikey) calling: ' . remove_query_arg( 'zapikey', $request_url ) );
			error_log( '[shub-zoho] functionGet zapikey ' . self::keyInfo( $apikey )
				. ' | raw_query=' . (string) wp_parse_url( $request_url, PHP_URL_QUERY ) );
		}

		$t0   = microtime( true );
		$resp = wp_remote_get( $request_url, array( 'timeout' => 30 ) );
		if ( $debug ) {
			$this->debugResponse( 'functionGet', $resp, $t0 );
		}
		return $this->normalizeUrl( $resp, remove_query_arg( 'zapikey', $request_url ) );
	}

	/** SUPPLIER_HUB_DEBUG_ZOHO gate shared by every Zoho debug line. */
	public static function debugOn(): bool {
		return defined( 'SUPPLIER_HUB_DEBUG_ZOHO' ) && SUPPLIER_HUB_DEBUG_ZOHO && function_exists( 'error_log' );
	}

	/** Shorten a long debug string (keeps logs readable). */
	public static function clip( string $s, int $max = 4000 ): string {
		return strlen( $s ) > $max ? substr( $s, 0, $max ) . '…[+' . ( strlen( $s ) - $max ) . ' bytes]' : $s;
	}

	/**
	 * Non-secret fingerprint of the Functions apikey: length, format, stray
	 * whitespace / non-printable characters, first 6 and last 4 characters.
	 * Zoho keys look like 1003.<32 hex>.<32 hex>.
	 */
	private static function keyInfo( string $key ): string {
		return sprintf(
			'len=%d format_ok=%s has_whitespace=%s non_printable=%s head=%s tail=%s',
			strlen( $key ),
			preg_match( '/^1003\.[0-9a-f]{32}\.[0-9a-f]{32}$/', $key ) ? 'yes' : 'NO',
			preg_match( '/\s/', $key ) ? 'YES' : 'no',
			preg_match( '/[^\x20-\x7E]/', $key ) ? 'YES' : 'no',
			substr( $key, 0, 6 ),
			substr( $key, -4 )
		);
	}

	/**
	 * Log a full HTTP response (status, time, headers, body) or the WP_Error.
	 *
	 * @param mixed $resp
	 */
	private function debugResponse( string $label, $resp, float $t0 ): void {
		$ms = (int) round( ( microtime( true ) - $t0 ) * 1000 );
		if ( is_wp_error( $resp ) ) {
			error_log( sprintf( '[shub-zoho] %s RESPONSE wp_error code=%s msg=%s ms=%d', $label, $resp->get_error_code(), $resp->get_error_message(), $ms ) );
			return;
		}
		$headers = wp_remote_retrieve_headers( $resp );
		$hdr     = is_object( $headers ) && method_exists( $headers, 'getAll' ) ? $headers->getAll() : (array) $headers;
		error_log( sprintf(
			'[shub-zoho] %s RESPONSE http=%d ms=%d headers=%s body=%s',
			$label,
			(int) wp_remote_retrieve_response_code( $resp ),
			$ms,
			wp_json_encode( $hdr ),
			self::clip( (string) wp_remote_retrieve_body( $resp ) )
		) );
	}

	public function post( string $path, array $body ): array {
		return $this->request( 'POST', $path, $body );
	}

	public function put( string $path, array $body ): array {
		return $this->request( 'PUT', $path, $body );
	}

	/**
	 * @param string                    $method GET|POST|PUT|PATCH
	 * @param string                    $path   e.g. "Contacts" or "Contacts/{id}"
	 * @param array<string,mixed>|null  $body   JSON body for write methods.
	 * @param array<string,mixed>       $query  Query args (GET).
	 * @return array{success:bool,code:int,body:mixed,raw:string,error:string,request_url:string,duration_ms:int}
	 */
	private function request( string $method, string $path, ?array $body = null, array $query = array() ): array {
		$token = ZohoConfig::accessToken();
		if ( '' === $token ) {
			return $this->fail( 'no access token (Zoho not configured or refresh failed)' );
		}

		$debug = self::debugOn();
		if ( $debug ) {
			error_log( '[shub-zoho] rest ' . $method . ' ' . ZohoConfig::apiBase() . ltrim( $path, '/' )
				. ' request=' . self::clip( (string) wp_json_encode( $body ?? $query ), 6000 ) );
		}

		$t0   = microtime( true );
		$resp = $this->send( $method, $path, $body, $query, $token );

		// One-shot 401 recovery: refresh the token and retry once.
		if ( ! is_wp_error( $resp ) && 401 === (int) wp_remote_retrieve_response_code( $resp ) ) {
			if ( $debug ) {
				error_log( '[shub-zoho] rest ' . $method . ' ' . $path . ' got 401 — refreshing token and retrying once' );
			}
			$token = ZohoConfig::refreshToken();
			if ( '' !== $token ) {
				$resp = $this->send( $method, $path, $body, $query, $token );
			}
		}

		if ( $debug ) {
			$this->debugResponse( 'rest ' . $method . ' ' . $path, $resp, $t0 );
		}

		return $this->normalize( $resp, $path );
	}

	/**
	 * @param mixed $token
	 * @return array|\WP_Error
	 */
	private function send( string $method, string $path, ?array $body, array $query, string $token ) {
		$url = ZohoConfig::apiBase() . ltrim( $path, '/' );
		if ( ! empty( $query ) ) {
			$url = add_query_arg( $query, $url );
		}
		$args = array(
			'method'  => $method,
			'timeout' => 30,
			'headers' => array(
				'Authorization' => 'Zoho-oauthtoken ' . $token,
				'Content-Type'  => 'application/json',
			),
		);
		if ( null !== $body ) {
			$args['body'] = wp_json_encode( $body );
		}
		return wp_remote_request( $url, $args );
	}

	/**
	 * @param mixed $response
	 * @return array{success:bool,code:int,body:mixed,raw:string,error:string,request_url:string,duration_ms:int}
	 */
	private function normalize( $response, string $path ): array {
		return $this->normalizeUrl( $response, ZohoConfig::apiBase() . ltrim( $path, '/' ) );
	}

	/**
	 * @param mixed $response
	 * @return array{success:bool,code:int,body:mixed,raw:string,error:string,request_url:string,duration_ms:int}
	 */
	private function normalizeUrl( $response, string $url ): array {
		if ( is_wp_error( $response ) ) {
			return array(
				'success'     => false,
				'code'        => 0,
				'body'        => null,
				'raw'         => '',
				'error'       => $response->get_error_message(),
				'request_url' => $url,
				'duration_ms' => 0,
			);
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		$raw  = (string) wp_remote_retrieve_body( $response );
		$body = json_decode( $raw, true );
		if ( null === $body && '' !== $raw ) {
			$body = $raw;
		}
		$success = $code >= 200 && $code < 300;
		return array(
			'success'     => $success,
			'code'        => $code,
			'body'        => $body,
			'raw'         => $raw,
			'error'       => $success ? '' : ( 'HTTP ' . $code ),
			'request_url' => $url,
			'duration_ms' => 0,
		);
	}

	private function fail( string $message ): array {
		return array(
			'success'     => false,
			'code'        => 0,
			'body'        => null,
			'raw'         => '',
			'error'       => $message,
			'request_url' => '',
			'duration_ms' => 0,
		);
	}
}
