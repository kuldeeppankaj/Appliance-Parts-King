<?php
/**
 * Activation routine.
 *
 * Runs once when the plugin is activated: provisions the bounded cache table,
 * schedules the cache GC event, and flushes rewrite rules (so the custom
 * Encompass URL patterns added in Phase 4 take effect).
 *
 * @package EncompassEngine
 */

namespace EncompassEngine\Support;

use EncompassEngine\Plugin;

defined( 'ABSPATH' ) || exit;

class Activator {

	/**
	 * @return void
	 */
	public static function activate() {
		// 1. Cache table (fallback store for the cache layer).
		Schema::create();

		// 2. Daily GC for expired cache rows. Action Scheduler will take over
		//    in Phase 2 if available; WP-Cron is a safe default here.
		if ( ! wp_next_scheduled( Plugin::CACHE_GC_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', Plugin::CACHE_GC_HOOK );
		}

		// 3. Rewrite rules registered by later phases need a flush. Rules are
		//    registered on `init`; flushing here picks up whatever is present.
		flush_rewrite_rules();
	}
}
