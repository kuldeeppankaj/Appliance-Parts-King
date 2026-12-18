<?php
/**
 * @package MSCE
 * @var array $checks
 */

defined( 'ABSPATH' ) || exit;

$summary = [ 'pass' => 0, 'warn' => 0, 'fail' => 0 ];
foreach ( $checks as $c ) {
    $summary[ $c['status'] ] = ( $summary[ $c['status'] ] ?? 0 ) + 1;
}
?>
<div class="wrap msce-wrap">
    <h1><?php esc_html_e( 'mSupply Commerce Engine — System Health', 'msupply-commerce-engine' ); ?></h1>

    <div class="msce-health-summary">
        <span class="msce-status msce-status-pass"><?php echo esc_html( $summary['pass'] ); ?> <?php esc_html_e( 'pass', 'msupply-commerce-engine' ); ?></span>
        <span class="msce-status msce-status-warn"><?php echo esc_html( $summary['warn'] ); ?> <?php esc_html_e( 'warn', 'msupply-commerce-engine' ); ?></span>
        <span class="msce-status msce-status-fail"><?php echo esc_html( $summary['fail'] ); ?> <?php esc_html_e( 'fail', 'msupply-commerce-engine' ); ?></span>
    </div>

    <table class="widefat striped msce-health-table">
        <thead>
            <tr>
                <th><?php esc_html_e( 'Check', 'msupply-commerce-engine' ); ?></th>
                <th><?php esc_html_e( 'Status', 'msupply-commerce-engine' ); ?></th>
                <th><?php esc_html_e( 'Current', 'msupply-commerce-engine' ); ?></th>
                <th><?php esc_html_e( 'Required', 'msupply-commerce-engine' ); ?></th>
                <th><?php esc_html_e( 'Notes', 'msupply-commerce-engine' ); ?></th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ( $checks as $check ) : ?>
                <tr>
                    <td><strong><?php echo esc_html( $check['label'] ); ?></strong></td>
                    <td><span class="msce-status msce-status-<?php echo esc_attr( $check['status'] ); ?>"><?php echo esc_html( strtoupper( $check['status'] ) ); ?></span></td>
                    <td><?php echo esc_html( is_scalar( $check['current'] ) ? (string) $check['current'] : wp_json_encode( $check['current'] ) ); ?></td>
                    <td><?php echo esc_html( (string) $check['required'] ); ?></td>
                    <td><?php echo esc_html( (string) $check['details'] ); ?></td>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
</div>
