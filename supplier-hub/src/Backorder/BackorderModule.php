<?php

declare( strict_types=1 );

namespace SupplierHub\Backorder;

/**
 * Backorder module entry point — isolated and default-OFF.
 *
 * With both supplier switches off (the default) only the admin settings page is
 * registered; no cart, status, notice or Zoho hook exists, so the store behaves
 * exactly as it did before the module was added. Switches take effect on the next
 * request.
 */
final class BackorderModule {

	public function register(): void {
		if ( is_admin() ) {
			( new BackorderSettingsPage() )->register();
		}

		if ( ! BackorderConfig::anyEnabled() ) {
			return;
		}

		( new BackorderCart() )->register();
		( new BackorderNotices() )->register();
		( new BackorderStatus() )->register();
		( new BackorderZoho() )->register();
	}
}
