<?php

declare( strict_types=1 );

namespace SupplierHub\SearchIndex;

/**
 * Which mSupply search path is active.
 *
 *   define( 'APK_PERF_MSUPPLY_INDEX', 'off' | 'shadow' | 'on' );   // default 'off'
 *
 *   off     the original search, byte for byte (default).
 *   shadow  the original search serves the page; the index search runs next to it
 *           and any difference is logged (never shown to customers).
 *   on      the index finds the product ids; everything after that (loading the
 *           products, building cards, prices, de-dupe, ranking) is the same code.
 *
 * 'shadow' / 'on' only take effect once the index has finished its first full
 * build — until then the original search runs, whatever the constant says.
 */
final class IndexMode {

	public const OFF    = 'off';
	public const SHADOW = 'shadow';
	public const ON     = 'on';

	/** Option holding the build state (autoloaded; small). */
	public const STATE_OPTION = 'shub_msidx_state';

	/** What the constant asks for. */
	public static function configured(): string {
		if ( ! defined( 'APK_PERF_MSUPPLY_INDEX' ) ) {
			return self::OFF;
		}
		$v = APK_PERF_MSUPPLY_INDEX;
		if ( true === $v ) {
			return self::ON;
		}
		$v = is_string( $v ) ? strtolower( trim( $v ) ) : '';

		return in_array( $v, array( self::SHADOW, self::ON ), true ) ? $v : self::OFF;
	}

	/** @return array<string,mixed> */
	public static function state(): array {
		$s = get_option( self::STATE_OPTION, array() );

		return is_array( $s ) ? $s : array();
	}

	/** @param array<string,mixed> $state */
	public static function saveState( array $state ): void {
		update_option( self::STATE_OPTION, $state, true );
	}

	/** Has the first full build finished? */
	public static function ready(): bool {
		$s = self::state();

		return ! empty( $s['complete'] );
	}

	/** The mode that actually applies right now (falls back to 'off' until the index is ready). */
	public static function effective(): string {
		$mode = self::configured();
		if ( self::OFF === $mode ) {
			return self::OFF;
		}

		return self::ready() ? $mode : self::OFF;
	}
}
