<?php
/**
 * Admin screen: Settings → "Encompass Cache".
 *
 * Shows the active backend, table row count / size / expired rows / per-group
 * breakdown, and provides flush controls (all, a single group, or reap expired
 * now). This is the observability the theme's opaque /include/db/ folder never
 * had.
 *
 * @package EncompassEngine
 */

namespace EncompassEngine\Admin;

use EncompassEngine\Cache\Cache;
use EncompassEngine\Cache\Groups;
use EncompassEngine\Support\Schema;

defined( 'ABSPATH' ) || exit;

class CacheToolsPage {

	const MENU_SLUG = 'encompass-engine-cache';
	const NONCE     = 'encompass_engine_cache_action';

	/** @var Cache */
	private $cache;

	public function __construct( Cache $cache ) {
		$this->cache = $cache;
	}

	/**
	 * @return void
	 */
	public function register() {
		add_action( 'admin_menu', array( $this, 'add_menu' ) );
		add_action( 'admin_post_encompass_engine_cache_action', array( $this, 'handle_action' ) );
	}

	/**
	 * @return void
	 */
	public function add_menu() {
		add_submenu_page(
			Menu::PARENT_SLUG,
			__( 'Cache', 'encompass-engine' ),
			__( 'Cache', 'encompass-engine' ),
			'manage_options',
			self::MENU_SLUG,
			array( $this, 'render' )
		);
	}

	/**
	 * Handle flush / purge actions.
	 *
	 * @return void
	 */
	public function handle_action() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'encompass-engine' ) );
		}
		check_admin_referer( self::NONCE );

		$op    = isset( $_POST['op'] ) ? sanitize_key( wp_unslash( $_POST['op'] ) ) : '';
		$group = isset( $_POST['group'] ) ? sanitize_key( wp_unslash( $_POST['group'] ) ) : '';
		$msg   = '';

		switch ( $op ) {
			case 'flush_all':
				$this->cache->flush();
				$msg = __( 'All cache entries flushed.', 'encompass-engine' );
				break;
			case 'flush_group':
				if ( in_array( $group, Groups::all(), true ) ) {
					$this->cache->flush( $group );
					/* translators: %s: cache group name */
					$msg = sprintf( __( 'Flushed cache group "%s".', 'encompass-engine' ), $group );
				}
				break;
			case 'purge_expired':
				$removed = Schema::purge_expired();
				/* translators: %d: number of rows */
				$msg = sprintf( __( 'Reaped %d expired row(s).', 'encompass-engine' ), $removed );
				break;
		}

		set_transient( 'encompass_engine_cache_msg', $msg, 60 );
		wp_safe_redirect( add_query_arg( array( 'page' => self::MENU_SLUG ), admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * @return void
	 */
	public function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$stats = $this->cache->stats();
		$table = $stats['table'];
		$msg   = get_transient( 'encompass_engine_cache_msg' );
		delete_transient( 'encompass_engine_cache_msg' );
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Encompass Cache', 'encompass-engine' ); ?></h1>

			<?php if ( $msg ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php echo esc_html( $msg ); ?></p></div>
			<?php endif; ?>

			<h2><?php esc_html_e( 'Status', 'encompass-engine' ); ?></h2>
			<table class="widefat striped" style="max-width:640px">
				<tbody>
					<tr>
						<th><?php esc_html_e( 'Active backend', 'encompass-engine' ); ?></th>
						<td><code><?php echo esc_html( $stats['using_object'] ? 'Object cache (Redis/Memcached)' : 'Database table' ); ?></code></td>
					</tr>
					<tr>
						<th><?php esc_html_e( 'Table rows', 'encompass-engine' ); ?></th>
						<td><?php echo esc_html( number_format_i18n( $table['rows'] ) ); ?></td>
					</tr>
					<tr>
						<th><?php esc_html_e( 'Expired (awaiting GC)', 'encompass-engine' ); ?></th>
						<td><?php echo esc_html( number_format_i18n( $table['expired'] ) ); ?></td>
					</tr>
					<tr>
						<th><?php esc_html_e( 'Table size', 'encompass-engine' ); ?></th>
						<td><?php echo esc_html( $table['size_human'] ); ?></td>
					</tr>
				</tbody>
			</table>

			<?php if ( ! empty( $table['by_group'] ) ) : ?>
				<h2><?php esc_html_e( 'Rows by group', 'encompass-engine' ); ?></h2>
				<table class="widefat striped" style="max-width:640px">
					<thead><tr><th><?php esc_html_e( 'Group', 'encompass-engine' ); ?></th><th><?php esc_html_e( 'Rows', 'encompass-engine' ); ?></th><th></th></tr></thead>
					<tbody>
						<?php foreach ( $table['by_group'] as $row ) : ?>
							<tr>
								<td><code><?php echo esc_html( $row['cache_group'] ); ?></code></td>
								<td><?php echo esc_html( number_format_i18n( $row['c'] ) ); ?></td>
								<td><?php $this->action_button( 'flush_group', __( 'Flush', 'encompass-engine' ), $row['cache_group'] ); ?></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>

			<h2><?php esc_html_e( 'Maintenance', 'encompass-engine' ); ?></h2>
			<p>
				<?php $this->action_button( 'purge_expired', __( 'Reap expired now', 'encompass-engine' ) ); ?>
				<?php $this->action_button( 'flush_all', __( 'Flush ALL cache', 'encompass-engine' ), '', 'delete' ); ?>
			</p>
		</div>
		<?php
	}

	/**
	 * Render a small POST form button for a cache action.
	 *
	 * @param string $op    Operation key.
	 * @param string $label Button label.
	 * @param string $group Optional group.
	 * @param string $class Optional extra button class.
	 * @return void
	 */
	private function action_button( $op, $label, $group = '', $class = 'secondary' ) {
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline">
			<input type="hidden" name="action" value="encompass_engine_cache_action" />
			<input type="hidden" name="op" value="<?php echo esc_attr( $op ); ?>" />
			<input type="hidden" name="group" value="<?php echo esc_attr( $group ); ?>" />
			<?php wp_nonce_field( self::NONCE ); ?>
			<button type="submit" class="button button-<?php echo esc_attr( $class ); ?>"><?php echo esc_html( $label ); ?></button>
		</form>
		<?php
	}
}
