<?php

declare( strict_types=1 );

namespace SupplierHub\Location;

/**
 * Reads/writes the customer's location for the session.
 *
 * Primary store is the WooCommerce session (survives across pages, per user).
 * A parallel cookie is written so the value is available early (before WC
 * session init) and so client JS can read the current label without an AJAX
 * round-trip. Reads prefer the WC session, then the cookie.
 *
 * Everything degrades safely: if WC/session is unavailable, we still have the
 * cookie; if neither has a value, get() returns an empty CustomerLocation and
 * the storefront shows the combined total.
 */
final class LocationStore {

	private const SESSION_KEY = 'shub_customer_location';
	private const COOKIE_NAME = 'shub_loc';
	private const COOKIE_TTL  = 2592000; // 30 days.

	private ?CustomerLocation $memo = null;

	/**
	 * Current location. Empty (null coords) when unknown.
	 */
	public function get(): CustomerLocation {
		if ( null !== $this->memo ) {
			return $this->memo;
		}

		// 1. WC session.
		$fromSession = $this->readSession();
		if ( null !== $fromSession ) {
			return $this->memo = $fromSession;
		}

		// 2. Cookie fallback.
		$fromCookie = $this->readCookie();
		if ( null !== $fromCookie ) {
			// Promote the cookie value into the session for consistency.
			$this->writeSession( $fromCookie );
			return $this->memo = $fromCookie;
		}

		return $this->memo = new CustomerLocation( null );
	}

	public function has(): bool {
		return $this->get()->hasCoordinates();
	}

	/**
	 * Persist a location to both the session and the cookie.
	 */
	public function set( CustomerLocation $location ): void {
		$this->memo = $location;
		$this->writeSession( $location );
		$this->writeCookie( $location );
	}

	/**
	 * Clear the stored location (both stores).
	 */
	public function clear(): void {
		$this->memo = new CustomerLocation( null );

		if ( $this->sessionAvailable() ) {
			WC()->session->set( self::SESSION_KEY, null );
		}
		if ( ! headers_sent() ) {
			setcookie( self::COOKIE_NAME, '', time() - 3600, defined( 'COOKIEPATH' ) ? COOKIEPATH : '/', defined( 'COOKIE_DOMAIN' ) ? COOKIE_DOMAIN : '' );
		}
	}

	// --- WC session ---------------------------------------------------------

	private function sessionAvailable(): bool {
		return function_exists( 'WC' ) && WC() && isset( WC()->session ) && WC()->session;
	}

	private function readSession(): ?CustomerLocation {
		if ( ! $this->sessionAvailable() ) {
			return null;
		}
		$data = WC()->session->get( self::SESSION_KEY );
		if ( empty( $data ) || ! is_array( $data ) ) {
			return null;
		}

		return CustomerLocation::fromArray( $data );
	}

	private function writeSession( CustomerLocation $location ): void {
		if ( $this->sessionAvailable() ) {
			WC()->session->set( self::SESSION_KEY, $location->toArray() );
		}
	}

	// --- Cookie -------------------------------------------------------------

	private function readCookie(): ?CustomerLocation {
		if ( empty( $_COOKIE[ self::COOKIE_NAME ] ) ) {
			return null;
		}
		$raw     = wp_unslash( (string) $_COOKIE[ self::COOKIE_NAME ] );
		$decoded = json_decode( (string) $raw, true );
		if ( ! is_array( $decoded ) ) {
			return null;
		}

		$loc = CustomerLocation::fromArray( $decoded );

		return $loc->hasCoordinates() ? $loc : null;
	}

	private function writeCookie( CustomerLocation $location ): void {
		if ( headers_sent() ) {
			return;
		}
		$value = wp_json_encode( $location->toArray() );
		setcookie(
			self::COOKIE_NAME,
			(string) $value,
			time() + self::COOKIE_TTL,
			defined( 'COOKIEPATH' ) ? COOKIEPATH : '/',
			defined( 'COOKIE_DOMAIN' ) ? COOKIE_DOMAIN : ''
		);
		// Make it readable within the same request too.
		$_COOKIE[ self::COOKIE_NAME ] = (string) $value;
	}
}
