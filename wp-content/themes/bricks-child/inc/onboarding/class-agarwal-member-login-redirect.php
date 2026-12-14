<?php
/**
 * Onboarding: send members to the right place after they log in.
 *
 * A newly-approved member (Module B approval -> "set your password" email ->
 * `wp-login.php?action=rp` -> logs in) otherwise lands on `/wp-admin/`, the
 * WordPress dashboard, which a `non_paid_member` / `paid_member` has no
 * business on. This filter redirects members (and role-less onboarding
 * accounts) to whatever `Agarwal_Membership_CTA::resolve()` says is their
 * correct destination:
 *
 *   - mid-onboarding            -> /complete-your-registration/  (resumes at their step)
 *   - non-primary family member -> /complete-your-registration/  (family-status landing)
 *   - onboarding done, unpaid   -> /complete-your-registration/  (plan step)
 *   - active member             -> the `agarwal_member_account_url` target
 *                                  (home_url('/') until Module D builds the dashboard)
 *
 * The destination logic is NOT re-derived here — it delegates to the same
 * resolver the header CTA uses, so the two can never disagree.
 *
 * Administrators, editors, shop managers and every other role are left
 * completely alone: they keep WordPress's normal wp-admin / requested-
 * redirect behaviour. A member who followed a real deep link to a front-end
 * page also keeps that destination.
 */

defined( 'ABSPATH' ) || exit;

class Agarwal_Member_Login_Redirect {

	public static function init() {
		add_filter( 'login_redirect', array( __CLASS__, 'filter_redirect' ), 10, 3 );
	}

	/**
	 * @param string          $redirect_to           Where WP intends to send them (requested value, or admin_url()).
	 * @param string          $requested_redirect_to Raw `redirect_to` request value ('' when none was passed).
	 * @param WP_User|WP_Error $user                 WP_User on a successful login, WP_Error on a failed one.
	 * @return string
	 */
	public static function filter_redirect( $redirect_to, $requested_redirect_to, $user ) {
		if ( ! $user instanceof WP_User ) {
			return $redirect_to;
		}

		if ( ! self::is_member_or_onboarding_user( $user ) ) {
			return $redirect_to;
		}

		// Honour a deliberate deep link — a member who clicked a link to a real
		// front-end page. An empty request, or anything pointing into wp-admin,
		// is exactly the default landing this filter exists to override.
		$requested_redirect_to = (string) $requested_redirect_to;
		if ( '' !== $requested_redirect_to && false === strpos( $requested_redirect_to, 'wp-admin' ) ) {
			return $redirect_to;
		}

		if ( function_exists( 'agarwal_membership_cta' ) ) {
			$cta = agarwal_membership_cta( $user->ID );
			if ( ! empty( $cta['url'] ) ) {
				return $cta['url'];
			}
		}

		// Resolver unavailable for some reason — still keep them off the dashboard.
		return home_url( '/' );
	}

	/**
	 * True for a user whose roles are ALL member roles (`non_paid_member` /
	 * `paid_member`), or who has no role at all (an onboarding account whose
	 * role was cleared). False for administrators / editors / anyone who also
	 * holds a non-member role — they keep normal login behaviour.
	 *
	 * Public — Agarwal_Password_Reset_Redirect (a sibling "after this WP
	 * auth event, send the user somewhere specific" concern) reuses this
	 * exact gate rather than re-deriving it.
	 */
	public static function is_member_or_onboarding_user( WP_User $user ) {
		$roles = (array) $user->roles;

		if ( array() === $roles ) {
			return true;
		}

		$member_roles = ( class_exists( 'Agarwal_Foundation_Roles' ) && method_exists( 'Agarwal_Foundation_Roles', 'get_role_slugs' ) )
			? Agarwal_Foundation_Roles::get_role_slugs()
			: array( 'non_paid_member', 'paid_member' );

		return array() === array_diff( $roles, $member_roles );
	}

	private function __construct() {}
}

Agarwal_Member_Login_Redirect::init();
