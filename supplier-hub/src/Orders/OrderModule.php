<?php

declare( strict_types=1 );

namespace SupplierHub\Orders;

use SupplierHub\Contracts\Dto\ProductRef;
use SupplierHub\Contracts\SupplierKey;
use SupplierHub\Flag\SupplierFlag;
use SupplierHub\Inventory\InventoryAggregator;
use SupplierHub\Location\Coordinates;
use SupplierHub\Location\GeocodingService;
use SupplierHub\Location\LocationStore;
use SupplierHub\Location\WarehouseLocator;
use SupplierHub\Support\Logger;
use SupplierHub\Support\Settings;

/**
 * Module 6 — order-submission coordination (Strategy A: Hub orchestrates,
 * plugins execute).
 *
 * Responsibilities:
 *  1. Register the OrderScoper so mSupply's submitter only sees mSupply lines.
 *  2. Stamp the nearest-in-stock mSupply warehouse number onto each mSupply
 *     order line (`_msce_warehouse_number`) BEFORE submission, so mSupply ships
 *     from the warehouse nearest the customer's billing address. Falls back to
 *     0 (mSupply auto-picks) when no nearby warehouse has stock or location is
 *     unknown. (mSupply itself retries with 0 if it rejects our chosen number —
 *     that behaviour is being added in the submission-status phase.)
 *
 * Encompass needs no warehouse stamping (its API has no warehouse field; it
 * auto-routes from the ship-to address).
 *
 * The actual API submission stays in each supplier plugin (already built +
 * proven). This module only prepares + scopes.
 */
final class OrderModule {

	public function __construct(
		private readonly OrderScoper $scoper,
		private readonly LocationStore $location,
		private readonly GeocodingService $geocoder,
		private readonly WarehouseLocator $locator,
		private readonly InventoryAggregator $inventory,
		private readonly Settings $settings,
		private readonly Logger $logger,
	) {}

	public function register(): void {
		// Always scope mSupply submission to its own lines (safe regardless of
		// the location feature).
		$this->scoper->register();

		// Ensure mSupply's order-submission log table exists. The mSupply plugin
		// marks `order_logs` as DEPRECATED (never created on activation), yet its
		// OrderSubmissionLogger still writes to it every step — producing a
		// "table doesn't exist" DB error on each checkout and an empty STEP
		// HISTORY. We create it once (idempotent) without touching the plugin, so
		// the per-order purchaseorder log fills correctly.
		add_action( 'init', array( $this, 'ensureMsupplyOrderLogTable' ), 4 );

		// Encompass-first phase: temporarily prevent mSupply from submitting so
		// we can perfect the Encompass flow in isolation. Toggle off via the
		// 'msupply_orders_enabled' setting (default true). When false, we remove
		// mSupply's own submission hooks at boot.
		if ( ! $this->settings->msupply_orders_enabled() ) {
			add_action( 'init', array( $this, 'suppressMsupplySubmission' ), 5 );
		}

		// NOTE: We deliberately do NOT touch the mSupply line warehouse number.
		// A verified working order (#1831816) sent the warehouse mSupply's own
		// CheckoutValidator stamped (e.g. "201") and succeeded. Earlier attempts to
		// override it to blank or "0" caused HTTP 500. So we leave mSupply's own
		// stamp intact and let its native flow submit exactly what worked before.

		// mSupply requires a shipping-method id (UPS/FedEx). We choose it at code
		// level (no customer carrier dropdown) by injecting a default into the
		// field mSupply reads, BEFORE its pre_validate (prio 10) runs. Only when
		// mSupply submission is on.
		if ( $this->settings->msupply_orders_enabled() ) {
			add_action( 'woocommerce_checkout_process', array( $this, 'injectMsupplyShippingMethod' ), 1 );

			// Skip mSupply's checkout pre-validation on a cart with NO mSupply line
			// (e.g. an Encompass-only order). mSupply's pre_validate() otherwise
			// aborts checkout with "No system-eligible items in cart." because it
			// finds nothing to reserve. We remove ONLY its pre_validate callback for
			// this request, at prio 9 (before mSupply's prio 10), and only when the
			// cart truly has no mSupply line — mixed/mSupply carts run it normally.
			add_action( 'woocommerce_checkout_process', array( $this, 'skipMsupplyPreValidateIfNoMsupplyLine' ), 9 );
		}

		// Relabel the checkout "Submitting your order…" loader to neutral,
		// supplier-agnostic wording (the overlay markup comes from the mSupply
		// plugin; we only rewrite its visible text). Late footer priority so the
		// overlay exists in the DOM.
		add_action( 'wp_footer', array( $this, 'relabelCheckoutLoader' ), 100 );

		// Order-edit screen: hide mSupply's internal STOCK-qty meta
		// (_msce_supplier_qty) from the order line — it's warehouse stock, not the
		// ordered quantity (which WooCommerce already shows in the Qty column).
		add_filter( 'woocommerce_hidden_order_itemmeta', array( $this, 'hideStockQtyMeta' ) );

		// Correct the mSupply shipping "carrier" meta to a valid shippingMethodName.
		// mSupply's submit_purchase_order() sends the order's _msce_shipping_carrier
		// meta as the purchaseorder `shippingMethod` string — but that meta holds the
		// bare CARRIER (e.g. "FEDEX"), while the endpoint requires the METHOD NAME
		// (e.g. "FEDEX-GND"). "UPS" worked only by coincidence (its carrier == its
		// name). When a customer picks FedEx Ground, "FEDEX" is sent and mSupply
		// 500s. We overwrite the carrier meta with the correct shippingMethodName
		// for the chosen method id, at prio 36 (after CheckoutShipping saves it @… on
		// create_order, before mSupply's later submit hooks). No plugin edit.
		if ( $this->settings->msupply_orders_enabled() ) {
			add_action( 'woocommerce_checkout_create_order', array( $this, 'fixMsupplyShippingMethodName' ), 36, 2 );
		}

		// Build the Encompass cart summary the Encompass OrderCreator consumes.
		// Since the Hub owns the cart (Encompass's own WooBridge is disabled via
		// cart_enabled=off), the summary the order layer reads is never built —
		// so no Encompass order submits. We build it here from the Hub's cart
		// lines, into BOTH the session key + order meta OrderCreator reads.
		// Priority 35: after supplier flags are stamped, before Encompass's
		// handler on woocommerce_checkout_order_processed (priority 10, a later
		// hook).
		add_action( 'woocommerce_checkout_create_order', array( $this, 'buildEncompassSummary' ), 35, 2 );

		// NOTE: Each supplier submits on its own native hook — Encompass on
		// woocommerce_checkout_order_processed (@10), mSupply on
		// woocommerce_order_status_processing / payment_complete (@20). In a mixed
		// order both run independently, each scoped to its own lines (OrderScoper),
		// so the two never touch each other's parts. We do NOT reorder them: the
		// mixed-order 500 was caused solely by a bad shippingMethod string ("FEDEX"),
		// now fixed to "UPS" — not by submission order. Leaving each on its native
		// hook also avoids re-attaching Encompass to two hooks (which risked a
		// duplicate createOrder call).
	}

	/**
	 * Temporarily disable the ENTIRE mSupply order/checkout flow (Encompass-first
	 * phase) — not just submission, but also its checkout pre-validation, the
	 * "Submitting your order…" JS overlay, and the address banner. Otherwise, on
	 * an Encompass-only cart, mSupply's pre_validate() blocks checkout with
	 * "No system-eligible items in cart." and its overlay hangs.
	 *
	 * We remove EVERY callback whose object is the mSupply OrderSubmitter, across
	 * all hooks, so we don't hard-couple to specific method names.
	 */
	public function suppressMsupplySubmission(): void {
		global $wp_filter;
		if ( empty( $wp_filter ) || ! is_array( $wp_filter ) ) {
			return;
		}

		$removed = 0;
		foreach ( $wp_filter as $hook => $registry ) {
			if ( empty( $registry->callbacks ) ) {
				continue;
			}
			foreach ( $registry->callbacks as $prio => $callbacks ) {
				foreach ( $callbacks as $cb ) {
					$fn = $cb['function'] ?? null;
					if ( is_array( $fn ) && isset( $fn[0] ) && is_object( $fn[0] )
						&& false !== strpos( get_class( $fn[0] ), 'OrderSubmitter' )
						&& false !== stripos( get_class( $fn[0] ), 'MSCE' ) // mSupply namespace guard.
					) {
						remove_action( (string) $hook, $fn, (int) $prio );
						++$removed;
					}
				}
			}
		}

		if ( $removed > 0 ) {
			$this->logger->info( 'mSupply checkout flow fully suppressed (Encompass-first phase).', array( 'callbacks_removed' => $removed ) );
		}
	}

	/**
	 * Rewrite the checkout loader's text to neutral, supplier-agnostic wording.
	 * The overlay + its steps are rendered by the mSupply plugin ("Reserving your
	 * cart in our system", etc.); since the storefront is unified across both
	 * suppliers, we relabel the visible text via JS (no plugin edit).
	 */
	public function relabelCheckoutLoader(): void {
		if ( ! function_exists( 'is_checkout' ) || ! is_checkout() ) {
			return;
		}
		?>
		<script>
		( function () {
			function relabel() {
				var ov = document.getElementById( 'msce-checkout-overlay' );
				if ( ! ov ) { return false; }
				var t = document.getElementById( 'msce-checkout-overlay-title' );
				if ( t ) { t.textContent = 'Placing your order…'; }
				var s = document.getElementById( 'msce-checkout-overlay-step' );
				if ( s ) { s.textContent = 'Processing with our suppliers'; }
				var map = {
					cartorder:       'Reserving your items',
					cartstatus:      'Confirming pricing & delivery',
					validateaddress: 'Validating delivery address',
					payment:         'Processing payment'
				};
				var subs = ov.querySelectorAll( '#msce-checkout-overlay-substeps li[data-step]' );
				Array.prototype.forEach.call( subs, function ( li ) {
					var k = li.getAttribute( 'data-step' );
					if ( map[ k ] ) {
						var icon = li.querySelector( '.step-icon' );
						li.textContent = '';
						if ( icon ) { li.appendChild( icon ); }
						li.appendChild( document.createTextNode( ' ' + map[ k ] ) );
					}
				} );
				return true;
			}
			if ( ! relabel() ) {
				// Overlay may be injected later; retry briefly.
				var n = 0, iv = setInterval( function () {
					if ( relabel() || ++n > 20 ) { clearInterval( iv ); }
				}, 300 );
			}
		} )();
		</script>
		<?php
	}

	/**
	 * Hide mSupply's internal stock-qty meta from the admin order-line display.
	 * (The ordered quantity is shown by WooCommerce in the Qty column.)
	 *
	 * @param string[] $hidden
	 * @return string[]
	 */
	public function hideStockQtyMeta( $hidden ) {
		$hidden   = is_array( $hidden ) ? $hidden : array();
		$hidden[] = '_msce_supplier_qty';
		return $hidden;
	}

	/** The field mSupply reads for the selected shipping-method id. */
	private const MS_SHIPPING_FIELD = 'msce_shipping_method';

	/**
	 * Fixed shipping methods seeded by the Hub (temporary — until the merchant
	 * syncs/configures real methods in the mSupply admin). Two carriers only:
	 * UPS (id 1) and FedEx (id 2). FedEx is the code-level default.
	 *
	 * mSupply's collect_selected_shipping() resolves the chosen method by reading
	 * the row from the shipping_methods DB table (get_by_method_id), so injecting
	 * just a POST id is not enough — the rows must exist. We seed them once.
	 *
	 * @var array<int,array{carrier:string,service_name:string,service_code:string}>
	 */
	// carrier is the exact `shippingMethod` STRING sent to mSupply's purchaseorder
	// endpoint. A verified working system order (#1831816) used the plain string
	// "UPS" — that is the value mSupply accepts. (Bare "FEDEX" was rejected with
	// HTTP 500 in testing, so UPS is the safe default; FedEx kept as a secondary.)
	private const MS_SEED_METHODS = array(
		1 => array( 'carrier' => 'UPS',   'service_name' => 'UPS Ground',   'service_code' => '03' ),
		2 => array( 'carrier' => 'FEDEX', 'service_name' => 'FedEx Ground', 'service_code' => '20' ),
	);

	/** Code-level default carrier id: UPS (id 1) — its "UPS RESID" string is the verified working value. */
	private const MS_DEFAULT_METHOD_ID = 1;

	/**
	 * Inject a default mSupply shipping-method id into the checkout POST when one
	 * isn't already set, so mSupply's pre_validate doesn't fail with "Please
	 * choose a shipping method." Chosen at code level (mSupply supports UPS/FedEx
	 * only): the configured default id, else the first enabled UPS/FedEx method.
	 *
	 * Only runs when the cart actually has an mSupply line.
	 */
	public function injectMsupplyShippingMethod(): void {
		$debug = static function ( string $msg ): void {
			if ( defined( 'SUPPLIER_HUB_DEBUG_ORDERS' ) && SUPPLIER_HUB_DEBUG_ORDERS && function_exists( 'error_log' ) ) {
				error_log( '[shub-order] injectMsupplyShippingMethod: ' . $msg );
			}
		};

		// Already chosen? leave it.
		if ( ! empty( $_POST[ self::MS_SHIPPING_FIELD ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			$debug( 'already set to ' . (string) $_POST[ self::MS_SHIPPING_FIELD ] ); // phpcs:ignore WordPress.Security.NonceVerification
			return;
		}
		if ( ! $this->cartHasMsupplyLine() ) {
			$debug( 'no mSupply-flagged line in cart -> NOT injecting (mSupply pre_validate will see no eligible items)' );
			return;
		}
		if ( ! class_exists( '\MSCE\Orders\ShippingMethodsManager' ) ) {
			$debug( 'ShippingMethodsManager class missing -> cannot resolve id' );
			return;
		}

		// Ensure the two fixed methods (UPS/FedEx) exist so mSupply can resolve
		// the chosen carrier from its DB table. No-op once seeded.
		$seeded = $this->ensureSeedShippingMethods();
		$debug( 'ensureSeedShippingMethods -> ' . ( $seeded ? 'ensured' : 'skipped/failed' ) );

		$id = $this->resolveMsupplyShippingId();
		$debug( 'resolved shipping id = ' . $id );
		if ( $id > 0 ) {
			$_POST[ self::MS_SHIPPING_FIELD ] = (string) $id;
			$debug( 'injected ' . self::MS_SHIPPING_FIELD . ' = ' . $id );
		} else {
			$debug( 'id <= 0 -> NOT injected (mSupply will bail on shipping method id 0)' );
		}
	}

	/** Order meta key mSupply reads for the purchaseorder `shippingMethod` string. */
	private const MS_CARRIER_META = '_msce_shipping_carrier';

	/**
	 * Official mSupply method_id → shippingMethodName (the value the purchaseorder
	 * endpoint requires as `shippingMethod`). Source: mSupply shippingMethods list.
	 *
	 * @var array<int,string>
	 */
	private const MS_METHOD_NAMES = array(
		1   => 'UPS RESID',
		2   => 'UPS RED',
		3   => 'UPS BLUE',
		4   => 'WILL CALL',
		5   => 'UPS SAVER',
		15  => 'UPS',
		16  => 'FEDEX-PRI',
		17  => 'FEDEX-STD',
		18  => 'FEDEX-2DY',
		19  => 'FEDEX-RES',
		20  => 'FEDEX-GND',
		26  => 'FEDEX SMARTPOST',
		33  => 'MAIL',
		34  => 'PRIORITY MAIL',
		48  => 'LTL',
		106 => 'FEDEX-EAM',
		107 => 'FEDEX-SAT',
	);

	/**
	 * Overwrite the order's mSupply shipping-carrier meta with the correct
	 * shippingMethodName for the selected method id.
	 *
	 * mSupply's submit_purchase_order() sends `_msce_shipping_carrier` as the
	 * purchaseorder `shippingMethod`, but that meta holds the bare carrier
	 * ("FEDEX"), which the endpoint rejects (HTTP 500). The endpoint wants the
	 * method NAME ("FEDEX-GND"). We map the chosen method id → name and store it in
	 * that meta so the value sent is always valid, regardless of which carrier the
	 * customer picked at checkout.
	 *
	 * @param \WC_Order $order
	 * @param array     $data
	 */
	public function fixMsupplyShippingMethodName( $order, $data = array() ): void {
		if ( ! $order instanceof \WC_Order ) {
			return;
		}

		// Chosen method id: the checkout POST field mSupply reads.
		$method_id = 0;
		if ( isset( $_POST[ self::MS_SHIPPING_FIELD ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			$method_id = (int) $_POST[ self::MS_SHIPPING_FIELD ]; // phpcs:ignore WordPress.Security.NonceVerification
		}
		// Fall back to the method-id meta CheckoutShipping stamps, if present.
		if ( $method_id <= 0 ) {
			$method_id = (int) $order->get_meta( '_msce_shipping_method_id' );
		}

		$name = self::MS_METHOD_NAMES[ $method_id ] ?? '';

		// If we don't recognise the id, fall back to the known-good default "UPS"
		// rather than let a bare carrier like "FEDEX" reach the endpoint.
		if ( '' === $name ) {
			$name = 'UPS';
		}

		$order->update_meta_data( self::MS_CARRIER_META, $name );

		if ( defined( 'SUPPLIER_HUB_DEBUG_ORDERS' ) && SUPPLIER_HUB_DEBUG_ORDERS && function_exists( 'error_log' ) ) {
			error_log( sprintf( '[shub-order] fixMsupplyShippingMethodName: method_id=%d -> shippingMethod="%s"', $method_id, $name ) );
		}
	}

	/**
	 * On a cart with no mSupply line, remove mSupply's pre_validate() callback for
	 * THIS checkout request so it doesn't abort with "No system-eligible items in
	 * cart." (An Encompass-only order has nothing for mSupply to reserve.)
	 *
	 * We target only the pre_validate callback on woocommerce_checkout_process and
	 * only when the cart genuinely has no mSupply line — mixed and mSupply-only
	 * carts keep the full mSupply flow. No plugin modification.
	 */
	public function skipMsupplyPreValidateIfNoMsupplyLine(): void {
		if ( $this->cartHasMsupplyLine() ) {
			return; // mSupply (or mixed) cart — let mSupply pre_validate run.
		}

		global $wp_filter;
		if ( empty( $wp_filter['woocommerce_checkout_process'] ) ) {
			return;
		}

		$removed = 0;
		foreach ( $wp_filter['woocommerce_checkout_process']->callbacks as $prio => $callbacks ) {
			foreach ( $callbacks as $cb ) {
				$fn = $cb['function'] ?? null;
				if ( is_array( $fn ) && isset( $fn[0] ) && is_object( $fn[0] )
					&& false !== strpos( get_class( $fn[0] ), 'OrderSubmitter' )
					&& false !== stripos( get_class( $fn[0] ), 'MSCE' )
					&& 'pre_validate' === ( $fn[1] ?? '' )
				) {
					remove_action( 'woocommerce_checkout_process', $fn, (int) $prio );
					++$removed;
				}
			}
		}

		if ( defined( 'SUPPLIER_HUB_DEBUG_ORDERS' ) && SUPPLIER_HUB_DEBUG_ORDERS && function_exists( 'error_log' ) ) {
			error_log( '[shub-order] skipMsupplyPreValidateIfNoMsupplyLine: Encompass-only cart -> removed mSupply pre_validate (' . $removed . ')' );
		}
	}

	/**
	 * Ensure the two fixed mSupply shipping methods (UPS id 1, FedEx id 2) exist
	 * and are enabled in mSupply's shipping_methods table. Idempotent: uses an
	 * INSERT ... ON DUPLICATE KEY UPDATE keyed on the unique method_id, so calling
	 * it every checkout is safe and cheap. Temporary until the merchant syncs real
	 * methods from the mSupply admin (this only fills the gap, and re-enables the
	 * two rows if they were toggled off).
	 *
	 * @return bool True when the table exists and the rows were ensured.
	 */
	/**
	 * Create mSupply's `order_logs` table if missing, matching the columns its
	 * OrderSubmissionLogger writes (log() / attach_wc_order() / for_order()).
	 *
	 * The mSupply plugin lists this table under DEPRECATED_TABLES so it is never
	 * created, yet the logger unconditionally writes to it — causing a DB error
	 * per step and an empty per-order step history. We create it here (idempotent
	 * CREATE TABLE IF NOT EXISTS) with no plugin change. Runs once at init prio 4,
	 * before the mSupply submitter's hooks (checkout is later in the request).
	 */
	public function ensureMsupplyOrderLogTable(): void {
		if ( ! class_exists( '\MSCE\Database\Schema' ) || ! isset( $GLOBALS['wpdb'] ) ) {
			return;
		}

		// Once the table is confirmed, remember it so this init hook stops running
		// SHOW TABLES on every request. Delete the option `shub_ms_order_logs_ok` to
		// force a re-check; define APK_PERF_REQUEST_QUERIES as false to restore the
		// old every-request check.
		$once = ! defined( 'APK_PERF_REQUEST_QUERIES' ) || (bool) APK_PERF_REQUEST_QUERIES;
		if ( $once && '1' === (string) get_option( 'shub_ms_order_logs_ok' ) ) {
			return;
		}

		global $wpdb;
		$table = \MSCE\Database\Schema::table_name( 'order_logs' );

		// Already present? nothing to do.
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table ) {
			if ( $once ) {
				update_option( 'shub_ms_order_logs_ok', '1', true );
			}
			return;
		}

		$collate = method_exists( $wpdb, 'get_charset_collate' ) ? $wpdb->get_charset_collate() : '';

		// Columns mirror OrderSubmissionLogger::log()'s insert array.
		$sql = "CREATE TABLE IF NOT EXISTS {$table} (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			wc_order_id BIGINT(20) UNSIGNED NULL,
			session_key VARCHAR(64) NULL,
			customer_id BIGINT(20) UNSIGNED NULL,
			step VARCHAR(32) NOT NULL DEFAULT '',
			status VARCHAR(20) NOT NULL DEFAULT '',
			msupply_cart_id BIGINT(20) UNSIGNED NULL,
			msupply_order_number VARCHAR(64) NULL,
			transaction_id VARCHAR(64) NULL,
			request_payload LONGTEXT NULL,
			response_payload LONGTEXT NULL,
			error_message VARCHAR(1000) NULL,
			duration_ms INT(11) NULL,
			created_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			KEY idx_wc_order (wc_order_id),
			KEY idx_session (session_key)
		) {$collate};";

		if ( ! function_exists( 'dbDelta' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}
		dbDelta( $sql );

		if ( $once && $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table ) {
			update_option( 'shub_ms_order_logs_ok', '1', true );
		}

		if ( defined( 'SUPPLIER_HUB_DEBUG_ORDERS' ) && SUPPLIER_HUB_DEBUG_ORDERS && function_exists( 'error_log' ) ) {
			$ok = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table;
			error_log( '[shub-order] ensureMsupplyOrderLogTable: ' . ( $ok ? 'created ' . $table : 'FAILED to create ' . $table ) );
		}
	}

	private function ensureSeedShippingMethods(): bool {
		if ( ! class_exists( '\MSCE\Database\Schema' ) || ! isset( $GLOBALS['wpdb'] ) ) {
			return false;
		}

		global $wpdb;
		$table = \MSCE\Database\Schema::table_name( 'shipping_methods' );

		// Bail quietly if the table isn't installed yet.
		$exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
		if ( $exists !== $table ) {
			return false;
		}

		$now = function_exists( 'current_time' ) ? current_time( 'mysql' ) : gmdate( 'Y-m-d H:i:s' );

		foreach ( self::MS_SEED_METHODS as $method_id => $m ) {
			$wpdb->query(
				$wpdb->prepare(
					"INSERT INTO {$table} (method_id, carrier, service_name, service_code, enabled, display_order, last_synced)
					 VALUES (%d, %s, %s, %s, 1, %d, %s)
					 ON DUPLICATE KEY UPDATE carrier = VALUES(carrier), service_name = VALUES(service_name),
					   service_code = VALUES(service_code), enabled = 1",
					(int) $method_id,
					$m['carrier'],
					$m['service_name'],
					$m['service_code'],
					(int) $method_id,
					$now
				)
			);
		}

		return true;
	}

	/**
	 * Resolve a valid mSupply shipping-method id: the configured default if it's
	 * a real enabled method, else the first enabled UPS/FedEx method.
	 */
	private function resolveMsupplyShippingId(): int {
		$mgr = '\MSCE\Orders\ShippingMethodsManager';

		// 1. Configured default (admin), if it's a real, existing method.
		$preferred = $this->settings->msupply_default_shipping_id();
		if ( $preferred > 0 && method_exists( $mgr, 'get_by_method_id' ) && $mgr::get_by_method_id( $preferred ) ) {
			return $preferred;
		}

		// 2. Code-level default = FedEx (our seeded id 2), when it exists.
		if ( method_exists( $mgr, 'get_by_method_id' ) && $mgr::get_by_method_id( self::MS_DEFAULT_METHOD_ID ) ) {
			return self::MS_DEFAULT_METHOD_ID;
		}

		if ( ! method_exists( $mgr, 'get_enabled' ) ) {
			return 0;
		}

		$enabled = (array) $mgr::get_enabled();

		// 2. Prefer a UPS/FedEx method (loose substring match so "UPS Ground",
		//    "FedEx Home", etc. all qualify).
		foreach ( $enabled as $row ) {
			$carrier = strtoupper( (string) ( $row['carrier'] ?? '' ) );
			if ( false !== strpos( $carrier, 'UPS' ) || false !== strpos( $carrier, 'FEDEX' ) || false !== strpos( $carrier, 'FED EX' ) ) {
				$id = (int) ( $row['method_id'] ?? 0 );
				if ( $id > 0 ) {
					return $id;
				}
			}
		}

		// 3. Last resort: ANY enabled method — better to submit with some carrier
		//    than to bail the whole mSupply order over carrier naming.
		foreach ( $enabled as $row ) {
			$id = (int) ( $row['method_id'] ?? 0 );
			if ( $id > 0 ) {
				return $id;
			}
		}

		return 0;
	}

	/**
	 * Whether the current cart contains at least one mSupply-flagged line.
	 */
	private function cartHasMsupplyLine(): bool {
		if ( ! function_exists( 'WC' ) || ! WC() || ! WC()->cart ) {
			return false;
		}
		foreach ( WC()->cart->get_cart() as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			// Primary: the Hub supplier flag.
			if ( SupplierKey::MSUPPLY === SupplierFlag::fromCartItem( $item ) ) {
				return true;
			}
			// Fallback: a real WC product carrying _msce_make is an mSupply part —
			// this is exactly how mSupply's own collect_cart_items_for_msupply()
			// recognises eligibility. Matching it here guarantees we inject the
			// shipping method whenever mSupply will actually try to submit, even if
			// the flag wasn't restored on this cart-item for some reason.
			$product = $item['data'] ?? null;
			if ( is_object( $product ) && method_exists( $product, 'get_id' )
				&& function_exists( 'get_post_meta' )
				&& '' !== (string) get_post_meta( (int) $product->get_id(), '_msce_make', true )
			) {
				return true;
			}
		}
		return false;
	}

	/** Session + order-meta keys the Encompass OrderCreator reads for its summary. */
	private const ENC_SUMMARY_SESSION = 'encompass_cart_summary';
	private const ENC_SUMMARY_META    = 'custom_cart_summary';

	/**
	 * Build the Encompass cart summary from the order's Encompass lines and write
	 * it to BOTH the WC session (encompass_cart_summary) and order meta
	 * (custom_cart_summary, JSON) — the two places Encompass's OrderCreator reads.
	 *
	 * Needed because the Hub owns the cart, so Encompass's own WooBridge (which
	 * normally builds this) is disabled. Each summary row carries the fields the
	 * createOrder payload needs: partNumber, mfgCode, basePN, quantity, symptom_id.
	 *
	 * @param \WC_Order $order
	 * @param array     $data
	 */
	public function buildEncompassSummary( $order, $data ): void {
		if ( ! $order instanceof \WC_Order ) {
			return;
		}

		$summary = array();
		foreach ( $order->get_items() as $item ) {
			if ( ! $item instanceof \WC_Order_Item_Product ) {
				continue;
			}
			if ( SupplierKey::ENCOMPASS !== SupplierFlag::fromOrderItem( $item ) ) {
				continue;
			}

			// Encompass identity is stamped on the order line by CartFlagger.
			$partNumber = (string) ( $item->get_meta( '_shub_supplier_sku', true ) ?: '' );
			$basePN     = (string) ( $item->get_meta( '_shub_base_pn', true ) ?: '' );
			$mfgCode    = (string) ( $item->get_meta( '_shub_mfg_code', true ) ?: '' );
			$symptomId  = (string) ( $item->get_meta( '_shub_symptom_id', true ) ?: '' );

			if ( '' === $partNumber || '' === $mfgCode ) {
				continue; // not a resolvable Encompass line.
			}

			$summary[] = array(
				'partNumber' => $partNumber,
				'mfgCode'    => $mfgCode,
				'basePN'     => $basePN,
				'quantity'   => (int) $item->get_quantity(),
				'symptom_id' => $symptomId,
				'title'      => $item->get_name(),
			);
		}

		if ( empty( $summary ) ) {
			// No Encompass line in THIS order. Critically, we must CLEAR any stale
			// Encompass cart summary left in the WC session by a previous order —
			// otherwise Encompass's OrderCreator::get_summary() reads that leftover
			// and wrongly creates an Encompass order (with the PREVIOUS cart's
			// parts) for an mSupply-only order. Clearing the session enforces
			// supplier isolation: an order with no Encompass line never hits the
			// Encompass API.
			if ( function_exists( 'WC' ) && WC() && WC()->session ) {
				WC()->session->set( self::ENC_SUMMARY_SESSION, array() );
			}
			$order->delete_meta_data( self::ENC_SUMMARY_META );
			return;
		}

		if ( function_exists( 'WC' ) && WC() && WC()->session ) {
			WC()->session->set( self::ENC_SUMMARY_SESSION, $summary );
		}
		$order->update_meta_data( self::ENC_SUMMARY_META, wp_json_encode( $summary ) );
		// Note: order is saved by WooCommerce after woocommerce_checkout_create_order.
	}

	/**
	 * For each mSupply line on the order, resolve the nearest in-stock mSupply
	 * warehouse to the billing address and stamp its number on the line meta
	 * (`_msce_warehouse_number`), which mSupply's submitter reads.
	 *
	 * @param \WC_Order $order
	 * @param array     $data  Posted checkout data (has billing address).
	 */
	public function stampMsupplyWarehouses( $order, $data ): void {
		if ( ! $order instanceof \WC_Order ) {
			return;
		}

		$coords = $this->billingCoordinates( is_array( $data ) ? $data : array() );
		if ( null === $coords ) {
			return; // No location -> leave warehouse at default (mSupply auto).
		}

		foreach ( $order->get_items() as $item ) {
			if ( ! $item instanceof \WC_Order_Item_Product ) {
				continue;
			}
			if ( SupplierKey::MSUPPLY !== SupplierFlag::fromOrderItem( $item ) ) {
				continue; // only mSupply lines carry a warehouse number.
			}

			$product = $item->get_product();
			$sku     = $product ? (string) $product->get_sku() : '';
			if ( '' === $sku ) {
				continue;
			}
			$make = $product ? (string) $product->get_meta( '_msce_make' ) : '';

			$ref  = ProductRef::forMSupply( $sku, $make );
			$whNo = $this->nearestInStockWarehouseNumber( $ref, $coords );

			// 0 (or blank) = let mSupply auto-pick; a real number = ship from there.
			if ( null !== $whNo ) {
				$item->update_meta_data( '_msce_warehouse_number', (string) $whNo );
				$item->save_meta_data();
			}
		}
	}

	/** mSupply order status meta (its own keys). */
	private const MS_STATUS     = '_msce_msupply_status';
	private const MS_LAST_ERROR = '_msce_msupply_last_error';

	/**
	 * If mSupply FAILED to submit an order that we routed to a specific
	 * warehouse, retry once with warehouseNumber=0 (mSupply auto-picks). Covers
	 * the case where our cached warehouse choice went out of stock between the
	 * snapshot and submission. Runs after mSupply's submitter (priority 20).
	 *
	 * @param int $order_id
	 */
	public function retryMsupplyWithAutoWarehouse( $order_id ): void {
		$order = function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : null;
		if ( ! $order instanceof \WC_Order ) {
			return;
		}

		// Only act on a mSupply FAILURE (submitted = nothing to do).
		if ( 'failed' !== (string) $order->get_meta( self::MS_STATUS ) ) {
			return;
		}

		// Did we route any mSupply line to a specific (non-zero) warehouse?
		$hadSpecificWarehouse = false;
		foreach ( $order->get_items() as $item ) {
			if ( ! $item instanceof \WC_Order_Item_Product ) {
				continue;
			}
			if ( SupplierKey::MSUPPLY !== SupplierFlag::fromOrderItem( $item ) ) {
				continue;
			}
			if ( (int) $item->get_meta( '_msce_warehouse_number' ) > 0 ) {
				$hadSpecificWarehouse = true;
				// Reset to BLANK (not "0") so mSupply auto-picks. mSupply's
				// purchaseorder rejects the literal warehouseNumber "0" as an
				// invalid location (HTTP 500), whereas an empty string is the
				// documented "let the system route it" value — matching the blank
				// top-level warehouseNumber the API itself sends.
				$item->update_meta_data( '_msce_warehouse_number', '' );
				$item->save_meta_data();
			}
		}

		// Nothing was warehouse-routed -> the failure is unrelated; don't retry.
		if ( ! $hadSpecificWarehouse ) {
			return;
		}

		// Guard against loops: retry at most once per order.
		if ( $order->get_meta( '_shub_msupply_wh_retried' ) ) {
			return;
		}
		$order->update_meta_data( '_shub_msupply_wh_retried', '1' );

		// Clear mSupply's failed status so its idempotency guard (returns early
		// only when status === 'submitted') lets the resubmit run.
		$order->update_meta_data( self::MS_STATUS, '' );
		$order->update_meta_data( self::MS_LAST_ERROR, '' );
		$order->save();

		$this->logger->info(
			'Retrying mSupply order with warehouseNumber=0 after a warehouse-routed failure.',
			array( 'order' => $order_id )
		);

		// Re-invoke mSupply's own submitter (its proven API path).
		$this->invokeMsupplySubmitter( (int) $order_id );
	}

	/**
	 * Call the mSupply plugin's submit_purchase_order() directly, located
	 * dynamically so we don't hard-couple to its class.
	 */
	private function invokeMsupplySubmitter( int $order_id ): void {
		global $wp_filter;

		// mSupply registers submit_purchase_order() on BOTH woocommerce_payment_complete
		// (prepaid) AND woocommerce_order_status_processing (COD). We must search both,
		// otherwise a COD order — whose submitter lives only on the processing hook —
		// would never be re-invoked here (the retry would silently no-op).
		$hooks = array( 'woocommerce_payment_complete', 'woocommerce_order_status_processing' );

		foreach ( $hooks as $hook ) {
			if ( empty( $wp_filter[ $hook ] ) ) {
				continue;
			}
			foreach ( $wp_filter[ $hook ]->callbacks as $callbacks ) {
				foreach ( $callbacks as $cb ) {
					$fn = $cb['function'] ?? null;
					if ( is_array( $fn ) && isset( $fn[0] ) && is_object( $fn[0] )
						&& false !== strpos( get_class( $fn[0] ), 'OrderSubmitter' )
						&& false !== stripos( get_class( $fn[0] ), 'MSCE' )
						&& 'submit_purchase_order' === ( $fn[1] ?? '' )
					) {
						// Scope to mSupply lines during the resubmit too.
						$this->scoper->beginScope();
						try {
							$fn( $order_id );
						} finally {
							$this->scoper->endScope();
						}
						return;
					}
				}
			}
		}

		if ( defined( 'SUPPLIER_HUB_DEBUG_ORDERS' ) && SUPPLIER_HUB_DEBUG_ORDERS && function_exists( 'error_log' ) ) {
			error_log( '[shub-order] invokeMsupplySubmitter: mSupply submitter not found on any hook — cannot retry order ' . $order_id );
		}
	}

	/**
	 * Nearest mSupply warehouse (by distance to $coords) that has this part in
	 * stock. Returns the warehouse `number`, or null when none is found (caller
	 * then leaves the default → mSupply auto-picks).
	 */
	private function nearestInStockWarehouseNumber( ProductRef $ref, Coordinates $coords ): ?string {
		try {
			$inv = $this->inventory->forRefs( array( $ref ) );
		} catch ( \Throwable $e ) {
			$this->logger->warning( 'Order warehouse routing: inventory lookup failed', array( 'err' => $e->getMessage() ) );
			return null;
		}

		if ( $inv->allFailed() ) {
			return null;
		}

		// Only consider mSupply warehouses (they carry the numeric `number`).
		$msupplyWarehouses = array();
		foreach ( $inv->warehouses as $wh ) {
			if ( SupplierKey::MSUPPLY->value === ( $wh->supplier ?? '' ) && null !== $wh->number ) {
				$msupplyWarehouses[] = $wh;
			}
		}

		$nearest = $this->locator->nearestInStock( $msupplyWarehouses, $coords );
		if ( null === $nearest ) {
			return null;
		}

		$number = $nearest->warehouse->number;

		return ( null !== $number && '' !== $number ) ? (string) $number : null;
	}

	/**
	 * Geocode the billing address (ZIP first, then city/state), falling back to
	 * the stored browsing location. Null when unresolvable.
	 *
	 * @param array<string,mixed> $data
	 */
	private function billingCoordinates( array $data ): ?Coordinates {
		$zip   = trim( (string) ( $data['billing_postcode'] ?? '' ) );
		$city  = trim( (string) ( $data['billing_city'] ?? '' ) );
		$state = trim( (string) ( $data['billing_state'] ?? '' ) );

		$queries = array();
		if ( '' !== $zip ) {
			$queries[] = substr( (string) preg_replace( '/\D/', '', $zip ), 0, 5 );
		}
		if ( '' !== $city && '' !== $state ) {
			$queries[] = $city . ', ' . $state;
		} elseif ( '' !== $city ) {
			$queries[] = $city;
		}

		foreach ( $queries as $q ) {
			if ( '' === $q ) {
				continue;
			}
			$coords = $this->geocoder->geocode( $q );
			if ( null !== $coords ) {
				return $coords;
			}
		}

		$stored = $this->location->get();

		return $stored->hasCoordinates() ? $stored->coordinates : null;
	}
}
