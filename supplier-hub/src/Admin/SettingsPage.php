<?php

declare( strict_types=1 );

namespace SupplierHub\Admin;

use SupplierHub\Support\Settings;

/**
 * Supplier Hub admin settings page.
 *
 * Currently surfaces the Module 5 location settings (Google Geocoding API key +
 * enable toggle). Kept intentionally small; other Hub settings can be added as
 * additional sections/fields over time.
 *
 * Registered under Settings → Supplier Hub. Writes into the same
 * Settings::OPTION_KEY array the rest of the plugin reads.
 */
final class SettingsPage {

	private const MENU_SLUG   = 'supplier-hub-settings';
	private const OPTION_GROUP = 'supplier_hub_settings_group';

	public function __construct(
		private readonly Settings $settings,
	) {}

	public function register(): void {
		add_action( 'admin_menu', array( $this, 'addMenu' ) );
		add_action( 'admin_init', array( $this, 'registerSettings' ) );
	}

	public function addMenu(): void {
		add_options_page(
			__( 'Supplier Hub', 'supplier-hub' ),
			__( 'Supplier Hub', 'supplier-hub' ),
			'manage_options',
			self::MENU_SLUG,
			array( $this, 'render' )
		);
	}

	/**
	 * Register the option + fields. We persist the whole Settings option array,
	 * merging our fields into it via sanitize so unrelated settings survive.
	 */
	public function registerSettings(): void {
		register_setting(
			self::OPTION_GROUP,
			Settings::OPTION_KEY,
			array( 'sanitize_callback' => array( $this, 'sanitize' ) )
		);

		add_settings_section(
			'supplier_hub_location',
			__( 'Location-based inventory (Module 5)', 'supplier-hub' ),
			static function (): void {
				echo '<p>' . esc_html__(
					'Show each customer stock from the warehouse nearest to them. Requires a Google Geocoding API key. When disabled or unconfigured, the storefront shows the combined all-warehouse total (current behaviour).',
					'supplier-hub'
				) . '</p>';
			},
			self::MENU_SLUG
		);

		add_settings_field(
			'location_inventory_enabled',
			__( 'Enable location inventory', 'supplier-hub' ),
			array( $this, 'renderEnabledField' ),
			self::MENU_SLUG,
			'supplier_hub_location'
		);

		add_settings_field(
			'google_geocoding_api_key',
			__( 'Google Geocoding API key', 'supplier-hub' ),
			array( $this, 'renderKeyField' ),
			self::MENU_SLUG,
			'supplier_hub_location'
		);
	}

	public function renderEnabledField(): void {
		$checked = (bool) $this->settings->get( 'location_inventory_enabled', false );
		printf(
			'<label><input type="checkbox" name="%1$s[location_inventory_enabled]" value="1" %2$s /> %3$s</label>',
			esc_attr( Settings::OPTION_KEY ),
			checked( $checked, true, false ),
			esc_html__( 'Rank warehouses by distance to the customer.', 'supplier-hub' )
		);
	}

	public function renderKeyField(): void {
		$value  = $this->settings->google_geocoding_api_key();
		$hasKey = '' !== $value;

		// Never echo the real key back to the browser. Show a masked preview as
		// the placeholder; leave the input empty so submitting blank means
		// "keep the existing key" (see sanitize()).
		$masked = $hasKey ? self::maskKey( $value ) : __( 'No key set', 'supplier-hub' );

		printf(
			'<input type="text" class="regular-text" name="%1$s[google_geocoding_api_key]" value="" placeholder="%2$s" autocomplete="off" />',
			esc_attr( Settings::OPTION_KEY ),
			esc_attr( $masked )
		);

		if ( $hasKey ) {
			echo '<p class="description">' . esc_html(
				sprintf(
					/* translators: %s: masked API key */
					__( 'A key is saved (%s). Leave blank to keep it, type a new key to replace it, or enter "clear" to remove it.', 'supplier-hub' ),
					$masked
				)
			) . '</p>';
		} else {
			echo '<p class="description">' . esc_html__(
				'Server-side key. In Google Cloud, restrict it to the Geocoding API. Leave blank to disable geocoding.',
				'supplier-hub'
			) . '</p>';
		}
	}

	/**
	 * Mask a secret for display: keep the first few chars, replace the rest with
	 * dots. e.g. "APXR233abcdef..." -> "APXR2•••••••••••".
	 */
	public static function maskKey( string $key ): string {
		$key = trim( $key );
		$len = strlen( $key );
		if ( 0 === $len ) {
			return '';
		}
		// Reveal at most 5 leading chars (fewer for short keys), mask the rest.
		$reveal = min( 5, (int) floor( $len / 3 ) );
		$reveal = max( 1, $reveal );

		return substr( $key, 0, $reveal ) . str_repeat( '•', max( 4, $len - $reveal ) );
	}

	/**
	 * Merge submitted fields into the existing settings array (so we never drop
	 * markup rules, placeholder id, etc.).
	 *
	 * @param mixed $input
	 * @return array<string,mixed>
	 */
	public function sanitize( $input ): array {
		$current = $this->settings->all();

		$submitted = is_array( $input ) ? $input : array();

		$current['location_inventory_enabled'] = ! empty( $submitted['location_inventory_enabled'] );

		// The key input is rendered empty (only a masked placeholder is shown), so:
		//   - blank submit  -> keep the existing key (don't wipe it),
		//   - "clear"       -> explicitly remove the key,
		//   - anything else -> the new key.
		$typed    = isset( $submitted['google_geocoding_api_key'] )
			? sanitize_text_field( (string) $submitted['google_geocoding_api_key'] )
			: '';
		$existing = (string) ( $current['google_geocoding_api_key'] ?? '' );

		if ( '' === $typed ) {
			$current['google_geocoding_api_key'] = $existing; // keep
		} elseif ( 0 === strcasecmp( $typed, 'clear' ) ) {
			$current['google_geocoding_api_key'] = ''; // remove
		} else {
			$current['google_geocoding_api_key'] = $typed; // replace
		}

		return $current;
	}

	public function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		?>
		<div class="wrap">
			<h1><?php echo esc_html__( 'Supplier Hub Settings', 'supplier-hub' ); ?></h1>
			<form method="post" action="options.php">
				<?php
				settings_fields( self::OPTION_GROUP );
				do_settings_sections( self::MENU_SLUG );
				submit_button();
				?>
			</form>
		</div>
		<?php
	}
}
