<?php
/**
 * Typed wrapper around a decoded Encompass response.
 *
 * Encompass returns { status: { errorCode, ... }, data: { ... } }. The theme
 * inspected $response['status']['errorCode'] inline everywhere (100 = success,
 * -204 = no results, -206 = not found). This object centralizes that so
 * callers stop reaching into raw arrays.
 *
 * @package EncompassEngine
 */

namespace EncompassEngine\Api;

defined( 'ABSPATH' ) || exit;

class Response {

	/** Encompass "success" error code. */
	const CODE_SUCCESS = 100;

	/** @var array */
	private $raw;

	/** @var string */
	private $operation;

	/**
	 * @param array  $raw       Decoded response body.
	 * @param string $operation Operation key that produced it.
	 */
	public function __construct( array $raw, $operation = '' ) {
		$this->raw       = $raw;
		$this->operation = (string) $operation;
	}

	/**
	 * The full decoded body.
	 *
	 * @return array
	 */
	public function raw() {
		return $this->raw;
	}

	public function operation() {
		return $this->operation;
	}

	/**
	 * The `data` portion.
	 *
	 * @return array
	 */
	public function data() {
		return isset( $this->raw['data'] ) && is_array( $this->raw['data'] ) ? $this->raw['data'] : array();
	}

	/**
	 * The `status` portion.
	 *
	 * @return array
	 */
	public function status() {
		return isset( $this->raw['status'] ) && is_array( $this->raw['status'] ) ? $this->raw['status'] : array();
	}

	/**
	 * Numeric error code (0 if absent).
	 *
	 * @return int
	 */
	public function error_code() {
		$status = $this->status();
		return isset( $status['errorCode'] ) ? (int) $status['errorCode'] : 0;
	}

	/**
	 * Human-readable status message, if Encompass supplied one.
	 *
	 * @return string
	 */
	public function error_message() {
		$status = $this->status();
		foreach ( array( 'errorDescription', 'errorMessage', 'message' ) as $k ) {
			if ( ! empty( $status[ $k ] ) ) {
				return (string) $status[ $k ];
			}
		}
		return '';
	}

	/**
	 * Whether the call succeeded (errorCode === 100).
	 *
	 * @return bool
	 */
	public function is_success() {
		return self::CODE_SUCCESS === $this->error_code();
	}

	/**
	 * Whether the response is empty (e.g. transport returned []).
	 *
	 * @return bool
	 */
	public function is_empty() {
		return empty( $this->raw );
	}

	/**
	 * Fetch a value from `data` using dot notation, e.g. get('parts.0.basePN').
	 *
	 * @param string $path    Dot path within data().
	 * @param mixed  $default Default.
	 * @return mixed
	 */
	public function get( $path, $default = null ) {
		$node = $this->data();
		foreach ( explode( '.', $path ) as $segment ) {
			if ( is_array( $node ) && array_key_exists( $segment, $node ) ) {
				$node = $node[ $segment ];
			} else {
				return $default;
			}
		}
		return $node;
	}
}
