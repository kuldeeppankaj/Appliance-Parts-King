<?php

declare( strict_types=1 );

namespace SupplierHub;

use RuntimeException;

/**
 * Tiny lazy service container.
 *
 * Services are registered as factories keyed by their fully-qualified class
 * name and built on first request (shared singletons). Mirrors the pattern
 * already used by the Encompass Engine so the codebase stays consistent.
 */
final class Container {

	/** @var array<string, callable> */
	private array $factories = array();

	/** @var array<string, mixed> */
	private array $instances = array();

	/**
	 * Register a service factory.
	 *
	 * @param string   $id      Service id (typically a `::class` constant).
	 * @param callable $factory Receives this Container, returns the service.
	 */
	public function set( string $id, callable $factory ): void {
		$this->factories[ $id ] = $factory;
		unset( $this->instances[ $id ] );
	}

	/**
	 * Resolve a service, building it once and caching the instance.
	 *
	 * @param string $id Service id.
	 * @return mixed
	 * @throws RuntimeException When the id is not registered.
	 */
	public function get( string $id ): mixed {
		if ( array_key_exists( $id, $this->instances ) ) {
			return $this->instances[ $id ];
		}

		if ( ! isset( $this->factories[ $id ] ) ) {
			throw new RuntimeException( sprintf( 'Supplier Hub: service "%s" is not registered.', $id ) );
		}

		$this->instances[ $id ] = ( $this->factories[ $id ] )( $this );

		return $this->instances[ $id ];
	}

	/**
	 * Whether a service id has been registered.
	 */
	public function has( string $id ): bool {
		return isset( $this->factories[ $id ] );
	}
}
