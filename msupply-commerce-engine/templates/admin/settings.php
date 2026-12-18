<?php
/**
 * @package MSCE
 * @var array<string,\MSCE\Admin\Settings\AbstractTab> $tabs
 * @var \MSCE\Admin\Settings\AbstractTab $tab
 * @var array $values
 */

defined( 'ABSPATH' ) || exit;

$current = $tab->slug();
$status  = isset( $_GET['msce_status'] ) ? sanitize_key( wp_unslash( $_GET['msce_status'] ) ) : '';
?>
<div class="wrap msce-wrap">
    <h1><?php esc_html_e( 'mSupply Engine — Settings', 'msupply-commerce-engine' ); ?></h1>

    <?php if ( $status === 'saved' ) : ?>
        <div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Settings saved.', 'msupply-commerce-engine' ); ?></p></div>
    <?php endif; ?>

    <h2 class="nav-tab-wrapper">
        <?php foreach ( $tabs as $t ) :
            $url   = add_query_arg(
                [
                    'page' => \MSCE\Admin\Settings\Settings::PAGE_SLUG,
                    'tab'  => $t->slug(),
                ],
                admin_url( 'admin.php' )
            );
            $class = 'nav-tab' . ( $t->slug() === $current ? ' nav-tab-active' : '' );
            ?>
            <a class="<?php echo esc_attr( $class ); ?>" href="<?php echo esc_url( $url ); ?>"><?php echo esc_html( $t->label() ); ?></a>
        <?php endforeach; ?>
    </h2>

    <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="msce-settings-form" autocomplete="off">
        <input type="hidden" name="action" value="<?php echo esc_attr( \MSCE\Admin\Settings\Settings::SAVE_ACTION ); ?>">
        <input type="hidden" name="tab" value="<?php echo esc_attr( $current ); ?>">
        <?php wp_nonce_field( \MSCE\Admin\Settings\Settings::NONCE_ACTION ); ?>

        <?php $tab->render( $values ); ?>

        <?php submit_button( __( 'Save changes', 'msupply-commerce-engine' ) ); ?>
    </form>

    <?php $tab->render_after_form( $values ); ?>
</div>
