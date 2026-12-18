<?php
/**
 * Object-cache backend (Redis / Memcached via WP's wp_cache_* API).
 *
 * This is the preferred tier when a persistent object cache is installed:
 * payloads stay entirely off disk/DB and eviction (LRU + TTL) is handled by the
 * cache server. The disk-filling JSON folder in the theme is replaced outright.
 *
 * Group invalidation: the WP object cache has no native "flush this group",
 * so we use the standard *version-stamping* trick — a per-group integer that we
 * fold into each key. Bumping the version orphans all old keys at once (they
 * expire naturally), giving O(1) group flush without scanning.
 *
 * @package EncompassEngine
 */

namespace EncompassEngine\Cache;

defined( 'ABSPATH' ) || exit;

class ObjectCacheStore implements CacheInterface {

	/** Single WP object-cache group that namespaces everything we store. */
	const WP_GROUP = 'encompass_engine';

	/** Key holding the global version (for flush_all). */
	const GLOBAL_VERSION_KEY = '__ee_global_version__';

	public function get( $key, $group = 'default' ) {
		$found = false;
		$value = wp_cache_get( $this->effective_key( $key, $group ), self::WP_GROUP, false, $found );
		return $found ? $value : null;
	}

	public function set( $key, $value, $ttl, $group = 'default' ) {
		return (bool) wp_cache_set( $this->effective_key( $key, $group ), $value, self::WP_GROUP, max( 0, (int) $ttl ) );
	}

	public function delete( $key, $group = 'default' ) {
		return (bool) wp_cache_delete( $this->effective_key( $key, $group ), self::WP_GROUP );
	}

	public function flush_group( $group ) {
		$this->bump_version( $this->group_version_key( $group ) );
		return true;
	}

	public function flush_all() {
		$this->bump_version( self::GLOBAL_VERSION_KEY );
		return true;
	}

	public function stats() {
		return array(
			'backend'    => 'object_cache',
			'persistent' => function_exists( 'wp_using_ext_object_cache' ) ? wp_using_ext_object_cache() : false,
			'note'       => __( 'Managed by the object cache server (Redis/Memcached); size not introspected here.', 'encompass-engine' ),
		);
	}

	/**
	 * Build the real cache key: global-version : group-version : group : md5(key).
	 *
	 * @param string $key   Logical key.
	 * @param string $group Logical group.
	 * @return string
	 */
	private function effective_key( $key, $group ) {
		$gv = $this->version( self::GLOBAL_VERSION_KEY );
		$pv = $this->version( $this->group_version_key( $group ) );
		return sprintf( '%d:%d:%s:%s', $gv, $pv, $group, md5( (string) $key ) );
	}

	private function group_version_key( $group ) {
		return '__ee_ver__' . $group;
	}

	private function version( $version_key ) {
		$found = false;
		$v     = wp_cache_get( $version_key, self::WP_GROUP, false, $found );
		if ( ! $found ) {
			$v = 1;
			wp_cache_set( $version_key, $v, self::WP_GROUP, 0 );
		}
		return (int) $v;
	}

	private function bump_version( $version_key ) {
		$current = $this->version( $version_key );
		wp_cache_set( $version_key, $current + 1, self::WP_GROUP, 0 );
	}
}
