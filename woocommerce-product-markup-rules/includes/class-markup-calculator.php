<?php
/**
 * Markup calculation logic.
 *
 * @package WC_Product_Markup_Rules
 */

declare( strict_types=1 );

namespace WC_Product_Markup_Rules;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Markup_Calculator
 *
 * Holds the rule definitions, default settings and the core
 * price calculation used throughout the plugin.
 */
class Markup_Calculator {

	/**
	 * Ordered rule definitions.
	 *
	 * Each entry maps an internal rule key to its upper price bound
	 * (inclusive), default markup percentage and human-readable label.
	 *
	 * `null` as the limit denotes the "above the last bound" catch-all rule.
	 *
	 * @return array<string, array{limit: float|null, default: float, label: string}>
	 */
	public static function get_rule_definitions(): array {
		return array(
			'upto_5'    => array(
				'limit'   => 5.0,
				'default' => 300.0,
				'label'   => __( '0 – 5 USD', 'wc-product-markup-rules' ),
			),
			'upto_10'   => array(
				'limit'   => 10.0,
				'default' => 200.0,
				'label'   => __( '5 – 10 USD', 'wc-product-markup-rules' ),
			),
			'upto_20'   => array(
				'limit'   => 20.0,
				'default' => 75.0,
				'label'   => __( '10 – 20 USD', 'wc-product-markup-rules' ),
			),
			'upto_50'   => array(
				'limit'   => 50.0,
				'default' => 50.0,
				'label'   => __( '20 – 50 USD', 'wc-product-markup-rules' ),
			),
			'upto_100'  => array(
				'limit'   => 100.0,
				'default' => 35.0,
				'label'   => __( '50 – 100 USD', 'wc-product-markup-rules' ),
			),
			'upto_200'  => array(
				'limit'   => 200.0,
				'default' => 30.0,
				'label'   => __( '100 – 200 USD', 'wc-product-markup-rules' ),
			),
			'above_200' => array(
				'limit'   => null,
				'default' => 25.0,
				'label'   => __( 'Above 200 USD', 'wc-product-markup-rules' ),
			),
		);
	}

	/**
	 * Build the default settings array.
	 *
	 * @return array{enabled: int, rules: array<string, array{value: float, active: int}>}
	 */
	public static function get_default_settings(): array {
		$rules = array();

		foreach ( self::get_rule_definitions() as $key => $definition ) {
			$rules[ $key ] = array(
				'value'  => (float) $definition['default'],
				'active' => 1,
			);
		}

		return array(
			'enabled' => 1,
			'rules'   => $rules,
		);
	}

	/**
	 * Retrieve the stored settings merged with sane defaults.
	 *
	 * Guarantees every rule key is present so callers never have to
	 * defensively check for missing array offsets.
	 *
	 * @return array{enabled: int, rules: array<string, array{value: float, active: int}>}
	 */
	/** In-request memo of the resolved settings (invalidated on option update). */
	private static ?array $settings_cache = null;

	/**
	 * Clear the in-request settings memo. Hooked to the option update so a save
	 * takes effect immediately within the same request.
	 */
	public static function flush_cache(): void {
		self::$settings_cache = null;
	}

	public static function get_settings(): array {
		// Resolved once per request — this method is called for every product's
		// price (multiple getters × many products on shop/search pages).
		if ( null !== self::$settings_cache ) {
			return self::$settings_cache;
		}

		$defaults = self::get_default_settings();
		$stored   = get_option( WC_PMR_OPTION, array() );

		if ( ! is_array( $stored ) ) {
			$stored = array();
		}

		$settings            = array();
		$settings['enabled'] = isset( $stored['enabled'] ) ? (int) (bool) $stored['enabled'] : $defaults['enabled'];
		$settings['rules']   = array();

		$stored_rules = ( isset( $stored['rules'] ) && is_array( $stored['rules'] ) ) ? $stored['rules'] : array();

		foreach ( $defaults['rules'] as $key => $default_rule ) {
			$value  = $default_rule['value'];
			$active = $default_rule['active'];

			if ( isset( $stored_rules[ $key ] ) && is_array( $stored_rules[ $key ] ) ) {
				if ( isset( $stored_rules[ $key ]['value'] ) ) {
					$value = (float) $stored_rules[ $key ]['value'];
				}
				$active = isset( $stored_rules[ $key ]['active'] ) ? (int) (bool) $stored_rules[ $key ]['active'] : 0;
			}

			$settings['rules'][ $key ] = array(
				'value'  => $value,
				'active' => $active,
			);
		}

		self::$settings_cache = $settings;

		return $settings;
	}

	/**
	 * Resolve the rule key that applies to a given price.
	 *
	 * @param float $price Base product price.
	 * @return string Rule key (e.g. "upto_5", "above_200").
	 */
	public static function get_rule_key_for_price( float $price ): string {
		foreach ( self::get_rule_definitions() as $key => $definition ) {
			if ( null === $definition['limit'] ) {
				return $key;
			}

			if ( $price <= $definition['limit'] ) {
				return $key;
			}
		}

		// Fallback (should never be reached because of the catch-all rule).
		return 'above_200';
	}

	/**
	 * Calculate the marked-up price for a base price.
	 *
	 * Returns the original price unchanged when the system is disabled,
	 * when the matching rule is inactive, or when the price is not a
	 * positive number.
	 *
	 * Formula: final = price + ( price * percentage / 100 ).
	 *
	 * @param float $price Base price to mark up.
	 * @return float Final (possibly marked-up) price.
	 */
	public static function get_markup_price( float $price ): float {
		if ( $price <= 0 ) {
			return $price;
		}

		$settings = self::get_settings();

		if ( empty( $settings['enabled'] ) ) {
			return $price;
		}

		$rule_key = self::get_rule_key_for_price( $price );

		if ( empty( $settings['rules'][ $rule_key ]['active'] ) ) {
			return $price;
		}

		$percentage = (float) $settings['rules'][ $rule_key ]['value'];
		$final      = $price + ( $price * $percentage / 100 );

		/**
		 * Filter the calculated markup price.
		 *
		 * @param float  $final      Calculated final price.
		 * @param float  $price      Original base price.
		 * @param string $rule_key   Matched rule key.
		 * @param float  $percentage Applied markup percentage.
		 */
		return (float) apply_filters( 'wc_pmr_markup_price', $final, $price, $rule_key, $percentage );
	}
}
