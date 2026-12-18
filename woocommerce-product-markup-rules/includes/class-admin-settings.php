<?php
/**
 * Admin settings page.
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
 * Class Admin_Settings
 *
 * Registers the WooCommerce submenu, the setting itself (via the
 * Settings API) and renders the markup rules configuration form.
 */
class Admin_Settings {

	/**
	 * Settings group used by the Settings API.
	 */
	private const OPTION_GROUP = 'wc_pmr_settings_group';

	/**
	 * Menu / page slug.
	 */
	private const PAGE_SLUG = 'wc-product-markup-rules';

	/**
	 * Hook up the admin actions.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'add_menu' ) );
		add_action( 'admin_init', array( $this, 'register_settings' ) );
	}

	/**
	 * Add the "Products Markup Rules" submenu under WooCommerce.
	 *
	 * @return void
	 */
	public function add_menu(): void {
		add_submenu_page(
			'woocommerce',
			__( 'Markup Price Settings', 'wc-product-markup-rules' ),
			__( 'Products Markup Rules', 'wc-product-markup-rules' ),
			'manage_woocommerce',
			self::PAGE_SLUG,
			array( $this, 'render_page' )
		);
	}

	/**
	 * Register the option with the Settings API.
	 *
	 * @return void
	 */
	public function register_settings(): void {
		register_setting(
			self::OPTION_GROUP,
			WC_PMR_OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize' ),
				'default'           => Markup_Calculator::get_default_settings(),
			)
		);
	}

	/**
	 * Sanitize and validate the submitted settings.
	 *
	 * The structure is rebuilt from the trusted rule definitions, so any
	 * unexpected keys in the input are discarded. Percentages are clamped
	 * to non-negative floats.
	 *
	 * @param mixed $input Raw submitted value.
	 * @return array{enabled: int, rules: array<string, array{value: float, active: int}>}
	 */
	public function sanitize( $input ): array {
		// Capability re-check on save for defence in depth.
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return Markup_Calculator::get_settings();
		}

		if ( ! is_array( $input ) ) {
			$input = array();
		}

		$clean            = array();
		$clean['enabled'] = empty( $input['enabled'] ) ? 0 : 1;
		$clean['rules']   = array();

		$submitted_rules = ( isset( $input['rules'] ) && is_array( $input['rules'] ) ) ? $input['rules'] : array();

		foreach ( Markup_Calculator::get_rule_definitions() as $key => $definition ) {
			$value  = (float) $definition['default'];
			$active = 0;

			if ( isset( $submitted_rules[ $key ] ) && is_array( $submitted_rules[ $key ] ) ) {
				if ( isset( $submitted_rules[ $key ]['value'] ) && is_numeric( $submitted_rules[ $key ]['value'] ) ) {
					$value = (float) $submitted_rules[ $key ]['value'];
				}
				$active = empty( $submitted_rules[ $key ]['active'] ) ? 0 : 1;
			}

			// Markup percentages cannot be negative.
			if ( $value < 0 ) {
				$value = 0.0;
			}

			$clean['rules'][ $key ] = array(
				'value'  => $value,
				'active' => $active,
			);
		}

		return $clean;
	}

	/**
	 * Render the settings page.
	 *
	 * @return void
	 */
	public function render_page(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'wc-product-markup-rules' ) );
		}

		$settings = Markup_Calculator::get_settings();
		$rules    = Markup_Calculator::get_rule_definitions();
		?>
		<div class="wrap">
			<h1><?php echo esc_html__( 'Markup Price Settings', 'wc-product-markup-rules' ); ?></h1>

			<form method="post" action="options.php">
				<?php
				// Outputs the nonce, action and option_page fields for this group.
				settings_fields( self::OPTION_GROUP );
				?>

				<table class="form-table" role="presentation">
					<tbody>
						<tr>
							<th scope="row">
								<?php echo esc_html__( 'Complete Markup System', 'wc-product-markup-rules' ); ?>
							</th>
							<td>
								<label for="wc_pmr_enabled">
									<input
										type="checkbox"
										id="wc_pmr_enabled"
										name="<?php echo esc_attr( WC_PMR_OPTION ); ?>[enabled]"
										value="1"
										<?php checked( 1, (int) $settings['enabled'] ); ?>
									/>
									<?php echo esc_html__( 'Enable Complete Markup System', 'wc-product-markup-rules' ); ?>
								</label>
								<p class="description">
									<?php echo esc_html__( 'When disabled, no markup is applied to any product price.', 'wc-product-markup-rules' ); ?>
								</p>
							</td>
						</tr>
					</tbody>
				</table>

				<h2><?php echo esc_html__( 'Price Range Markup Rules', 'wc-product-markup-rules' ); ?></h2>

				<table class="widefat striped" style="max-width:760px;">
					<thead>
						<tr>
							<th><?php echo esc_html__( 'Price Range', 'wc-product-markup-rules' ); ?></th>
							<th><?php echo esc_html__( 'Markup Percentage (%)', 'wc-product-markup-rules' ); ?></th>
							<th><?php echo esc_html__( 'Enabled', 'wc-product-markup-rules' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $rules as $key => $definition ) : ?>
							<?php
							$value     = isset( $settings['rules'][ $key ]['value'] ) ? (float) $settings['rules'][ $key ]['value'] : (float) $definition['default'];
							$active    = ! empty( $settings['rules'][ $key ]['active'] );
							$field_id  = 'wc_pmr_rule_' . $key;
							$value_key = sprintf( '%s[rules][%s][value]', WC_PMR_OPTION, $key );
							$active_ky = sprintf( '%s[rules][%s][active]', WC_PMR_OPTION, $key );
							?>
							<tr>
								<td><?php echo esc_html( $definition['label'] ); ?></td>
								<td>
									<input
										type="number"
										step="0.01"
										min="0"
										id="<?php echo esc_attr( $field_id ); ?>"
										name="<?php echo esc_attr( $value_key ); ?>"
										value="<?php echo esc_attr( (string) $value ); ?>"
										class="small-text"
									/>
								</td>
								<td>
									<label>
										<input
											type="checkbox"
											name="<?php echo esc_attr( $active_ky ); ?>"
											value="1"
											<?php checked( true, $active ); ?>
										/>
										<?php echo esc_html__( 'Enabled', 'wc-product-markup-rules' ); ?>
									</label>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>

				<?php submit_button( __( 'Save Markup Rules', 'wc-product-markup-rules' ) ); ?>
			</form>
		</div>
		<?php
	}
}
