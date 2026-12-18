<?php
/**
 * Immutable Encompass credential set.
 *
 * The single source of truth for the four values the API envelope needs:
 * jsonUser / jsonPassword (the integration account) and customerNumber /
 * customerPassword (the trade-account). Previously these were hardcoded and
 * duplicated across 6+ theme classes (customerNumber 307510, "King123!").
 *
 * @package EncompassEngine
 */

namespace EncompassEngine\Config;

defined( 'ABSPATH' ) || exit;

final class Credentials {

	/** @var string */
	private $json_user;

	/** @var string */
	private $json_password;

	/** @var string */
	private $customer_number;

	/** @var string */
	private $customer_password;

	public function __construct( $json_user, $json_password, $customer_number, $customer_password ) {
		$this->json_user         = (string) $json_user;
		$this->json_password     = (string) $json_password;
		$this->customer_number   = (string) $customer_number;
		$this->customer_password = (string) $customer_password;
	}

	public function json_user() {
		return $this->json_user;
	}

	public function json_password() {
		return $this->json_password;
	}

	public function customer_number() {
		return $this->customer_number;
	}

	public function customer_password() {
		return $this->customer_password;
	}

	/**
	 * Whether all required fields are present.
	 *
	 * @return bool
	 */
	public function is_complete() {
		return '' !== $this->json_user
			&& '' !== $this->json_password
			&& '' !== $this->customer_number
			&& '' !== $this->customer_password;
	}

	/**
	 * The `settings` envelope fragment Encompass expects, minus programName
	 * (which the client adds per request).
	 *
	 * @return array<string, string>
	 */
	public function to_settings() {
		return array(
			'jsonUser'         => $this->json_user,
			'jsonPassword'     => $this->json_password,
			'customerNumber'   => $this->customer_number,
			'customerPassword' => $this->customer_password,
		);
	}
}
