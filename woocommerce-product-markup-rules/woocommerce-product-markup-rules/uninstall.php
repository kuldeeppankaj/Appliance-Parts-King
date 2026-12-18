<?php
/**
 * Uninstall routine.
 *
 * Removes the plugin's stored option when it is deleted from the
 * WordPress admin. Runs only via the official uninstall mechanism.
 *
 * @package WC_Product_Markup_Rules
 */

// Bail if not called by WordPress during uninstall.
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'markup_rules' );
