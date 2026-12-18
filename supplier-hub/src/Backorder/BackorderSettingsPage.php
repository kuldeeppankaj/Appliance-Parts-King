<?php

declare( strict_types=1 );

namespace SupplierHub\Backorder;

/**
 * Admin switches for the Backorder module (Settings → Supplier Hub Backorder).
 * Own option + own page: no change to the Hub's Settings / SettingsPage.
 */
final class BackorderSettingsPage {

	private const PAGE  = 'supplier-hub-backorder';
	private const GROUP = 'supplier_hub_backorder_group';

	public function register(): void {
		add_action( 'admin_menu', array( $this, 'addPage' ) );
		add_action( 'admin_init', array( $this, 'registerSetting' ) );
	}

	public function addPage(): void {
		add_options_page(
			__( 'Supplier Hub Backorder', 'supplier-hub' ),
			__( 'SH Backorder', 'supplier-hub' ),
			'manage_options',
			self::PAGE,
			array( $this, 'render' )
		);
	}

	public function registerSetting(): void {
		register_setting(
			self::GROUP,
			BackorderConfig::OPTION_KEY,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize' ),
				'default'           => array(),
			)
		);
	}

	/**
	 * @param mixed $input
	 * @return array<string,mixed>
	 */
	public function sanitize( $input ): array {
		$input = is_array( $input ) ? $input : array();
		$label = isset( $input['zoho_line_status'] ) ? sanitize_text_field( (string) $input['zoho_line_status'] ) : '';

		return array(
			'msupply_enabled'   => empty( $input['msupply_enabled'] ) ? 0 : 1,
			'encompass_enabled' => empty( $input['encompass_enabled'] ) ? 0 : 1,
			'zoho_line_status'  => '' !== $label ? $label : 'back order',
		);
	}

	public function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$cfg = BackorderConfig::all();
		$key = BackorderConfig::OPTION_KEY;
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Supplier Hub — Backorder', 'supplier-hub' ); ?></h1>
			<p><?php esc_html_e( 'Let customers order parts that are currently out of stock. The order is placed with the supplier through the normal order API and ships once the item is in stock. Off by default; each supplier is independent.', 'supplier-hub' ); ?></p>
			<form method="post" action="options.php">
				<?php settings_fields( self::GROUP ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'mSupply backorders', 'supplier-hub' ); ?></th>
						<td><label><input type="checkbox" name="<?php echo esc_attr( $key ); ?>[msupply_enabled]" value="1" <?php checked( ! empty( $cfg['msupply_enabled'] ) ); ?>> <?php esc_html_e( 'Allow backorders for out-of-stock mSupply parts', 'supplier-hub' ); ?></label></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Encompass backorders', 'supplier-hub' ); ?></th>
						<td><label><input type="checkbox" name="<?php echo esc_attr( $key ); ?>[encompass_enabled]" value="1" <?php checked( ! empty( $cfg['encompass_enabled'] ) ); ?>> <?php esc_html_e( 'Allow backorders for out-of-stock Encompass parts', 'supplier-hub' ); ?></label></td>
					</tr>
					<tr>
						<th scope="row"><label for="shub-bo-zoho"><?php esc_html_e( 'Zoho line status', 'supplier-hub' ); ?></label></th>
						<td>
							<input id="shub-bo-zoho" type="text" class="regular-text" name="<?php echo esc_attr( $key ); ?>[zoho_line_status]" value="<?php echo esc_attr( (string) $cfg['zoho_line_status'] ); ?>">
							<p class="description"><?php esc_html_e( 'Sent as Product_Details Line_Status for backorder lines (Zoho sends the customer email).', 'supplier-hub' ); ?></p>
						</td>
					</tr>
				</table>
				<?php submit_button(); ?>
			</form>
		</div>
		<?php
	}
}
