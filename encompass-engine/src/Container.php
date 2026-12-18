<?php
/**
 * Minimal dependency-injection container.
 *
 * Lazy service registry: factories run on first resolution and the result is
 * cached so the whole plugin shares one instance of each service. Keeps the
 * layers decoupled (no `new Foo()` scattered through the code) without pulling
 * in a heavyweight container dependency.
 *
 * @package EncompassEngine
 */

namespace EncompassEngine;

defined( 'ABSPATH' ) || exit;

class Container {

	/**
	 * Registered factories, keyed by service id.
	 *
	 * @var array<string, callable>
	 */
	private $factories = array();

	/**
	 * Resolved singleton instances, keyed by service id.
	 *
	 * @var array<string, mixed>
	 */
	private $instances = array();

	/**
	 * Register a shared service factory.
	 *
	 * The factory receives this container so it can resolve dependencies.
	 *
	 * @param string   $id      Service identifier (usually the class name).
	 * @param callable $factory function( Container $c ): mixed.
	 * @return void
	 */
	public function set( $id, callable $factory ) {
		$this->factories[ $id ] = $factory;
		unset( $this->instances[ $id ] ); // Allow re-binding before first use.
	}

	/**
	 * Whether a service is registered.
	 *
	 * @param string $id Service identifier.
	 * @return bool
	 */
	public function has( $id ) {
		return isset( $this->factories[ $id ] ) || isset( $this->instances[ $id ] );
	}

	/**
	 * Resolve a service, building it on first request.
	 *
	 * @param string $id Service identifier.
	 * @return mixed
	 * @throws \RuntimeException When the id is not registered.
	 */
	public function get( $id ) {
		if ( array_key_exists( $id, $this->instances ) ) {
			return $this->instances[ $id ];
		}

		if ( ! isset( $this->factories[ $id ] ) ) {
			throw new \RuntimeException( sprintf( 'Encompass Engine: service "%s" is not registered.', esc_html( $id ) ) );
		}

		$this->instances[ $id ] = ( $this->factories[ $id ] )( $this );

		return $this->instances[ $id ];
	}
}
