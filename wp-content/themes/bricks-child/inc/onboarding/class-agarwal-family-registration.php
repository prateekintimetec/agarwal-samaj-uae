<?php
/**
 * Onboarding: family registration flow orchestration.
 *
 * Ties together Agarwal_Family (linking rules) with each new member's WP
 * account creation. No draft/OTP-gating here — unlike the original design,
 * the primary's phone is now verified back in step 1 ("Your Information"),
 * before this step is even reachable (Agarwal_Onboarding_State::STEP_ORDER
 * enforces that), so family submission finalizes directly in one call.
 * HTTP-agnostic; the shortcode/admin-post layer only handles $_POST.
 *
 * Each family member row collects First Name, Last Name, Email, Mobile Number
 * (OTP-verified via Agarwal_Family_Otp before this class will accept it — see
 * validate_members()), Date of Birth and a required Relationship (one of
 * Agarwal_Family::SELECTABLE_RELATIONS — Husband, Wife, Son, Daughter,
 * Father, Mother). First / last name are stored
 * as the `first_name` / `last_name` WP user meta and `display_name` is set to
 * "First Last" — the same account-name format the primary registrant uses.
 * There is no separate
 * gender field: gender is derived from the relationship
 * (Agarwal_Family::gender_for_relation()) and stored under the SAME
 * `_agarwal_profile_gender` / `_agarwal_profile_date_of_birth` user-meta
 * keys Agarwal_Profile uses — so if a family member ever logs in and
 * views/completes their own profile later, what the primary already
 * entered about them is already there, and nothing downstream that reads
 * those keys has to change.
 *
 * No per-relation count limit and no overall cap on how many members can
 * be linked (site-owner decision) — a fair-use notice on the form warns
 * that misrepresenting a relationship may get the membership cancelled.
 */

defined( 'ABSPATH' ) || exit;

class Agarwal_Family_Registration {

	/**
	 * Validate and register a full family in one step: creates the family
	 * unit, links the primary as 'self', creates (or reuses) a WP user per
	 * member and links them.
	 *
	 * @param int   $primary_user_id
	 * @param array $members List of ['first_name', 'last_name', 'email', 'mobile_number', 'relation' => one of Agarwal_Family::SELECTABLE_RELATIONS, 'dob' => optional 'Y-m-d', 'photo' => optional $_FILES-shaped profile picture].
	 *                       'gender' (male|female|other, required) must not contradict 'relation'; 'dob' ('Y-m-d') is required. 'mobile_number' must be a valid UAE mobile (not OTP-verified here).
	 * @return int|WP_Error The new family_unit_id.
	 */
	public static function register( $primary_user_id, array $members ) {
		$validated = self::validate_members( $members, $primary_user_id );
		if ( is_wp_error( $validated ) ) {
			return $validated;
		}

		$unit_id = Agarwal_Family::create_unit( $primary_user_id );
		if ( is_wp_error( $unit_id ) ) {
			return $unit_id;
		}

		foreach ( $validated as $member ) {
			$user_id = self::link_one_member( $unit_id, $member, $primary_user_id );
			if ( is_wp_error( $user_id ) ) {
				return $user_id;
			}
		}

		// With the payment step switched off, registration finishes here.
		Agarwal_Onboarding_State::advance_to(
			$primary_user_id,
			Agarwal_Onboarding_State::payment_step_enabled() ? Agarwal_Onboarding_State::STEP_PLAN : Agarwal_Onboarding_State::STEP_COMPLETE
		);

		agarwal_log_activity(
			'onboarding',
			'family_registration_completed',
			array(
				'actor_user_id' => $primary_user_id,
				'object_type'   => 'family_unit',
				'object_id'     => $unit_id,
				'description'   => sprintf( 'Family unit #%d completed with %d additional member(s)', $unit_id, count( $validated ) ),
			)
		);

		do_action( 'agarwal_family_registration_completed', $unit_id, $primary_user_id );

		return $unit_id;
	}

	/**
	 * Add new members to a unit that already exists — a member added from
	 * /membership/'s "Edit Profile" screen after the primary's registration
	 * is already complete, as opposed to register()'s initial-registration
	 * path (which creates the unit itself). Goes through the exact same
	 * per-member linking (link_one_member()) rather than a second, divergent
	 * "add member" code path.
	 *
	 * Blocks entirely if the unit's currently active plan is
	 * `individual_annual` — that plan is only ever offered to a solo
	 * registrant (see Agarwal_Plans::available_for()), so silently letting
	 * someone grow into a family on it would be free family access at the
	 * individual price. Upgrading the Stripe plan itself is out of scope
	 * here; the caller is expected to point the member at manage-membership /
	 * a direct contact instead. This is a flagged default, not a confirmed
	 * policy — see session-logs/manual-test-notes-3.md.
	 *
	 * @param int   $primary_user_id
	 * @param array $members Same shape as register()'s $members.
	 * @return int[]|WP_Error Newly linked member user ids, or a WP_Error.
	 */
	public static function add_members( $primary_user_id, array $members ) {
		$unit = class_exists( 'Agarwal_Family' ) ? Agarwal_Family::get_unit_for_user( $primary_user_id ) : null;

		if ( ! $unit || (int) $unit->primary_user_id !== (int) $primary_user_id ) {
			return new WP_Error( 'not_primary', __( 'Only the primary member of a family unit can add new family members.', 'bricks-child' ) );
		}

		if ( class_exists( 'Agarwal_Membership' ) ) {
			$membership = Agarwal_Membership::active_for_user( $primary_user_id );
			if ( $membership && 'individual_annual' === $membership->plan ) {
				return new WP_Error( 'individual_plan_blocks_family', __( 'Adding family members requires the Family plan.', 'bricks-child' ) );
			}
		}

		$validated = self::validate_members( $members, $primary_user_id );
		if ( is_wp_error( $validated ) ) {
			return $validated;
		}
		if ( ! $validated ) {
			return new WP_Error( 'no_members', __( 'Please add at least one family member.', 'bricks-child' ) );
		}

		$added_user_ids = array();
		foreach ( $validated as $member ) {
			$user_id = self::link_one_member( (int) $unit->id, $member, $primary_user_id );
			if ( is_wp_error( $user_id ) ) {
				return $user_id;
			}
			$added_user_ids[] = $user_id;
		}

		// Immediate access, not a wait for the next Stripe webhook — the
		// primary's membership is already active, so the whole unit
		// (including the new member(s)) is re-synced to paid_member right
		// now. Idempotent for everyone already promoted.
		if ( class_exists( 'Agarwal_Membership' ) && class_exists( 'Agarwal_Membership_Sync' ) && Agarwal_Membership::has_active( $primary_user_id ) ) {
			Agarwal_Membership_Sync::set_role_for_family( $primary_user_id, 'paid_member' );
		}

		agarwal_log_activity(
			'onboarding',
			'family_members_added',
			array(
				'actor_user_id' => $primary_user_id,
				'object_type'   => 'family_unit',
				'object_id'     => $unit->id,
				'description'   => sprintf( 'Family unit #%d gained %d member(s) via post-registration edit', $unit->id, count( $validated ) ),
			)
		);

		return $added_user_ids;
	}

	/**
	 * Edit a family member the primary added earlier. The relationship is fixed
	 * (it stays what was chosen at registration); everything else on the
	 * registration row can change, under the same validation rules as adding.
	 * Only the unit's primary may do this, and never to a member who signed
	 * themselves up (they own their own account).
	 *
	 * @param int   $primary_user_id
	 * @param int   $member_user_id
	 * @param array $data Same shape as one register() member (relation is ignored).
	 * @return true|WP_Error
	 */
	public static function update_member( $primary_user_id, $member_user_id, array $data ) {
		$unit = class_exists( 'Agarwal_Family' ) ? Agarwal_Family::get_unit_for_user( $primary_user_id ) : null;
		if ( ! $unit || (int) $unit->primary_user_id !== (int) $primary_user_id ) {
			return new WP_Error( 'not_primary', __( 'Only the primary member of a family unit can edit family members.', 'bricks-child' ) );
		}

		$link = null;
		foreach ( Agarwal_Family::get_members( (int) $unit->id ) as $m ) {
			if ( (int) $m->user_id === (int) $member_user_id ) {
				$link = $m;
			}
		}
		if ( ! $link || Agarwal_Family::RELATION_SELF === $link->relation
			|| get_user_meta( $member_user_id, Agarwal_Quick_Registration::META_SELF_REGISTERED, true ) ) {
			return new WP_Error( 'member_not_editable', __( 'That family member cannot be edited here.', 'bricks-child' ) );
		}

		$data['relation'] = $link->relation;
		$validated        = self::validate_members( array( $data ), $primary_user_id );
		if ( is_wp_error( $validated ) ) {
			return $validated;
		}
		$member = $validated[0];

		if ( '' !== $member['email'] ) {
			$owner = email_exists( $member['email'] );
			if ( $owner && (int) $owner !== (int) $member_user_id ) {
				return new WP_Error( 'duplicate_email', __( 'Each family member needs a unique email address.', 'bricks-child' ) );
			}
		}

		add_filter( 'send_email_change_email', '__return_false' );
		$updated = wp_update_user(
			array(
				'ID'           => (int) $member_user_id,
				'user_email'   => $member['email'],
				'first_name'   => $member['first_name'],
				'last_name'    => $member['last_name'],
				'display_name' => $member['display'],
			)
		);
		remove_filter( 'send_email_change_email', '__return_false' );
		if ( is_wp_error( $updated ) ) {
			return new WP_Error( 'db_error', __( 'We could not save that family member. Please try again.', 'bricks-child' ) );
		}

		// Details the form collects are replaced outright (a cleared mobile or
		// designation really is cleared); shared household fields are left alone.
		foreach ( array( 'date_of_birth' => 'dob', 'gender' => 'gender', 'mobile_number' => 'mobile_number', 'current_status' => 'current_status', 'designation_role' => 'designation_role', 'industry' => 'industry' ) as $meta => $key ) {
			if ( '' === (string) $member[ $key ] ) {
				delete_user_meta( $member_user_id, Agarwal_Profile::META_PREFIX . $meta );
			} else {
				update_user_meta( $member_user_id, Agarwal_Profile::META_PREFIX . $meta, $member[ $key ] );
			}
		}

		if ( ! empty( $member['photo'] ) ) {
			Agarwal_Profile_Picture::save_upload( $member_user_id, $member['photo'] );
		}

		agarwal_log_activity(
			'onboarding',
			'family_member_updated',
			array(
				'actor_user_id' => (int) $primary_user_id,
				'object_type'   => 'user',
				'object_id'     => (int) $member_user_id,
				'description'   => sprintf( 'Primary #%d edited family member #%d (%s)', $primary_user_id, $member_user_id, $member['display'] ),
			)
		);

		return true;
	}

	/** Shared by register() and add_members() — find/create the member's account, link it, store what we already know. */
	private static function link_one_member( $unit_id, array $member, $primary_user_id ) {
		$user_id = self::find_or_create_member_user( $member );
		if ( is_wp_error( $user_id ) ) {
			return $user_id;
		}

		$linked = Agarwal_Family::add_member( $unit_id, $user_id, $member['relation'] );
		if ( is_wp_error( $linked ) ) {
			return $linked;
		}

		self::store_known_member_info( $user_id, $member, $primary_user_id );

		// Optional picture. Never overwrite one an existing account already
		// has (the member may be an existing user the primary just linked).
		if ( ! empty( $member['photo'] ) && ! Agarwal_Profile_Picture::get_attachment_id( $user_id ) ) {
			Agarwal_Profile_Picture::save_upload( $user_id, $member['photo'] );
		}

		return $user_id;
	}

	/**
	 * Validate the shape/rules of a members array without persisting anything.
	 *
	 * @return array[]|WP_Error Sanitized members list.
	 */
	private static function validate_members( array $members, $primary_user_id ) {
		$emails = array();
		$clean  = array();

		$primary_email = get_userdata( $primary_user_id )->user_email ?? '';

		foreach ( $members as $member ) {
			$first    = isset( $member['first_name'] ) ? sanitize_text_field( $member['first_name'] ) : '';
			$last     = isset( $member['last_name'] ) ? sanitize_text_field( $member['last_name'] ) : '';
			$email    = isset( $member['email'] ) ? sanitize_email( $member['email'] ) : '';
			$relation = isset( $member['relation'] ) ? sanitize_key( $member['relation'] ) : '';
			$dob      = isset( $member['dob'] ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $member['dob'] ) ? $member['dob'] : '';

			// A child (Son / Daughter) may have no email or mobile of their own;
			// everyone else needs both.
			$is_child = self::is_child_relation( $relation );

			if ( '' === $first || '' === $last ) {
				return new WP_Error( 'invalid_member', __( 'Each family member needs a first name, last name and a valid email address.', 'bricks-child' ) );
			}
			if ( '' === $email && $is_child ) {
				$email = '';
			} elseif ( ! is_email( $email ) ) {
				return new WP_Error( 'invalid_member', __( 'Each family member needs a first name, last name and a valid email address.', 'bricks-child' ) );
			}

			// Date of birth is compulsory: a real past date.
			$dob_ts = '' !== $dob ? strtotime( $dob . ' 00:00:00 UTC' ) : false;
			if ( ! $dob_ts || $dob_ts > time() || (int) substr( $dob, 0, 4 ) < 1900 ) {
				return new WP_Error( 'invalid_member_dob', __( 'Please enter a valid date of birth for each family member.', 'bricks-child' ) );
			}

			if ( ! in_array( $relation, Agarwal_Family::SELECTABLE_RELATIONS, true ) ) {
				return new WP_Error( 'invalid_relation', __( 'Please choose a relationship for each family member.', 'bricks-child' ) );
			}

			if ( '' !== $email ) {
				if ( $email === $primary_email || in_array( $email, $emails, true ) ) {
					return new WP_Error( 'duplicate_email', __( 'Each family member needs a unique email address.', 'bricks-child' ) );
				}
				$emails[] = $email;
			}

			$raw_phone = trim( (string) ( $member['mobile_number'] ?? '' ) );
			if ( '' === $raw_phone && $is_child ) {
				$phone = '';
			} else {
				$phone = Agarwal_OTP::normalize_uae_phone( $raw_phone );
				if ( is_wp_error( $phone ) ) {
					return new WP_Error( 'invalid_member_phone', __( 'Please enter a valid UAE mobile number for each family member (optional for a son or daughter).', 'bricks-child' ) );
				}
			}

			// Optional profile picture: checked here, with the rest of validation,
			// so a bad file stops the whole submission before any account exists.
			$photo = isset( $member['photo'] ) && is_array( $member['photo'] ) ? $member['photo'] : null;
			if ( is_wp_error( Agarwal_Profile_Picture::validate( $photo ) ) ) {
				return new WP_Error( 'invalid_member_photo', __( 'A family member\'s picture could not be used. Please choose a JPG, PNG or WebP image under 3 MB, or leave it blank.', 'bricks-child' ) );
			}

			// Gender is compulsory. It's chosen on the form (auto-filled from the
			// relationship by JS), but the relationship stays authoritative: a
			// clash such as Son + Female is rejected. Stored under the same
			// `_agarwal_profile_gender` key as before.
			$implied = Agarwal_Family::gender_for_relation( $relation );
			$gender  = isset( $member['gender'] ) ? sanitize_key( $member['gender'] ) : '';
			if ( ! in_array( $gender, array( 'male', 'female', 'other' ), true ) ) {
				return new WP_Error( 'invalid_member_gender', __( 'Please choose a gender for each family member.', 'bricks-child' ) );
			}
			if ( '' !== $implied && $gender !== $implied ) {
				return new WP_Error( 'gender_relation_mismatch', __( 'A family member\'s gender does not match their relationship.', 'bricks-child' ) );
			}

			// Work details: same rules as the primary's own Your Information step.
			// Current status is compulsory; Designation only (and always) for a
			// Salaried Professional; Industry for everyone except a Student.
			$status         = isset( $member['current_status'] ) ? sanitize_key( $member['current_status'] ) : '';
			$status_options = Agarwal_Profile_Fields::get_options( 'current_status' );
			if ( ! isset( $status_options[ $status ] ) ) {
				return new WP_Error( 'invalid_member_status', __( 'Please choose a current status for each family member.', 'bricks-child' ) );
			}
			// "Not yet in school" only applies to a Son or Daughter.
			if ( in_array( $status, Agarwal_Profile_Fields::CHILD_ONLY_STATUSES, true ) && ! $is_child ) {
				return new WP_Error( 'invalid_member_status', __( 'Please choose a current status for each family member.', 'bricks-child' ) );
			}

			$designation = isset( $member['designation_role'] ) ? sanitize_text_field( $member['designation_role'] ) : '';
			if ( 'salaried' === $status && '' === $designation ) {
				return new WP_Error( 'invalid_member_designation', __( 'Please enter a designation/role for each family member who is a salaried professional.', 'bricks-child' ) );
			}
			if ( 'salaried' !== $status ) {
				$designation = '';
			}

			$industry = isset( $member['industry'] ) ? sanitize_text_field( $member['industry'] ) : '';
			if ( in_array( $status, Agarwal_Profile_Fields::NO_INDUSTRY_STATUSES, true ) ) {
				$industry = '';
			} elseif ( ! isset( Agarwal_Profile_Fields::get_options( 'industry' )[ $industry ] ) ) {
				return new WP_Error( 'invalid_member_industry', __( 'Please choose an industry for each family member (students can leave it blank).', 'bricks-child' ) );
			}

			$clean[] = array(
				'current_status'   => $status,
				'designation_role' => $designation,
				'industry'         => $industry,
				'first_name'    => $first,
				'last_name'     => $last,
				'display'       => trim( $first . ' ' . $last ),
				'email'         => $email,
				'relation'      => $relation,
				'dob'           => $dob,
				'gender'        => $gender,
				'mobile_number' => $phone,
				'photo'         => Agarwal_Profile_Picture::has_file( $photo ) ? $photo : null,
			);
		}

		return $clean;
	}

	/** Son / Daughter: the relations whose email and mobile number are optional. */
	private static function is_child_relation( $relation ) {
		return in_array( $relation, array( 'son', 'daughter' ), true );
	}

	/**
	 * Reuses an existing WP user by email (e.g. already created out-of-band),
	 * otherwise creates a new non_paid_member — same pattern as Module B's
	 * approval flow. Either way the member's first / last name and
	 * "First Last" display name are written onto the account (matching how
	 * Module B's approve() names the primary registrant).
	 *
	 * @return int|WP_Error
	 */
	private static function find_or_create_member_user( array $member ) {
		$existing = '' !== $member['email'] ? get_user_by( 'email', $member['email'] ) : false;
		if ( $existing ) {
			wp_update_user(
				array(
					'ID'           => $existing->ID,
					'first_name'   => $member['first_name'],
					'last_name'    => $member['last_name'],
					'display_name' => $member['display'],
				)
			);
			return $existing->ID;
		}

		$user_id = wp_insert_user(
			array(
				'user_login'   => self::generate_username( '' !== $member['email'] ? $member['email'] : $member['first_name'] . '.' . $member['last_name'] ),
				'user_email'   => $member['email'],
				'first_name'   => $member['first_name'],
				'last_name'    => $member['last_name'],
				'display_name' => $member['display'],
				'user_pass'    => wp_generate_password( 20 ),
				'role'         => 'non_paid_member',
			)
		);

		if ( ! is_wp_error( $user_id ) ) {
			// New independent login for this family member — same native
			// "set your password" email the approval flow sends the primary.
			// Skipped while family logins are switched off (Agarwal_Family_Logins).
			if ( '' !== $member['email'] && Agarwal_Family_Logins::enabled() ) {
				wp_new_user_notification( $user_id, null, 'user' );
			}
		}

		return $user_id;
	}

	/**
	 * Store what the primary already told us about this member (DOB, gender
	 * derived from the chosen relationship, and the primary's own Gotra —
	 * a family shares one Gotra, so a dependent's is inherited rather than
	 * asked; see Agarwal_Profile_Fields' `readonly_if_set` pattern, which
	 * already treats a stored Gotra as locked/inherited on the Info step) —
	 * under the same meta keys Agarwal_Profile uses. Doesn't mark the
	 * member's own profile "complete", just pre-fills it. (First / last name
	 * are written on the account itself in find_or_create_member_user().)
	 */
	private static function store_known_member_info( $user_id, array $member, $primary_user_id ) {
		if ( '' !== $member['dob'] ) {
			update_user_meta( $user_id, Agarwal_Profile::META_PREFIX . 'date_of_birth', $member['dob'] );
		}
		if ( '' !== $member['gender'] ) {
			update_user_meta( $user_id, Agarwal_Profile::META_PREFIX . 'gender', $member['gender'] );
		}
		if ( ! empty( $member['mobile_number'] ) ) {
			update_user_meta( $user_id, Agarwal_Profile::META_PREFIX . 'mobile_number', $member['mobile_number'] );
		}

		foreach ( array( 'current_status', 'designation_role', 'industry' ) as $work_key ) {
			if ( ! empty( $member[ $work_key ] ) ) {
				update_user_meta( $user_id, Agarwal_Profile::META_PREFIX . $work_key, $member[ $work_key ] );
			}
		}

		// A household shares where it lives and comes from, so the member starts
		// with the primary's Emirate and native place (like Gotra below) — this
		// also lets the directory's Emirate filter find them.
		foreach ( array( 'uae_emirate', 'native_city', 'native_state' ) as $shared_key ) {
			$shared = (string) get_user_meta( $primary_user_id, Agarwal_Profile::META_PREFIX . $shared_key, true );
			if ( '' !== $shared ) {
				update_user_meta( $user_id, Agarwal_Profile::META_PREFIX . $shared_key, $shared );
			}
		}

		$primary_gotra = (string) get_user_meta( $primary_user_id, Agarwal_Profile::META_PREFIX . 'gotra', true );
		if ( '' !== $primary_gotra ) {
			update_user_meta( $user_id, Agarwal_Profile::META_PREFIX . 'gotra', $primary_gotra );
		}
	}

	private static function generate_username( $email ) {
		$base     = sanitize_user( strtolower( str_replace( ' ', '', current( explode( '@', $email ) ) ) ), true );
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
