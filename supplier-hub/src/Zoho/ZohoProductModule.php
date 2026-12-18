<?php

declare( strict_types=1 );

namespace SupplierHub\Zoho;

use SupplierHub\Support\Logger;

/**
 * Zoho product resolver (Hub-owned) — Module 2.
 *
 * Resolves the Zoho CRM Product id for a supplier line. The order module calls
 * this while building the Sales Order payload, so each Product_Details line can
 * carry its Product_Zoho_Id.
 *
 * Encompass (this module, now):
 *   - Calls the product_details_data Function (apikey / zapikey, GET) with
 *     basePN / mfgCode / partNumber. The Function creates the product in Zoho if
 *     missing and returns it inside details.userMessage[] as a JSON string; the
 *     entry carrying a Modified_Time holds the product id.
 *
 * mSupply support will be added next (separate Function).
 */
final class ZohoProductModule {

	/** Captured product-resolve calls (request + response) for the current request. */
	private array $calls = array();

	public function __construct(
		private readonly Logger $logger,
		private readonly ZohoClient $client,
	) {}

	/** Gated debug logger. */
	private function dbg( string $msg ): void {
		if ( defined( 'SUPPLIER_HUB_DEBUG_ZOHO' ) && SUPPLIER_HUB_DEBUG_ZOHO && function_exists( 'error_log' ) ) {
			error_log( '[shub-zoho] product ' . $msg );
		}
	}

	/**
	 * All product-resolve calls made this request (request + raw response + id).
	 * Used by the order debug view to show what each product API call sent/got.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function takeCalls(): array {
		$calls = $this->calls;
		$this->calls = array();
		return $calls;
	}

	/**
	 * Resolve the Zoho product id for an Encompass part. Returns '' if it can't be
	 * resolved (so the caller can decide how to proceed).
	 */
	public function resolveEncompassProductId( string $basePN, string $mfgCode, string $partNumber ): string {
		return $this->resolveEncompassProductRaw( $basePN, $mfgCode, $partNumber )['id'];
	}

	/**
	 * Same as resolveEncompassProductId() but returns the full detail (request +
	 * raw Zoho response + parsed id + http code) for debugging.
	 *
	 * @return array{id:string,http:int,request_url:string,request:array<string,string>,response:mixed,error:string}
	 */
	public function resolveEncompassProductRaw( string $basePN, string $mfgCode, string $partNumber ): array {
		$request = array(
			'basePN'     => $basePN,
			'mfgCode'    => $mfgCode,
			'partNumber' => $partNumber,
		);
		$fn_url = (string) ZohoConfig::get( 'fn_encompass_product_url', '' );

		if ( '' === $basePN && '' === $partNumber ) {
			return $this->record( array( 'supplier' => 'encompass', 'id' => '', 'http' => 0, 'request_url' => '', 'configured_url' => $fn_url, 'request' => $request, 'response' => null, 'error' => 'no basePN/partNumber' ) );
		}
		if ( '' === $fn_url ) {
			return $this->record( array( 'supplier' => 'encompass', 'id' => '', 'http' => 0, 'request_url' => '', 'configured_url' => '', 'request' => $request, 'response' => null, 'error' => 'fn_encompass_product_url NOT set in Zoho settings' ) );
		}

		$this->dbg( 'encompass resolve START | inputs='
			. wp_json_encode( array(
				'basePN'     => $basePN,
				'mfgCode'    => $mfgCode,
				'partNumber' => $partNumber,
			) )
			. ' | lengths=' . strlen( $basePN ) . '/' . strlen( $mfgCode ) . '/' . strlen( $partNumber )
			. ' | fn_url=' . $fn_url
			. ' | apikey_set=' . ( '' !== ZohoConfig::apiKey() ? 'yes' : 'NO' ) );

		$resp = $this->client->functionGet( $fn_url, $request );
		$id   = $this->idFromUserMessage( $resp['body'] ?? null );
		$this->dbg( 'encompass resolve call done | sent_keys=' . implode( ',', array_keys( $request ) )
			. ' | http=' . (int) ( $resp['code'] ?? 0 ) . ' | parsed_id=' . ( '' !== $id ? $id : '(none)' ) );

		// Full request + response dump (gated by SUPPLIER_HUB_DEBUG_ZOHO).
		$this->dbg( 'encompass resolve'
			. ' | request=' . wp_json_encode( $request )
			. ' | fn_url=' . $fn_url
			. ' | request_url=' . (string) ( $resp['request_url'] ?? '' )
			. ' | http=' . (int) ( $resp['code'] ?? 0 )
			. ' | parsed_id=' . ( '' !== $id ? $id : '(none)' )
			. ' | error=' . (string) ( $resp['error'] ?? '' )
			. ' | response=' . wp_json_encode( $resp['body'] ?? null ) );

		return $this->record( array(
			'supplier'       => 'encompass',
			'id'             => $id,
			'http'           => (int) ( $resp['code'] ?? 0 ),
			'request_url'    => (string) ( $resp['request_url'] ?? '' ),
			'configured_url' => $fn_url,
			'request'        => $request,
			'response'       => $resp['body'] ?? null,
			'error'          => (string) ( $resp['error'] ?? '' ),
		) );
	}

	/** Capture a resolve call so the order debug view can show it, and return it. */
	private function record( array $result ): array {
		$this->calls[] = $result;
		return $result;
	}

	/**
	 * The Function returns product JSON inside details.userMessage[] (each entry a
	 * JSON string). Pick the entry carrying a Modified_Time and read its id —
	 * mirrors the proven legacy fetchZohoProductData().
	 *
	 * @param mixed $body
	 */
	private function idFromUserMessage( $body ): string {
		if ( ! is_array( $body ) ) {
			return '';
		}
		$userMessage = $body['details']['userMessage'] ?? null;
		if ( ! is_array( $userMessage ) ) {
			return '';
		}
		foreach ( $userMessage as $entry ) {
			if ( ! is_string( $entry ) ) {
				continue;
			}
			$decoded = json_decode( $entry, true );
			if ( JSON_ERROR_NONE === json_last_error()
				&& is_array( $decoded )
				&& isset( $decoded['Modified_Time'] )
				&& ! empty( $decoded['id'] ) ) {
				return (string) $decoded['id'];
			}
		}
		return '';
	}

	/* ---------------------------------------------------------------------
	 * mSupply — WC DB products created in Zoho via the Products REST module.
	 * ------------------------------------------------------------------- */

	/** WC product meta: the cached Zoho Product id (create-once, then reuse). */
	/**
	 * Per-product cache (Zoho product id, price-synced flag). Catalogue parts have no post, so theirs
	 * lives in the per-part store (it survives catalogue rebuilds); native products keep using post meta.
	 */
	private function metaGet( \WC_Product $product, string $key ): string {
		if ( $product instanceof \MSCE\Storefront\CatalogProduct ) {
			return \MSCE\Storefront\PartMeta::get( $product->get_part_id(), $key );
		}

		return (string) get_post_meta( (int) $product->get_id(), $key, true );
	}

	private function metaSet( \WC_Product $product, string $key, string $value ): void {
		if ( $product instanceof \MSCE\Storefront\CatalogProduct ) {
			\MSCE\Storefront\PartMeta::set( $product->get_part_id(), $key, $value );
			return;
		}
		update_post_meta( (int) $product->get_id(), $key, $value );
	}

	/** Stable id of the product on the website: the part id for catalogue parts, the post id otherwise. */
	private function siteProductId( \WC_Product $product ): int {
		return $product instanceof \MSCE\Storefront\CatalogProduct ? $product->get_part_id() : (int) $product->get_id();
	}

	private const META_ZOHO_PRODUCT_ID = '_shub_zoho_product_id';

	/** WC product meta: the Zoho product already carries the marked-up price. */
	private const META_PRICE_SYNCED = '_shub_zoho_price_markup_synced';

	/**
	 * The customer-facing (marked-up) price for a raw DB price — the same value the
	 * storefront shows. Delegates to the markup plugin like MarkupEngine does; with
	 * the plugin absent (or a band off) the raw price passes through.
	 */
	public function markedUp( float $price ): float {
		if ( $price <= 0 ) {
			return $price;
		}
		if ( function_exists( 'wc_pmr_get_markup_price' ) ) {
			$final = (float) wc_pmr_get_markup_price( $price );
		} elseif ( function_exists( 'get_markup_price' ) ) {
			$final = (float) get_markup_price( $price );
		} else {
			return $price;
		}

		return round( $final > 0 ? $final : $price, 2 );
	}

	/**
	 * One-time correction of an existing Zoho product's price to the marked-up
	 * price. Best-effort: a failure is logged and retried on the product's next
	 * order; it never blocks the order sync.
	 *
	 * @return string already|skipped|updated|failed:<http>
	 */
	private function syncMsupplyPriceOnce( \WC_Product $product, string $zoho_id ): string {
		$wc_id = $this->siteProductId( $product );
		if ( '1' === $this->metaGet( $product, self::META_PRICE_SYNCED ) ) {
			return 'already';
		}

		$regular = $this->markedUp( (float) $product->get_regular_price( 'edit' ) );
		$sale    = $this->markedUp( (float) $product->get_sale_price( 'edit' ) );
		$price   = $this->markedUp( (float) $product->get_price( 'edit' ) );
		if ( $regular <= 0 && $price <= 0 ) {
			return 'skipped';
		}

		$payload = array(
			'id'            => $zoho_id,
			'Regular_Price' => $regular > 0 ? $regular : $price,
			'Unit_Price'    => $price > 0 ? $price : $regular,
			'Sale_Price'    => $sale > 0 ? $sale : null,
		);
		$resp = $this->client->put( 'Products/' . rawurlencode( $zoho_id ), array( 'data' => array( $payload ) ) );

		$row = is_array( $resp['body'] ?? null ) ? ( $resp['body']['data'][0] ?? null ) : null;
		$ok  = is_array( $row ) && 'success' === strtolower( (string) ( $row['status'] ?? '' ) );

		$this->dbg( 'msupply price sync wc=' . $wc_id . ' zoho_id=' . $zoho_id . ' http=' . (int) ( $resp['code'] ?? 0 )
			. ' ok=' . ( $ok ? 'yes' : 'no' ) . ' | request=' . wp_json_encode( $payload )
			. ( $ok ? '' : ' | response=' . wp_json_encode( $resp['body'] ?? null ) ) );

		if ( $ok ) {
			$this->metaSet( $product, self::META_PRICE_SYNCED, '1' );
			return 'updated';
		}

		return 'failed:' . (int) ( $resp['code'] ?? 0 );
	}

	/**
	 * Resolve the Zoho product id for an mSupply line. Reuse the cached WC meta;
	 * else POST the full product record to Zoho's Products module (OAuth REST) and
	 * cache the returned id on the WC product for next time.
	 */
	public function resolveMsupplyProductId( \WC_Order_Item_Product $item ): string {
		return $this->resolveMsupplyProductRaw( $item )['id'];
	}

	/**
	 * Same as resolveMsupplyProductId() but returns full detail for debugging.
	 *
	 * @return array{id:string,http:int,request_url:string,request:array<string,mixed>,response:mixed,error:string,reused:bool}
	 */
	public function resolveMsupplyProductRaw( \WC_Order_Item_Product $item ): array {
		$product = $item->get_product();
		if ( ! $product ) {
			return $this->record( array( 'supplier' => 'msupply', 'id' => '', 'http' => 0, 'request_url' => '', 'request' => array(), 'response' => null, 'error' => 'no WC product', 'reused' => false ) );
		}
		$wc_id = $this->siteProductId( $product );

		$cached = $this->metaGet( $product, self::META_ZOHO_PRODUCT_ID );
		if ( '' !== $cached ) {
			// Products created before the markup fix carry the raw price in Zoho —
			// correct it once (flagged), never on every order.
			$price_sync = $this->syncMsupplyPriceOnce( $product, $cached );
			$this->dbg( 'msupply reuse wc=' . $wc_id . ' zoho_id=' . $cached . ' price_sync=' . $price_sync );
			return $this->record( array( 'supplier' => 'msupply', 'id' => $cached, 'http' => 0, 'request_url' => '', 'request' => array( 'wc_id' => $wc_id, 'note' => 'reused cached id', 'price_sync' => $price_sync ), 'response' => null, 'error' => '', 'reused' => true ) );
		}

		$record = $this->msupplyProductRecord( $item, $product );
		$resp   = $this->client->post( 'Products', array( 'data' => array( $record ) ) );
		$id     = $this->idFromCrmResult( $resp['body'] ?? null );

		if ( '' !== $id ) {
			$this->metaSet( $product, self::META_ZOHO_PRODUCT_ID, $id );
			// Created with the marked-up price — nothing to correct later.
			$this->metaSet( $product, self::META_PRICE_SYNCED, '1' );
		}

		$this->dbg( 'msupply create wc=' . $wc_id . ' http=' . (int) ( $resp['code'] ?? 0 )
			. ' zoho_id=' . ( '' !== $id ? $id : '(none)' )
			. ' | request=' . wp_json_encode( $record )
			. ' | response=' . wp_json_encode( $resp['body'] ?? null ) );

		return $this->record( array(
			'supplier'    => 'msupply',
			'id'          => $id,
			'http'        => (int) ( $resp['code'] ?? 0 ),
			'request_url' => (string) ( $resp['request_url'] ?? '' ),
			'request'     => $record,
			'response'    => $resp['body'] ?? null,
			'error'       => (string) ( $resp['error'] ?? '' ),
			'reused'      => false,
		) );
	}

	/**
	 * Build the Zoho Products record for an mSupply WC product. Only fields we can
	 * read from WC are filled; the rest are blank/0/null.
	 *
	 * @return array<string,mixed>
	 */
	private function msupplyProductRecord( \WC_Order_Item_Product $item, \WC_Product $product ): array {
		$wc_id     = $this->siteProductId( $product );
		$name      = (string) ( $item->get_meta( '_shub_line_name', true ) ?: $product->get_name() );
		$sku       = (string) ( $product->get_sku() ?: $item->get_meta( '_shub_supplier_sku', true ) );
		// 'edit' context returns the raw DB price (bypasses the markup price filter),
		// so mark each one up explicitly — Zoho must carry the price shown on the site.
		$regular   = $this->markedUp( (float) $product->get_regular_price( 'edit' ) );
		$sale      = $this->markedUp( (float) $product->get_sale_price( 'edit' ) );
		$price     = $this->markedUp( (float) $product->get_price( 'edit' ) );
		$stock_qty = null !== $product->get_stock_quantity() ? (int) $product->get_stock_quantity() : 0;

		// Featured image.
		$image_url  = '';
		$image_name = '';
		if ( $product instanceof \MSCE\Storefront\CatalogProduct ) {
			// Supplier CDN image of the catalogue part (there is no media-library attachment).
			$image_url  = (string) $product->get_meta( '_msce_image_url', true );
			$image_name = $name;
		}
		$img_id     = (int) $product->get_image_id();
		if ( $img_id > 0 && function_exists( 'wp_get_attachment_image_url' ) ) {
			$image_url  = (string) wp_get_attachment_image_url( $img_id, 'full' );
			$image_name = (string) get_the_title( $img_id );
		}

		return array(
			'Supplier'            => 'msupply',
			'Product_Name'        => $name,
			'Product_Code'        => $sku,
			'Website_Product_Id'  => (string) $wc_id,
			'Type'                => (string) $product->get_type(),
			'Status'              => (string) $product->get_status(),
			'Permalink'           => $product instanceof \MSCE\Storefront\CatalogProduct ? (string) $product->get_permalink() : (string) get_permalink( $wc_id ),
			'Slug'                => (string) $product->get_slug(),

			'Regular_Price'       => $regular > 0 ? $regular : $price,
			'Unit_Price'          => $price > 0 ? $price : $regular,
			'Sale_Price'          => $sale > 0 ? $sale : null,

			'Description'         => (string) $product->get_description(),
			'Short_Description'   => (string) $product->get_short_description(),
			'Purchase_Note'       => (string) $product->get_purchase_note(),

			'Manage_Stock'        => (bool) $product->get_manage_stock(),
			'Qty_in_Stock'        => $stock_qty,
			'Backorders'          => 'no' !== $product->get_backorders(),
			'Purchasable'         => (bool) $product->is_purchasable(),
			'Featured'            => (bool) $product->get_featured(),
			'Catalog_Visibility'  => (string) $product->get_catalog_visibility(),
			'Taxable'             => 'taxable' === $product->get_tax_status(),

			'Weight'              => '' !== (string) $product->get_weight() ? (float) $product->get_weight() : null,
			'Length'              => '' !== (string) $product->get_length() ? (float) $product->get_length() : null,
			'Width'               => '' !== (string) $product->get_width() ? (float) $product->get_width() : null,
			'Height'              => '' !== (string) $product->get_height() ? (float) $product->get_height() : null,

			'Total_Sales'         => (int) $product->get_total_sales(),
			'Average_Rating'      => (float) $product->get_average_rating(),
			'Rating_Count'        => (int) $product->get_rating_count(),

			'Image_Information'   => array(
				array( 'Image_Url' => $image_url, 'Image_Name' => $image_name ),
			),
		);
	}

	/**
	 * Extract the record id from a CRM REST write response:
	 *   success    → { data: [ { status:"success", details:{ id } } ] }
	 *   duplicate  → { data: [ { code:"DUPLICATE_DATA", details:{ id } } ] }
	 * In BOTH cases details.id is the Zoho product id — a duplicate just means the
	 * product already exists, so we reuse that id (create-once).
	 *
	 * @param mixed $body
	 */
	private function idFromCrmResult( $body ): string {
		if ( ! is_array( $body ) ) {
			return '';
		}
		$rec = $body['data'][0] ?? null;
		if ( ! is_array( $rec ) ) {
			return '';
		}
		$status = strtolower( (string) ( $rec['status'] ?? '' ) );
		$code   = strtoupper( (string) ( $rec['code'] ?? '' ) );
		$id     = (string) ( $rec['details']['id'] ?? '' );

		// Accept the id on success OR on DUPLICATE_DATA (existing product).
		if ( ( 'success' === $status || 'DUPLICATE_DATA' === $code ) && preg_match( '/^\d{6,}$/', $id ) ) {
			return $id;
		}
		return '';
	}
}
