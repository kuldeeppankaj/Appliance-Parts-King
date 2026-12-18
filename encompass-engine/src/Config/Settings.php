<?php
/**
 * Central plugin configuration.
 *
 * Resolves every setting from two sources, in this precedence:
 *   1. wp-config.php / PHP constants (highest — great for staging/CI and for
 *      keeping secrets out of the database entirely).
 *   2. The encrypted `encompass_engine_settings` option (managed from the
 *      admin Settings page).
 *
 * Honors the legacy constants the theme already defines (ENCOMPASS_USERNAME,
 * ENCOMPASS_PASSWORD, API_ROOT_URL, LIVE_MODE) so nothing breaks during
 * migration, plus new ENCOMPASS_CUSTOMER_NUMBER / ENCOMPASS_CUSTOMER_PASSWORD.
 *
 * @package EncompassEngine
 */

namespace EncompassEngine\Config;

use EncompassEngine\Support\Encryptor;

defined( 'ABSPATH' ) || exit;

class Settings {

	const OPTION = 'encompass_engine_settings';

	const DEFAULT_BASE_URL = 'https://test.encompass.com';
	const DEFAULT_TIMEOUT  = 60;

	/** Keys whose stored values are encrypted at rest. */
	const SECRET_KEYS = array( 'json_user', 'json_password', 'customer_password' );

	/** @var Encryptor */
	private $encryptor;

	/**
	 * Cached decrypted option array.
	 *
	 * @var array|null
	 */
	private $cache = null;

	public function __construct( Encryptor $encryptor ) {
		$this->encryptor = $encryptor;
	}

	/**
	 * API base URL (no trailing slash). Constant API_ROOT_URL wins.
	 *
	 * @return string
	 */
	public function base_url() {
		if ( defined( 'API_ROOT_URL' ) && API_ROOT_URL ) {
			return untrailingslashit( API_ROOT_URL );
		}
		$url = $this->raw( 'base_url' );
		return untrailingslashit( $url ? $url : self::DEFAULT_BASE_URL );
	}

	/**
	 * Whether the integration is in live mode.
	 *
	 * @return bool
	 */
	public function is_live() {
		if ( defined( 'LIVE_MODE' ) ) {
			return (bool) LIVE_MODE;
		}
		return (bool) $this->raw( 'live_mode' );
	}

	/**
	 * Whether the plugin should own the front-end routes/templates.
	 *
	 * Off by default so activating the plugin never changes the live site; the
	 * team flips this on (and removes the theme's duplicate rewrite rules) when
	 * ready to cut over. A constant override allows per-environment control.
	 *
	 * @return bool
	 */
	public function frontend_enabled() {
		if ( defined( 'ENCOMPASS_ENGINE_FRONTEND' ) ) {
			return (bool) ENCOMPASS_ENGINE_FRONTEND;
		}
		return (bool) $this->raw( 'frontend_enabled', false );
	}

	/**
	 * Whether the plugin owns the custom cart / WooCommerce bridge.
	 *
	 * Separate from frontend_enabled so cart can be cut over independently.
	 *
	 * @return bool
	 */
	public function cart_enabled() {
		if ( defined( 'ENCOMPASS_ENGINE_CART' ) ) {
			return (bool) ENCOMPASS_ENGINE_CART;
		}
		return (bool) $this->raw( 'cart_enabled', false );
	}

	/**
	 * The placeholder WooCommerce product id that custom Encompass lines are
	 * attached to (the theme hardcoded 41519).
	 *
	 * @return int
	 */
	public function cart_product_id() {
		if ( defined( 'ENCOMPASS_ENGINE_CART_PRODUCT_ID' ) ) {
			return (int) ENCOMPASS_ENGINE_CART_PRODUCT_ID;
		}
		$id = (int) $this->raw( 'cart_product_id', 0 );
		return $id > 0 ? $id : 41519;
	}

	/**
	 * Whether the plugin owns the order lifecycle (create / status sync /
	 * cancel / return / custom statuses). Independent toggle for a staged
	 * cutover. Constant override: ENCOMPASS_ENGINE_ORDERS.
	 *
	 * @return bool
	 */
	public function orders_enabled() {
		if ( defined( 'ENCOMPASS_ENGINE_ORDERS' ) ) {
			return (bool) ENCOMPASS_ENGINE_ORDERS;
		}
		return (bool) $this->raw( 'orders_enabled', false );
	}


	/**
	 * Contact email sent with Encompass orders (theme hardcoded
	 * support@appliancepartsking.com).
	 *
	 * @return string
	 */
	public function order_email() {
		$email = (string) $this->raw( 'order_email' );
		return $email ? $email : 'support@appliancepartsking.com';
	}

	/**
	 * Prefix for the Encompass order reference number (referenceNumber1).
	 * Default "appliance" → "appliance-{order_id}".
	 *
	 * @return string
	 */
	public function reference_prefix() {
		$prefix = (string) $this->raw( 'reference_prefix' );
		return $prefix ? $prefix : 'appliance';
	}

	/**
	 * HTTP timeout in seconds.
	 *
	 * @return int
	 */
	public function timeout() {
		$t = (int) $this->raw( 'timeout' );
		return $t > 0 ? $t : self::DEFAULT_TIMEOUT;
	}

	/**
	 * Build the credential set, constants overriding stored (decrypted) values.
	 *
	 * @return Credentials
	 */
	public function credentials() {
		$json_user         = $this->resolve_secret( 'ENCOMPASS_USERNAME', 'json_user' );
		$json_password     = $this->resolve_secret( 'ENCOMPASS_PASSWORD', 'json_password' );
		$customer_password = $this->resolve_secret( 'ENCOMPASS_CUSTOMER_PASSWORD', 'customer_password' );

		$customer_number = defined( 'ENCOMPASS_CUSTOMER_NUMBER' )
			? (string) ENCOMPASS_CUSTOMER_NUMBER
			: (string) $this->raw( 'customer_number' );

		return new Credentials( $json_user, $json_password, $customer_number, $customer_password );
	}

	/**
	 * Resolve a secret: constant first, else decrypted option value.
	 *
	 * @param string $constant Constant name to check.
	 * @param string $key      Option key.
	 * @return string
	 */
	private function resolve_secret( $constant, $key ) {
		if ( defined( $constant ) && constant( $constant ) ) {
			return (string) constant( $constant );
		}
		return (string) $this->raw( $key );
	}

	/**
	 * Read a single resolved (decrypted) option value.
	 *
	 * @param string $key     Key.
	 * @param mixed  $default Default.
	 * @return mixed
	 */
	public function raw( $key, $default = '' ) {
		$all = $this->all();
		return array_key_exists( $key, $all ) ? $all[ $key ] : $default;
	}

	/**
	 * The full decrypted settings array (constants NOT merged in here — those
	 * are applied by the typed accessors above).
	 *
	 * @return array
	 */
	public function all() {
		if ( null !== $this->cache ) {
			return $this->cache;
		}

		$stored = get_option( self::OPTION, array() );
		if ( ! is_array( $stored ) ) {
			$stored = array();
		}

		foreach ( self::SECRET_KEYS as $secret_key ) {
			if ( isset( $stored[ $secret_key ] ) && '' !== $stored[ $secret_key ] ) {
				$stored[ $secret_key ] = $this->encryptor->decrypt( $stored[ $secret_key ] );
			}
		}

		$this->cache = $stored;
		return $this->cache;
	}

	/**
	 * Persist settings, encrypting secret keys. Accepts plaintext secrets;
	 * empty secret values are ignored so a blank field doesn't wipe an
	 * existing credential.
	 *
	 * @param array $input Plaintext settings (subset allowed).
	 * @return void
	 */
	public function save( array $input ) {
		$existing = get_option( self::OPTION, array() );
		if ( ! is_array( $existing ) ) {
			$existing = array();
		}

		$merged = array_merge( $existing, array() );

		foreach ( $input as $key => $value ) {
			if ( in_array( $key, self::SECRET_KEYS, true ) ) {
				if ( '' === (string) $value ) {
					continue; // Keep the previously stored secret.
				}
				$merged[ $key ] = $this->encryptor->encrypt( (string) $value );
			} else {
				$merged[ $key ] = $value;
			}
		}

		update_option( self::OPTION, $merged, false );
		$this->cache = null; // Invalidate.
	}

	/**
	 * Whether a given setting is locked by a constant (for UI hints).
	 *
	 * @param string $key Logical key.
	 * @return bool
	 */
	public function is_overridden_by_constant( $key ) {
		$map = array(
			'base_url'          => 'API_ROOT_URL',
			'live_mode'         => 'LIVE_MODE',
			'json_user'         => 'ENCOMPASS_USERNAME',
			'json_password'     => 'ENCOMPASS_PASSWORD',
			'customer_number'   => 'ENCOMPASS_CUSTOMER_NUMBER',
			'customer_password' => 'ENCOMPASS_CUSTOMER_PASSWORD',
		);
		return isset( $map[ $key ] ) && defined( $map[ $key ] );
	}
}
