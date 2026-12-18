<?php

declare( strict_types=1 );

namespace SupplierHub\Support;

/**
 * Lightweight logger.
 *
 * Phase 0: writes through WooCommerce's logger when available (source
 * `supplier-hub`), otherwise falls back to error_log. A richer DB-backed
 * audit log can be layered in during Phase 7 hardening.
 */
final class Logger {

	private const SOURCE = 'supplier-hub';

	public function debug( string $message, array $context = array() ): void {
		$this->log( 'debug', $message, $context );
	}

	public function info( string $message, array $context = array() ): void {
		$this->log( 'info', $message, $context );
	}

	public function warning( string $message, array $context = array() ): void {
		$this->log( 'warning', $message, $context );
	}

	public function error( string $message, array $context = array() ): void {
		$this->log( 'error', $message, $context );
	}

	private function log( string $level, string $message, array $context ): void {
		if ( $context ) {
			$message .= ' ' . wp_json_encode( $context );
		}

		if ( function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->log( $level, $message, array( 'source' => self::SOURCE ) );

			return;
		}

		error_log( sprintf( '[%s] %s: %s', self::SOURCE, strtoupper( $level ), $message ) );
	}
}
