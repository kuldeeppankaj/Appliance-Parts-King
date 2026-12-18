<?php

declare( strict_types=1 );

namespace SupplierHub\Support;

/**
 * Runs on plugin activation.
 *
 * Phase 0: seed default settings (without clobbering existing ones) and
 * stamp the version. No custom tables yet.
 */
final class Activator {

	public static function activate(): void {
		if ( false === get_option( Settings::OPTION_KEY, false ) ) {
			update_option( Settings::OPTION_KEY, Settings::defaults(), false );
		}

		update_option( 'supplier_hub_version', SUPPLIER_HUB_VERSION, false );
	}
}
