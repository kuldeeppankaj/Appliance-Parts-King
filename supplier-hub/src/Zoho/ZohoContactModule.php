<?php

declare( strict_types=1 );

namespace SupplierHub\Zoho;

use SupplierHub\Support\Logger;

/**
 * Zoho contact sync (Hub-owned).
 *
 * Syncs a registered WooCommerce customer to a Zoho CRM Contact in real time:
 *   - user_register / profile_update             → sync
 *   - woocommerce_customer_save_address          → re-sync (fresh billing/shipping)
 *
 * Create vs update is decided by the user's `zoho_user_id` meta (the legacy,
 * proven rule): meta present → PUT Contacts/{id}; absent → POST Contacts, then
 * store the returned id. Contact data is read from user meta.
 */
final class ZohoContactModule {

	private const META_ZOHO_ID = 'zoho_user_id';

	/** Per-request de-dupe (a single request can fire several hooks). */
	private array $synced = array();

	public function __construct(
		private readonly Logger $logger,
		private readonly ZohoClient $client,
	) {}

	public function register(): void {
		add_action( 'user_register', array( $this, 'onUserSave' ), 20, 1 );
		add_action( 'profile_update', array( $this, 'onUserSave' ), 20, 1 );
		// WC address save passes the user id; re-sync with the fresh address.
		add_action( 'woocommerce_customer_save_address', array( $this, 'onAddressSave' ), 20, 1 );
	}

	/** Gated debug logger. */
	private function dbg( string $msg ): void {
		if ( defined( 'SUPPLIER_HUB_DEBUG_ZOHO' ) && SUPPLIER_HUB_DEBUG_ZOHO && function_exists( 'error_log' ) ) {
			error_log( '[shub-zoho] contact ' . $msg );
		}
	}

	/** @param int $user_id */
	public function onUserSave( $user_id ): void {
		$this->syncUser( (int) $user_id );
	}

	/** @param int $user_id */
	public function onAddressSave( $user_id ): void {
		// Force a fresh sync even if this request already synced (address changed).
		unset( $this->synced[ (int) $user_id ] );
		$this->syncUser( (int) $user_id );
	}

	/**
	 * Create or update the Zoho contact for a WP user. Returns the Zoho contact
	 * id on success, '' otherwise.
	 */
	public function syncUser( int $user_id ): string {
		return (string) ( $this->syncUserRaw( $user_id )['zoho_id'] ?? '' );
	}

	/**
	 * Same as syncUser() but returns the full detail (request + raw Zoho response
	 * + parsed id + http) for debugging.
	 *
	 * @return array{zoho_id:string,http:int,request:array<string,mixed>,response:mixed,request_url:string,reason:string}
	 */
	public function syncUserRaw( int $user_id ): array {
		if ( ! ZohoConfig::syncContacts() ) {
			return $this->contactResult( '', 0, array(), null, '', 'sync_contacts disabled' );
		}
		if ( $user_id <= 0 || isset( $this->synced[ $user_id ] ) ) {
			return $this->contactResult( '', 0, array(), null, '', 'bad id or already synced this request' );
		}
		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return $this->contactResult( '', 0, array(), null, '', 'user not found' );
		}
		if ( '' === (string) $user->user_email ) {
			return $this->contactResult( '', 0, array(), null, '', 'no email' );
		}

		$this->synced[ $user_id ] = true;

		$existing_id = (string) get_user_meta( $user_id, self::META_ZOHO_ID, true );

		// Contact create/update via the apikey Function (contact_creation_based_on_site).
		$params = $this->contactData( $user_id, $user );
		if ( '' !== $existing_id ) {
			$params['zoho_user_id'] = $existing_id;
		}

		$resp    = $this->client->functionGet( (string) ZohoConfig::get( 'fn_contact_url', '' ), $params );
		$zoho_id = $this->extractId( $resp['body'] ?? null );

		if ( '' !== $zoho_id ) {
			update_user_meta( $user_id, self::META_ZOHO_ID, $zoho_id );
		}

		$this->dbg( sprintf(
			'user=%d http=%d zoho_id=%s | request=%s | response=%s',
			$user_id,
			(int) ( $resp['code'] ?? 0 ),
			'' !== $zoho_id ? $zoho_id : ( '' !== $existing_id ? $existing_id : '(none)' ),
			wp_json_encode( $params ),
			wp_json_encode( $resp['body'] ?? null )
		) );

		$final_id = '' !== $zoho_id ? $zoho_id : $existing_id;
		return $this->contactResult(
			$final_id,
			(int) ( $resp['code'] ?? 0 ),
			$params,
			$resp['body'] ?? null,
			(string) ( $resp['request_url'] ?? '' ),
			''
		);
	}

	/** @return array{zoho_id:string,http:int,request:array<string,mixed>,response:mixed,request_url:string,reason:string} */
	private function contactResult( string $zoho_id, int $http, array $request, $response, string $request_url, string $reason ): array {
		return array(
			'zoho_id'     => $zoho_id,
			'http'        => $http,
			'request'     => $request,
			'response'    => $response,
			'request_url' => $request_url,
			'reason'      => $reason,
		);
	}

	/**
	 * Build the Zoho Contact record from user meta (mirrors the legacy
	 * get_appliance_users_data mapping).
	 *
	 * @return array<string,mixed>
	 */
	private function contactData( int $user_id, \WP_User $user ): array {
		$g = static fn ( string $key ): string => (string) get_user_meta( $user_id, $key, true );

		$billing_street  = trim( $g( 'billing_address_1' ) . ' ' . $g( 'billing_address_2' ) );
		$shipping_street = trim( $g( 'shipping_address_1' ) . ' ' . $g( 'shipping_address_2' ) );

		$first = (string) $user->first_name;
		$last  = (string) $user->last_name;
		// Zoho Contacts require Last_Name — fall back so create never fails on it.
		if ( '' === $last ) {
			$last = '' !== $first ? $first
				: ( '' !== (string) $user->display_name ? (string) $user->display_name
					: ( '' !== (string) $user->user_login ? (string) $user->user_login
						: strtok( (string) $user->user_email, '@' ) ) );
		}

		return array(
			'Email'               => (string) $user->user_email,
			'Username'            => (string) $user->user_login,
			'First_Name'          => $first,
			'Last_Name'           => $last,
			'Full_Name'           => trim( $first . ' ' . $last ),
			'Role'                => ! empty( $user->roles ) ? (string) $user->roles[0] : 'Customer',

			'Billing_First_Name'  => $g( 'billing_first_name' ),
			'Billing_Last_Name'   => $g( 'billing_last_name' ),
			'Billing_Email'       => $g( 'billing_email' ) ?: (string) $user->user_email,
			'Billing_Country'     => $g( 'billing_country' ),
			'Billing_State'       => $g( 'billing_state' ),
			'Billing_City'        => $g( 'billing_city' ),
			'Billing_Zip'         => $g( 'billing_postcode' ),
			'Billing_Street'      => $billing_street,
			'Billing_Phone'       => $g( 'billing_phone' ),

			'Shipping_First_Name' => $g( 'shipping_first_name' ),
			'Shipping_Last_Name'  => $g( 'shipping_last_name' ),
			'Shipping_Email'      => $g( 'shipping_email' ) ?: (string) $user->user_email,
			'Shipping_Phone'      => "",
			'Shipping_Country'    => $g( 'shipping_country' ),
			'Shipping_State'      => $g( 'shipping_state' ),
			'Shipping_City'       => $g( 'shipping_city' ),
			'Shipping_Zip'        => $g( 'shipping_postcode' ),
			'Shipping_Street'     => $shipping_street,

			'Description'         => 'Website contact sync',
		);
	}

	/**
	 * The contact Function returns the contact id in details.output (legacy shape).
	 * Also tolerate a userMessage[] Modified_Time entry, or a CRM data[0] result,
	 * in case the Function's response shape varies.
	 *
	 * @param mixed $body
	 */
	private function extractId( $body ): string {
		if ( ! is_array( $body ) ) {
			return '';
		}

		// Primary: details.output (as in the legacy contact_creation Function).
		$out = $body['details']['output'] ?? ( $body['output'] ?? '' );
		if ( is_scalar( $out ) && preg_match( '/^\d{6,}$/', (string) $out ) ) {
			return (string) $out;
		}

		// Fallback: userMessage[] entry carrying a Modified_Time.
		$um = $body['details']['userMessage'] ?? null;
		if ( is_array( $um ) ) {
			foreach ( $um as $entry ) {
				$decoded = is_string( $entry ) ? json_decode( $entry, true ) : null;
				if ( is_array( $decoded ) && isset( $decoded['Modified_Time'] ) && ! empty( $decoded['id'] ) ) {
					return (string) $decoded['id'];
				}
			}
		}

		// Fallback: CRM REST-style data[0].details.id.
		$rec = $body['data'][0] ?? null;
		if ( is_array( $rec ) && 'success' === strtolower( (string) ( $rec['status'] ?? '' ) ) ) {
			$id = (string) ( $rec['details']['id'] ?? '' );
			if ( preg_match( '/^\d{6,}$/', $id ) ) {
				return $id;
			}
		}
		return '';
	}
}
