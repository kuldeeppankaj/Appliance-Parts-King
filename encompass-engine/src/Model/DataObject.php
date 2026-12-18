<?php
/**
 * Base for all data-transfer objects.
 *
 * Wraps a decoded API array and exposes typed accessors plus a raw() escape
 * hatch and dot-path get(). This gives callers a typed surface for the common
 * fields while remaining tolerant of the (large, evolving) Encompass payloads —
 * a template can still reach an uncommon field via get('some.nested.key').
 *
 * @package EncompassEngine
 */

namespace EncompassEngine\Model;

defined( 'ABSPATH' ) || exit;

abstract class DataObject {

	/** @var array */
	protected $data;

	/**
	 * @param array $data Underlying data.
	 */
	public function __construct( array $data = array() ) {
		$this->data = $data;
	}

	/**
	 * The full underlying array.
	 *
	 * @return array
	 */
	public function raw() {
		return $this->data;
	}

	/**
	 * Fetch a value by dot path, e.g. get('availabilityByLocation.0.city').
	 *
	 * @param string $path    Dot path.
	 * @param mixed  $default Default.
	 * @return mixed
	 */
	public function get( $path, $default = null ) {
		$node = $this->data;
		foreach ( explode( '.', $path ) as $segment ) {
			if ( is_array( $node ) && array_key_exists( $segment, $node ) ) {
				$node = $node[ $segment ];
			} else {
				return $default;
			}
		}
		return $node;
	}

	/* --- typed readers for top-level keys --- */

	protected function str( $key, $default = '' ) {
		return isset( $this->data[ $key ] ) && is_scalar( $this->data[ $key ] ) ? (string) $this->data[ $key ] : $default;
	}

	protected function int( $key, $default = 0 ) {
		return isset( $this->data[ $key ] ) ? (int) $this->data[ $key ] : $default;
	}

	protected function float( $key, $default = 0.0 ) {
		return isset( $this->data[ $key ] ) ? (float) $this->data[ $key ] : $default;
	}

	protected function arr( $key ) {
		return isset( $this->data[ $key ] ) && is_array( $this->data[ $key ] ) ? $this->data[ $key ] : array();
	}
}
