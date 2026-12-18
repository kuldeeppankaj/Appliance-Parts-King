<?php
/**
 * @package MSCE
 * @var array $stats
 */

defined( 'ABSPATH' ) || exit;
?>
<div class="wrap msce-wrap">
    <h1><?php esc_html_e( 'mSupply Commerce Engine', 'msupply-commerce-engine' ); ?></h1>
    <p class="msce-subtitle"><?php esc_html_e( 'Pricing and order sync between WooCommerce and mSupply.', 'msupply-commerce-engine' ); ?></p>

    <div class="msce-grid">
        <div class="msce-card">
            <h2><?php esc_html_e( 'Staged parts', 'msupply-commerce-engine' ); ?></h2>
            <p class="msce-stat"><?php echo esc_html( number_format_i18n( $stats['total_parts'] ) ); ?></p>
            <p class="msce-stat-label"><?php esc_html_e( 'Rows in msce_parts (the catalogue source)', 'msupply-commerce-engine' ); ?></p>
        </div>

        <div class="msce-card">
            <h2><?php esc_html_e( 'Queue', 'msupply-commerce-engine' ); ?></h2>
            <p><?php esc_html_e( 'Pending:', 'msupply-commerce-engine' ); ?> <strong><?php echo esc_html( $stats['queue']['pending'] ); ?></strong></p>
            <p><?php esc_html_e( 'Processing:', 'msupply-commerce-engine' ); ?> <strong><?php echo esc_html( $stats['queue']['processing'] ); ?></strong></p>
            <p><?php esc_html_e( 'Failed:', 'msupply-commerce-engine' ); ?> <strong class="<?php echo $stats['queue']['failed'] ? 'msce-error' : ''; ?>"><?php echo esc_html( $stats['queue']['failed'] ); ?></strong></p>
        </div>

        <div class="msce-card">
            <h2><?php esc_html_e( 'Failed Records', 'msupply-commerce-engine' ); ?></h2>
            <p class="msce-stat <?php echo $stats['failed_records'] ? 'msce-error' : ''; ?>">
                <?php echo esc_html( number_format_i18n( $stats['failed_records'] ) ); ?>
            </p>
        </div>

        <div class="msce-card">
            <h2><?php esc_html_e( 'API Status', 'msupply-commerce-engine' ); ?></h2>
            <p class="msce-status msce-status-<?php echo esc_attr( $stats['api_status']['status'] === 'ok' ? 'pass' : ( $stats['api_status']['status'] === 'error' ? 'fail' : 'warn' ) ); ?>">
                <?php echo esc_html( strtoupper( $stats['api_status']['status'] ) ); ?>
            </p>
            <?php if ( $stats['api_status']['last_at'] ) : ?>
                <p><?php esc_html_e( 'Last call:', 'msupply-commerce-engine' ); ?> <?php echo esc_html( $stats['api_status']['last_at'] ); ?> (HTTP <?php echo esc_html( $stats['api_status']['last_code'] ); ?>)</p>
            <?php else : ?>
                <p><?php esc_html_e( 'No API calls logged yet.', 'msupply-commerce-engine' ); ?></p>
            <?php endif; ?>
            <p><?php esc_html_e( 'API errors (24h):', 'msupply-commerce-engine' ); ?> <strong class="<?php echo $stats['api_errors_24h'] ? 'msce-error' : ''; ?>"><?php echo esc_html( number_format_i18n( $stats['api_errors_24h'] ) ); ?></strong></p>
        </div>

        <div class="msce-card">
            <h2><?php esc_html_e( 'OAuth Token', 'msupply-commerce-engine' ); ?></h2>
            <?php
            $token_status = $stats['token_status'];
            $token_class  = 'unknown';
            $token_label  = __( 'Not configured', 'msupply-commerce-engine' );
            if ( $token_status['status'] === 'active' ) { $token_class = 'pass'; $token_label = __( 'Active', 'msupply-commerce-engine' ); }
            elseif ( $token_status['status'] === 'expired' ) { $token_class = 'fail'; $token_label = __( 'Expired', 'msupply-commerce-engine' ); }
            ?>
            <p class="msce-status msce-status-<?php echo esc_attr( $token_class ); ?>"><?php echo esc_html( strtoupper( $token_label ) ); ?></p>
            <p class="msce-muted"><?php echo esc_html( ucfirst( $token_status['environment'] ) ); ?></p>
            <?php if ( ! empty( $token_status['expires_at'] ) ) : ?>
                <p>
                    <?php esc_html_e( 'Expires:', 'msupply-commerce-engine' ); ?>
                    <strong><?php echo esc_html( $token_status['expires_in'] > 0
                        ? sprintf( __( 'in %s', 'msupply-commerce-engine' ), human_time_diff( time(), $token_status['expires_at'] ) )
                        : __( 'expired', 'msupply-commerce-engine' ) ); ?></strong>
                </p>
            <?php endif; ?>
            <?php if ( ! empty( $token_status['last_refresh_at'] ) ) : ?>
                <p class="msce-muted"><?php esc_html_e( 'Refreshed:', 'msupply-commerce-engine' ); ?> <?php echo esc_html( human_time_diff( $token_status['last_refresh_at'] ) ); ?> ago</p>
            <?php endif; ?>
        </div>

        <div class="msce-card">
            <h2><?php esc_html_e( 'Background work', 'msupply-commerce-engine' ); ?></h2>
            <p>
                <?php if ( ! empty( $stats['queue_pending'] ) ) : ?>
                    <strong class="msce-status msce-status-warn"><?php esc_html_e( 'Pending tasks queued', 'msupply-commerce-engine' ); ?></strong>
                    <br>
                    <span class="msce-muted"><?php esc_html_e( 'Will drain on the next admin-side page load (lazy drain, throttled to every 5 min).', 'msupply-commerce-engine' ); ?></span>
                <?php else : ?>
                    <strong class="msce-status msce-status-pass"><?php esc_html_e( 'Queue idle', 'msupply-commerce-engine' ); ?></strong>
                <?php endif; ?>
            </p>
            <?php if ( $stats['cron_next'] ) : ?>
                <p class="msce-muted">
                    <?php esc_html_e( 'Inventory cache purge:', 'msupply-commerce-engine' ); ?>
                    <strong><?php echo esc_html( human_time_diff( $stats['cron_next'] ) ); ?></strong>
                    (<?php echo esc_html( gmdate( 'Y-m-d H:i:s', $stats['cron_next'] ) ); ?> UTC)
                </p>
            <?php endif; ?>
        </div>

        <div class="msce-card">
            <h2><?php esc_html_e( 'Database', 'msupply-commerce-engine' ); ?></h2>
            <p>
                <span class="msce-status msce-status-<?php echo esc_attr( $stats['db_health']['status'] ); ?>"><?php echo esc_html( strtoupper( $stats['db_health']['status'] ) ); ?></span>
                <?php echo esc_html( $stats['db_health']['current'] ); ?>
            </p>
            <p><?php echo esc_html( $stats['storage']['total_mb'] ); ?> MB <?php esc_html_e( 'storage', 'msupply-commerce-engine' ); ?></p>
        </div>

        <div class="msce-card">
            <h2><?php esc_html_e( 'Last Import', 'msupply-commerce-engine' ); ?></h2>
            <?php if ( ! empty( $stats['last_import'] ) ) : ?>
                <p><strong><?php echo esc_html( $stats['last_import']['import_type'] ); ?></strong></p>
                <p><?php esc_html_e( 'Status:', 'msupply-commerce-engine' ); ?> <?php echo esc_html( $stats['last_import']['status'] ); ?></p>
                <p><?php echo esc_html( number_format_i18n( (int) $stats['last_import']['processed_records'] ) ); ?> / <?php echo esc_html( number_format_i18n( (int) $stats['last_import']['total_records'] ) ); ?></p>
                <?php if ( ! empty( $stats['last_import']['error_summary'] ) ) : ?>
                    <p class="msce-error"><?php echo esc_html( $stats['last_import']['error_summary'] ); ?></p>
                <?php endif; ?>
            <?php else : ?>
                <p><?php esc_html_e( 'No imports yet.', 'msupply-commerce-engine' ); ?></p>
            <?php endif; ?>
        </div>
    </div>

    <h2 class="msce-section-title"><?php esc_html_e( 'Storage by table', 'msupply-commerce-engine' ); ?></h2>
    <table class="widefat striped msce-storage-table">
        <thead>
            <tr>
                <th><?php esc_html_e( 'Table', 'msupply-commerce-engine' ); ?></th>
                <th><?php esc_html_e( 'Rows (estimate)', 'msupply-commerce-engine' ); ?></th>
                <th><?php esc_html_e( 'Size (MB)', 'msupply-commerce-engine' ); ?></th>
            </tr>
        </thead>
        <tbody>
            <?php if ( empty( $stats['storage']['tables'] ) ) : ?>
                <tr><td colspan="3"><?php esc_html_e( 'No plugin tables detected.', 'msupply-commerce-engine' ); ?></td></tr>
            <?php else : ?>
                <?php foreach ( $stats['storage']['tables'] as $row ) : ?>
                    <tr>
                        <td><code><?php echo esc_html( $row['name'] ); ?></code></td>
                        <td><?php echo esc_html( number_format_i18n( (int) $row['rows_estimate'] ) ); ?></td>
                        <td><?php echo esc_html( $row['size_mb'] ); ?></td>
                    </tr>
                <?php endforeach; ?>
            <?php endif; ?>
        </tbody>
    </table>
</div>
