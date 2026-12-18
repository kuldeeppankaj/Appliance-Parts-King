<?php

declare( strict_types=1 );

namespace SupplierHub\Zoho;

/**
 * Hub Zoho admin page — credentials + sync toggles. Shared config for all Zoho
 * modules (contacts now; products/orders later). Settings → "Supplier Hub Zoho".
 */
final class ZohoSettingsPage {

	private const MENU_SLUG = 'supplier-hub-zoho';
	private const NONCE     = 'shub_zoho_settings';

	public function register(): void {
		add_action( 'admin_menu', array( $this, 'addMenu' ) );
		add_action( 'admin_post_shub_zoho_save', array( $this, 'handleSave' ) );
	}

	public function addMenu(): void {
		add_submenu_page(
			'options-general.php',
			__( 'Supplier Hub — Zoho', 'supplier-hub' ),
			__( 'Supplier Hub Zoho', 'supplier-hub' ),
			'manage_options',
			self::MENU_SLUG,
			array( $this, 'render' )
		);
	}

	public function handleSave(): void {
		if ( ! current_user_can( 'manage_options' ) || ! check_admin_referer( self::NONCE ) ) {
			wp_die( 'Not allowed.' );
		}
		ZohoConfig::save( wp_unslash( $_POST ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		wp_safe_redirect( add_query_arg( array( 'page' => self::MENU_SLUG, 'saved' => '1' ), admin_url( 'options-general.php' ) ) );
		exit;
	}

	public function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$c    = ZohoConfig::all();
		$mask = static fn ( string $v ): string => '' !== $v ? '••••••••' : '';
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Supplier Hub — Zoho CRM', 'supplier-hub' ); ?></h1>
			<?php if ( ! empty( $_GET['saved'] ) ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Settings saved.', 'supplier-hub' ); ?></p></div>
			<?php endif; ?>

			<p>
				<strong><?php esc_html_e( 'Status:', 'supplier-hub' ); ?></strong>
				<?php echo ZohoConfig::isConfigured()
					? '<span style="color:#1a7f37;">' . esc_html__( 'credentials set', 'supplier-hub' ) . '</span>'
					: '<span style="color:#d63638;">' . esc_html__( 'not configured', 'supplier-hub' ) . '</span>'; ?>
			</p>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="shub_zoho_save">
				<?php wp_nonce_field( self::NONCE ); ?>

				<h2><?php esc_html_e( 'Sync', 'supplier-hub' ); ?></h2>
				<table class="form-table">
					<tr>
						<th><?php esc_html_e( 'Enable Zoho sync', 'supplier-hub' ); ?></th>
						<td><label><input type="checkbox" name="enabled" value="1" <?php checked( ! empty( $c['enabled'] ) ); ?>> <?php esc_html_e( 'Master switch for all Hub Zoho syncing', 'supplier-hub' ); ?></label></td>
					</tr>
					<tr>
						<th><?php esc_html_e( 'Sync contacts', 'supplier-hub' ); ?></th>
						<td><label><input type="checkbox" name="sync_contacts" value="1" <?php checked( ! empty( $c['sync_contacts'] ) ); ?>> <?php esc_html_e( 'On register / profile / address update', 'supplier-hub' ); ?></label></td>
					</tr>
				</table>

				<h2><?php esc_html_e( 'OAuth credentials', 'supplier-hub' ); ?></h2>
				<p class="description"><?php esc_html_e( 'Leave secret fields blank when re-saving to keep the stored value.', 'supplier-hub' ); ?></p>
				<table class="form-table">
					<tr>
						<th><label><?php esc_html_e( 'Client ID', 'supplier-hub' ); ?></label></th>
						<td><input type="text" class="regular-text" name="client_id" value="<?php echo esc_attr( $c['client_id'] ); ?>"></td>
					</tr>
					<tr>
						<th><label><?php esc_html_e( 'Client Secret', 'supplier-hub' ); ?></label></th>
						<td><input type="password" class="regular-text" name="client_secret" value="" autocomplete="new-password" placeholder="<?php echo esc_attr( $mask( $c['client_secret'] ) ); ?>"></td>
					</tr>
					<tr>
						<th><label><?php esc_html_e( 'Refresh Token', 'supplier-hub' ); ?></label></th>
						<td><input type="password" class="regular-text" name="refresh_token" value="" autocomplete="new-password" placeholder="<?php echo esc_attr( $mask( $c['refresh_token'] ) ); ?>"></td>
					</tr>
					<tr>
						<th><label><?php esc_html_e( 'Token endpoint', 'supplier-hub' ); ?></label></th>
						<td><input type="url" class="large-text" name="token_endpoint" value="<?php echo esc_attr( $c['token_endpoint'] ); ?>"></td>
					</tr>
					<tr>
						<th><label><?php esc_html_e( 'CRM API base URL', 'supplier-hub' ); ?></label></th>
						<td><input type="url" class="large-text" name="api_endpoint" value="<?php echo esc_attr( $c['api_endpoint'] ); ?>"></td>
					</tr>
				</table>

				<h2><?php esc_html_e( 'Functions (apikey)', 'supplier-hub' ); ?></h2>
				<table class="form-table">
					<tr>
						<th><label><?php esc_html_e( 'Functions API key (zapikey)', 'supplier-hub' ); ?></label></th>
						<td><input type="password" class="regular-text" name="functions_api_key" value="" autocomplete="new-password" placeholder="<?php echo esc_attr( $mask( $c['functions_api_key'] ) ); ?>"></td>
					</tr>
					<tr>
						<th><label><?php esc_html_e( 'Contact create/update URL', 'supplier-hub' ); ?></label></th>
						<td><input type="url" class="large-text" name="fn_contact_url" value="<?php echo esc_attr( $c['fn_contact_url'] ); ?>"></td>
					</tr>
					<tr>
						<th><label><?php esc_html_e( 'Encompass product URL', 'supplier-hub' ); ?></label></th>
						<td><input type="url" class="large-text" name="fn_encompass_product_url" value="<?php echo esc_attr( $c['fn_encompass_product_url'] ); ?>"></td>
					</tr>
				</table>

				<?php submit_button(); ?>
			</form>
		</div>
		<?php
	}
}
