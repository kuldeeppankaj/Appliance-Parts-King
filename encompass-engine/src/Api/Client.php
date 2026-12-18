<?php
/**
 * The single Encompass HTTP client.
 *
 * Every Encompass call in the plugin goes through here. It builds the auth
 * envelope from one Credentials source, posts JSON via the WordPress HTTP API,
 * decodes the body, and returns a typed Response. Replaces the six duplicated
 * `api_request()` methods scattered across the theme.
 *
 * Cross-cutting concerns handled here (not in callers):
 *   - request-scoped memoization of identical calls (as the theme did with a
 *     static $request_cache), so repeated lookups in one page don't re-hit the
 *     network;
 *   - retry with backoff for transport-level failures only;
 *   - structured logging.
 *
 * Persistent caching is a separate concern, added in Phase 2 as a decorator
 * around the repositories — deliberately NOT here.
 *
 * @package EncompassEngine
 */

namespace EncompassEngine\Api;

use EncompassEngine\Api\Exceptions\ApiException;
use EncompassEngine\Config\Settings;
use EncompassEngine\Support\Logger;

defined( 'ABSPATH' ) || exit;

class Client {

	/** @var Settings */
	private $settings;

	/** @var Logger */
	private $logger;

	/**
	 * Request-scoped memo: md5(op|data) => Response.
	 *
	 * @var array<string, Response>
	 */
	private $memo = array();

	public function __construct( Settings $settings, Logger $logger ) {
		$this->settings = $settings;
		$this->logger   = $logger;
	}

	/**
	 * Perform an Encompass operation.
	 *
	 * @param string $operation One of the Endpoints::* constants.
	 * @param array  $data      The `data` payload for the operation.
	 * @param array  $opts      { timeout?: int, retries?: int, memo?: bool }.
	 * @return Response Always returns a Response. On failure (unknown operation,
	 *                  missing credentials, transport error, unparseable body) it
	 *                  logs and returns an EMPTY response (is_success() === false)
	 *                  rather than throwing — so a storefront page never fatals on
	 *                  an API hiccup. Callers inspect the Response.
	 */
	public function call( $operation, array $data = array(), array $opts = array() ) {
		if ( ! Endpoints::exists( $operation ) ) {
			$this->logger->error( 'Unknown Encompass operation.', array( 'operation' => $operation ) );
			return new Response( array(), $operation );
		}

		$use_memo = ! isset( $opts['memo'] ) || $opts['memo'];
		$memo_key = md5( $operation . '|' . wp_json_encode( $data ) );

		if ( $use_memo && isset( $this->memo[ $memo_key ] ) ) {
			return $this->memo[ $memo_key ];
		}

		$credentials = $this->settings->credentials();
		if ( ! $credentials->is_complete() ) {
			$this->logger->error( 'Encompass credentials are not configured.', array( 'operation' => $operation ) );
			return new Response( array(), $operation );
		}

		$url  = $this->settings->base_url() . Endpoints::path( $operation );
		$body = wp_json_encode(
			array(
				'settings' => array_merge(
					$credentials->to_settings(),
					array( 'programName' => Endpoints::program( $operation ) )
				),
				'data'     => $data,
			)
		);

		$timeout  = isset( $opts['timeout'] ) ? (int) $opts['timeout'] : $this->settings->timeout();
		$attempts = max( 1, isset( $opts['retries'] ) ? (int) $opts['retries'] + 1 : 2 );

		// Failure handling for catalogue READS only (never orders / returns / ship-to):
		// a short connect timeout and a shared circuit breaker, so an unreachable or
		// failing Encompass costs seconds, not minutes, and stops pinning PHP workers.
		// Live-stock lookups (memo=false) are exempt from the fast-fail so cart /
		// checkout stock checks are never short-circuited. APK_PERF_FAILURE_CACHE=false
		// turns all of this off.
		$guard    = $this->failure_guard_enabled() && in_array( $operation, self::READ_OPS, true );
		$critical = ! empty( $opts['critical'] ) || ( isset( $opts['memo'] ) && ! $opts['memo'] );

		if ( $guard && ! $critical && $this->breaker_open() ) {
			$this->logger->debug( 'Encompass circuit breaker open; skipping call.', array( 'operation' => $operation ) );
			return new Response( array(), $operation );
		}

		$connect_hook = null;
		if ( $guard ) {
			$connect_hook = static function ( $handle, $args, $request_url ) use ( $url ) {
				if ( 0 === strpos( (string) $request_url, $url ) && function_exists( 'curl_setopt' ) ) {
					curl_setopt( $handle, CURLOPT_CONNECTTIMEOUT, self::CONNECT_TIMEOUT );
				}
			};
			add_action( 'http_api_curl', $connect_hook, 10, 3 );
		}

		$last_error = '';
		try {
			for ( $i = 1; $i <= $attempts; $i++ ) {
				$response = wp_remote_post(
					$url,
					array(
						'headers' => array( 'Content-Type' => 'application/json' ),
						'body'    => $body,
						'timeout' => $timeout,
					)
				);

				if ( is_wp_error( $response ) ) {
					$last_error = $response->get_error_message();
					$this->logger->warning(
						'Encompass transport error; will retry if attempts remain.',
						array( 'operation' => $operation, 'attempt' => $i, 'error' => $last_error )
					);
					$this->backoff( $i );
					continue;
				}

				$status_code = (int) wp_remote_retrieve_response_code( $response );
				$decoded     = json_decode( wp_remote_retrieve_body( $response ), true );

				// Encompass sometimes uses non-standard HTTP codes (e.g. 452) while
				// still returning a valid JSON body. Honor the body regardless of the
				// HTTP status — the business errorCode inside is what matters (this is
				// how the legacy theme client behaved).
				if ( is_array( $decoded ) ) {
					$result = new Response( $decoded, $operation );

					if ( ! $result->is_success() ) {
						// Business-level non-success is a valid outcome (e.g. -204 no
						// results). Log at debug and return it for the caller to read.
						$this->logger->debug(
							'Encompass business non-success.',
							array( 'operation' => $operation, 'http' => $status_code, 'errorCode' => $result->error_code() )
						);
					}

					if ( $use_memo ) {
						$this->memo[ $memo_key ] = $result;
					}
					if ( $guard ) {
						$this->breaker_success();
					}
					return $result;
				}

				// No parseable JSON body — treat as a transient failure and retry.
				$last_error = sprintf( 'HTTP %d, unparseable body', $status_code );
				$this->logger->warning(
					'Encompass returned no parseable JSON.',
					array( 'operation' => $operation, 'attempt' => $i, 'http' => $status_code )
				);
				$this->backoff( $i );
			}
		} finally {
			if ( null !== $connect_hook ) {
				remove_action( 'http_api_curl', $connect_hook, 10 );
			}
		}

		// All attempts failed — log and return an empty response so callers and
		// templates degrade gracefully instead of fataling.
		$this->logger->error(
			sprintf( 'Encompass call "%s" failed after %d attempt(s): %s', $operation, $attempts, $last_error ),
			array( 'operation' => $operation )
		);
		if ( $guard ) {
			$this->breaker_failure();
		}
		return new Response( array(), $operation );
	}

	/** Catalogue read operations the failure guard applies to (never order/return/ship-to). */
	const READ_OPS = array(
		Endpoints::BRAND_LIST,
		Endpoints::SEARCH,
		Endpoints::MODEL_PART_LIST,
		Endpoints::LIST_ASSEMBLIES,
		Endpoints::VIEW_ASSEMBLY,
		Endpoints::PARTS_INFORMATION,
		Endpoints::FREQUENTLY_PURCHASED,
	);

	/** Connect timeout (s) for guarded reads. */
	const CONNECT_TIMEOUT = 5;

	/** Breaker: consecutive failed calls that open it, the window they must fall in, and how long it stays open. */
	const BREAKER_THRESHOLD = 3;
	const BREAKER_WINDOW    = 60;
	const BREAKER_OPEN_FOR  = 45;
	const BREAKER_GROUP     = 'encompass_engine_rt';

	/** Failure guard (short connect timeout + breaker). ON by default. */
	private function failure_guard_enabled() {
		return ( ! defined( 'APK_PERF_FAILURE_CACHE' ) || (bool) APK_PERF_FAILURE_CACHE )
			&& function_exists( 'wp_using_ext_object_cache' ) && wp_using_ext_object_cache();
	}

	private function breaker_open() {
		return (bool) wp_cache_get( 'breaker_open', self::BREAKER_GROUP );
	}

	/** A call completed with a parseable answer: forget earlier failures. */
	private function breaker_success() {
		wp_cache_delete( 'breaker_fails', self::BREAKER_GROUP );
	}

	/** A call failed after all attempts: count it and open the breaker after N in the window. */
	private function breaker_failure() {
		wp_cache_add( 'breaker_fails', 0, self::BREAKER_GROUP, self::BREAKER_WINDOW );
		$n = wp_cache_incr( 'breaker_fails', 1, self::BREAKER_GROUP );
		if ( false !== $n && (int) $n >= self::BREAKER_THRESHOLD ) {
			wp_cache_set( 'breaker_open', 1, self::BREAKER_GROUP, self::BREAKER_OPEN_FOR );
			$this->logger->warning( 'Encompass circuit breaker opened.', array( 'open_for_s' => self::BREAKER_OPEN_FOR ) );
		}
	}

	/**
	 * Smoke-test connectivity + credentials (used by the admin page).
	 *
	 * @return array{ok:bool, message:string}
	 */
	public function test_connection() {
		try {
			$response = $this->call( Endpoints::BRAND_LIST, array(), array( 'memo' => false, 'retries' => 0 ) );
		} catch ( ApiException $e ) {
			return array( 'ok' => false, 'message' => $e->getMessage() );
		}

		if ( $response->is_success() || ! empty( $response->raw() ) ) {
			return array(
				'ok'      => true,
				'message' => sprintf( 'Connected. errorCode=%d', $response->error_code() ),
			);
		}

		return array( 'ok' => false, 'message' => 'Empty response from Encompass.' );
	}

	/**
	 * Linear backoff between transport retries (skipped on the final attempt).
	 *
	 * @param int $attempt Current attempt number (1-based).
	 * @return void
	 */
	private function backoff( $attempt ) {
		// Keep it short; these run during page/cron execution.
		usleep( min( 3, $attempt ) * 200000 ); // 0.2s, 0.4s, 0.6s ...
	}
}
