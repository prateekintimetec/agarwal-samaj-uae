<?php
/**
 * Foundation: custom role registration.
 *
 * Registers non_paid_member and paid_member. Native `administrator` is
 * WordPress core and is never touched here (per build plan Section 2).
 */

defined( 'ABSPATH' ) || exit;

class Agarwal_Foundation_Roles {

	const ROLES_VERSION_OPTION = 'agarwal_foundation_roles_version';
	const ROLES_VERSION        = '1.0.0';

	/**
	 * Hooked on after_setup_theme (every request) and after_switch_theme
	 * (explicit activation). Cheap no-op once the stored version matches.
	 */
	public static function maybe_register() {
		if ( get_option( self::ROLES_VERSION_OPTION ) === self::ROLES_VERSION ) {
			return;
		}

		self::register_roles();
		update_option( self::ROLES_VERSION_OPTION, self::ROLES_VERSION );
	}

	/**
	 * Re-registers role definitions from scratch so capability changes on a
	 * version bump actually take effect. This only touches the role
	 * definitions (wp_user_roles option) — it does not strip the role from
	 * any user who already has it assigned.
	 */
	public static function register_roles() {
		remove_role( 'non_paid_member' );
		add_role(
			'non_paid_member',
			__( 'Non-Paid Member', 'bricks-child' ),
			array( 'read' => true )
		);

		remove_role( 'paid_member' );
		add_role(
			'paid_member',
			__( 'Paid Member', 'bricks-child' ),
			array( 'read' => true )
		);
	}

	/**
	 * @return string[] Custom role slugs this module owns.
	 */
	public static function get_role_slugs() {
		return array( 'non_paid_member', 'paid_member' );
	}
}
