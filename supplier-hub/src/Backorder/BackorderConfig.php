<?php

declare( strict_types=1 );

namespace SupplierHub\Backorder;

/**
 * Backorder module configuration (Hub-owned, isolated).
 *
 * Own option (`supplier_hub_backorder`) — same pattern as ZohoConfig — so the
 * module never touches Support/Settings. Everything defaults to OFF: with both
 * switches off the module registers no hooks at all and the store behaves
 * exactly as before.
 *
 * Per-supplier switches can also be forced from wp-config.php:
 *   define( 'SUPPLIER_HUB_BACKORDER_MSUPPLY', true );
 *   define( 'SUPPLIER_HUB_BACKORDER_ENCOMPASS', true );
 */
final class BackorderConfig {

	public const OPTION_KEY = 'supplier_hub_backorder';

	/** WC order status used for backordered orders (registered by the mSupply plugin). */
	public const STATUS = 'msce-backorder';

	private const DEFAULTS = array(
		'msupply_enabled'   => 0,
		'encompass_enabled' => 0,
		// Value sent to Zoho in the Product_Details `Line_Status` of backorder lines.
		'zoho_line_status'  => 'back order',
	);

	/**
	 * @return array<string,mixed>
	 */
	public static function all(): array {
		$cfg = get_option( self::OPTION_KEY, array() );

		return array_merge( self::DEFAULTS, is_array( $cfg ) ? $cfg : array() );
	}

	public static function msupplyEnabled(): bool {
		if ( defined( 'SUPPLIER_HUB_BACKORDER_MSUPPLY' ) ) {
			return (bool) SUPPLIER_HUB_BACKORDER_MSUPPLY;
		}

		return (bool) self::all()['msupply_enabled'];
	}

	public static function encompassEnabled(): bool {
		if ( defined( 'SUPPLIER_HUB_BACKORDER_ENCOMPASS' ) ) {
			return (bool) SUPPLIER_HUB_BACKORDER_ENCOMPASS;
		}

		return (bool) self::all()['encompass_enabled'];
	}

	public static function anyEnabled(): bool {
		return self::msupplyEnabled() || self::encompassEnabled();
	}

	/**
	 * @param string $supplier 'msupply' | 'encompass'
	 */
	public static function enabledFor( string $supplier ): bool {
		return 'msupply' === $supplier ? self::msupplyEnabled() : ( 'encompass' === $supplier && self::encompassEnabled() );
	}

	public static function zohoLineStatus(): string {
		$v = trim( (string) self::all()['zoho_line_status'] );

		return '' !== $v ? $v : (string) self::DEFAULTS['zoho_line_status'];
	}

	/** Customer-facing backorder sentence (cart / checkout / thank-you / PDP). */
	public static function message(): string {
		return (string) apply_filters(
			'shub_backorder_message',
			__( 'Backorder: this item is currently out of stock. Your order will ship once the item is back in stock.', 'supplier-hub' )
		);
	}

	public static function debug( string $msg ): void {
		if ( defined( 'SUPPLIER_HUB_DEBUG_ORDERS' ) && SUPPLIER_HUB_DEBUG_ORDERS && function_exists( 'error_log' ) ) {
			error_log( '[shub-backorder] ' . $msg ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		}
	}
}
