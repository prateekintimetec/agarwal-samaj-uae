<?php
/**
 * Admin Membership Management: manually move a non-paid member to paid.
 *
 * Registration always creates `non_paid_member` accounts (the payment gateway
 * is off), and Agarwal_Role_Lock stops every administrator hand-granting a
 * member role. This is the one deliberate exception: a single, named
 * administrator may promote a non-paid member to paid from Members → "Mark as
 * paid" — e.g. after receiving payment offline.
 *
 * Who that administrator is lives in wp-config.php, not in the database, so no
 * other admin can grant themselves the power from wp-admin:
 *
 *   define( 'AGARWAL_PAID_UPGRADE_ADMIN', 'owner@example.com' ); // user ID, login or email
 *
 * (or return the same from the `agarwal_paid_upgrade_admin` filter). While it is
 * undefined nobody can use the action.
 *
 * A primary member (or a solo registrant) takes their whole family unit with
 * them, exactly like a Stripe payment does (Agarwal_Membership_Sync::
 * set_role_for_family()); a dependent is promoted on their own. The grant runs
 * from admin-post.php, which Agarwal_Role_Lock already treats as a sanctioned
 * context, and is written to the activity log.
 */

defined( 'ABSPATH' ) || exit;

class Agarwal_Paid_Upgrade {

	const ACTION = 'agarwal_mark_member_paid';

	/** @return WP_User|null The one administrator allowed to use the action, or null if none is configured. */
	public static function designated_admin() {
		$configured = defined( 'AGARWAL_PAID_UPGRADE_ADMIN' ) ? AGARWAL_PAID_UPGRADE_ADMIN : '';
		$configured = apply_filters( 'agarwal_paid_upgrade_admin', $configured );

		if ( is_int( $configured ) || ( is_string( $configured ) && ctype_digit( $configured ) ) ) {
			$user = get_user_by( 'id', (int) $configured );
		} elseif ( is_string( $configured ) && '' !== trim( $configured ) ) {
			$user = is_email( $configured ) ? get_user_by( 'email', $configured ) : get_user_by( 'login', $configured );
		} else {
			$user = false;
		}

		return ( $user && in_array( 'administrator', (array) $user->roles, true ) ) ? $user : null;
	}

	/** @return bool Whether $user_id is that administrator. */
	public static function user_can_upgrade( $user_id ) {
		$admin = self::designated_admin();

		return $admin && (int) $admin->ID === (int) $user_id && user_can( $user_id, 'manage_options' );
	}

	/**
	 * Give a paid primary/solo member an active, manual (no Stripe subscription)
	 * membership row. The directory, dashboard and reports all key off that
	 * table, not off the role, so without it a "paid" member would be invisible
	 * to them. No-op if they already have a live row.
	 *
	 * @return int The new row id, or 0 if none was needed/created.
	 */
	public static function ensure_membership_row( $user_id, $plan = null ) {
		global $wpdb;

		if ( ! class_exists( 'Agarwal_Membership' ) || Agarwal_Membership::has_active( $user_id ) ) {
			return 0;
		}

		$unit           = class_exists( 'Agarwal_Family' ) ? Agarwal_Family::get_unit_for_user( (int) $user_id ) : null;
		$has_dependents = $unit && count( Agarwal_Family::get_members( (int) $unit->id ) ) > 1;

		$wpdb->insert(
			Agarwal_Membership::table(),
			array(
				'user_id'                => (int) $user_id,
				'plan'                   => $plan ? $plan : ( $has_dependents ? 'family_annual' : 'individual_annual' ),
				'status'                 => 'active',
				'stripe_subscription_id' => null,
				'start_date'             => current_time( 'Y-m-d' ),
				'end_date'               => null,
				'auto_renew'             => 0,
				'created_at'             => current_time( 'mysql' ),
			),
			array( '%d', '%s', '%s', '%s', '%s', '%s', '%d', '%s' )
		);

		return (int) $wpdb->insert_id;
	}

	/** @return bool True for a solo registrant or the primary of a family unit, false for a dependent. */
	public static function is_primary_or_solo( $user_id ) {
		$unit = class_exists( 'Agarwal_Family' ) ? Agarwal_Family::get_unit_for_user( (int) $user_id ) : null;

		return ! $unit || (int) $unit->primary_user_id === (int) $user_id;
	}

	/**
	 * Promote a non-paid member (and their family, if they are its primary).
	 *
	 * @return true|WP_Error Error codes: not_allowed, not_found, not_non_paid.
	 */
	public static function upgrade( $user_id, $actor_id ) {
		if ( ! self::user_can_upgrade( $actor_id ) ) {
			return new WP_Error( 'not_allowed', __( 'You are not allowed to mark members as paid.', 'bricks-child' ) );
		}

		$user = get_userdata( (int) $user_id );
		if ( ! $user ) {
			return new WP_Error( 'not_found', __( 'That user account does not exist.', 'bricks-child' ) );
		}
		if ( ! in_array( 'non_paid_member', (array) $user->roles, true ) ) {
			return new WP_Error( 'not_non_paid', __( 'Only non-paid members can be marked as paid.', 'bricks-child' ) );
		}

		// A family member has no membership of their own: they become paid when
		// their primary does.
		if ( ! self::is_primary_or_solo( $user->ID ) ) {
			return new WP_Error( 'not_primary', __( 'Family members become paid together with their primary member. Mark the primary member as paid instead.', 'bricks-child' ) );
		}

		$unit       = class_exists( 'Agarwal_Family' ) ? Agarwal_Family::get_unit_for_user( $user->ID ) : null;
		$is_primary = true;

		if ( class_exists( 'Agarwal_Membership_Sync' ) ) {
			Agarwal_Membership_Sync::set_role_for_family( $user->ID, 'paid_member' );
		} else {
			$user->set_role( 'paid_member' );
		}

		self::ensure_membership_row( $user->ID );

		agarwal_log_activity(
			'admin-members',
			'marked_paid',
			array(
				'actor_user_id' => (int) $actor_id,
				'object_type'   => 'user',
				'object_id'     => $user->ID,
				'description'   => sprintf( 'Member #%d (%s) manually marked as paid%s', $user->ID, $user->user_email, $is_primary && $unit ? ' together with their family unit' : '' ),
			)
		);

		do_action( 'agarwal_member_marked_paid', $user->ID, (int) $actor_id );

		return true;
	}
}
