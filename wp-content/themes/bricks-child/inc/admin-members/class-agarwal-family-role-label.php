<?php
/**
 * Admin Membership Management: show a family member's Role as
 * "{Primary member's name} - Family member" in wp-admin.
 *
 * Display only. A dependent's real WordPress role (non_paid_member /
 * paid_member) is untouched; the label replaces it in the Role column of
 * Users → All Users (the `get_role_list` filter) and of the Members list
 * (see Agarwal_Members_List_Table).
 */

defined( 'ABSPATH' ) || exit;

class Agarwal_Family_Role_Label {

	public static function init() {
		add_filter( 'get_role_list', array( __CLASS__, 'filter_role_list' ), 10, 2 );
	}

	/**
	 * @return string The label for a dependent family member, or '' for anyone else
	 *                (a primary, a solo registrant, an administrator, a non-member).
	 */
	public static function label_for( $user_id ) {
		if ( ! class_exists( 'Agarwal_Family' ) ) {
			return '';
		}

		$user = get_userdata( (int) $user_id );
		if ( ! $user || array_diff( (array) $user->roles, Agarwal_Member_Status::member_roles() ) ) {
			return '';
		}

		$unit = Agarwal_Family::get_unit_for_user( $user->ID );
		if ( ! $unit || (int) $unit->primary_user_id === (int) $user->ID ) {
			return '';
		}

		$primary = get_userdata( (int) $unit->primary_user_id );
		if ( ! $primary ) {
			return '';
		}

		/* translators: %s: the primary member's name */
		return sprintf( __( '%s - Family member', 'bricks-child' ), $primary->display_name ? $primary->display_name : $primary->user_login );
	}

	public static function filter_role_list( $role_list, $user_object ) {
		$label = $user_object instanceof WP_User ? self::label_for( $user_object->ID ) : '';

		// Core expects [ role slug => display name ]; keep the slug (it becomes a
		// CSS class on the row) and swap only the name shown.
		if ( '' === $label || ! is_array( $role_list ) || ! $role_list ) {
			return $role_list;
		}

		return array( key( $role_list ) => $label );
	}
}
