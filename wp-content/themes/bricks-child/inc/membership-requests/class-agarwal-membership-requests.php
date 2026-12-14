<?php
/**
 * Membership Request & Admin Approval: state machine + data access.
 *
 * Owns wp_agarwal_membership_requests (created by the Foundation module).
 * Kept HTTP-agnostic (no $_POST/$_GET here) so it's directly unit-testable
 * and reusable from the shortcode form handler, the admin list table, and
 * any future module that needs to read request state.
 */

defined( 'ABSPATH' ) || exit;

class Agarwal_Membership_Requests {

	const STATUS_PENDING  = 'pending';
	const STATUS_APPROVED = 'approved';
	const STATUS_REJECTED = 'rejected';

	/** Statuses that block a new request for the same email. */
	const ACTIVE_STATUSES = array( self::STATUS_PENDING, self::STATUS_APPROVED );

	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'agarwal_membership_requests';
	}

	/**
	 * The canonical Gotra list (Foundation's shared dataset), with an inline
	 * fallback for the odd context where the dataset file isn't loaded.
	 *
	 * @return string[]
	 */
	public static function gotra_options() {
		if ( function_exists( 'agarwal_get_gotras' ) ) {
			return agarwal_get_gotras();
		}

		return array(
			'Garg', 'Goyal (Goel)', 'Jindal', 'Bansal', 'Mittal', 'Mangal',
			'Airan (Aeran)', 'Madhukul', 'Kuchhal (Kuchchal)', 'Tingal',
			'Bindal', 'Tayal', 'Singhal', 'Nagal', 'Bhandal', 'Dharan',
			'Kansal', 'Goyan',
		);
	}

	/**
	 * Submit a new membership request.
	 *
	 * @return int|WP_Error Insert ID, or WP_Error( 'invalid_name' | 'invalid_email' | 'invalid_gotra' | 'duplicate_request' ).
	 */
	public static function create( $first_name, $last_name, $gotra, $email ) {
		global $wpdb;

		$first_name = sanitize_text_field( $first_name );
		$last_name  = sanitize_text_field( $last_name );
		$gotra      = sanitize_text_field( $gotra );
		$email      = sanitize_email( $email );

		if ( '' === $first_name || '' === $last_name ) {
			return new WP_Error( 'invalid_name', __( 'Please provide your first and last name.', 'bricks-child' ) );
		}

		if ( ! is_email( $email ) ) {
			return new WP_Error( 'invalid_email', __( 'Please provide a valid email address.', 'bricks-child' ) );
		}

		if ( ! in_array( $gotra, self::gotra_options(), true ) ) {
			return new WP_Error( 'invalid_gotra', __( 'Please choose your Gotra from the list.', 'bricks-child' ) );
		}

		if ( self::has_active_request( $email ) ) {
			return new WP_Error( 'duplicate_request', __( 'A membership request for this email is already pending or approved.', 'bricks-child' ) );
		}

		$inserted = $wpdb->insert(
			self::table(),
			array(
				'first_name' => $first_name,
				'last_name'  => $last_name,
				'gotra'      => $gotra,
				'email'      => $email,
				'status'     => self::STATUS_PENDING,
				'created_at' => current_time( 'mysql' ),
			),
			array( '%s', '%s', '%s', '%s', '%s', '%s' )
		);

		if ( ! $inserted ) {
			return new WP_Error( 'db_error', __( 'Could not save your request. Please try again.', 'bricks-child' ) );
		}

		$id = (int) $wpdb->insert_id;

		agarwal_log_activity(
			'membership-requests',
			'submitted',
			array(
				'object_type' => 'membership_request',
				'object_id'   => $id,
				'description' => sprintf( 'Membership request submitted by %s %s <%s> (Gotra: %s)', $first_name, $last_name, $email, $gotra ),
			)
		);

		/**
		 * Fires after a membership request is successfully created.
		 *
		 * @param int    $id         The new request's ID.
		 * @param string $first_name Requester first name.
		 * @param string $last_name  Requester last name.
		 * @param string $email      Requester email.
		 */
		do_action( 'agarwal_membership_request_created', $id, $first_name, $last_name, $email );

		return $id;
	}

	/**
	 * @return bool True if a pending or approved request already exists for this email.
	 */
	public static function has_active_request( $email ) {
		global $wpdb;

		$placeholders = implode( ',', array_fill( 0, count( self::ACTIVE_STATUSES ), '%s' ) );

		$sql = $wpdb->prepare(
			"SELECT COUNT(*) FROM " . self::table() . " WHERE email = %s AND status IN ($placeholders)",
			array_merge( array( $email ), self::ACTIVE_STATUSES )
		);

		return (int) $wpdb->get_var( $sql ) > 0;
	}

	/**
	 * The most recent rejected request for this email, if any — used to warn
	 * an admin that someone re-registering was rejected before.
	 *
	 * @param string $email
	 * @param int    $exclude_id Row id to exclude (the current request itself).
	 * @return object|null Row with `decided_at`/`remark`, or null if none.
	 */
	public static function previous_rejection( $email, $exclude_id = 0 ) {
		global $wpdb;

		$sql = 'SELECT * FROM ' . self::table() . ' WHERE email = %s AND status = %s AND id != %d ORDER BY decided_at DESC LIMIT 1';

		return $wpdb->get_row( $wpdb->prepare( $sql, $email, self::STATUS_REJECTED, $exclude_id ) );
	}

	public static function get( $id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE id = %d', $id ) );
	}

	/**
	 * @param array $args {
	 *     @type string $status Filter by exact status. Empty = all.
	 *     @type string $search Matches against name or email (LIKE).
	 *     @type int    $number Rows per page. Default 20.
	 *     @type int    $offset Default 0.
	 *     @type string $orderby Column to sort by. Default 'created_at'.
	 *     @type string $order  'ASC'|'DESC'. Default 'DESC'.
	 * }
	 * @return object[]
	 */
	public static function query( $args = array() ) {
		global $wpdb;

		$args = wp_parse_args(
			$args,
			array(
				'status'  => '',
				'search'  => '',
				'number'  => 20,
				'offset'  => 0,
				'orderby' => 'created_at',
				'order'   => 'DESC',
			)
		);

		$allowed_orderby = array( 'id', 'first_name', 'last_name', 'gotra', 'email', 'status', 'created_at', 'decided_at' );
		$orderby         = in_array( $args['orderby'], $allowed_orderby, true ) ? $args['orderby'] : 'created_at';
		$order           = 'ASC' === strtoupper( $args['order'] ) ? 'ASC' : 'DESC';

		$where  = array( '1=1' );
		$params = array();

		if ( '' !== $args['status'] ) {
			$where[]  = 'status = %s';
			$params[] = $args['status'];
		}

		if ( '' !== $args['search'] ) {
			$like     = '%' . $wpdb->esc_like( $args['search'] ) . '%';
			$where[]  = '(first_name LIKE %s OR last_name LIKE %s OR gotra LIKE %s OR email LIKE %s)';
			$params[] = $like;
			$params[] = $like;
			$params[] = $like;
			$params[] = $like;
		}

		$sql = 'SELECT * FROM ' . self::table() . ' WHERE ' . implode( ' AND ', $where )
			. " ORDER BY {$orderby} {$order} LIMIT %d OFFSET %d";

		$params[] = (int) $args['number'];
		$params[] = (int) $args['offset'];

		return $wpdb->get_results( $wpdb->prepare( $sql, $params ) );
	}

	/**
	 * @return int Total rows matching status/search (ignoring pagination) — for WP_List_Table pagination.
	 */
	public static function count( $args = array() ) {
		global $wpdb;

		$args = wp_parse_args( $args, array( 'status' => '', 'search' => '' ) );

		$where  = array( '1=1' );
		$params = array();

		if ( '' !== $args['status'] ) {
			$where[]  = 'status = %s';
			$params[] = $args['status'];
		}

		if ( '' !== $args['search'] ) {
			$like     = '%' . $wpdb->esc_like( $args['search'] ) . '%';
			$where[]  = '(first_name LIKE %s OR last_name LIKE %s OR gotra LIKE %s OR email LIKE %s)';
			$params[] = $like;
			$params[] = $like;
			$params[] = $like;
			$params[] = $like;
		}

		$sql = 'SELECT COUNT(*) FROM ' . self::table() . ' WHERE ' . implode( ' AND ', $where );

		if ( $params ) {
			$sql = $wpdb->prepare( $sql, $params );
		}

		return (int) $wpdb->get_var( $sql );
	}

	/**
	 * Approve a pending request: creates the WP user account (role
	 * non_paid_member) and sends WP's native password-setup email.
	 *
	 * @return true|WP_Error
	 */
	public static function approve( $id, $admin_user_id ) {
		$request = self::get( $id );

		if ( ! $request ) {
			return new WP_Error( 'not_found', __( 'Membership request not found.', 'bricks-child' ) );
		}

		if ( self::STATUS_PENDING !== $request->status ) {
			return new WP_Error( 'invalid_state', __( 'Only pending requests can be approved.', 'bricks-child' ) );
		}

		$user_id = self::find_or_create_user( $request );

		if ( is_wp_error( $user_id ) ) {
			return $user_id;
		}

		// Carry the request-time details onto the account so Module C's
		// onboarding doesn't re-ask for them:
		//  - first/last name -> WP's native user fields (also feeds the
		//    greeting in WP core's password-setup email sent just below);
		//  - gotra -> the exact user-meta key Agarwal_Profile reads/writes
		//    (`_agarwal_profile_` . 'gotra'); literal here to avoid a Module B
		//    dependency on Module C's class.
		wp_update_user(
			array(
				'ID'         => $user_id,
				'first_name' => $request->first_name,
				'last_name'  => $request->last_name,
			)
		);
		update_user_meta( $user_id, '_agarwal_profile_gotra', $request->gotra );

		self::set_decision( $id, self::STATUS_APPROVED, $admin_user_id );

		agarwal_log_activity(
			'membership-requests',
			'approved',
			array(
				'actor_user_id' => $admin_user_id,
				'object_type'   => 'membership_request',
				'object_id'     => $id,
				'description'   => sprintf( 'Membership request for %s approved; user #%d created', $request->email, $user_id ),
			)
		);

		// WP core's own "your account was created, set your password" email.
		wp_new_user_notification( $user_id, null, 'user' );

		do_action( 'agarwal_membership_request_approved', $id, $user_id, $request );

		return true;
	}

	/**
	 * Reject a pending request.
	 *
	 * @return true|WP_Error
	 */
	public static function reject( $id, $admin_user_id, $remark = '' ) {
		$request = self::get( $id );

		if ( ! $request ) {
			return new WP_Error( 'not_found', __( 'Membership request not found.', 'bricks-child' ) );
		}

		if ( self::STATUS_PENDING !== $request->status ) {
			return new WP_Error( 'invalid_state', __( 'Only pending requests can be rejected.', 'bricks-child' ) );
		}

		if ( '' === trim( (string) $remark ) ) {
			return new WP_Error( 'missing_remark', __( 'Please provide a reason for rejecting this request.', 'bricks-child' ) );
		}

		self::set_decision( $id, self::STATUS_REJECTED, $admin_user_id, $remark );

		agarwal_log_activity(
			'membership-requests',
			'rejected',
			array(
				'actor_user_id' => $admin_user_id,
				'object_type'   => 'membership_request',
				'object_id'     => $id,
				'description'   => sprintf( 'Membership request for %s rejected', $request->email ),
				'meta'          => array( 'remark' => $remark ),
			)
		);

		do_action( 'agarwal_membership_request_rejected', $id, $request, $remark );

		return true;
	}

	private static function set_decision( $id, $status, $admin_user_id, $remark = null ) {
		global $wpdb;

		$data    = array(
			'status'     => $status,
			'decided_by' => (int) $admin_user_id,
			'decided_at' => current_time( 'mysql' ),
		);
		$formats = array( '%s', '%d', '%s' );

		if ( null !== $remark ) {
			$data['remark'] = sanitize_textarea_field( $remark );
			$formats[]      = '%s';
		}

		$wpdb->update( self::table(), $data, array( 'id' => $id ), $formats, array( '%d' ) );
	}

	/**
	 * Reuses an existing WP user with the request's email if one exists
	 * (e.g. created out-of-band), otherwise creates a new non_paid_member.
	 *
	 * @return int|WP_Error
	 */
	private static function find_or_create_user( $request ) {
		$existing = get_user_by( 'email', $request->email );

		if ( $existing ) {
			return $existing->ID;
		}

		$display_name = trim( $request->first_name . ' ' . $request->last_name );

		$user_id = wp_insert_user(
			array(
				'user_login'   => self::generate_username( $request->email ),
				'user_email'   => $request->email,
				'display_name' => $display_name,
				'first_name'   => $request->first_name,
				'last_name'    => $request->last_name,
				'user_pass'    => wp_generate_password( 20 ),
				'role'         => 'non_paid_member',
			)
		);

		return $user_id;
	}

	/**
	 * @return string A unique username derived from the email's local part.
	 */
	private static function generate_username( $email ) {
		$base     = sanitize_user( current( explode( '@', $email ) ), true );
		$base     = '' !== $base ? $base : 'member';
		$username = $base;
		$suffix   = 1;

		while ( username_exists( $username ) ) {
			$username = $base . $suffix;
			++$suffix;
		}

		return $username;
	}
}
