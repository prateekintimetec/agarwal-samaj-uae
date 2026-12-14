<?php
/**
 * Onboarding: keep a failed attempt on one of this site's own embedded
 * login forms (dashboard/membership, directory, onboarding — all wrap
 * wp_login_form()) off WordPress's default wp-login.php error screen.
 *
 * wp_login_form()'s hidden `redirect_to` field defaults to the front-end
 * page it was rendered on (none of our three call sites override it) — on
 * a SUCCESSFUL login, WP core's own `login_redirect` filter already sends
 * the member on from there (Agarwal_Member_Login_Redirect). On a FAILED
 * login, though, wp-login.php has no redirect of its own: it just falls
 * through to re-render itself with the error, which is exactly a member
 * landing on wp-login.php — `wp_login_failed` fires before that
 * fallthrough, so redirecting from here intercepts it.
 *
 * A sibling of Agarwal_Member_Login_Redirect / Agarwal_Password_Reset_Redirect
 * ("after this WP auth event, send them somewhere specific") for the
 * `wp_login_failed` event instead. Gated to `redirect_to` values that point
 * at a front-end page (not wp-admin, not wp-login.php itself, not empty) —
 * the same "was this a deep link into wp-admin" signal
 * Agarwal_Member_Login_Redirect already uses for the success case — so a
 * real administrator's own wp-login.php visit (no redirect_to, or one
 * pointing into wp-admin) keeps WordPress's normal error behaviour
 * untouched.
 */

defined( 'ABSPATH' ) || exit;

class Agarwal_Login_Failure_Redirect {

	/** Query arg the destination page reads to show a "that didn't work" notice. */
	const FLAG = 'agarwal_login_failed';

	public static function init() {
		add_action( 'wp_login_failed', array( __CLASS__, 'redirect_on_failure' ) );
	}

	public static function redirect_on_failure() {
		$destination = self::destination();
		if ( ! $destination ) {
			return;
		}

		wp_safe_redirect( add_query_arg( self::FLAG, '1', $destination ) );
		exit;
	}

	/**
	 * The front-end page to send them back to, or null if WordPress's own
	 * wp-login.php error screen should apply instead (not one of our
	 * embedded forms). Pure — no redirect/exit — so it's directly
	 * unit-testable.
	 *
	 * @return string|null
	 */
	public static function destination() {
		$redirect_to = isset( $_POST['redirect_to'] ) && is_string( $_POST['redirect_to'] ) ? wp_unslash( $_POST['redirect_to'] ) : '';

		if ( '' === $redirect_to || false !== strpos( $redirect_to, 'wp-admin' ) || false !== strpos( $redirect_to, 'wp-login' ) ) {
			return null;
		}

		return $redirect_to;
	}
}

Agarwal_Login_Failure_Redirect::init();
