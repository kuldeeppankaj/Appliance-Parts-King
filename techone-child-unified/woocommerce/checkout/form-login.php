<?php
/**
 * Checkout login form — coupon-style toggle bar.
 *
 * A grey notice bar (like the coupon bar) with two anchors: "Login" and
 * "Register". Clicking either opens the matching form below; both are hidden by
 * default. Both forms redirect back to checkout after auth
 * (see includes/checkout-auth.php).
 *
 * @see https://woocommerce.com/document/template-structure/
 * @package WooCommerce\Templates
 */

defined( 'ABSPATH' ) || exit;

if ( is_user_logged_in() ) {
	return;
}

$show_register = WC_Checkout::instance()->is_registration_enabled()
	|| 'yes' === get_option( 'woocommerce_enable_myaccount_registration' );

$checkout_url = function_exists( 'wc_get_checkout_url' ) ? wc_get_checkout_url() : '';
?>

<div class="shub-auth-toggle" id="shub-auth-toggle">
	<div class="shub-auth-bar woocommerce-info">
		<span class="shub-auth-bar-text">Already have an account?</span>
		<a href="#" class="shub-auth-link" data-target="login">Click here to login</a>
		<?php if ( $show_register ) : ?>
			<span class="shub-auth-sep">&nbsp;|&nbsp;</span>
			<span class="shub-auth-bar-text">New customer?</span>
			<a href="#" class="shub-auth-link" data-target="register">Create an account</a>
		<?php endif; ?>
	</div>

	<div class="shub-auth-panels" hidden>

	<!-- LOGIN (hidden until toggled) -->
	<div class="shub-auth-panel" data-panel="login" hidden>
		<h3><?php esc_html_e( 'Login', 'woocommerce' ); ?></h3>
		<form class="woocommerce-form woocommerce-form-login login" method="post">

			<?php do_action( 'woocommerce_login_form_start' ); ?>

			<p class="woocommerce-form-row woocommerce-form-row--wide form-row form-row-wide">
				<label for="username"><?php esc_html_e( 'Username or email address', 'woocommerce' ); ?>&nbsp;<span class="required">*</span></label>
				<input type="text" class="woocommerce-Input woocommerce-Input--text input-text" name="username" id="username" autocomplete="username" value="<?php echo ( ! empty( $_POST['username'] ) && is_string( $_POST['username'] ) ) ? esc_attr( wp_unslash( $_POST['username'] ) ) : ''; ?>" /><?php // phpcs:ignore ?>
			</p>
			<p class="woocommerce-form-row woocommerce-form-row--wide form-row form-row-wide">
				<label for="password"><?php esc_html_e( 'Password', 'woocommerce' ); ?>&nbsp;<span class="required">*</span></label>
				<input class="woocommerce-Input woocommerce-Input--text input-text" type="password" name="password" id="password" autocomplete="current-password" />
			</p>

			<?php do_action( 'woocommerce_login_form' ); ?>

			<p class="form-row">
				<label class="woocommerce-form__label woocommerce-form__label-for-checkbox woocommerce-form-login__rememberme">
					<input class="woocommerce-form__input woocommerce-form__input-checkbox" name="rememberme" type="checkbox" id="rememberme" value="forever" /> <span><?php esc_html_e( 'Remember me', 'woocommerce' ); ?></span>
				</label>
				<?php wp_nonce_field( 'woocommerce-login', 'woocommerce-login-nonce' ); ?>
				<input type="hidden" name="redirect" value="<?php echo esc_url( $checkout_url ); ?>" />
				<input type="hidden" name="redirect_to_checkout" value="1" />
			</p>
			<p class="woocommerce-LostPassword lost_password">
				<a href="<?php echo esc_url( wp_lostpassword_url() ); ?>"><?php esc_html_e( 'Lost your password?', 'woocommerce' ); ?></a>
			</p>
			<button type="submit" class="woocommerce-button button woocommerce-form-login__submit" name="login" value="<?php esc_attr_e( 'Log in', 'woocommerce' ); ?>"><?php esc_html_e( 'Log in', 'woocommerce' ); ?></button>

			<?php do_action( 'woocommerce_login_form_end' ); ?>
		</form>
	</div>

	<?php if ( $show_register ) : ?>
	<!-- REGISTER (hidden until toggled) -->
	<div class="shub-auth-panel" data-panel="register" hidden>
		<h3><?php esc_html_e( 'Create an account', 'woocommerce' ); ?></h3>
		<form method="post" class="woocommerce-form woocommerce-form-register register" action="<?php echo esc_url( wc_get_page_permalink( 'myaccount' ) ); ?>" <?php do_action( 'woocommerce_register_form_tag' ); ?>>

			<?php do_action( 'woocommerce_register_form_start' ); ?>

			<?php if ( 'no' === get_option( 'woocommerce_registration_generate_username' ) ) : ?>
				<p class="woocommerce-form-row woocommerce-form-row--wide form-row form-row-wide">
					<label for="reg_username"><?php esc_html_e( 'Username', 'woocommerce' ); ?>&nbsp;<span class="required">*</span></label>
					<input type="text" class="woocommerce-Input woocommerce-Input--text input-text" name="username" id="reg_username" autocomplete="username" value="<?php echo ( ! empty( $_POST['username'] ) ) ? esc_attr( wp_unslash( $_POST['username'] ) ) : ''; ?>" /><?php // phpcs:ignore ?>
				</p>
			<?php endif; ?>

			<p class="woocommerce-form-row woocommerce-form-row--wide form-row form-row-wide">
				<label for="reg_email"><?php esc_html_e( 'Email address', 'woocommerce' ); ?>&nbsp;<span class="required">*</span></label>
				<input type="email" class="woocommerce-Input woocommerce-Input--text input-text" name="email" id="reg_email" autocomplete="email" value="<?php echo ( ! empty( $_POST['email'] ) ) ? esc_attr( wp_unslash( $_POST['email'] ) ) : ''; ?>" /><?php // phpcs:ignore ?>
			</p>

			<?php if ( 'no' === get_option( 'woocommerce_registration_generate_password' ) ) : ?>
				<p class="woocommerce-form-row woocommerce-form-row--wide form-row form-row-wide">
					<label for="reg_password"><?php esc_html_e( 'Password', 'woocommerce' ); ?>&nbsp;<span class="required">*</span></label>
					<input type="password" class="woocommerce-Input woocommerce-Input--text input-text" name="password" id="reg_password" autocomplete="new-password" />
				</p>
			<?php else : ?>
				<p><?php esc_html_e( 'A link to set a new password will be sent to your email address.', 'woocommerce' ); ?></p>
			<?php endif; ?>

			<?php do_action( 'woocommerce_register_form' ); ?>

			<p class="woocommerce-form-row form-row">
				<?php wp_nonce_field( 'woocommerce-register', 'woocommerce-register-nonce' ); ?>
				<input type="hidden" name="redirect_to_checkout" value="1" />
				<button type="submit" class="woocommerce-Button woocommerce-button button woocommerce-form-register__submit" name="register" value="<?php esc_attr_e( 'Register', 'woocommerce' ); ?>"><?php esc_html_e( 'Register', 'woocommerce' ); ?></button>
			</p>

			<?php do_action( 'woocommerce_register_form_end' ); ?>
		</form>
	</div>
	<?php endif; ?>

	</div><!-- /.shub-auth-panels -->
</div>

<script>
( function () {
	var root = document.getElementById( 'shub-auth-toggle' );
	if ( ! root ) { return; }
	var links   = root.querySelectorAll( '.shub-auth-link' );
	var panels  = root.querySelectorAll( '.shub-auth-panel' );
	var wrap     = root.querySelector( '.shub-auth-panels' );

	function setOpen( open ) {
		Array.prototype.forEach.call( panels, function ( p ) { p.hidden = ! open; } );
		if ( wrap ) { wrap.hidden = ! open; }
		Array.prototype.forEach.call( links, function ( l ) { l.classList.toggle( 'is-active', open ); } );
	}

	Array.prototype.forEach.call( links, function ( link ) {
		link.addEventListener( 'click', function ( e ) {
			e.preventDefault();
			// A single click on EITHER anchor reveals both forms together.
			var anyHidden = false;
			Array.prototype.forEach.call( panels, function ( p ) { if ( p.hidden ) { anyHidden = true; } } );
			setOpen( anyHidden ); // open both if any are hidden, else collapse both.
		} );
	} );
} )();
</script>
<?php
