<?php
/**
 * @package MSCE
 * @var array $status
 */

defined( 'ABSPATH' ) || exit;

$status_class = 'unknown';
$status_label = __( 'Never authenticated', 'msupply-commerce-engine' );

if ( isset( $status['status'] ) ) {
    if ( $status['status'] === 'active' ) {
        $status_class = 'pass';
        $status_label = __( 'Active', 'msupply-commerce-engine' );
    } elseif ( $status['status'] === 'expired' ) {
        $status_class = 'fail';
        $status_label = __( 'Expired', 'msupply-commerce-engine' );
    }
}

$has_error       = ! empty( $status['last_error_message'] );
$has_token       = ! empty( $status['has_token'] );
$token_preview   = isset( $status['token_preview'] ) ? (string) $status['token_preview'] : '';
$manual_override = ! empty( $status['manual_override'] );
$reveal_nonce    = wp_create_nonce( \MSCE\Admin\Settings\RevealToken::NONCE_ACTION );
?>

<?php if ( $manual_override ) : ?>
    <?php $manual_disabled = ! empty( $status['manual_disabled'] ); ?>
    <?php if ( $manual_disabled ) : ?>
        <div class="notice notice-error inline" style="margin:0 0 12px;padding:8px 12px;">
            <strong><?php esc_html_e( 'Manual token rejected by mSupply (HTTP 401)', 'msupply-commerce-engine' ); ?>:</strong>
            <?php esc_html_e( 'The pasted token is no longer valid. The plugin is temporarily falling back to OAuth for the next 5 minutes. Either clear the "Test token (manual override)" field to use OAuth permanently, or paste a fresh token.', 'msupply-commerce-engine' ); ?>
        </div>
    <?php else : ?>
        <div class="notice notice-warning inline" style="margin:0 0 12px;padding:8px 12px;">
            <strong><?php esc_html_e( 'Manual override active', 'msupply-commerce-engine' ); ?>:</strong>
            <?php esc_html_e( 'The plugin is using the test token you pasted in settings. OAuth refresh is bypassed. Clear the "Test token (manual override)" field to resume normal OAuth flow.', 'msupply-commerce-engine' ); ?>
        </div>
    <?php endif; ?>
<?php endif; ?>
<table class="widefat striped msce-token-status">
    <tbody>
        <tr>
            <th><?php esc_html_e( 'Token status', 'msupply-commerce-engine' ); ?></th>
            <td><span class="msce-status msce-status-<?php echo esc_attr( $status_class ); ?>"><?php echo esc_html( strtoupper( $status_label ) ); ?></span></td>
        </tr>
        <tr>
            <th><?php esc_html_e( 'Current access token', 'msupply-commerce-engine' ); ?></th>
            <td>
                <?php if ( $has_token ) : ?>
                    <code id="msce-token-display"
                          class="msce-token-display"
                          data-masked="<?php echo esc_attr( $token_preview ); ?>"
                          data-revealed=""><?php echo esc_html( $token_preview ); ?></code>
                    <button type="button" class="button button-small" id="msce-token-show"
                            data-nonce="<?php echo esc_attr( $reveal_nonce ); ?>"
                            data-action="<?php echo esc_attr( \MSCE\Admin\Settings\RevealToken::ACTION ); ?>">
                        <?php esc_html_e( 'Show', 'msupply-commerce-engine' ); ?>
                    </button>
                    <button type="button" class="button button-small" id="msce-token-copy"
                            data-nonce="<?php echo esc_attr( $reveal_nonce ); ?>"
                            data-action="<?php echo esc_attr( \MSCE\Admin\Settings\RevealToken::ACTION ); ?>">
                        <?php esc_html_e( 'Copy', 'msupply-commerce-engine' ); ?>
                    </button>
                    <span id="msce-token-feedback" class="msce-muted" style="margin-left:8px"></span>
                <?php else : ?>
                    <span class="msce-muted">
                        <?php esc_html_e( 'No token issued yet — click "Get New Access Token" below.', 'msupply-commerce-engine' ); ?>
                    </span>
                <?php endif; ?>
            </td>
        </tr>
        <tr>
            <th><?php esc_html_e( 'Environment', 'msupply-commerce-engine' ); ?></th>
            <td><?php echo esc_html( ucfirst( $status['environment'] ?? 'production' ) ); ?></td>
        </tr>
        <tr>
            <th><?php esc_html_e( 'Token type', 'msupply-commerce-engine' ); ?></th>
            <td><?php echo esc_html( $status['token_type'] ?? 'Bearer' ); ?></td>
        </tr>
        <tr>
            <th><?php esc_html_e( 'Expires at', 'msupply-commerce-engine' ); ?></th>
            <td>
                <?php if ( ! empty( $status['expires_at'] ) ) : ?>
                    <?php echo esc_html( gmdate( 'Y-m-d H:i:s', $status['expires_at'] ) ); ?> UTC
                    <span class="msce-muted">
                        (<?php echo esc_html( $status['expires_in'] > 0
                            ? sprintf( __( 'in %s', 'msupply-commerce-engine' ), human_time_diff( time(), $status['expires_at'] ) )
                            : __( 'expired', 'msupply-commerce-engine' ) ); ?>)
                    </span>
                <?php else : ?>
                    —
                <?php endif; ?>
            </td>
        </tr>
        <tr>
            <th><?php esc_html_e( 'Last successful authentication', 'msupply-commerce-engine' ); ?></th>
            <td>
                <?php if ( ! empty( $status['last_successful_auth'] ) ) : ?>
                    <?php echo esc_html( gmdate( 'Y-m-d H:i:s', $status['last_successful_auth'] ) ); ?> UTC
                    <span class="msce-muted">(<?php echo esc_html( human_time_diff( $status['last_successful_auth'] ) . ' ' . __( 'ago', 'msupply-commerce-engine' ) ); ?>)</span>
                <?php else : ?>
                    <span class="msce-muted"><?php esc_html_e( '— never', 'msupply-commerce-engine' ); ?></span>
                <?php endif; ?>
            </td>
        </tr>
        <tr>
            <th><?php esc_html_e( 'Last authentication error', 'msupply-commerce-engine' ); ?></th>
            <td>
                <?php if ( $has_error ) : ?>
                    <span class="msce-status msce-status-fail"><?php esc_html_e( 'ERROR', 'msupply-commerce-engine' ); ?></span>
                    <code><?php echo esc_html( $status['last_error_message'] ); ?></code>
                    <?php if ( ! empty( $status['last_error_at'] ) ) : ?>
                        <p class="msce-muted">
                            <?php echo esc_html( sprintf(
                                /* translators: 1: human-readable time ago */
                                __( '%s ago', 'msupply-commerce-engine' ),
                                human_time_diff( $status['last_error_at'] )
                            ) ); ?>
                            — <?php echo esc_html( gmdate( 'Y-m-d H:i:s', $status['last_error_at'] ) ); ?> UTC
                        </p>
                    <?php endif; ?>
                <?php else : ?>
                    <span class="msce-muted"><?php esc_html_e( '— none', 'msupply-commerce-engine' ); ?></span>
                <?php endif; ?>
            </td>
        </tr>
    </tbody>
</table>
