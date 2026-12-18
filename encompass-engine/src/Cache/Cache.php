<?php
/**
 * Cache facade / manager.
 *
 * Selects the active backend at runtime — the object cache when a persistent
 * one is installed (Redis/Memcached), otherwise the bounded DB table — and
 * exposes a small API the repositories (Phase 3) use, chiefly remember().
 *
 * Caching is applied HERE (around data fetches), deliberately not inside
 * Api\Client, so live-only calls (e.g. real-time stock) can simply skip the
 * cache, exactly as the theme's stock lookup bypassed its file cache.
 *
 * @package EncompassEngine
 */

namespace EncompassEngine\Cache;

defined( 'ABSPATH' ) || exit;

class Cache {

	/** Default TTL (12h) — matches the theme's previous cache lifetime. */
	const DEFAULT_TTL = 43200;

	/** How long a failure / empty answer is remembered (seconds). */
	const NEGATIVE_TTL = 45;

	/** Marker stored for a remembered failure. */
	const NEG_FLAG = '__ee_neg';

	/** Stampede lock: object-cache group, lifetime (s), and wait (steps x microseconds). */
	const LOCK_GROUP      = 'encompass_engine_lock';
	const LOCK_TTL        = 30;
	const LOCK_WAIT_STEPS = 25;
	const LOCK_WAIT_US    = 120000;

	/** @var ObjectCacheStore */
	private $object_store;

	/** @var TableStore */
	private $table_store;

	/** @var CacheInterface */
	private $active;

	public function __construct( ObjectCacheStore $object_store, TableStore $table_store ) {
		$this->object_store = $object_store;
		$this->table_store  = $table_store;
		$this->active       = $this->select_backend();
	}

	/**
	 * Resolve a value from cache, computing + storing it on a miss.
	 *
	 * @param string   $key      Logical key.
	 * @param callable $callback Produces the value on a miss.
	 * @param int      $ttl      TTL seconds (0 = default).
	 * @param string   $group    Logical group.
	 * @param bool     $ignore_negative When true, a remembered failure is NOT trusted: the
	 *                          lookup is tried again. Used for what a customer explicitly
	 *                          asked for (a product page), so a failed listing lookup a few
	 *                          seconds earlier can never turn into "product not found".
	 * @return mixed
	 */
	public function remember( $key, callable $callback, $ttl = 0, $group = 'default', $ignore_negative = false ) {
		$cached = $this->active->get( $key, $group );
		if ( null !== $cached && ! $this->is_negative( $cached ) ) {
			return $cached;
		}

		$guard = $this->failure_cache_enabled();

		// A recent failure/empty answer for this key: don't hit the API again until
		// the short negative TTL lapses (keeps a slow/erroring API from being
		// hammered on every request). Disabled with APK_PERF_FAILURE_CACHE=false.
		if ( null !== $cached && $guard && ! $ignore_negative ) {
			return array();
		}

		// Stampede guard (persistent object cache only): if another request is
		// already computing this key, wait briefly for its result instead of
		// firing the same API call in parallel.
		$lock_key = null;
		if ( $guard && $this->active instanceof ObjectCacheStore ) {
			$lock_key = 'lk:' . md5( $group . '|' . $key );
			if ( ! wp_cache_add( $lock_key, 1, self::LOCK_GROUP, self::LOCK_TTL ) ) {
				$waited = $this->wait_for( $key, $group );
				if ( null !== $waited ) {
					return $this->is_negative( $waited ) ? array() : $waited;
				}
				$lock_key = null; // lock is held elsewhere; compute without owning it.
			}
		}

		try {
			$value = $callback();
		} finally {
			if ( null !== $lock_key ) {
				wp_cache_delete( $lock_key, self::LOCK_GROUP );
			}
		}

		if ( null !== $value && array() !== $value ) {
			$this->active->set( $key, $value, $ttl > 0 ? $ttl : self::DEFAULT_TTL, $group );
		} elseif ( $guard ) {
			// Remember the failure/empty answer briefly instead of pinning it for
			// the full TTL (so a transient failure heals quickly) or not at all.
			$this->active->set( $key, array( self::NEG_FLAG => 1 ), self::NEGATIVE_TTL, $group );
		}

		return $value;
	}

	/**
	 * Failure/empty-answer caching + stampede guard. ON by default; define
	 * APK_PERF_FAILURE_CACHE as false in wp-config.php to restore the old behaviour.
	 *
	 * @return bool
	 */
	private function failure_cache_enabled() {
		return ! defined( 'APK_PERF_FAILURE_CACHE' ) || (bool) APK_PERF_FAILURE_CACHE;
	}

	/**
	 * Is this stored value the short-lived "failure" marker?
	 *
	 * @param mixed $value Stored value.
	 * @return bool
	 */
	private function is_negative( $value ) {
		return is_array( $value ) && 1 === count( $value ) && isset( $value[ self::NEG_FLAG ] );
	}

	/**
	 * Poll the cache for a value another request is computing (max ~3s).
	 *
	 * @param string $key   Logical key.
	 * @param string $group Logical group.
	 * @return mixed|null Value (possibly the negative marker) or null if still absent.
	 */
	private function wait_for( $key, $group ) {
		for ( $i = 0; $i < self::LOCK_WAIT_STEPS; $i++ ) {
			usleep( self::LOCK_WAIT_US );
			$v = $this->active->get( $key, $group );
			if ( null !== $v ) {
				return $v;
			}
		}
		return null;
	}

	public function get( $key, $group = 'default' ) {
		return $this->active->get( $key, $group );
	}

	public function set( $key, $value, $ttl = 0, $group = 'default' ) {
		return $this->active->set( $key, $value, $ttl > 0 ? $ttl : self::DEFAULT_TTL, $group );
	}

	public function delete( $key, $group = 'default' ) {
		return $this->active->delete( $key, $group );
	}

	/**
	 * Flush one group (or all if $group is null) across BOTH stores, so
	 * switching backends or leftover table rows never serve stale data.
	 *
	 * @param string|null $group Group to flush, or null for everything.
	 * @return void
	 */
	public function flush( $group = null ) {
		if ( null === $group ) {
			$this->object_store->flush_all();
			$this->table_store->flush_all();
			return;
		}
		$this->object_store->flush_group( $group );
		$this->table_store->flush_group( $group );
	}

	/**
	 * The active backend (for repositories that want direct access).
	 *
	 * @return CacheInterface
	 */
	public function active() {
		return $this->active;
	}

	/**
	 * Stats for the active backend plus the table (which may still hold rows
	 * even when the object cache is active).
	 *
	 * @return array
	 */
	public function stats() {
		return array(
			'active'       => $this->active->stats(),
			'table'        => $this->table_store->stats(),
			'using_object' => $this->active instanceof ObjectCacheStore,
		);
	}

	/**
	 * Choose object cache when a persistent one is present; else the table.
	 *
	 * @return CacheInterface
	 */
	private function select_backend() {
		$use_object = function_exists( 'wp_using_ext_object_cache' ) && wp_using_ext_object_cache();

		/**
		 * Filter the cache backend choice.
		 *
		 * @param bool $use_object Whether to use the object cache.
		 */
		$use_object = (bool) apply_filters( 'encompass_engine_use_object_cache', $use_object );

		return $use_object ? $this->object_store : $this->table_store;
	}
}
