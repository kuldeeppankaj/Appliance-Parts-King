<?php

declare( strict_types=1 );

namespace SupplierHub\Support;

use SupplierHub\Orders\OrderStatusCron;

/**
 * Runs on plugin deactivation.
 *
 * Settings and order meta are intentionally preserved; full cleanup lives in
 * uninstall.php. Scheduled tasks are cleared here so no orphan cron remains.
 */
final class Deactivator {

	public static function deactivate(): void {
		// Clear the recurring mSupply status-poll cron (Module 6.5).
		OrderStatusCron::clearSchedule();
	}
}
