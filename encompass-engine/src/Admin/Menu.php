<?php
/**
 * Top-level admin menu for the plugin.
 *
 * Gives Encompass Engine its own menu section (rather than living under the
 * generic Settings menu). The individual screens (SettingsPage, CacheToolsPage)
 * register themselves as submenus under PARENT_SLUG.
 *
 * @package EncompassEngine
 */

namespace EncompassEngine\Admin;

defined( 'ABSPATH' ) || exit;

class Menu {

	/** Shared parent slug used by all Encompass Engine submenus. */
	const PARENT_SLUG = 'encompass-engine';

	/**
	 * @return void
	 */
	public function register() {
		// Priority 9 so the parent exists before submenus (default priority 10).
		add_action( 'admin_menu', array( $this, 'add_parent' ), 9 );
	}

	/**
	 * @return void
	 */
	public function add_parent() {
		add_menu_page(
			__( 'Encompass Engine', 'encompass-engine' ),
			__( 'Encompass Engine', 'encompass-engine' ),
			'manage_options',
			self::PARENT_SLUG,
			'', // First submenu (Settings) provides the callback.
			'dashicons-admin-generic',
			56 // Just below WooCommerce.
		);
	}
}
