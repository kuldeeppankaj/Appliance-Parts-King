<?php
/**
 * Lightweight PSR-3-style logger.
 *
 * Routes through the WooCommerce logger when available (so entries show under
 * WooCommerce → Status → Logs, source "encompass-engine"), and falls back to
 * the standard PHP error log otherwise. Replaces the ad-hoc file writes the
 * theme made to /include/logs/.
 *
 * @package EncompassEngine
 */

namespace EncompassEngine\Support;

defined( 'ABSPATH' ) || exit;

class Logger {

	const SOURCE = 'encompass-engine';

	/**
	 * Whether logging is enabled. Defaults to WP_DEBUG; later phases can wire
	 * this to a plugin setting.
	 *
	 * @var bool
	 */
	private $enabled;

	public function __construct( $enabled = null ) {
		$this->enabled = null === $enabled ? ( defined( 'WP_DEBUG' ) && WP_DEBUG ) : (bool) $enabled;
	}

	public function debug( $message, array $context = array() ) {
		$this->log( 'debug', $message, $context );
	}

	public function info( $message, array $context = array() ) {
		$this->log( 'info', $message, $context );
	}

	public function warning( $message, array $context = array() ) {
		$this->log( 'warning', $message, $context );
	}

	public function error( $message, array $context = array() ) {
		// Always record errors, even when general logging is off.
		$this->log( 'error', $message, $context, true );
	}

	/**
	 * Write a log entry.
	 *
	 * @param string $level   PSR-3 level.
	 * @param string $message Message.
	 * @param array  $context Structured context, appended as JSON.
	 * @param bool   $force   Bypass the enabled flag (used for errors).
	 * @return void
	 */
	private function log( $level, $message, array $context = array(), $force = false ) {
		if ( ! $this->enabled && ! $force ) {
			return;
		}

		$line = (string) $message;
		if ( ! empty( $context ) ) {
			$line .= ' ' . wp_json_encode( $context );
		}

		if ( function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->log( $level, $line, array( 'source' => self::SOURCE ) );
			return;
		}

		error_log( sprintf( '[%s][%s] %s', self::SOURCE, strtoupper( $level ), $line ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
	}
}
