<?php
/**
 * Onboarding: per-user step tracking.
 *
 * A `non_paid_member` account lands here right after setting their password
 * (Module B's approval flow). Tracks which step of info -> OTP -> family ->
 * plan/payment they're on, as user meta. HTTP-agnostic.
 *
 * Order: "Your Information" (registrar's own details, incl. mobile number)
 * -> phone OTP verification (a sub-state of STEP_INFO, not tracked here —
 * see Agarwal_OTP::get_pending_phone()) -> family details (spouse/children,
 * only reachable once the phone is verified) -> plan/payment -> complete.
 */

defined( 'ABSPATH' ) || exit;

class Agarwal_Onboarding_State {

	const META_STEP    = '_agarwal_onboarding_step';
	const META_EDITING = '_agarwal_onboarding_editing';

	const STEP_INFO      = 'info';
	const STEP_FAMILY     = 'family';
	const STEP_PLAN       = 'plan';
	const STEP_COMPLETE   = 'complete';

	/** Order matters — used to detect forward/backward moves. */
	const STEP_ORDER = array( self::STEP_INFO, self::STEP_FAMILY, self::STEP_PLAN, self::STEP_COMPLETE );

	/**
	 * Whether the Plan/payment step is part of registration right now (see
	 * Agarwal_Payments_Switch). A missing switch means "on" — the original
	 * behaviour — so code and tests that load this class alone are unaffected.
	 */
	public static function payment_step_enabled() {
		return ! class_exists( 'Agarwal_Payments_Switch' ) || Agarwal_Payments_Switch::enabled();
	}

	/**
	 * @return string The user's current step. Defaults to the first step —
	 *                every non_paid_member starts here, no explicit init needed.
	 */
	public static function get_step( $user_id ) {
		$step = get_user_meta( $user_id, self::META_STEP, true );
		return in_array( $step, self::STEP_ORDER, true ) ? $step : self::STEP_INFO;
	}

	/**
	 * Move a user to a step. Only moves forward (or stays put) — never
	 * silently rewinds someone who's already further along.
	 */
	public static function advance_to( $user_id, $step ) {
		if ( ! in_array( $step, self::STEP_ORDER, true ) ) {
			return false;
		}

		$current = self::get_step( $user_id );
		if ( array_search( $step, self::STEP_ORDER, true ) < array_search( $current, self::STEP_ORDER, true ) ) {
			return false;
		}

		update_user_meta( $user_id, self::META_STEP, $step );
		return true;
	}

	public static function is_complete( $user_id ) {
		return self::STEP_COMPLETE === self::get_step( $user_id );
	}

	/**
	 * The user id whose OWN step actually governs $user_id's registration
	 * completeness: themselves for a primary/solo registrant, or their family
	 * unit's primary for a non-primary member. A non-primary never goes
	 * through the info/OTP/family/plan flow themselves (nothing ever advances
	 * their own step past STEP_INFO), so their own get_step()/is_complete()
	 * is meaningless for "is registration/payment done" — it's always the
	 * primary's.
	 */
	public static function registration_owner_id( $user_id ) {
		$unit = class_exists( 'Agarwal_Family' ) ? Agarwal_Family::get_unit_for_user( $user_id ) : null;
		return ( $unit && (int) $unit->primary_user_id !== (int) $user_id ) ? (int) $unit->primary_user_id : (int) $user_id;
	}

	/** @return bool Whether the household's registration (the primary's, or this user's own if solo/primary) is complete. */
	public static function is_registration_owner_complete( $user_id ) {
		return self::is_complete( self::registration_owner_id( $user_id ) );
	}

	/**
	 * Explicitly set a user's step, forward or backward — unlike advance_to(),
	 * this is deliberate navigation (a real "Back" click, or the dev nav
	 * toolbar), not automatic progression, so the forward-only guard doesn't
	 * apply here.
	 */
	public static function set_step( $user_id, $step ) {
		if ( ! in_array( $step, self::STEP_ORDER, true ) ) {
			return false;
		}

		update_user_meta( $user_id, self::META_STEP, $step );
		return true;
	}

	/**
	 * A separate "re-visiting Info/Family after finishing" flag for a
	 * STEP_COMPLETE user who clicked "Edit Profile" on /membership/ — kept
	 * deliberately independent of the step itself rather than rewinding it
	 * with set_step(): STEP_COMPLETE / is_complete() is read all over the
	 * codebase (the CTA resolver, the dashboard's gating) to mean
	 * "registration is finished," and entering edit mode must never make a
	 * finished registration look unfinished to any of that. Same "explicit,
	 * not forward-guarded" nature as set_step() — not a third mechanism, just
	 * the one extra bit set_step()/advance_to() have no room for: staying on
	 * STEP_COMPLETE while re-entering earlier screens.
	 */
	public static function is_editing( $user_id ) {
		return (bool) get_user_meta( $user_id, self::META_EDITING, true );
	}

	/**
	 * @return bool False (no-op) if the household's registration hasn't
	 *              finished yet — gated on registration_owner_id(), not
	 *              is_complete($user_id) directly, so a non-primary family
	 *              member can enter edit mode once their PRIMARY is done,
	 *              even though their own step never moves off STEP_INFO.
	 */
	public static function start_editing( $user_id ) {
		if ( ! self::is_registration_owner_complete( $user_id ) ) {
			return false;
		}
		update_user_meta( $user_id, self::META_EDITING, 1 );
		return true;
	}

	public static function stop_editing( $user_id ) {
		delete_user_meta( $user_id, self::META_EDITING );
	}
}
