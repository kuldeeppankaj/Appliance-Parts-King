<?php
/**
 * Deactivation routine.
 *
 * Unschedules the cache GC event and flushes rewrite rules. Intentionally does
 * NOT drop data (cache table, options) — that belongs in uninstall.php so a
 * temporary deactivation is non-destructive.
 *
 * @package EncompassEngine
 */

namespace EncompassEngine\Support;

use EncompassEngine\Order\StatusSync;
use EncompassEngine\Plugin;

defined( 'ABSPATH' ) || exit;

class Deactivator {

	/**
	 * @return void
	 */
	public static function deactivate() {
		$timestamp = wp_next_scheduled( Plugin::CACHE_GC_HOOK );
		if ( $timestamp ) {
			wp_unschedule_event( $timestamp, Plugin::CACHE_GC_HOOK );
		}
		wp_clear_scheduled_hook( Plugin::CACHE_GC_HOOK );

		// Order status sync (Action Scheduler or WP-Cron fallback).
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( StatusSync::HOOK, array(), StatusSync::GROUP );
		}
		wp_clear_scheduled_hook( StatusSync::HOOK );

		flush_rewrite_rules();
	}
}
