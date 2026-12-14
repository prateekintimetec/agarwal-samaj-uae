<?php
/**
 * Admin Membership Management: member activation state + member queries.
 *
 * Owns: /inc/admin-members/* and the read/write of the per-user activation
 * status. See Agarwal_Samaj_Phase2_Multi_Session_Orchestration.md, Section 2.
 *
 * Kept HTTP-agnostic (no $_POST/$_GET here) so it is directly unit-testable
 * and reusable from the list table, the admin action handlers, and any
 * future module (Dashboard, Directory) that needs to check whether a member
 * is deactivated.
 *
 * -----------------------------------------------------------------------
 * What "deactivate" means here (decision + reasoning — see session log)
 * -----------------------------------------------------------------------
 * A deactivated member is one an administrator has administratively
 * suspended: they cannot log in, and downstream modules must treat them as
 * not-visible / not-current. WordPress has NO native "disable user"
 * primitive, so the options were:
 *
 *   (a) Change the WP role (e.g. to a `deactivated_member` role, or strip
 *       the member role). Rejected: this destroys the paid/non-paid
 *       distinction (the role IS that fact), and Module C's Stripe webhook
 *       sync — which sets roles from subscription events and is unaware of
 *       this feature — would silently re-grant a member role on the next
 *       Stripe event, undoing the deactivation.
 *
 *   (b) A separate orthogonal status flag stored in user meta, leaving the
 *       role untouched. CHOSEN. Deactivation becomes an independent axis:
 *       `agarwal_member_status` user meta = 'deactivated' (absent / any
 *       other value = active). The role still records what the member was
 *       (`paid_member` / `non_paid_member`); reactivation is a clean
 *       single-key restore; and because login/directory/dashboard gating
 *       all key off THIS flag independently of the role, a future Stripe
 *       event that touches only the role/`wp_agarwal_memberships` cannot
 *       let a deactivated member back in.
 *
 *   (c) Spoof the password hash / block in `wp_authenticate`. We do the
 *       `authenticate`-filter half of this (so deactivate actually blocks
 *       login) but drive it from the meta flag in (b), not a mangled hash.
 *
 * Boundary with Module C's Stripe webhook sync (their file, not ours — noted
 * for the orchestrator): Module C's sync should ideally check
 * `Agarwal_Member_Status::is_deactivated( $user_id )` before promoting a
 * role or emailing a "welcome/payment received" notice. Even without that
 * change, access stays correctly denied (login + every downstream gate read
 * this flag); the only leakage is cosmetic — a role label of `paid_member`
 * on a row that still shows "Deactivated", and a possible stray Stripe
 * email. We cannot make that change (Module C owns the file); it is written
 * up in session-logs/admin-management.md under "Module C boundary".
 */

defined( 'ABSPATH' ) || exit;

class Agarwal_Member_Status {

	/** User-meta key holding the activation state. Absent = active. */
	const META_KEY = 'agarwal_member_status';

	const STATUS_ACTIVE      = 'active';
	const STATUS_DEACTIVATED = 'deactivated';

	/**
	 * Fallback list of the member roles this module manages, used only if
	 * the Foundation roles class is not loaded (e.g. a narrow unit test).
	 */
	const MEMBER_ROLES_FALLBACK = array( 'non_paid_member', 'paid_member' );

	public static function init() {
		// Block login for deactivated members. Priority 30 = after WP core's
		// own username/password checks (20), so $user is a real WP_User here.
		add_filter( 'authenticate', array( __CLASS__, 'filter_authenticate' ), 30, 3 );
	}

	/* --------------------------------------------------------------------- *
	 * Role helpers
	 * --------------------------------------------------------------------- */

	/**
	 * @return string[] The member role slugs this module manages.
	 */
	public static function member_roles() {
		if ( class_exists( 'Agarwal_Foundation_Roles' ) ) {
			return Agarwal_Foundation_Roles::get_role_slugs();
		}
		return self::MEMBER_ROLES_FALLBACK;
	}

	/**
	 * @param int|WP_User $user
	 * @return bool True if the user has at least one managed member role.
	 */
	public static function is_member( $user ) {
		$user = is_numeric( $user ) ? get_user_by( 'id', (int) $user ) : $user;
		if ( ! $user instanceof WP_User ) {
			return false;
		}
		return (bool) array_intersect( self::member_roles(), (array) $user->roles );
	}

	/* --------------------------------------------------------------------- *
	 * Status read
	 * --------------------------------------------------------------------- */

	/**
	 * @param int $user_id
	 * @return string self::STATUS_ACTIVE | self::STATUS_DEACTIVATED
	 */
	public static function get_status( $user_id ) {
		$raw = get_user_meta( (int) $user_id, self::META_KEY, true );
		return self::STATUS_DEACTIVATED === $raw ? self::STATUS_DEACTIVATED : self::STATUS_ACTIVE;
	}

	/**
	 * @param int $user_id
	 * @return bool
	 */
	public static function is_deactivated( $user_id ) {
		return self::STATUS_DEACTIVATED === self::get_status( $user_id );
	}

	/* --------------------------------------------------------------------- *
	 * Status write
	 * --------------------------------------------------------------------- */

	/**
	 * Deactivate a member: set the status flag, destroy their active
	 * sessions, log the action, fire an action hook.
	 *
	 * @param int    $user_id
	 * @param int    $actor_user_id Admin performing the action.
	 * @param string $reason        Optional free-text reason (audit + hook only).
	 * @return true|WP_Error
	 */
	public static function deactivate( $user_id, $actor_user_id, $reason = '' ) {
		$user_id = (int) $user_id;
		$user    = get_user_by( 'id', $user_id );

		if ( ! $user instanceof WP_User ) {
			return new WP_Error( 'not_found', __( 'That user account does not exist.', 'bricks-child' ) );
		}

		if ( ! self::is_member( $user ) ) {
			return new WP_Error(
				'not_a_member',
				__( 'Only members (paid or non-paid) can be deactivated here.', 'bricks-child' )
			);
		}

		if ( self::is_deactivated( $user_id ) ) {
			return new WP_Error( 'already_deactivated', __( 'That member is already deactivated.', 'bricks-child' ) );
		}

		update_user_meta( $user_id, self::META_KEY, self::STATUS_DEACTIVATED );

		// Kill any live sessions so an already-logged-in member is booted.
		$sessions = WP_Session_Tokens::get_instance( $user_id );
		$sessions->destroy_all();

		$reason = sanitize_textarea_field( $reason );

		agarwal_log_activity(
			'admin-members',
			'deactivated',
			array(
				'actor_user_id' => (int) $actor_user_id,
				'object_type'   => 'user',
				'object_id'     => $user_id,
				'description'   => sprintf(
					'Member %s <%s> deactivated',
					$user->display_name,
					$user->user_email
				),
				'meta'          => array(
					'reason' => $reason,
					'roles'  => array_values( (array) $user->roles ),
				),
			)
		);

		/**
		 * Fires after a member is deactivated.
		 *
		 * @param int    $user_id
		 * @param int    $actor_user_id
		 * @param string $reason
		 */
		do_action( 'agarwal_member_deactivated', $user_id, (int) $actor_user_id, $reason );

		return true;
	}

	/**
	 * A family rides on its primary: when the PRIMARY of a family unit is
	 * deactivated or reactivated, do the same to every dependent in the unit
	 * (they have no separate standing, and most have no login of their own to
	 * lose). Deactivating or reactivating a dependent alone never touches the
	 * primary. Dependents already in the target state are skipped.
	 *
	 * @param int    $user_id       The primary just (de/re)activated.
	 * @param int    $actor_user_id Admin performing the action.
	 * @param string $action        'deactivate' | 'activate'.
	 * @param string $reason        Optional note, deactivate only.
	 * @return int[] Ids of the dependents that were changed.
	 */
	public static function cascade_to_family( $user_id, $actor_user_id, $action, $reason = '' ) {
		if ( ! class_exists( 'Agarwal_Family' ) ) {
			return array();
		}

		$unit = Agarwal_Family::get_unit_for_user( (int) $user_id );
		if ( ! $unit || (int) $unit->primary_user_id !== (int) $user_id ) {
			return array();
		}

		$changed = array();
		foreach ( Agarwal_Family::get_member_user_ids( (int) $unit->id ) as $member_id ) {
			if ( (int) $member_id === (int) $user_id ) {
				continue;
			}
			$result = 'deactivate' === $action
				? self::deactivate( $member_id, $actor_user_id, trim( $reason . ' (deactivated with their primary member)' ) )
				: self::activate( $member_id, $actor_user_id );
			if ( true === $result ) {
				$changed[] = (int) $member_id;
			}
		}

		return $changed;
	}

	/**
	 * Reactivate a previously deactivated member.
	 *
	 * @param int $user_id
	 * @param int $actor_user_id
	 * @return true|WP_Error
	 */
	public static function activate( $user_id, $actor_user_id ) {
		$user_id = (int) $user_id;
		$user    = get_user_by( 'id', $user_id );

		if ( ! $user instanceof WP_User ) {
			return new WP_Error( 'not_found', __( 'That user account does not exist.', 'bricks-child' ) );
		}

		if ( ! self::is_deactivated( $user_id ) ) {
			return new WP_Error( 'already_active', __( 'That member is already active.', 'bricks-child' ) );
		}

		// Canonical "active" = meta absent.
		delete_user_meta( $user_id, self::META_KEY );

		agarwal_log_activity(
			'admin-members',
			'activated',
			array(
				'actor_user_id' => (int) $actor_user_id,
				'object_type'   => 'user',
				'object_id'     => $user_id,
				'description'   => sprintf(
					'Member %s <%s> reactivated',
					$user->display_name,
					$user->user_email
				),
				'meta'          => array( 'roles' => array_values( (array) $user->roles ) ),
			)
		);

		/**
		 * Fires after a member is reactivated.
		 *
		 * @param int $user_id
		 * @param int $actor_user_id
		 */
		do_action( 'agarwal_member_activated', $user_id, (int) $actor_user_id );

		return true;
	}

	/* --------------------------------------------------------------------- *
	 * Login gate
	 * --------------------------------------------------------------------- */

	/**
	 * `authenticate` filter callback. Rejects a deactivated member's login.
	 *
	 * @param null|WP_User|WP_Error $user
	 * @return null|WP_User|WP_Error
	 */
	public static function filter_authenticate( $user, $username = '', $password = '' ) {
		if ( ! $user instanceof WP_User ) {
			return $user;
		}

		if ( self::is_deactivated( $user->ID ) ) {
			return new WP_Error(
				'agarwal_member_deactivated',
				__( 'Your membership account has been deactivated. Please contact the Agarwal Samaj administrators.', 'bricks-child' )
			);
		}

		return $user;
	}

	/* --------------------------------------------------------------------- *
	 * Member list queries
	 * --------------------------------------------------------------------- */

	/**
	 * Query members (users with a managed member role) with optional
	 * search / role / status filters and pagination.
	 *
	 * @param array $args {
	 *     @type string $search  Matches display_name / user_login / user_email / user_nicename (LIKE).
	 *     @type string $role    One of self::member_roles(), or '' for all managed roles.
	 *     @type string $status  self::STATUS_ACTIVE | self::STATUS_DEACTIVATED | '' for all.
	 *     @type int    $number  Rows per page. Default 20. -1 = all.
	 *     @type int    $offset  Default 0.
	 *     @type string $orderby 'display_name' | 'user_login' | 'user_email' | 'user_registered' | 'ID'. Default 'display_name'.
	 *     @type string $order   'ASC' | 'DESC'. Default 'ASC'.
	 * }
	 * @return WP_User[]
	 */
	public static function query( $args = array() ) {
		$query = new WP_User_Query( self::build_query_args( $args ) );
		return $query->get_results();
	}

	/**
	 * @param array $args Same shape as query(); pagination keys ignored.
	 * @return int Total matching members.
	 */
	public static function count( $args = array() ) {
		$args             = is_array( $args ) ? $args : array();
		$args['number']   = -1;
		$args['offset']   = 0;
		$args['count_only'] = true;

		$query = new WP_User_Query( self::build_query_args( $args ) );
		return (int) $query->get_total();
	}

	/**
	 * Translate this module's filter args into WP_User_Query args.
	 *
	 * @param array $args
	 * @return array
	 */
	private static function build_query_args( $args ) {
		$args = wp_parse_args(
			$args,
			array(
				'search'     => '',
				'role'       => '',
				'status'     => '',
				'number'     => 20,
				'offset'     => 0,
				'orderby'    => 'display_name',
				'order'      => 'ASC',
				'count_only' => false,
			)
		);

		$allowed_orderby = array( 'display_name', 'user_login', 'user_email', 'user_registered', 'ID' );
		$orderby         = in_array( $args['orderby'], $allowed_orderby, true ) ? $args['orderby'] : 'display_name';
		$order           = 'DESC' === strtoupper( (string) $args['order'] ) ? 'DESC' : 'ASC';

		$member_roles = self::member_roles();
		$role         = in_array( $args['role'], $member_roles, true ) ? $args['role'] : '';

		$wp_args = array(
			'role__in'    => $role ? array( $role ) : $member_roles,
			'number'      => (int) $args['number'],
			'offset'      => (int) $args['offset'],
			'orderby'     => $orderby,
			'order'       => $order,
			'count_total' => true,
			'fields'      => 'all',
		);

		$search = trim( (string) $args['search'] );
		if ( '' !== $search ) {
			$wp_args['search']         = '*' . $search . '*';
			$wp_args['search_columns'] = array( 'user_login', 'user_email', 'user_nicename', 'display_name' );
		}

		if ( self::STATUS_DEACTIVATED === $args['status'] ) {
			$wp_args['meta_query'] = array(
				array(
					'key'   => self::META_KEY,
					'value' => self::STATUS_DEACTIVATED,
				),
			);
		} elseif ( self::STATUS_ACTIVE === $args['status'] ) {
			// Active = meta absent OR meta set to something other than 'deactivated'.
			$wp_args['meta_query'] = array(
				'relation' => 'OR',
				array(
					'key'     => self::META_KEY,
					'compare' => 'NOT EXISTS',
				),
				array(
					'key'     => self::META_KEY,
					'value'   => self::STATUS_DEACTIVATED,
					'compare' => '!=',
				),
			);
		}

		return $wp_args;
	}
}
