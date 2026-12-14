<?php
/**
 * Admin Activity Log expansion — users & accounts event listener.
 *
 * module 'users'. Covers account lifecycle (created/updated/deleted), role
 * changes, and the full password-event lifecycle, distinguishing a
 * self-service action from an admin acting on someone else's account.
 *
 * Deduplication notes (see docs/audit-coverage.md for the full writeup):
 *  - `user_register` fires during Module B's own membership-approval flow
 *    (which already logs `membership-requests / approved`). BOTH rows are
 *    kept (an auditor wants "account #42 created" as its own fact) — the
 *    `user_created` description notes the membership-approval origin when
 *    it's detectable from the request context.
 *  - `set_user_role` is also guarded by Module E's `Agarwal_Role_Lock`,
 *    which reverts + logs a *blocked* grant of `paid_member` /
 *    `non_paid_member` from a manual admin screen (`admin-members` /
 *    `blocked_role_grant` / `unsanctioned_role_grant`). This listener skips
 *    logging `role_changed` for exactly that same transition (a grant of a
 *    locked role) so the two modules don't both narrate one event; every
 *    other role transition — including the revert itself, and any change
 *    to a non-member role — is logged here as `role_changed`.
 */

defined( 'ABSPATH' ) || exit;

class Agarwal_Audit_User_Events {

	const MODULE = 'users';

	/** Pre-delete capture: user_id => array( login, email ). */
	private static $pending_delete = array();

	public static function init() {
		add_action( 'user_register', array( __CLASS__, 'on_user_register' ), 10, 1 );
		add_action( 'profile_update', array( __CLASS__, 'on_profile_update' ), 10, 3 );

		add_action( 'set_user_role', array( __CLASS__, 'on_set_user_role' ), 20, 3 );
		add_action( 'add_user_role', array( __CLASS__, 'on_add_user_role' ), 10, 2 );
		add_action( 'remove_user_role', array( __CLASS__, 'on_remove_user_role' ), 10, 2 );

		add_action( 'delete_user', array( __CLASS__, 'on_delete_user_pre' ), 10, 3 );
		add_action( 'deleted_user', array( __CLASS__, 'on_deleted_user' ), 10, 3 );

		add_action( 'retrieve_password', array( __CLASS__, 'on_retrieve_password' ), 10, 1 );
		add_action( 'after_password_reset', array( __CLASS__, 'on_after_password_reset' ), 10, 2 );
	}

	/* ------------------------------------------------------------------ *
	 * Account lifecycle
	 * ------------------------------------------------------------------ */

	public static function on_user_register( $user_id ) {
		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return;
		}

		$via_approval = self::called_from_membership_approval();

		agarwal_log_activity(
			self::MODULE,
			'user_created',
			array(
				'object_type' => 'user',
				'object_id'   => $user_id,
				'description' => $via_approval
					? sprintf( 'Account created for %s <%s> (via membership approval)', $user->display_name ?: $user->user_login, $user->user_email )
					: sprintf( 'Account created for %s <%s>', $user->display_name ?: $user->user_login, $user->user_email ),
				'meta'        => array(
					'user_login' => $user->user_login,
					'user_email' => $user->user_email,
					'roles'      => array_values( (array) $user->roles ),
				),
			)
		);
	}

	/**
	 * @param int          $user_id
	 * @param WP_User      $old_user_data Pre-update snapshot.
	 * @param array|null   $userdata      Raw data passed to wp_insert_user() (not always present pre-5.8 callers).
	 */
	public static function on_profile_update( $user_id, $old_user_data, $userdata = null ) {
		if ( ! $old_user_data instanceof WP_User ) {
			return;
		}
		$new_user = get_userdata( $user_id );
		if ( ! $new_user ) {
			return;
		}

		// Password changed? Never log the hash — just the fact, and who it belongs to.
		if ( $old_user_data->user_pass !== $new_user->user_pass ) {
			$actor = get_current_user_id();
			agarwal_log_activity(
				self::MODULE,
				'password_changed',
				array(
					'object_type' => 'user',
					'object_id'   => $user_id,
					'description' => ( (int) $actor === (int) $user_id )
						? sprintf( '%s changed their own password', $new_user->display_name ?: $new_user->user_login )
						: sprintf( 'Password changed for %s <%s>', $new_user->display_name ?: $new_user->user_login, $new_user->user_email ),
					'meta'        => array(
						'target_user_id' => $user_id,
						'self_service'   => ( (int) $actor === (int) $user_id ),
					),
				)
			);
		}

		// Email changed — its own dedicated, security-relevant event.
		if ( $old_user_data->user_email !== $new_user->user_email ) {
			agarwal_log_activity(
				self::MODULE,
				'email_changed',
				array(
					'object_type' => 'user',
					'object_id'   => $user_id,
					'description' => sprintf(
						'Email changed for %s: %s -> %s',
						$new_user->display_name ?: $new_user->user_login,
						$old_user_data->user_email,
						$new_user->user_email
					),
					'meta'        => array(
						'old_email' => $old_user_data->user_email,
						'new_email' => $new_user->user_email,
					),
				)
			);
		}

		// Any other tracked field change (display name, roles) — a general update note.
		$changed = array();
		if ( $old_user_data->display_name !== $new_user->display_name ) {
			$changed['display_name'] = array( $old_user_data->display_name, $new_user->display_name );
		}
		$old_roles = array_values( (array) $old_user_data->roles );
		$new_roles = array_values( (array) $new_user->roles );
		sort( $old_roles );
		$new_roles_sorted = $new_roles;
		sort( $new_roles_sorted );
		if ( $old_roles !== $new_roles_sorted ) {
			$changed['roles'] = array( $old_roles, $new_roles );
		}

		if ( $changed ) {
			$meta = array(
				'target_user_id' => $user_id,
				'fields_changed' => array_keys( $changed ),
			);
			foreach ( $changed as $field => $pair ) {
				$meta[ 'old_' . $field ] = $pair[0];
				$meta[ 'new_' . $field ] = $pair[1];
			}

			agarwal_log_activity(
				self::MODULE,
				'user_updated',
				array(
					'object_type' => 'user',
					'object_id'   => $user_id,
					'description' => sprintf(
						'Profile updated for %s (%s)',
						$new_user->display_name ?: $new_user->user_login,
						implode( ', ', array_keys( $changed ) )
					),
					'meta'        => $meta,
				)
			);
		}
	}

	/**
	 * `user_register` fires synchronously inside Module B's
	 * `Agarwal_Membership_Requests::approve()` (via `wp_insert_user()`),
	 * BEFORE that method's own `agarwal_membership_request_approved` hook —
	 * so `did_action()` can't see it yet at this point. A short call-stack
	 * check is the only reliable, read-only way to tell "this account was
	 * just created by the approval flow" without editing Module B's file.
	 */
	private static function called_from_membership_approval() {
		if ( ! class_exists( 'Agarwal_Membership_Requests' ) ) {
			return false;
		}
		foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 8 ) as $frame ) { // phpcs:ignore WordPress.PHP.DevelopmentFunctions
			if ( isset( $frame['class'], $frame['function'] ) && 'Agarwal_Membership_Requests' === $frame['class'] && 'approve' === $frame['function'] ) {
				return true;
			}
		}
		return false;
	}

	/* ------------------------------------------------------------------ *
	 * Role changes
	 * ------------------------------------------------------------------ */

	public static function on_set_user_role( $user_id, $new_role, $old_roles ) {
		$old_roles = array_values( (array) $old_roles );

		if ( array( $new_role ) === $old_roles ) {
			return; // No-op re-set of the same single role.
		}

		if ( ! $old_roles ) {
			return; // Initial role assignment (new account, or a role-less user's first role) — not a "change"; already covered by user_created's meta.roles.
		}

		if ( self::is_locked_role_grant( $new_role, $old_roles ) ) {
			return; // Already fully narrated by Module E's Agarwal_Role_Lock.
		}

		$user = get_userdata( $user_id );

		agarwal_log_activity(
			self::MODULE,
			'role_changed',
			array(
				'object_type' => 'user',
				'object_id'   => $user_id,
				'description' => sprintf(
					'Role changed for %s: %s -> %s',
					$user ? ( $user->display_name ?: $user->user_login ) : ( '#' . $user_id ),
					$old_roles ? implode( ', ', $old_roles ) : '(none)',
					$new_role
				),
				'meta'        => array(
					'old_roles' => $old_roles,
					'new_roles' => array( $new_role ),
				),
			)
		);
	}

	/**
	 * `WP_User::set_role()` — the path every real caller in this codebase
	 * uses (`wp_insert_user()`, `wp_update_user()`, `wp user set-role`,
	 * Module C's sync) — internally fires `remove_user_role` then
	 * `add_user_role` for its own old/new roles, THEN `set_user_role` for the
	 * transition as a whole. Without this guard every `set_role()` call would
	 * log three overlapping rows instead of one. `add_role()`/`remove_role()`
	 * called directly (never through `set_role()`) are the only case these
	 * two handlers exist to catch — a theoretical gap today (Module E's
	 * docblock notes nothing in this codebase uses them directly), but a real
	 * one under WP-CLI's `wp user add-role`, for instance.
	 */
	private static function within_set_role_call() {
		foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 10 ) as $frame ) { // phpcs:ignore WordPress.PHP.DevelopmentFunctions
			if ( isset( $frame['class'], $frame['function'] ) && 'WP_User' === $frame['class'] && 'set_role' === $frame['function'] ) {
				return true;
			}
		}
		return false;
	}

	public static function on_add_user_role( $user_id, $role ) {
		if ( self::within_set_role_call() ) {
			return;
		}

		$user = get_userdata( $user_id );
		agarwal_log_activity(
			self::MODULE,
			'role_changed',
			array(
				'object_type' => 'user',
				'object_id'   => $user_id,
				'description' => sprintf(
					'Role "%s" added for %s',
					$role,
					$user ? ( $user->display_name ?: $user->user_login ) : ( '#' . $user_id )
				),
				'meta'        => array( 'role_added' => $role ),
			)
		);
	}

	public static function on_remove_user_role( $user_id, $role ) {
		if ( self::within_set_role_call() ) {
			return;
		}

		$user = get_userdata( $user_id );
		agarwal_log_activity(
			self::MODULE,
			'role_changed',
			array(
				'object_type' => 'user',
				'object_id'   => $user_id,
				'description' => sprintf(
					'Role "%s" removed for %s',
					$role,
					$user ? ( $user->display_name ?: $user->user_login ) : ( '#' . $user_id )
				),
				'meta'        => array( 'role_removed' => $role ),
			)
		);
	}

	/**
	 * Mirrors Agarwal_Role_Lock::is_locked_grant() (admin-members module,
	 * not editable from here) so this listener can defer to that module's
	 * own blocked_role_grant / unsanctioned_role_grant entries instead of
	 * narrating the same transition a second time.
	 */
	private static function is_locked_role_grant( $new_role, array $old_roles ) {
		$locked = class_exists( 'Agarwal_Role_Lock' ) ? Agarwal_Role_Lock::locked_roles() : array( 'non_paid_member', 'paid_member' );

		if ( ! in_array( $new_role, $locked, true ) ) {
			return false;
		}
		if ( in_array( $new_role, $old_roles, true ) ) {
			return false;
		}
		if ( 'non_paid_member' === $new_role && in_array( 'paid_member', $old_roles, true ) ) {
			return false; // Allowed reduction, not a grant.
		}
		return true;
	}

	/* ------------------------------------------------------------------ *
	 * Deletion
	 * ------------------------------------------------------------------ */

	public static function on_delete_user_pre( $id, $reassign = null, $user = null ) {
		if ( ! $user instanceof WP_User ) {
			$user = get_userdata( $id );
		}
		if ( $user instanceof WP_User ) {
			self::$pending_delete[ $id ] = array(
				'login' => $user->user_login,
				'email' => $user->user_email,
				'name'  => $user->display_name,
			);
		}
	}

	public static function on_deleted_user( $id, $reassign = null, $user = null ) {
		$info = self::$pending_delete[ $id ] ?? null;
		unset( self::$pending_delete[ $id ] );

		if ( ! $info && $user instanceof WP_User ) {
			$info = array( 'login' => $user->user_login, 'email' => $user->user_email, 'name' => $user->display_name );
		}
		if ( ! $info ) {
			return; // Nothing reliable to attribute — WP core guarantees $user since 5.5, but stay defensive.
		}

		$meta = array(
			'user_login' => $info['login'],
			'user_email' => $info['email'],
		);
		if ( $reassign ) {
			$meta['reassign'] = (int) $reassign;
		}

		agarwal_log_activity(
			self::MODULE,
			'user_deleted',
			array(
				'object_type' => 'user',
				'object_id'   => $id,
				'description' => sprintf( 'Account deleted: %s <%s>', $info['name'] ?: $info['login'], $info['email'] ),
				'meta'        => $meta,
			)
		);
	}

	/* ------------------------------------------------------------------ *
	 * Password events
	 * ------------------------------------------------------------------ */

	/** A reset LINK was requested for $user_login (not yet completed). */
	public static function on_retrieve_password( $user_login ) {
		$target = get_user_by( 'login', $user_login );
		if ( ! $target ) {
			return;
		}

		$current_id = get_current_user_id();
		$is_self    = ( 0 === $current_id ) || ( (int) $current_id === (int) $target->ID );

		if ( ! $is_self && current_user_can( 'edit_users' ) ) {
			$admin = wp_get_current_user();
			agarwal_log_activity(
				self::MODULE,
				'password_reset_sent_for_user',
				array(
					'actor_user_id' => $current_id,
					'object_type'   => 'user',
					'object_id'     => $target->ID,
					'description'   => sprintf(
						'%s sent a password reset link to %s <%s>',
						$admin->display_name ?: $admin->user_login,
						$target->display_name ?: $target->user_login,
						$target->user_email
					),
					'meta'          => array(
						'admin_user_id'  => $current_id,
						'admin_login'    => $admin->user_login,
						'target_user_id' => $target->ID,
						'target_login'   => $target->user_login,
					),
				)
			);
			return;
		}

		agarwal_log_activity(
			self::MODULE,
			'password_reset_requested',
			array(
				'actor_user_id' => $target->ID,
				'object_type'   => 'user',
				'object_id'     => $target->ID,
				'description'   => sprintf(
					'Password reset requested for %s <%s>',
					$target->display_name ?: $target->user_login,
					$target->user_email
				),
			)
		);
	}

	/** The new password from a reset LINK was actually saved. */
	public static function on_after_password_reset( $user ) {
		if ( ! $user instanceof WP_User ) {
			return;
		}

		agarwal_log_activity(
			self::MODULE,
			'password_reset_completed',
			array(
				'actor_user_id' => $user->ID,
				'object_type'   => 'user',
				'object_id'     => $user->ID,
				'description'   => sprintf(
					'Password reset completed for %s <%s>',
					$user->display_name ?: $user->user_login,
					$user->user_email
				),
			)
		);
	}
}
