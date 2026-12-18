<?php
/**
 * Contract for a cache backend.
 *
 * Two implementations exist: ObjectCacheStore (Redis/Memcached via the WP
 * object cache) and TableStore (a single bounded DB table). The Cache manager
 * picks between them at runtime.
 *
 * Convention: get() returns null on a miss. Callers therefore must not cache a
 * literal null value (our payloads are always arrays/objects, so this is fine).
 *
 * @package EncompassEngine
 */

namespace EncompassEngine\Cache;

defined( 'ABSPATH' ) || exit;

interface CacheInterface {

	/**
	 * @param string $key   Logical cache key.
	 * @param string $group Logical group (namespace).
	 * @return mixed|null Cached value, or null on miss.
	 */
	public function get( $key, $group = 'default' );

	/**
	 * @param string $key   Logical cache key.
	 * @param mixed  $value Serializable value.
	 * @param int    $ttl   Seconds until expiry (0 = backend default / no expiry).
	 * @param string $group Logical group.
	 * @return bool
	 */
	public function set( $key, $value, $ttl, $group = 'default' );

	/**
	 * @param string $key   Logical cache key.
	 * @param string $group Logical group.
	 * @return bool
	 */
	public function delete( $key, $group = 'default' );

	/**
	 * Invalidate an entire group.
	 *
	 * @param string $group Logical group.
	 * @return bool
	 */
	public function flush_group( $group );

	/**
	 * Invalidate everything owned by this plugin.
	 *
	 * @return bool
	 */
	public function flush_all();

	/**
	 * Human-friendly backend stats for the admin screen.
	 *
	 * @return array<string, mixed>
	 */
	public function stats();
}
