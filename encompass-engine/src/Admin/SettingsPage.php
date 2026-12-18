<?php
/**
 * Admin settings screen: WooCommerce → … → "Encompass Engine".
 *
 * Lets an admin manage the API base URL, mode, timeout and the four
 * credentials. Secrets are stored encrypted (see Config\Settings +
 * Support\Encryptor) and never echoed back into the form — a left-blank secret
 * field keeps the stored value. Where a value is pinned by a wp-config.php
 * constant, the field is shown read-only with a notice.
 *
 * Also exposes a "Test connection" action that runs a live brand-list call.
 *
 * @package EncompassEngine
 */

namespace EncompassEngine\Admin;

use EncompassEngine\Api\Client;
use EncompassEngine\Config\Settings;

defined( 'ABSPATH' ) || exit;

class SettingsPage {

	const MENU_SLUG  = 'encompass-engine';
	const NONCE      = 'encompass_engine_settings_save';
	const TEST_NONCE = 'encompass_engine_test_connection';

	/** @var Settings */
	private $settings;

	/** @var Client */
	private $client;

	public function __construct( Settings $settings, Client $client ) {
		$this->settings = $settings;
		$this->client   = $client;
	}

	/**
	 * Register menu + form/test handlers.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'admin_menu', array( $this, 'add_menu' ) );
		add_action( 'admin_post_encompass_engine_save_settings', array( $this, 'handle_save' ) );
		add_action( 'admin_post_encompass_engine_test_connection', array( $this, 'handle_test' ) );
	}

	/**
	 * @return void
	 */
	public function add_menu() {
		// Shares the parent slug, so it becomes the first ("Settings") submenu
		// under the top-level Encompass Engine menu.
		add_submenu_page(
			Menu::PARENT_SLUG,
			__( 'Settings', 'encompass-engine' ),
			__( 'Settings', 'encompass-engine' ),
			'manage_options',
			self::MENU_SLUG,
			array( $this, 'render' )
		);
	}

	/**
	 * Persist submitted settings.
	 *
	 * @return void
	 */
	public function handle_save() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'encompass-engine' ) );
		}
		check_admin_referer( self::NONCE );

		$input = array(
			'base_url'         => isset( $_POST['base_url'] ) ? esc_url_raw( wp_unslash( $_POST['base_url'] ) ) : '',
			'live_mode'        => ! empty( $_POST['live_mode'] ) ? 1 : 0,
			'frontend_enabled' => ! empty( $_POST['frontend_enabled'] ) ? 1 : 0,
			'cart_enabled'     => ! empty( $_POST['cart_enabled'] ) ? 1 : 0,
			'cart_product_id'  => isset( $_POST['cart_product_id'] ) ? absint( $_POST['cart_product_id'] ) : 0,
			'orders_enabled'   => ! empty( $_POST['orders_enabled'] ) ? 1 : 0,
			'order_email'      => isset( $_POST['order_email'] ) ? sanitize_email( wp_unslash( $_POST['order_email'] ) ) : '',
			'timeout'          => isset( $_POST['timeout'] ) ? absint( $_POST['timeout'] ) : Settings::DEFAULT_TIMEOUT,
			'customer_number'  => isset( $_POST['customer_number'] ) ? sanitize_text_field( wp_unslash( $_POST['customer_number'] ) ) : '',
		);

		// Routing rules change when the front-end toggle flips. Defer the flush
		// to the next request's init (after Rewrites has registered the rules).
		if ( $this->settings->frontend_enabled() !== (bool) $input['frontend_enabled'] ) {
			update_option( 'encompass_engine_flush_needed', 1, false );
		}

		// Secrets — only persisted when non-empty (handled in Settings::save()).
		foreach ( array( 'json_user', 'json_password', 'customer_password' ) as $secret ) {
			if ( isset( $_POST[ $secret ] ) ) {
				// Do not over-sanitize secrets; just unslash + trim.
				$input[ $secret ] = trim( (string) wp_unslash( $_POST[ $secret ] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			}
		}

		$this->settings->save( $input );

		wp_safe_redirect( add_query_arg( array( 'page' => self::MENU_SLUG, 'updated' => '1' ), admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * Run a live connection test, then redirect with the result.
	 *
	 * @return void
	 */
	public function handle_test() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'encompass-engine' ) );
		}
		check_admin_referer( self::TEST_NONCE );

		$result = $this->client->test_connection();

		set_transient(
			'encompass_engine_test_result',
			array(
				'ok'      => (bool) $result['ok'],
				'message' => (string) $result['message'],
			),
			60
		);

		wp_safe_redirect( add_query_arg( array( 'page' => self::MENU_SLUG, 'tested' => '1' ), admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * Render the settings screen.
	 *
	 * @return void
	 */
	public function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$creds       = $this->settings->credentials();
		$has_secret  = static function ( $val ) {
			return '' !== $val ? '••••••••' : '';
		};
		$test_result = get_transient( 'encompass_engine_test_result' );
		delete_transient( 'encompass_engine_test_result' );
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Encompass Engine', 'encompass-engine' ); ?></h1>

			<?php if ( isset( $_GET['updated'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Settings saved.', 'encompass-engine' ); ?></p></div>
			<?php endif; ?>

			<?php if ( is_array( $test_result ) ) : ?>
				<div class="notice notice-<?php echo $test_result['ok'] ? 'success' : 'error'; ?> is-dismissible">
					<p><strong><?php esc_html_e( 'Connection test:', 'encompass-engine' ); ?></strong> <?php echo esc_html( $test_result['message'] ); ?></p>
				</div>
			<?php endif; ?>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="encompass_engine_save_settings" />
				<?php wp_nonce_field( self::NONCE ); ?>

				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="ee-base-url"><?php esc_html_e( 'API Base URL', 'encompass-engine' ); ?></label></th>
						<td>
							<input name="base_url" id="ee-base-url" type="url" class="regular-text"
								value="<?php echo esc_attr( $this->settings->base_url() ); ?>"
								<?php disabled( $this->settings->is_overridden_by_constant( 'base_url' ) ); ?> />
							<?php $this->constant_hint( 'base_url', 'API_ROOT_URL' ); ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Live mode', 'encompass-engine' ); ?></th>
						<td>
							<label>
								<input name="live_mode" type="checkbox" value="1"
									<?php checked( $this->settings->is_live() ); ?>
									<?php disabled( $this->settings->is_overridden_by_constant( 'live_mode' ) ); ?> />
								<?php esc_html_e( 'Use live Encompass environment', 'encompass-engine' ); ?>
							</label>
							<?php $this->constant_hint( 'live_mode', 'LIVE_MODE' ); ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="ee-timeout"><?php esc_html_e( 'HTTP timeout (seconds)', 'encompass-engine' ); ?></label></th>
						<td><input name="timeout" id="ee-timeout" type="number" min="5" max="600" value="<?php echo esc_attr( $this->settings->timeout() ); ?>" /></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Front-end routing', 'encompass-engine' ); ?></th>
						<td>
							<label>
								<input name="frontend_enabled" type="checkbox" value="1"
									<?php checked( $this->settings->frontend_enabled() ); ?>
									<?php disabled( defined( 'ENCOMPASS_ENGINE_FRONTEND' ) ); ?> />
								<?php esc_html_e( 'Let the plugin own the catalogue routes & templates (search, model, product, exploded view)', 'encompass-engine' ); ?>
							</label>
							<p class="description">
								<?php esc_html_e( 'Leave OFF until you are ready to cut over. When ON, remove the duplicate rewrite rules from the theme to avoid conflicts.', 'encompass-engine' ); ?>
								<?php if ( defined( 'ENCOMPASS_ENGINE_FRONTEND' ) ) : ?>
									<br><?php esc_html_e( 'Locked by constant', 'encompass-engine' ); ?> <code>ENCOMPASS_ENGINE_FRONTEND</code>.
								<?php endif; ?>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Cart integration', 'encompass-engine' ); ?></th>
						<td>
							<label>
								<input name="cart_enabled" type="checkbox" value="1"
									<?php checked( $this->settings->cart_enabled() ); ?>
									<?php disabled( defined( 'ENCOMPASS_ENGINE_CART' ) ); ?> />
								<?php esc_html_e( 'Let the plugin own the custom cart & WooCommerce bridge (add-to-cart, pricing, symptoms, stock checks)', 'encompass-engine' ); ?>
							</label>
							<p class="description">
								<?php esc_html_e( 'When ON, remove the equivalent cart hooks from the theme to avoid double-processing.', 'encompass-engine' ); ?>
								<?php if ( defined( 'ENCOMPASS_ENGINE_CART' ) ) : ?>
									<br><?php esc_html_e( 'Locked by constant', 'encompass-engine' ); ?> <code>ENCOMPASS_ENGINE_CART</code>.
								<?php endif; ?>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="ee-cart-product"><?php esc_html_e( 'Cart placeholder product ID', 'encompass-engine' ); ?></label></th>
						<td>
							<input name="cart_product_id" id="ee-cart-product" type="number" min="0" value="<?php echo esc_attr( $this->settings->cart_product_id() ); ?>"
								<?php disabled( defined( 'ENCOMPASS_ENGINE_CART_PRODUCT_ID' ) ); ?> />
							<p class="description"><?php esc_html_e( 'The WooCommerce product all custom Encompass lines attach to (default 41519).', 'encompass-engine' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Order lifecycle', 'encompass-engine' ); ?></th>
						<td>
							<label>
								<input name="orders_enabled" type="checkbox" value="1"
									<?php checked( $this->settings->orders_enabled() ); ?>
									<?php disabled( defined( 'ENCOMPASS_ENGINE_ORDERS' ) ); ?> />
								<?php esc_html_e( 'Let the plugin create Encompass orders, sync statuses, and handle cancellations', 'encompass-engine' ); ?>
							</label>
							<p class="description">
								<?php esc_html_e( 'When ON, remove the theme order classes (EncompassOrderCreate, the status cron, the cancel class) to avoid double submission.', 'encompass-engine' ); ?>
								<?php if ( defined( 'ENCOMPASS_ENGINE_ORDERS' ) ) : ?>
									<br><?php esc_html_e( 'Locked by constant', 'encompass-engine' ); ?> <code>ENCOMPASS_ENGINE_ORDERS</code>.
								<?php endif; ?>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="ee-order-email"><?php esc_html_e( 'Order contact email', 'encompass-engine' ); ?></label></th>
						<td><input name="order_email" id="ee-order-email" type="email" class="regular-text" value="<?php echo esc_attr( $this->settings->order_email() ); ?>" /></td>
					</tr>
					<tr><th colspan="2"><h2><?php esc_html_e( 'Credentials', 'encompass-engine' ); ?></h2></th></tr>

					<tr>
						<th scope="row"><label for="ee-json-user"><?php esc_html_e( 'JSON User', 'encompass-engine' ); ?></label></th>
						<td>
							<input name="json_user" id="ee-json-user" type="text" class="regular-text" autocomplete="off"
								placeholder="<?php echo esc_attr( $has_secret( $creds->json_user() ) ); ?>"
								<?php disabled( $this->settings->is_overridden_by_constant( 'json_user' ) ); ?> />
							<?php $this->secret_hint( 'json_user', 'ENCOMPASS_USERNAME' ); ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="ee-json-pass"><?php esc_html_e( 'JSON Password', 'encompass-engine' ); ?></label></th>
						<td>
							<input name="json_password" id="ee-json-pass" type="password" class="regular-text" autocomplete="new-password"
								placeholder="<?php echo esc_attr( $has_secret( $creds->json_password() ) ); ?>"
								<?php disabled( $this->settings->is_overridden_by_constant( 'json_password' ) ); ?> />
							<?php $this->secret_hint( 'json_password', 'ENCOMPASS_PASSWORD' ); ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="ee-cust-num"><?php esc_html_e( 'Customer Number', 'encompass-engine' ); ?></label></th>
						<td>
							<input name="customer_number" id="ee-cust-num" type="text" class="regular-text"
								value="<?php echo esc_attr( $creds->customer_number() ); ?>"
								<?php disabled( $this->settings->is_overridden_by_constant( 'customer_number' ) ); ?> />
							<?php $this->constant_hint( 'customer_number', 'ENCOMPASS_CUSTOMER_NUMBER' ); ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="ee-cust-pass"><?php esc_html_e( 'Customer Password', 'encompass-engine' ); ?></label></th>
						<td>
							<input name="customer_password" id="ee-cust-pass" type="password" class="regular-text" autocomplete="new-password"
								placeholder="<?php echo esc_attr( $has_secret( $creds->customer_password() ) ); ?>"
								<?php disabled( $this->settings->is_overridden_by_constant( 'customer_password' ) ); ?> />
							<?php $this->secret_hint( 'customer_password', 'ENCOMPASS_CUSTOMER_PASSWORD' ); ?>
						</td>
					</tr>
				</table>

				<?php submit_button( __( 'Save settings', 'encompass-engine' ) ); ?>
			</form>

			<hr />
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="encompass_engine_test_connection" />
				<?php wp_nonce_field( self::TEST_NONCE ); ?>
				<?php submit_button( __( 'Test connection', 'encompass-engine' ), 'secondary', 'submit', false ); ?>
				<p class="description"><?php esc_html_e( 'Runs a live brand-list call against Encompass using the current settings.', 'encompass-engine' ); ?></p>
			</form>
		</div>
		<?php
	}

	/**
	 * Print a "set via constant" hint for a non-secret field.
	 *
	 * @param string $key      Logical key.
	 * @param string $constant Constant name.
	 * @return void
	 */
	private function constant_hint( $key, $constant ) {
		if ( $this->settings->is_overridden_by_constant( $key ) ) {
			printf(
				'<p class="description">%s <code>%s</code> %s</p>',
				esc_html__( 'Locked by constant', 'encompass-engine' ),
				esc_html( $constant ),
				esc_html__( 'in wp-config.php.', 'encompass-engine' )
			);
		}
	}

	/**
	 * Print a hint for a secret field (constant note + "leave blank to keep").
	 *
	 * @param string $key      Logical key.
	 * @param string $constant Constant name.
	 * @return void
	 */
	private function secret_hint( $key, $constant ) {
		if ( $this->settings->is_overridden_by_constant( $key ) ) {
			$this->constant_hint( $key, $constant );
			return;
		}
		printf( '<p class="description">%s</p>', esc_html__( 'Leave blank to keep the stored value. Stored encrypted.', 'encompass-engine' ) );
	}
}
