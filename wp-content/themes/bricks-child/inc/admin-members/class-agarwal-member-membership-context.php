<?php
/**
 * Admin Membership Management: READ-ONLY membership context for the member list.
 *
 * IMPORTANT OWNERSHIP NOTE
 * -----------------------------------------------------------------------
 * `wp_agarwal_memberships` is created by Module A (Foundation) and WRITTEN
 * exclusively by Module C (Onboarding/Payment) via its Stripe webhook sync.
 * This module (E) does NOT own it and never writes it. This class performs a
 * single, isolated, read-only SELECT purely so the admin member list can
 * show plan/status alongside each user row, as explicitly permitted by the
 * Module E task brief. All access is confined to this one file so the
 * boundary stays obvious.
 *
 * Until Module C has produced real data these rows are expected to be
 * sparse/empty — every accessor here returns null / '—' gracefully in that
 * case and nothing in this module depends on a row existing.
 */

defined( 'ABSPATH' ) || exit;

class Agarwal_Member_Membership_Context {

	private static $table_exists = null;

	/**
	 * @return string Prefixed table name.
	 */
	private static function table() {
		global $wpdb;
		return $wpdb->prefix . 'agarwal_memberships';
	}

	/**
	 * Guard against querying before Foundation has created the table.
	 *
	 * @return bool
	 */
	private static function table_exists() {
		global $wpdb;
		if ( null === self::$table_exists ) {
			$table               = self::table();
			self::$table_exists  = ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table );
		}
		return self::$table_exists;
	}

	/**
	 * The most recent membership row for a user, or null.
	 *
	 * @param int $user_id
	 * @return object|null Row with ->plan, ->status, ->end_date, ->auto_renew, ...
	 */
	public static function latest_for_user( $user_id ) {
		global $wpdb;

		if ( ! self::table_exists() ) {
			return null;
		}

		return $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM ' . self::table() . ' WHERE user_id = %d ORDER BY created_at DESC, id DESC LIMIT 1',
				(int) $user_id
			)
		);
	}

	/* --------------------------------------------------------------------- *
	 * Effective member state (manual-test-fixes pass, #6)
	 *
	 * The member list used to show two separate columns — "Status" (the
	 * admin activate/deactivate flag) and "Membership" (the raw Stripe
	 * status). That was misleading: a never-paid member still read "Active"
	 * in the status column. These collapse into ONE plain-language state:
	 *
	 *   Deactivated       — an admin has disabled the account (always wins)
	 *   Active member     — a live membership (active/trialing), or a
	 *                       family dependent carrying paid_member with no
	 *                       row of their own
	 *   Payment overdue   — Stripe reports past_due / unpaid
	 *   Expired / Cancelled — a membership that has ended
	 *   Payment pending   — registered, no completed payment yet
	 * --------------------------------------------------------------------- */

	const STATE_DEACTIVATED = 'deactivated';
	const STATE_ACTIVE      = 'active';
	const STATE_OVERDUE     = 'overdue';
	const STATE_ENDED       = 'ended';
	const STATE_PENDING     = 'pending';

	/**
	 * Resolve the one effective state for a user row.
	 *
	 * @param int $user_id
	 * @return array{slug:string,label:string}
	 */
	public static function effective_state_for_user( $user_id ) {
		$user = get_user_by( 'id', (int) $user_id );

		return self::resolve_effective_state(
			class_exists( 'Agarwal_Member_Status' ) && Agarwal_Member_Status::is_deactivated( $user_id ),
			$user ? (array) $user->roles : array(),
			self::latest_for_user( $user_id )
		);
	}

	/**
	 * Pure resolver — no DB access, directly unit-testable.
	 *
	 * @param bool        $is_deactivated
	 * @param string[]    $roles          The user's WP roles.
	 * @param object|null $membership_row  Latest wp_agarwal_memberships row, or null.
	 * @return array{slug:string,label:string}
	 */
	public static function resolve_effective_state( $is_deactivated, array $roles, $membership_row ) {
		if ( $is_deactivated ) {
			return array( 'slug' => self::STATE_DEACTIVATED, 'label' => __( 'Deactivated', 'bricks-child' ) );
		}

		$status = $membership_row && isset( $membership_row->status )
			? strtolower( (string) $membership_row->status )
			: '';

		if ( in_array( $status, array( 'active', 'trialing', 'trial' ), true ) ) {
			return array( 'slug' => self::STATE_ACTIVE, 'label' => __( 'Active member', 'bricks-child' ) );
		}
		if ( in_array( $status, array( 'past_due', 'unpaid' ), true ) ) {
			return array( 'slug' => self::STATE_OVERDUE, 'label' => __( 'Payment overdue', 'bricks-child' ) );
		}
		if ( in_array( $status, array( 'cancelled', 'canceled', 'expired', 'incomplete_expired' ), true ) ) {
			return array( 'slug' => self::STATE_ENDED, 'label' => __( 'Expired / Cancelled', 'bricks-child' ) );
		}
		if ( $membership_row ) {
			// A row exists but the status is 'incomplete' / unknown — treat as
			// not-yet-paid.
			return array( 'slug' => self::STATE_PENDING, 'label' => __( 'Payment pending', 'bricks-child' ) );
		}

		// No membership row of their own. A family dependent inherits
		// paid_member from the household primary's subscription fan-out.
		if ( in_array( 'paid_member', $roles, true ) ) {
			return array( 'slug' => self::STATE_ACTIVE, 'label' => __( 'Active member', 'bricks-child' ) );
		}

		return array( 'slug' => self::STATE_PENDING, 'label' => __( 'Payment pending', 'bricks-child' ) );
	}

	/**
	 * Human-readable "Plan — status" label for a user, or '—'.
	 *
	 * @param int $user_id
	 * @return string
	 */
	public static function label_for_user( $user_id ) {
		$row = self::latest_for_user( $user_id );

		if ( ! $row ) {
			return '—';
		}

		$plan   = $row->plan ? ucwords( str_replace( array( '-', '_' ), ' ', $row->plan ) ) : __( 'Unknown plan', 'bricks-child' );
		$status = $row->status ? ucfirst( $row->status ) : '';

		return $status ? "{$plan} ({$status})" : $plan;
	}
}
