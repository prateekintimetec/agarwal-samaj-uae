<?php
/**
 * Onboarding: the on/off switch for FAMILY MEMBERS having their own logins.
 *
 * Every family member a primary adds is still a real WordPress user (their
 * profile, directory entry and family links all hang off that account), but
 * while this switch is OFF (the default):
 *   - no "set your password" email is sent to them when they're added, and
 *   - they cannot log in (any existing session of theirs is ended too, and
 *     "lost password" is refused for them).
 * Nothing about how family members are created, linked, shown in the
 * directory or edited by their primary changes — and nothing is deleted, so
 * switching ON restores the original behaviour as-is.
 *
 * To switch ON, add to wp-config.php:
 *   define( 'AGARWAL_FAMILY_LOGINS_ENABLED', true );
 * (or return true from the `agarwal_family_logins_enabled` filter).
 *
 * Who is "blocked": a non-primary member of a family unit who did NOT sign
 * themselves up (self-registered accounts keep their login even if a primary
 * later links them), and never an administrator.
 */

defined( 'ABSPATH' ) || exit;

class Agarwal_Family_Logins {

	public static function init() {
		add_filter( 'authenticate', array( __CLASS__, 'block_login' ), 99, 1 );
		add_filter( 'determine_current_user', array( __CLASS__, 'end_session' ), 100 );
		add_filter( 'allow_password_reset', array( __CLASS__, 'block_password_reset' ), 10, 2 );
	}

	public static function enabled() {
		$on = defined( 'AGARWAL_FAMILY_LOGINS_ENABLED' ) && AGARWAL_FAMILY_LOGINS_ENABLED;

		return (bool) apply_filters( 'agarwal_family_logins_enabled', $on );
	}

	/** @return bool Whether this user is a family member whose login is switched off right now. */
	public static function is_blocked( $user_id ) {
		$user_id = (int) $user_id;

		if ( ! $user_id || self::enabled() || ! class_exists( 'Agarwal_Family' ) ) {
			return false;
		}

		$user = get_userdata( $user_id );
		if ( ! $user || in_array( 'administrator', (array) $user->roles, true ) ) {
			return false;
		}

		if ( class_exists( 'Agarwal_Quick_Registration' ) && get_user_meta( $user_id, Agarwal_Quick_Registration::META_SELF_REGISTERED, true ) ) {
			return false;
		}

		$unit = Agarwal_Family::get_unit_for_user( $user_id );

		return $unit && (int) $unit->primary_user_id !== $user_id;
	}

	/** After WP has checked the password: refuse a blocked family member. */
	public static function block_login( $user ) {
		if ( $user instanceof WP_User && self::is_blocked( $user->ID ) ) {
			return new WP_Error(
				'family_login_disabled',
				__( 'Family members do not have separate logins. Please contact the primary member of your household.', 'bricks-child' )
			);
		}

		return $user;
	}

	/** Treat an already-logged-in blocked family member as logged out. */
	public static function end_session( $user_id ) {
		return ( $user_id && self::is_blocked( $user_id ) ) ? 0 : $user_id;
	}

	public static function block_password_reset( $allow, $user_id ) {
		return self::is_blocked( $user_id ) ? false : $allow;
	}
}
