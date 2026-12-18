<?php

declare( strict_types=1 );

namespace SupplierHub\Zoho;

use SupplierHub\Contracts\SupplierKey;
use SupplierHub\Flag\SupplierFlag;
use SupplierHub\Support\Logger;

/**
 * Zoho Sales Order sync (Hub-owned) — Module 3.
 *
 * On order placement / status change:
 *   CREATE (no zoho_sales_order_id meta yet):
 *     - resolve each Encompass line's Zoho product id (ZohoProductModule),
 *       fill it into the Product_Details row (Product_Zoho_Id),
 *     - POST the full payload to Sales_Orders (OAuth REST),
 *     - save the returned Sales Order id to order meta.
 *   UPDATE (meta present):
 *     - PATCH Sales_Orders/{id} with order-level fields only (status / shipping /
 *       billing / tracking) — line items are not re-sent.
 *
 * Encompass only for now; mSupply fields stay blank until that supplier's
 * product resolver is wired in.
 */
final class ZohoOrderModule {

	private const META_ZOHO_ORDER_ID = 'zoho_sales_order_id';

	// Supplier meta keys (Encompass; mSupply added later).
	private const ENC_REFERENCE    = 'encompass_reference_number';
	private const ENC_TRACKING     = '_encompass_tracking_number';
	private const ENC_TRACKING_URL = '_encompass_tracking_link';

	// mSupply order meta.
	private const MS_ORDER_NUMBER  = '_msce_msupply_order_number';
	private const MS_STATUS         = '_msce_msupply_msupply_status';

	/** Per-request de-dupe. */
	private array $synced = array();

	public function __construct(
		private readonly Logger $logger,
		private readonly ZohoClient $client,
		private readonly ZohoProductModule $products,
		private readonly ?ZohoContactModule $contacts = null,
	) {}

	public function register(): void {
		add_action( 'woocommerce_thankyou', array( $this, 'onOrderEvent' ), 90, 1 );
		add_action( 'woocommerce_order_status_changed', array( $this, 'onStatusChanged' ), 90, 4 );
	}

	/** Gated debug logger. */
	private function dbg( string $msg ): void {
		if ( defined( 'SUPPLIER_HUB_DEBUG_ZOHO' ) && SUPPLIER_HUB_DEBUG_ZOHO && function_exists( 'error_log' ) ) {
			error_log( '[shub-zoho] order ' . $msg );
		}
	}

	/** @param int $order_id */
	public function onOrderEvent( $order_id ): void {
		$this->syncOrder( (int) $order_id );
	}

	/** @param int $order_id */
	public function onStatusChanged( $order_id, $from = '', $to = '', $order = null ): void {
		$this->syncOrder( (int) $order_id );
	}

	/**
	 * Create or update the Zoho Sales Order for a WC order.
	 *
	 * @return array<string,mixed> Detailed result (for debug/introspection).
	 */
	public function syncOrder( int $order_id ): array {
		if ( ! ZohoConfig::enabled() ) {
			return array( 'skipped' => true, 'reason' => 'zoho disabled' );
		}
		if ( $order_id <= 0 || isset( $this->synced[ $order_id ] ) ) {
			return array( 'skipped' => true, 'reason' => 'bad id or already synced this request' );
		}
		$order = function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : null;
		if ( ! $order instanceof \WC_Order ) {
			return array( 'skipped' => true, 'reason' => 'order not found' );
		}
		$this->synced[ $order_id ] = true;

		$existing = (string) $order->get_meta( self::META_ZOHO_ORDER_ID );

		$this->dbg( sprintf(
			'SYNC START #%d hook=%s status=%s mode=%s existing_zoho_id=%s',
			$order_id,
			function_exists( 'current_filter' ) ? current_filter() : '?',
			$order->get_status(),
			'' === $existing ? 'create' : 'update',
			'' === $existing ? '(none)' : $existing
		) );
		if ( ZohoClient::debugOn() ) {
			foreach ( $order->get_items() as $dbg_item ) {
				if ( ! $dbg_item instanceof \WC_Order_Item_Product ) {
					continue;
				}
				$dbg_supplier = SupplierFlag::fromOrderItem( $dbg_item );
				$this->dbg( sprintf(
					'  line item #%d name=%s supplier=%s meta=%s',
					(int) $dbg_item->get_id(),
					$dbg_item->get_name(),
					null !== $dbg_supplier ? $dbg_supplier->value : '(none)',
					wp_json_encode( array(
						'_shub_base_pn'      => (string) $dbg_item->get_meta( '_shub_base_pn', true ),
						'_shub_mfg_code'     => (string) $dbg_item->get_meta( '_shub_mfg_code', true ),
						'_shub_supplier_sku' => (string) $dbg_item->get_meta( '_shub_supplier_sku', true ),
						'_shub_backorder'    => (string) $dbg_item->get_meta( '_shub_backorder', true ),
					) )
				) );
			}
		}

		if ( '' === $existing ) {
			return $this->createOrder( $order );
		}
		return $this->updateOrder( $order, $existing );
	}

	/**
	 * DEBUG (temporary): build and return the FULL Sales Order payload for an
	 * order — including resolved Zoho product ids (Product_Zoho_Id in each line)
	 * and the Zoho contact id (Customer_Id) — WITHOUT creating the order in Zoho.
	 * Note: this DOES call the product Function to resolve ids (that is the point).
	 *
	 * @return array<string,mixed>
	 */
	public function debugOrderPayload( int $order_id ): array {
		$order = function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : null;
		if ( ! $order instanceof \WC_Order ) {
			return array( 'error' => 'order not found', 'order_id' => $order_id );
		}
		return $this->orderPayload( $order );
	}

	/**
	 * DEBUG (temporary): for each Encompass line on an order, run the product
	 * resolver and return the RAW Function request + response + parsed id — so we
	 * can see exactly what the product_details_data Function returns.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function debugResolveProducts( int $order_id ): array {
		$order = function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : null;
		if ( ! $order instanceof \WC_Order ) {
			return array();
		}
		$out = array();
		foreach ( $order->get_items() as $item ) {
			if ( ! $item instanceof \WC_Order_Item_Product ) {
				continue;
			}
			if ( SupplierKey::ENCOMPASS !== SupplierFlag::fromOrderItem( $item ) ) {
				continue;
			}
			$out[] = $this->products->resolveEncompassProductRaw(
				(string) $item->get_meta( '_shub_base_pn', true ),
				(string) $item->get_meta( '_shub_mfg_code', true ),
				(string) $item->get_meta( '_shub_supplier_sku', true )
			);
		}
		return $out;
	}

	/** CREATE: resolve product ids, POST full payload, save the returned id. */
	private function createOrder( \WC_Order $order ): array {
		$payload = $this->orderPayload( $order );

		// Product API calls made while building the payload (request + response).
		$product_calls = $this->products->takeCalls();

		$resp    = $this->client->post( 'Sales_Orders', array( 'data' => array( $payload ) ) );
		$zoho_id = $this->extractRecordId( $resp['body'] ?? null );

		if ( '' !== $zoho_id ) {
			$order->update_meta_data( self::META_ZOHO_ORDER_ID, $zoho_id );
			$order->save();
		}

		$this->dbg( sprintf(
			'create #%d http=%d zoho_id=%s%s',
			$order->get_id(),
			(int) ( $resp['code'] ?? 0 ),
			'' !== $zoho_id ? $zoho_id : '(none)',
			'' === $zoho_id ? ' response=' . wp_json_encode( $resp['body'] ?? null ) : ''
		) );

		return array(
			'mode'          => 'create',
			'ok'            => '' !== $zoho_id,
			'zoho_id'       => $zoho_id,
			'http'          => (int) ( $resp['code'] ?? 0 ),
			'request'       => $payload,
			'response'      => $resp['body'] ?? null,
			'product_calls' => $product_calls,
		);
	}

	/** UPDATE: PATCH order-level fields only (status / shipping / tracking). */
	private function updateOrder( \WC_Order $order, string $zoho_id ): array {
		// Resolve/create supplier products on update too, so the product API
		// request/response is available for inspection (create-once still applies —
		// mSupply reuses its cached id). The PATCH itself stays order-level only.
		$this->resolveOrderProducts( $order );
		$product_calls = $this->products->takeCalls();

		$payload = $this->orderUpdatePayload( $order, $zoho_id );
		$resp    = $this->client->put( 'Sales_Orders/' . rawurlencode( $zoho_id ), array( 'data' => array( $payload ) ) );

		$ok = ! empty( $resp['success'] ) || '' !== $this->extractRecordId( $resp['body'] ?? null );

		$this->dbg( sprintf(
			'update #%d zoho_id=%s http=%d ok=%s%s',
			$order->get_id(),
			$zoho_id,
			(int) ( $resp['code'] ?? 0 ),
			$ok ? 'yes' : 'no',
			$ok ? '' : ' response=' . wp_json_encode( $resp['body'] ?? null )
		) );

		return array(
			'mode'          => 'update',
			'ok'            => $ok,
			'zoho_id'       => $zoho_id,
			'http'          => (int) ( $resp['code'] ?? 0 ),
			'request'       => $payload,
			'response'      => $resp['body'] ?? null,
			'product_calls' => $product_calls,
		);
	}

	/** Resolve the Zoho product id for every supplier line (fires the product API). */
	private function resolveOrderProducts( \WC_Order $order ): void {
		foreach ( $order->get_items() as $item ) {
			if ( ! $item instanceof \WC_Order_Item_Product ) {
				continue;
			}
			$supplier = SupplierFlag::fromOrderItem( $item );
			if ( SupplierKey::MSUPPLY === $supplier ) {
				$this->products->resolveMsupplyProductId( $item );
			} elseif ( SupplierKey::ENCOMPASS === $supplier ) {
				$this->products->resolveEncompassProductId(
					(string) $item->get_meta( '_shub_base_pn', true ),
					(string) $item->get_meta( '_shub_mfg_code', true ),
					(string) $item->get_meta( '_shub_supplier_sku', true )
				);
			}
		}
	}

	/**
	 * Build the full Sales Order payload for CREATE. Encompass lines carry their
	 * resolved Zoho product id in Product_Zoho_Id; mSupply blank for now.
	 *
	 * @return array<string,mixed>
	 */
	private function orderPayload( \WC_Order $order ): array {
		$contact_id = $this->contactId( $order );
		$name       = trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() );

		// Contact_Name is a lookup to the Contacts module — it wants the contact
		// record id only. Sending a name alongside a valid id can trip INVALID_DATA;
		// send just { id }. If we have no id, omit the lookup entirely so it doesn't
		// fail validation (Customer_Id carries the link too).
		$contact_lookup = '' !== $contact_id ? array( 'id' => $contact_id ) : null;

		$payload = array(
			'Purchase_Order_Id'   => (string) $order->get_order_number(),
			'number'              => (int) $order->get_order_number(),
			'Parent_Id'           => (string) ( $order->get_parent_id() ?: '' ),
			'Version'             => 'v.2.0',
			'Order_Key'           => (string) $order->get_order_key(),
			'Subject'             => (string) $order->get_order_key(),
			'Status'              => (string) $order->get_status(),

			'Grand_Total'         => (float) $order->get_total(),
			'Sub_Total'           => (float) $order->get_subtotal(),
			'Discount'            => (float) $order->get_total_discount(),
			'Shipping_Charge_Value' => (float) ( $order->get_shipping_total() + $order->get_shipping_tax() ),

			'Payment_Method'      => (string) $order->get_payment_method(),
			'Payment_Method_Title' => (string) $order->get_payment_method_title(),
			'Transaction_Id'      => (string) $order->get_transaction_id(),
			'Cart_Hash'           => (string) $order->get_cart_hash(),
			'Payment_Url'         => (string) $order->get_checkout_payment_url( true ),
			'Customer_Ip_Address' => (string) $order->get_customer_ip_address(),
			'orchestration'       => false,

			'Customer_Id'         => $contact_id,
			'Customer_No'         => null,
			'Contact_Name'        => $contact_lookup,

			'Billing_First_Name'  => (string) $order->get_billing_first_name(),
			'Billing_Last_Name'   => (string) $order->get_billing_last_name(),
			'Billing_Email'       => (string) $order->get_billing_email(),
			'Billing_Phone'       => (string) $order->get_billing_phone(),
			'Billing_Company'     => (string) $order->get_billing_company(),
			'Billing_Street'      => trim( $order->get_billing_address_1() . ' ' . $order->get_billing_address_2() ),
			'Billing_City'        => (string) $order->get_billing_city(),
			'Billing_State'       => (string) $order->get_billing_state(),
			'Billing_Code'        => (string) $order->get_billing_postcode(),
			'Billing_Country'     => (string) $order->get_billing_country(),

			'Shipping_First_Name' => (string) $order->get_shipping_first_name(),
			'Shipping_Last_Name'  => (string) $order->get_shipping_last_name(),
			'Shipping_Company'    => (string) $order->get_shipping_company(),
			'Shipping_Email'      => (string) $order->get_billing_email(),
			'Shipping_Phone'      => (string) $order->get_shipping_phone(),
			'Shipping_Street'     => trim( $order->get_shipping_address_1() . ' ' . $order->get_shipping_address_2() ),
			'Shipping_City'       => (string) $order->get_shipping_city(),
			'Shipping_State'      => (string) $order->get_shipping_state(),
			'Shipping_Code'       => (string) $order->get_shipping_postcode(),
			'Shipping_Country'    => (string) $order->get_shipping_country(),

			'Customer_Note'       => (string) $order->get_customer_note(),
			'Description'         => (string) $order->get_customer_note(),

			'Product_Details'     => $this->lineItems( $order ),
		);

		// Drop the Contact_Name lookup entirely when we have no contact id.
		if ( null === $contact_lookup ) {
			unset( $payload['Contact_Name'] );
		}

		return $payload;
	}

	/**
	 * Build Product_Details. Encompass lines resolve their Zoho product id first.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function lineItems( \WC_Order $order ): array {
		$rows = array();
		foreach ( $order->get_items() as $item ) {
			if ( ! $item instanceof \WC_Order_Item_Product ) {
				continue;
			}
			$supplier = SupplierFlag::fromOrderItem( $item );

			if ( SupplierKey::MSUPPLY === $supplier ) {
				$row = $this->msupplyLine( $order, $item );
			} elseif ( SupplierKey::ENCOMPASS === $supplier ) {
				$row = $this->encompassLine( $order, $item );
			} else {
				continue;
			}

			if ( null !== $row ) {
				$rows[] = $row;
			}
		}

		$this->dbg( 'lineItems #' . $order->get_id() . ' built ' . count( $rows ) . ' row(s)' );
		return $rows;
	}

	/**
	 * Encompass Product_Details line. Product id from the product_details_data
	 * Function. Returns null (skip) if the id can't be resolved.
	 *
	 * @return array<string,mixed>|null
	 */
	private function encompassLine( \WC_Order $order, \WC_Order_Item_Product $item ): ?array {
		$qty      = (int) $item->get_quantity();
		$line_tot = (float) $item->get_total();
		$unit     = $qty > 0 ? round( $line_tot / $qty, 2 ) : $line_tot;

		$part_no = (string) $item->get_meta( '_shub_supplier_sku', true );
		$mfg     = (string) $item->get_meta( '_shub_mfg_code', true );
		$base_pn = (string) $item->get_meta( '_shub_base_pn', true );
		$name    = (string) ( $item->get_meta( '_shub_line_name', true ) ?: $item->get_name() );
		$image   = (string) ( $item->get_meta( 'shub_image', true ) ?: $item->get_meta( '_shub_image', true ) );

		$zoho_pid = $this->products->resolveEncompassProductId( $base_pn, $mfg, $part_no );
		if ( '' === $zoho_pid ) {
			$this->dbg( 'line #' . $order->get_id() . ' part=' . $part_no . ' (encompass) SKIPPED — no Zoho product id' );
			return null;
		}

		return array(
			// Standard Sales Order subform fields (product lookup + pricing).
			'product'               => array(
				'Product_Code' => $part_no,
				'name'         => $name,
				'id'           => (int) $zoho_pid,
			),
			'quantity'              => $qty,
			'Discount'              => 0,
			'list_price'            => $unit,
			'unit_price'            => $unit,
			'total'                 => $line_tot,
			'product_description'   => $name,

			// Custom subform fields.
			'Supplier'              => 'encompass',
			'Product_Name'          => $name,
			'Part_Number'           => $part_no,
			'Mfg_Code'              => $mfg,
			'Base_PN'               => $base_pn,
			'Symptom_Id'            => (string) $item->get_meta( '_shub_symptom_id', true ),
			'Image_Url'             => $image,
			'Unit_Price'            => $unit,
			'Regular_Price'         => $unit,
			'Line_Total'            => $line_tot,
			'Supplier_Order_Number' => (string) $order->get_meta( self::ENC_REFERENCE ),
			// `shub_zoho_line_status` lets a Hub module (Backorder) set this; unchanged otherwise.
			'Line_Status'           => (string) apply_filters( 'shub_zoho_line_status', '', $order, $item ),
			'Tracking_Number'       => (string) $order->get_meta( self::ENC_TRACKING ),
			'Product_Zoho_Id'       => $zoho_pid,
		);
	}

	/**
	 * mSupply Product_Details line. WC DB product; id from the Products REST
	 * module. Returns null (skip) if the id can't be resolved.
	 *
	 * @return array<string,mixed>|null
	 */
	private function msupplyLine( \WC_Order $order, \WC_Order_Item_Product $item ): ?array {
		$product  = $item->get_product();
		$qty      = (int) $item->get_quantity();
		$line_tot = (float) $item->get_total();
		$unit     = $qty > 0 ? round( $line_tot / $qty, 2 ) : $line_tot;

		$name    = (string) ( $item->get_meta( '_shub_line_name', true ) ?: $item->get_name() );
		$sku     = $product ? (string) $product->get_sku() : (string) $item->get_meta( '_shub_supplier_sku', true );
		$part_no = (string) ( $item->get_meta( '_shub_supplier_sku', true ) ?: $sku );
		$mfg     = (string) $item->get_meta( '_shub_mfg_code', true );
		// 'edit' context is the raw DB price; mark it up so list/regular price matches the storefront.
		$regular = $product ? $this->products->markedUp( (float) $product->get_regular_price( 'edit' ) ) : $unit;
		$image   = $product ? (string) $product->get_meta( '_msce_image_url', true ) : '';
		if ( '' === $image && $product ) {
			$image = (string) get_post_meta( $product->get_id(), '_msce_image_url', true );
		}

		$zoho_pid = $this->products->resolveMsupplyProductId( $item );
		if ( '' === $zoho_pid ) {
			$this->dbg( 'line #' . $order->get_id() . ' part=' . $part_no . ' (msupply) SKIPPED — no Zoho product id' );
			return null;
		}

		return array(
			// Standard Sales Order subform fields (product lookup + pricing).
			'product'               => array(
				'Product_Code' => $part_no,
				'name'         => $name,
				'id'           => (int) $zoho_pid,
			),
			'quantity'              => $qty,
			'Discount'              => 0,
			'list_price'            => $regular > 0 ? $regular : $unit,
			'unit_price'            => $unit,
			'total'                 => $line_tot,
			'product_description'   => $name,

			// Custom subform fields.
			'Supplier'              => 'msupply',
			'Is_DB_Product'         => true,
			'Product_Name'          => $name,
			'Part_Number'           => $part_no,
			'Mfg_Code'              => $mfg,
			'SKU'                   => $sku,
			'Image_Url'             => $image,
			'Unit_Price'            => $unit,
			'Regular_Price'         => $regular > 0 ? $regular : $unit,
			'Line_Total'            => $line_tot,
			'Warehouse_Number'      => (string) $item->get_meta( '_msce_warehouse_number', true ),
			'Warehouse_Name'        => (string) $item->get_meta( '_msce_warehouse_name', true ),
			'Supplier_Order_Number' => (string) $order->get_meta( self::MS_ORDER_NUMBER ),
			'Line_Status'           => (string) apply_filters( 'shub_zoho_line_status', (string) $order->get_meta( self::MS_STATUS ), $order, $item ),
			'Tracking_Number'       => (string) $order->get_meta( '_msce_msupply_tracking' ),
			'Product_Zoho_Id'       => $zoho_pid,
		);
	}

	/**
	 * Minimal PATCH payload for UPDATE — order-level fields only.
	 *
	 * @return array<string,mixed>
	 */
	private function orderUpdatePayload( \WC_Order $order, string $zoho_id ): array {
		return array(
			'id'                 => $zoho_id,
			'Status'             => (string) $order->get_status(),
			'Grand_Total'        => (float) $order->get_total(),
			'Payment_Url'        => (string) $order->get_checkout_payment_url( true ),
			'Customer_Note'      => (string) $order->get_customer_note(),

			'Billing_First_Name' => (string) $order->get_billing_first_name(),
			'Billing_Last_Name'  => (string) $order->get_billing_last_name(),
			'Billing_Street'     => trim( $order->get_billing_address_1() . ' ' . $order->get_billing_address_2() ),
			'Billing_City'       => (string) $order->get_billing_city(),
			'Billing_State'      => (string) $order->get_billing_state(),
			'Billing_Country'    => (string) $order->get_billing_country(),
			'Billing_Code'       => (string) $order->get_billing_postcode(),
			'Billing_Phone'      => (string) $order->get_billing_phone(),
			'Billing_Email'      => (string) $order->get_billing_email(),

			'Shipping_First_Name' => (string) $order->get_shipping_first_name(),
			'Shipping_Last_Name'  => (string) $order->get_shipping_last_name(),
			'Shipping_Street'     => trim( $order->get_shipping_address_1() . ' ' . $order->get_shipping_address_2() ),
			'Shipping_City'       => (string) $order->get_shipping_city(),
			'Shipping_State'      => (string) $order->get_shipping_state(),
			'Shipping_Country'    => (string) $order->get_shipping_country(),
			'Shipping_Code'       => (string) $order->get_shipping_postcode(),
			'Shipping_Phone'      => (string) $order->get_shipping_phone(),

			'Order_Track_Number' => (string) $order->get_meta( self::ENC_TRACKING ),
			'Order_Tracking_URL' => (string) $order->get_meta( self::ENC_TRACKING_URL ),

			// mSupply shipping + tracking, read from order meta (JSON-safe extract).
			'Shipping_Method'          => $this->metaValue( $order, '_msce_shipping_carrier' ),
			'Msupply_Order_Tracking_ID' => $this->metaValue( $order, '_msce_msupply_tracking_numbers' ),

			// Return address (set by the Return module on a successful return).
			// The meta holds an address array/JSON — metaValue() flattens it.
			'Return_Address'           => $this->metaValue( $order, '_wrm_return_encompass_address' ),
		);
	}

	/**
	 * Read a meta value as a plain string. If the stored value is JSON (array or
	 * object), decode it and return the first scalar / comma-joined values;
	 * otherwise return the trimmed string as-is.
	 */
	private function metaValue( \WC_Order $order, string $key ): string {
		$raw = $order->get_meta( $key );

		if ( is_array( $raw ) ) {
			$flat = array();
			array_walk_recursive( $raw, static function ( $v ) use ( &$flat ) {
				if ( is_scalar( $v ) && '' !== (string) $v ) {
					$flat[] = (string) $v;
				}
			} );
			return implode( ', ', $flat );
		}

		$val = (string) $raw;
		$trim = trim( $val );
		// JSON array/object stored as a string → decode and flatten.
		if ( '' !== $trim && ( '[' === $trim[0] || '{' === $trim[0] ) ) {
			$decoded = json_decode( $trim, true );
			if ( is_array( $decoded ) ) {
				$flat = array();
				array_walk_recursive( $decoded, static function ( $v ) use ( &$flat ) {
					if ( is_scalar( $v ) && '' !== (string) $v ) {
						$flat[] = (string) $v;
					}
				} );
				return implode( ', ', $flat );
			}
		}
		return $val;
	}

	/** Zoho contact id for the order's customer (from user meta). */
	private function contactId( \WC_Order $order ): string {
		$uid = (int) $order->get_customer_id();
		if ( $uid > 0 ) {
			$id = (string) get_user_meta( $uid, 'zoho_user_id', true );
			// Not synced yet? sync now so the order links to a real contact.
			if ( '' === $id && null !== $this->contacts ) {
				$id = $this->contacts->syncUser( $uid );
			}
			if ( '' !== $id ) {
				return $id;
			}
		}
		return (string) $order->get_meta( 'zoho_user_id' );
	}

	/**
	 * Sales Order id from a CRM REST response: data[0].details.id on success.
	 *
	 * @param mixed $body
	 */
	private function extractRecordId( $body ): string {
		if ( ! is_array( $body ) ) {
			return '';
		}
		$rec = $body['data'][0] ?? null;
		if ( is_array( $rec ) ) {
			$status = strtolower( (string) ( $rec['status'] ?? '' ) );
			$id     = (string) ( $rec['details']['id'] ?? '' );
			if ( 'success' === $status && preg_match( '/^\d{6,}$/', $id ) ) {
				return $id;
			}
		}
		return '';
	}
}
