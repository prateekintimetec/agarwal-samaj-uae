<?php
/**
 * Onboarding: after a member successfully sets a new password on
 * `wp-login.php?action=resetpass`, send them to /membership/ instead of WP
 * core's bare "Your password has been reset." text + login link — carrying
 * a flag so the membership page's embedded login form can show a brief
 * "Password set — log in below" notice.
 *
 * A sibling concern of Agarwal_Member_Login_Redirect ("after this WP auth
 * event, send the user somewhere specific") for the `after_password_reset`
 * event instead of `login_redirect`, reusing the same
 * is_member_or_onboarding_user() gate so an administrator resetting their
 * own password here keeps WP's normal behaviour untouched.
 *
 * `after_password_reset` fires inside WP core's own reset_password()
 * (wp-includes/user.php), which wp-login.php's `action=resetpass` handler
 * calls BEFORE it renders its own hardcoded success markup and exits.
 * Redirecting + exiting from this hook therefore runs first, so that
 * hardcoded markup is never reached.
 */

defined( 'ABSPATH' ) || exit;

class Agarwal_Password_Reset_Redirect {

	/** Query arg the destination page reads to show the "password set" notice. */
	const FLAG = 'agarwal_password_set';

	public static function init() {
		add_action( 'after_password_reset', array( __CLASS__, 'redirect_after_reset' ), 10, 2 );
		add_action( 'resetpass_form', array( __CLASS__, 'render_username_field' ) );
		add_action( 'login_footer', array( __CLASS__, 'allow_password_manager' ) );
		add_filter( 'login_form_middle', array( __CLASS__, 'add_forgot_password_link' ) );
	}

	/**
	 * "Forgot your password?" under the password field of the embedded
	 * front-end login forms (/membership/, /directory/, registration) so nobody
	 * has to find wp-login.php or wp-admin themselves. `login_form_middle` only
	 * fires from wp_login_form(), never on wp-login.php itself, and lands
	 * between the password field and "Remember Me". The reset email link then
	 * lands on the branded set-password screen and redirect_after_reset()
	 * brings the member back to /membership/.
	 *
	 * @param string $content Markup already added after the password field.
	 * @return string
	 */
	public static function add_forgot_password_link( $content ) {
		return $content . sprintf(
			'<p class="agarwal-embedded-login__forgot"><a href="%s">%s</a></p>',
			esc_url( wp_lostpassword_url() ),
			esc_html__( 'Forgot your password?', 'bricks-child' )
		);
	}

	/**
	 * WP core's set-password form has no usable username field (just an unnamed
	 * hidden input, inside a form marked autocomplete="off"), so a browser's
	 * password manager offers to save the password alone, with no username, and
	 * can't fill the login form later. Give it an off-screen, read-only username
	 * field holding the member's email — which the login form accepts as the
	 * username — so the saved credential is the complete pair.
	 *
	 * @param WP_User $user
	 */
	public static function render_username_field( $user ) {
		if ( ! $user instanceof WP_User ) {
			return;
		}

		printf(
			'<input type="text" name="agarwal_saved_username" id="agarwal_saved_username" value="%s" autocomplete="username" readonly tabindex="-1" aria-hidden="true" style="position:absolute;left:-9999px;width:1px;height:1px;opacity:0;" />',
			esc_attr( $user->user_email ? $user->user_email : $user->user_login )
		);
	}

	/** Drop the form-level autocomplete="off" so browsers will offer to save the new password. */
	public static function allow_password_manager() {
		if ( ! isset( $_REQUEST['action'] ) || ! in_array( $_REQUEST['action'], array( 'rp', 'resetpass' ), true ) ) {
			return;
		}

		echo '<script>(function(){var f=document.getElementById("resetpassform");if(f){f.removeAttribute("autocomplete");}})();</script>';
	}

	/**
	 * @param WP_User $user
	 * @param string  $new_pass Unused — never logged/stored here.
	 */
	public static function redirect_after_reset( $user, $new_pass ) {
		if ( ! self::is_wp_login_resetpass_request() ) {
			return;
		}

		$destination = self::destination_for( $user );
		if ( ! $destination ) {
			return;
		}

		wp_safe_redirect( $destination );
		exit;
	}

	/**
	 * The redirect target for a successful password reset, or null if WP
	 * core's default "your password has been reset" behaviour should apply
	 * instead (not a member/onboarding account). Pure — no redirect/exit —
	 * so it's directly unit-testable.
	 *
	 * @param WP_User|mixed $user
	 * @return string|null
	 */
	public static function destination_for( $user ) {
		if ( ! $user instanceof WP_User || ! Agarwal_Member_Login_Redirect::is_member_or_onboarding_user( $user ) ) {
			return null;
		}

		$url = apply_filters( 'agarwal_member_account_url', home_url( '/membership/' ) );

		return add_query_arg( self::FLAG, '1', $url );
	}

	/** Only act for the public wp-login.php resetpass screen, not an admin/REST password change. */
	private static function is_wp_login_resetpass_request() {
		return ! is_admin() && isset( $_REQUEST['action'] ) && 'resetpass' === $_REQUEST['action'];
	}
}

Agarwal_Password_Reset_Redirect::init();
