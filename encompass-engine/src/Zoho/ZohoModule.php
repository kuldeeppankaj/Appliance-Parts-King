<?php
/**
 * Zoho CRM syncing module.
 *
 * Brings the theme's Zoho integration into the plugin WITHOUT changing its
 * behaviour. The original class is bundled verbatim (class-zoho-sync.php, the
 * global `Zoho_Syncing_Order_Contact`); this module reproduces the trigger
 * wiring that previously lived in the theme's functions.php (the seven user
 * hooks) and appliance-custom-functions.php (the two order hooks). The class's
 * own constructor still registers its REST routes and the thankyou handler.
 *
 * Gated OFF by default. While the theme's Zoho is still active, leaving this off
 * means (a) no duplicate CRM writes and (b) no fatal class redeclare — we only
 * require the bundled class when enabled and not already defined. At cutover:
 * enable this, then remove the theme's Zoho file + bindings.
 *
 * @package EncompassEngine
 */

namespace EncompassEngine\Zoho;

use EncompassEngine\Config\Settings;

defined( 'ABSPATH' ) || exit;

class ZohoModule {

	/** @var Settings */
	private $settings;

	/** @var \Zoho_Syncing_Order_Contact|null */
	private $sync = null;

	public function __construct( Settings $settings ) {
		$this->settings = $settings;
	}

	/**
	 * @return void
	 */
	public function register() {
		if ( ! $this->settings->zoho_enabled() ) {
			return;
		}

		// Guard against a redeclare if the theme still defines the class.
		if ( ! class_exists( '\Zoho_Syncing_Order_Contact' ) ) {
			require_once __DIR__ . '/class-zoho-sync.php';
		}

		// One shared instance (its constructor registers REST routes +
		// woocommerce_thankyou → createSalesOrder).
		$this->sync = new \Zoho_Syncing_Order_Contact();

		// Contact sync — the seven triggers formerly in functions.php.
		$contact_hooks = array(
			'user_register',
			'profile_update',
			'edit_user_profile_update',
			'personal_options_update',
			'woocommerce_created_customer',
			'woocommerce_save_account_details',
			'woocommerce_checkout_update_user_meta',
		);
		foreach ( $contact_hooks as $hook ) {
			add_action( $hook, array( $this, 'sync_contact' ) );
		}

		// Sales-order sync — the two triggers formerly in appliance-custom-functions.php.
		add_action( 'woocommerce_new_order', array( $this, 'sync_order' ) );
		add_action( 'woocommerce_order_status_changed', array( $this, 'sync_order' ) );
	}

	/**
	 * @param int $user_id User id.
	 * @return void
	 */
	public function sync_contact( $user_id ) {
		if ( $this->sync && $user_id ) {
			$this->sync->create_contact( $user_id );
		}
	}

	/**
	 * @param int $order_id Order id.
	 * @return void
	 */
	public function sync_order( $order_id ) {
		if ( $this->sync && $order_id ) {
			$this->sync->createSalesOrder( $order_id );
		}
	}
}
