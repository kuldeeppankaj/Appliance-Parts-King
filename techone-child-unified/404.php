<?php
/**
 * The template for displaying 404 pages (not found) — child override.
 *
 * @package WordPress
 * @subpackage TechOne
 */

/* -------------------------------------------------------------------------
 * TEMPORARY admin-only debug: run the Zoho Sales Order sync for an order and
 * print the FULL payload (with resolved Zoho product ids + contact id) AND the
 * actual Zoho response. NOTE: this performs the real create/update in Zoho.
 *   Open any 404 URL with ?shub_order_debug=<order_id>
 * Remove this block when done.
 * ---------------------------------------------------------------------- */
if ( isset( $_GET['shub_order_debug'] )
	&& function_exists( 'current_user_can' ) && current_user_can( 'manage_options' ) ) {

	$debug_order_id = (int) $_GET['shub_order_debug'];

	echo '<pre style="background:#111;color:#0f0;padding:16px;font-size:12px;'
		. 'white-space:pre-wrap;word-break:break-word;line-height:1.5;">';
	echo "===== Zoho Sales Order sync — order #" . $debug_order_id . " =====\n\n";

	if ( $debug_order_id <= 0 ) {
		echo "No/invalid order id. Use ?shub_order_debug=<order_id>\n";
	} elseif ( ! class_exists( '\SupplierHub\Plugin' ) ) {
		echo "Supplier Hub plugin not loaded.\n";
	} else {
		try {
			/** @var \SupplierHub\Zoho\ZohoOrderModule $module */
			$module = \SupplierHub\Plugin::instance()->service( \SupplierHub\Zoho\ZohoOrderModule::class );

			// Diagnostic: show each order line's detected supplier + key meta, so we
			// can see why a line is or isn't picked up (empty Product_Details).
			$dbg_order = wc_get_order( $debug_order_id );
			echo "----- ORDER LINES (supplier detection) -----\n";
			if ( $dbg_order instanceof \WC_Order ) {
				foreach ( $dbg_order->get_items() as $li ) {
					if ( ! $li instanceof \WC_Order_Item_Product ) {
						continue;
					}
					$sup = \SupplierHub\Flag\SupplierFlag::fromOrderItem( $li );
					echo "  line #" . $li->get_id() . " '" . $li->get_name() . "'"
						. " supplier=" . ( $sup instanceof \SupplierHub\Contracts\SupplierKey ? $sup->value : '(none)' )
						. " | _shub_supplier_sku=" . (string) $li->get_meta( '_shub_supplier_sku', true )
						. " | _shub_base_pn=" . (string) $li->get_meta( '_shub_base_pn', true )
						. " | product_id=" . ( $li->get_product() ? $li->get_product()->get_id() : '(none)' )
						. " | _shub_zoho_product_id=" . ( $li->get_product() ? (string) get_post_meta( $li->get_product()->get_id(), '_shub_zoho_product_id', true ) : '' )
						. "\n";
				}
			}
			echo "\n";

			// Real sync — resolves product ids + contact, then creates/updates the
			// Sales Order in Zoho. Returns { mode, ok, zoho_id, http, request, response }.
			$result = $module->syncOrder( $debug_order_id );

			echo "mode=" . ( $result['mode'] ?? ( $result['reason'] ?? '?' ) )
				. "  ok=" . ( ! empty( $result['ok'] ) ? 'true' : 'false' )
				. "  zoho_id=" . ( '' !== (string) ( $result['zoho_id'] ?? '' ) ? $result['zoho_id'] : '(none)' )
				. "  http=" . (int) ( $result['http'] ?? 0 ) . "\n\n";

			// Product API calls made while building the payload (mSupply + Encompass).
			$pcalls = $result['product_calls'] ?? array();
			echo "----- PRODUCT API CALLS (" . count( $pcalls ) . ") -----\n";
			if ( empty( $pcalls ) ) {
				echo "(no product calls — no supplier lines, or CREATE didn't run)\n";
			}
			foreach ( $pcalls as $pi => $pc ) {
				echo "===== product call [" . ( $pi + 1 ) . "] supplier=" . ( $pc['supplier'] ?? '?' )
					. ( ! empty( $pc['reused'] ) ? ' (reused cached id)' : '' ) . " =====\n";
				echo "http: " . (int) ( $pc['http'] ?? 0 )
					. "   parsed id: " . ( '' !== (string) ( $pc['id'] ?? '' ) ? $pc['id'] : '(empty)' ) . "\n";
				if ( isset( $pc['configured_url'] ) ) {
					echo "configured_url: " . ( '' !== (string) $pc['configured_url'] ? $pc['configured_url'] : '(EMPTY — set URL in Zoho settings!)' ) . "\n";
				}
				echo "request_url: " . ( $pc['request_url'] ?? '' ) . "\n";
				if ( '' !== (string) ( $pc['error'] ?? '' ) ) {
					echo "error: " . $pc['error'] . "\n";
				}
				echo "--- PRODUCT REQUEST (JSON) ---\n";
				echo wp_json_encode( $pc['request'] ?? array(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) . "\n";
				echo "--- PRODUCT RESPONSE (JSON) ---\n";
				echo wp_json_encode( $pc['response'] ?? null, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) . "\n\n";
			}
			echo "\n";

			echo "----- SALES ORDER API — REQUEST (JSON) -----\n";
			echo wp_json_encode( $result['request'] ?? array(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );

			echo "\n\n----- SALES ORDER API — RESPONSE (print_r) -----\n";
			print_r( $result['response'] ?? null );

			echo "\n----- SALES ORDER API — RESPONSE (JSON) -----\n";
			echo wp_json_encode( $result['response'] ?? null, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
			echo "\n";
		} catch ( \Throwable $e ) {
			echo "EXCEPTION: " . esc_html( $e->getMessage() ) . "\n";
			echo esc_html( $e->getTraceAsString() ) . "\n";
		}
	}

	echo '</pre>';
	exit;
} elseif ( isset( $_GET['shub_product_debug'] )
	&& function_exists( 'current_user_can' ) && current_user_can( 'manage_options' ) ) {

	// Show the RAW product_details_data Function response for each Encompass line
	// of an order — to see exactly what the Function returns (and why id is empty).
	$pd_order_id = (int) $_GET['shub_product_debug'];

	echo '<pre style="background:#111;color:#0f0;padding:16px;font-size:12px;'
		. 'white-space:pre-wrap;word-break:break-word;line-height:1.5;">';
	echo "===== Encompass product resolve — order #" . $pd_order_id . " =====\n\n";

	if ( ! class_exists( '\SupplierHub\Plugin' ) ) {
		echo "Supplier Hub plugin not loaded.\n";
	} else {
		try {
			/** @var \SupplierHub\Zoho\ZohoOrderModule $module */
			$module  = \SupplierHub\Plugin::instance()->service( \SupplierHub\Zoho\ZohoOrderModule::class );
			$results = $module->debugResolveProducts( $pd_order_id );

			if ( empty( $results ) ) {
				echo "No Encompass lines found on order #" . $pd_order_id . "\n";
			} else {
				foreach ( $results as $i => $r ) {
					echo "===== line " . ( $i + 1 ) . " =====\n";
					echo "request: " . wp_json_encode( $r['request'] ?? array() ) . "\n";
					echo "configured_url (settings): " . ( '' !== (string) ( $r['configured_url'] ?? '' ) ? $r['configured_url'] : '(EMPTY — set it in Zoho settings!)' ) . "\n";
					echo "request_url: " . ( $r['request_url'] ?? '' ) . "\n";
					echo "http: " . (int) ( $r['http'] ?? 0 ) . "   parsed id: " . ( '' !== (string) ( $r['id'] ?? '' ) ? $r['id'] : '(empty)' ) . "\n";
					if ( '' !== (string) ( $r['error'] ?? '' ) ) {
						echo "error: " . $r['error'] . "\n";
					}
					echo "----- RAW RESPONSE (print_r) -----\n";
					print_r( $r['response'] ?? null );
					echo "\n\n";
				}
			}
		} catch ( \Throwable $e ) {
			echo "EXCEPTION: " . esc_html( $e->getMessage() ) . "\n";
			echo esc_html( $e->getTraceAsString() ) . "\n";
		}
	}

	echo '</pre>';
	exit;
}
/* ---------------------- end debug ---------------------- */

get_header();
?>
    <div id="content" class="container site-content">
        <div id="primary" class="content-area">
            <main id="main" class="site-main" role="main">
                <section class="error-404 not-found">
                    <h1 class="title"><?php echo esc_html__( '404', 'techone' ); ?></h1>
                    <h2 class="subtitle"><?php echo esc_html__( 'OOPS, PAGE NOT FOUND', 'techone' ); ?></h2>
                    <p class="desc"><?php echo wp_specialchars_decode( 'We are very sory for the inconvenience.<br>It looks like you are trying to access a page that has been deleted or never even existed.', 'techone' ); ?></p>
                    <a class="button" href="<?php echo esc_url( home_url( '/' ) ); ?>"><?php echo esc_html__( 'Back to Homepage', 'techone' ); ?></a>
                </section><!-- .error-404 -->
            </main><!-- #main -->
        </div><!-- #primary -->
    </div><!-- .wrap -->
<?php
get_footer();
