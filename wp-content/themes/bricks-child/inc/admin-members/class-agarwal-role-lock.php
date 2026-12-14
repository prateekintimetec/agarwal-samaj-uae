<?php
/**
 * Admin Membership Management: member-role assignment lock.
 *
 * Purpose (per site owner decision, 2026-08-27): with multiple administrators
 * drawn from different partner organisations, no administrator may hand-grant
 * the `paid_member` OR `non_paid_member` role. Membership may only be conferred
 * by a sanctioned path:
 *   - Module B  — approval of a membership request (creates a non_paid_member)
 *   - Module C  — the Stripe / payment flow (promotes to paid_member)
 *   - Agarwal_Paid_Upgrade — Members → "Mark as paid", usable by the single
 *     administrator named in wp-config.php (runs from admin-post.php, so it
 *     passes as a sanctioned context)
 * This keeps membership — and therefore the collective accounting — driven by
 * the vetted request + payment pipeline rather than by individual admins.
 *
 * Two layers:
 *
 *   LAYER 1 — `editable_roles` filter. Removes both member roles from every
 *   wp-admin role selector (Users → Add New, Users → Edit, the Users-list bulk
 *   "Change role to…", Settings → General default role). WordPress core's own
 *   `edit_user()` then also refuses a forged POST of a non-editable role. This
 *   layer fully covers the stated threat (multi-admin misuse via wp-admin).
 *
 *   LAYER 2 — `set_user_role` guard. A backstop + audit trail. If a member role
 *   is granted from a manual user-admin screen it is reverted and the attempt
 *   is written to the activity log. Grants from a sanctioned context (Module B's
 *   `admin-post.php` approval handler; Module C's front-end / webhook payment
 *   completion; cron) pass through untouched and unlogged. WP-CLI / other
 *   out-of-band grants are logged (not reverted) so misuse via server access is
 *   still visible.
 *
 *   `set_user_role` fires from `WP_User::set_role()`, which is what
 *   `wp_insert_user()`, `wp_update_user()`, `wp user set-role`, and Module C's
 *   sync all call — so this one hook covers every path that matters. A direct
 *   multi-role `WP_User::add_role('paid_member')` (fires only `add_user_role`)
 *   is a theoretical gap: nothing in this codebase or the wp-admin UI uses it,
 *   and Layer 1 still hides the role from every selector.
 *
 * Exception: the single administrator named in wp-config.php
 * (AGARWAL_PAID_UPGRADE_ADMIN, see Agarwal_Paid_Upgrade) sees both roles in the
 * selectors and their grants stand. That is also how a member accidentally
 * switched to another role is put back: Users → Edit → Role.
 *
 * Allowed by design (site owner: "block granting only"):
 *   - Removing a member role / reducing a member to a non-member role.
 *   - `paid_member` → `non_paid_member` (a reduction, not a grant).
 * Everything a member's paid status legitimately needs — promotion on payment,
 * demotion on cancellation — flows through Module C. The admin's manual lever
 * for a problem member is Deactivate (see Agarwal_Member_Status).
 */

defined( 'ABSPATH' ) || exit;

class Agarwal_Role_Lock {

	/** Re-entry guard so our own revert doesn't recurse through the same hooks. */
	private static $reverting = false;

	public static function init() {
		add_filter( 'editable_roles', array( __CLASS__, 'filter_editable_roles' ) );
		add_action( 'set_user_role', array( __CLASS__, 'guard_set_role' ), 10, 3 );
	}

	/**
	 * @return string[] The role slugs that may not be hand-assigned.
	 */
	public static function locked_roles() {
		if ( class_exists( 'Agarwal_Member_Status' ) ) {
			return Agarwal_Member_Status::member_roles();
		}
		return array( 'non_paid_member', 'paid_member' );
	}

	/* --------------------------------------------------------------------- *
	 * Layer 1 — hide member roles from every admin role selector
	 * --------------------------------------------------------------------- */

	public static function filter_editable_roles( $roles ) {
		if ( self::actor_is_designated_admin() ) {
			return $roles;
		}

		foreach ( self::locked_roles() as $slug ) {
			unset( $roles[ $slug ] );
		}
		return $roles;
	}

	/* --------------------------------------------------------------------- *
	 * Layer 2 — guard the actual role-change hooks
	 * --------------------------------------------------------------------- */

	/**
	 * Fires from WP_User::set_role() after the change.
	 *
	 * @param int      $user_id
	 * @param string   $new_role
	 * @param string[] $old_roles Roles the user had before this call.
	 */
	public static function guard_set_role( $user_id, $new_role, $old_roles ) {
		if ( self::$reverting ) {
			return;
		}

		if ( ! self::is_locked_grant( $new_role, (array) $old_roles ) ) {
			return;
		}

		if ( self::grant_is_sanctioned( $user_id, $new_role, (array) $old_roles ) ) {
			return;
		}

		// Determine what to put the user back to.
		$revert_to = '';
		foreach ( (array) $old_roles as $role ) {
			if ( get_role( $role ) ) {
				$revert_to = $role;
				break;
			}
		}

		if ( self::in_manual_admin_context() ) {
			self::$reverting = true;
			$user = new WP_User( $user_id );
			$user->set_role( $revert_to );
			self::$reverting = false;

			self::log_block( $user_id, $new_role, (array) $old_roles, $revert_to, true );
		} else {
			// Out-of-band (e.g. WP-CLI): record but do not fight it.
			self::log_block( $user_id, $new_role, (array) $old_roles, null, false );
		}
	}

	/* --------------------------------------------------------------------- *
	 * Decision helpers
	 * --------------------------------------------------------------------- */

	/**
	 * Is this transition a *grant* of a locked member role (as opposed to a
	 * removal, a no-op, or the allowed paid→non-paid reduction)?
	 */
	private static function is_locked_grant( $new_role, array $old_roles ) {
		if ( ! in_array( $new_role, self::locked_roles(), true ) ) {
			return false; // granting a non-member role — not our concern
		}

		if ( in_array( $new_role, $old_roles, true ) ) {
			return false; // already had it — nothing granted
		}

		// Allowed reduction: paid_member → non_paid_member.
		if ( 'non_paid_member' === $new_role && in_array( 'paid_member', $old_roles, true ) ) {
			return false;
		}

		return true;
	}

	/**
	 * A grant is sanctioned unless it originates from a manual admin user-admin
	 * screen. Module B (admin-post.php), Module C (front-end / webhook) and cron
	 * all fall on the sanctioned side. Filterable so a future module can opt a
	 * specific path in or out explicitly.
	 */
	private static function grant_is_sanctioned( $user_id, $new_role, array $old_roles ) {
		$sanctioned = ! self::in_manual_admin_context() || self::actor_is_designated_admin();

		if ( $sanctioned && self::in_manual_admin_context() ) {
			// Hand-granted by the designated administrator from Users: let it
			// stand, give a paid member the membership row the rest of the
			// site keys off, and leave a trail.
			if ( 'paid_member' === $new_role && class_exists( 'Agarwal_Paid_Upgrade' ) ) {
				Agarwal_Paid_Upgrade::ensure_membership_row( $user_id );
			}
			agarwal_log_activity(
				'admin-members',
				'role_set_by_designated_admin',
				array(
					'actor_user_id' => get_current_user_id(),
					'object_type'   => 'user',
					'object_id'     => (int) $user_id,
					'description'   => sprintf( 'Member role "%s" set on user #%d from the Users screen by the designated administrator.', $new_role, $user_id ),
					'meta'          => array( 'old_roles' => array_values( $old_roles ) ),
				)
			);
		}

		/**
		 * Filter whether a member-role grant is sanctioned (allowed to stand).
		 *
		 * @param bool     $sanctioned
		 * @param int      $user_id
		 * @param string   $new_role
		 * @param string[] $old_roles
		 */
		return (bool) apply_filters( 'agarwal_sanctioned_role_grant', $sanctioned, $user_id, $new_role, $old_roles );
	}

	/** The one administrator named in wp-config.php (see Agarwal_Paid_Upgrade) may assign member roles by hand. */
	private static function actor_is_designated_admin() {
		return class_exists( 'Agarwal_Paid_Upgrade' ) && Agarwal_Paid_Upgrade::user_can_upgrade( get_current_user_id() );
	}

	/**
	 * True when the current request is one of WordPress's manual
	 * user-management screens — i.e. an administrator assigning a role by hand.
	 */
	private static function in_manual_admin_context() {
		if ( ! is_admin() ) {
			return false;
		}

		$pagenow = isset( $GLOBALS['pagenow'] ) ? $GLOBALS['pagenow'] : '';

		return in_array( $pagenow, array( 'user-new.php', 'user-edit.php', 'profile.php', 'users.php' ), true );
	}

	private static function log_block( $user_id, $attempted_role, array $old_roles, $reverted_to, $was_reverted ) {
		agarwal_log_activity(
			'admin-members',
			$was_reverted ? 'blocked_role_grant' : 'unsanctioned_role_grant',
			array(
				'object_type' => 'user',
				'object_id'   => (int) $user_id,
				'description' => $was_reverted
					? sprintf(
						'Blocked a manual attempt to grant the "%s" role to user #%d; role reverted to "%s". Membership roles can only be set by the request-approval or payment flow.',
						$attempted_role,
						$user_id,
						$reverted_to ? $reverted_to : 'none'
					)
					: sprintf(
						'Member role "%s" was granted to user #%d outside the request-approval / payment flow (not reverted — out-of-band context).',
						$attempted_role,
						$user_id
					),
				'meta'        => array(
					'attempted_role' => $attempted_role,
					'old_roles'      => array_values( $old_roles ),
					'pagenow'        => isset( $GLOBALS['pagenow'] ) ? $GLOBALS['pagenow'] : null,
					'is_cli'         => ( defined( 'WP_CLI' ) && WP_CLI ),
				),
			)
		);
	}
}
