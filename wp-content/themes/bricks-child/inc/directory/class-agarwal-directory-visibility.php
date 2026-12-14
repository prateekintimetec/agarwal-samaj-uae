<?php
/**
 * Directory: the role-based field-visibility projection matrix (Module G).
 *
 * READ-ONLY module. Owns nothing in the database.
 *
 * ---------------------------------------------------------------------------
 * ⚠️  DERIVED GUESS — NOT SPECIFIED IN THIS REPO. FLAG FOR BRD CONFIRMATION.
 * ---------------------------------------------------------------------------
 * The build plan (Section 1 Module 6 "Member Directory, Role-Based Visibility"
 * and Section 2 "field-visibility gating enforced server-side") requires a
 * role-keyed projection but does NOT enumerate which viewer role may see which
 * field — the BRD that would is not present in this repository. Module F hit
 * the same gap with its filter-field list and handled it the same way: choose
 * a sensible, conservative default, put it in ONE dedicated class, document it,
 * and flag it in the session log for the user to confirm against the real BRD.
 *
 * The chosen default (see MATRIX below and session-logs/directory.md):
 *
 *   field group        | logged-out | non_paid | paid | administrator
 *   -------------------------------------------------------------------
 *   name               |     ✓      |    ✓     |  ✓   |      ✓
 *   gotra              |     ✓      |    ✓     |  ✓   |      ✓
 *   emirate            |     –      |    ✓     |  ✓   |      ✓
 *   native_place       |     –      |    ✓     |  ✓   |      ✓   (city + state in India)
 *   current_status     |     –      |    ✓     |  ✓   |      ✓   (occupation bucket)
 *   profession         |     –      |    –     |  ✓   |      ✓   (designation + company)
 *   linkedin           |     –      |    –     |  ✓   |      ✓
 *   contact            |     –      |    –     |  ✓   |      ✓   (email)
 *   family             |     –      |    –     |  ✓   |      ✓   (member names + relations)
 *   age                |     –      |    –     |  ✓   |      ✓   (year count, derived from DOB)
 *   private            |     –      |    –     |  –   |      ✓   (blood group, address, visa,
 *                                                                 emergency contact, DOB, …)
 *
 * Rationale for the default: the directory is a member benefit, so the
 * community-useful "who is in our network + how do I reach them" fields
 * (profession, LinkedIn, contact, family links) are reserved for paying
 * members; a logged-out visitor gets only a name + gotra roll-call; the
 * genuinely sensitive identity/health/contact-of-record fields are
 * administrator-only. If the BRD says otherwise, THIS FILE plus
 * Agarwal_Directory_Data::project_row() are the only things that change —
 * no schema, no other module.
 * ---------------------------------------------------------------------------
 *
 * The projection is applied SERVER-SIDE in Agarwal_Directory_Data, before any
 * value leaves the data layer — a hidden field is never placed in the listing
 * array, the single-profile array, or the search-match set, so it cannot leak
 * through the listing, a profile view, search results, or (there are none, by
 * design) an AJAX/REST response.
 */

defined( 'ABSPATH' ) || exit;

class Agarwal_Directory_Visibility {

	const ROLE_LOGGED_OUT = 'logged_out';
	const ROLE_NON_PAID   = 'non_paid_member';
	const ROLE_PAID       = 'paid_member';
	const ROLE_ADMIN      = 'administrator';

	/** All field-group tokens the directory can project, widest-first. */
	const FIELDS = array(
		'name',
		'gotra',
		'emirate',
		'native_place',
		'current_status',
		'profession',
		'linkedin',
		'contact',
		'family',
		'age',
		'hobbies',
		'private',
	);

	/**
	 * viewer role => the field-group tokens that role may see.
	 * DERIVED GUESS — see the file docblock.
	 */
	const MATRIX = array(
		self::ROLE_LOGGED_OUT => array( 'name', 'gotra' ),
		self::ROLE_NON_PAID   => array( 'name', 'gotra', 'emirate', 'native_place', 'current_status' ),
		self::ROLE_PAID       => array( 'name', 'gotra', 'emirate', 'native_place', 'current_status', 'profession', 'linkedin', 'contact', 'family', 'age', 'hobbies' ),
		self::ROLE_ADMIN      => self::FIELDS,
	);

	/**
	 * The searchable subset per role. Search only ever matches on a field the
	 * viewer is allowed to SEE — so a `non_paid_member` (or logged-out visitor)
	 * searching for a phone number, company, or LinkedIn URL gets exactly the
	 * same "no results" they would get searching for a random string: a hidden
	 * field can never be confirmed present/absent via a match/no-match.
	 *
	 * `family`, `age` and `private` are deliberately not free-text-searchable
	 * for anyone (age is a number; family is a relation graph; private fields
	 * would let an admin needle-in-haystack a passport number, which the
	 * directory is not for — the Reports module is).
	 */
	const SEARCHABLE = array( 'name', 'gotra', 'emirate', 'native_place', 'current_status', 'profession', 'linkedin', 'contact' );

	/**
	 * Resolve the current viewer (or an explicit user id) to one of the four
	 * matrix roles.
	 *
	 * Precedence: not-logged-in → administrator (`manage_options`, covers the
	 * native Administrator role) → paid (the `paid_member` role OR a live
	 * membership, so an admin-demoted edge case still resolves sanely) →
	 * non_paid (anyone else who is logged in, including `non_paid_member`,
	 * `subscriber`, an editor, …).
	 *
	 * @param int|null $user_id Defaults to the current user.
	 */
	public static function role_for_viewer( $user_id = null ) {
		if ( null === $user_id ) {
			if ( ! is_user_logged_in() ) {
				return self::ROLE_LOGGED_OUT;
			}
			$user_id = get_current_user_id();
		}

		$user_id = (int) $user_id;
		if ( $user_id <= 0 ) {
			return self::ROLE_LOGGED_OUT;
		}

		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return self::ROLE_LOGGED_OUT;
		}

		if ( user_can( $user, 'manage_options' ) ) {
			return self::ROLE_ADMIN;
		}

		if ( in_array( 'paid_member', (array) $user->roles, true ) ) {
			return self::ROLE_PAID;
		}

		if ( class_exists( 'Agarwal_Membership' ) && Agarwal_Membership::has_active( $user_id ) ) {
			return self::ROLE_PAID;
		}

		return self::ROLE_NON_PAID;
	}

	/**
	 * @param string $role One of the ROLE_* tokens (unknown → logged-out).
	 * @return string[] Field-group tokens visible to that role.
	 */
	public static function visible_fields( $role ) {
		return self::MATRIX[ $role ] ?? self::MATRIX[ self::ROLE_LOGGED_OUT ];
	}

	/**
	 * @return string[] Field-group tokens this role may search on.
	 */
	public static function searchable_fields( $role ) {
		return array_values( array_intersect( self::SEARCHABLE, self::visible_fields( $role ) ) );
	}

	/**
	 * @return bool Whether $role may see the given field-group token.
	 */
	public static function can_see( $role, $field ) {
		return in_array( $field, self::visible_fields( $role ), true );
	}

	/**
	 * Human-readable labels for the field groups (for the "what you can see"
	 * hint the shortcode shows non-paid/logged-out viewers, and for tests).
	 *
	 * @return array<string,string>
	 */
	public static function field_labels() {
		return array(
			'name'           => __( 'Name', 'bricks-child' ),
			'gotra'          => __( 'Gotra', 'bricks-child' ),
			'emirate'        => __( 'Emirate of residence', 'bricks-child' ),
			'native_place'   => __( 'Native city & state', 'bricks-child' ),
			'current_status' => __( 'Current status', 'bricks-child' ),
			'profession'     => __( 'Profession (role & company)', 'bricks-child' ),
			'linkedin'       => __( 'LinkedIn', 'bricks-child' ),
			'contact'        => __( 'Contact details', 'bricks-child' ),
			'family'         => __( 'Family members', 'bricks-child' ),
			'age'            => __( 'Age', 'bricks-child' ),
			'hobbies'        => __( 'Hobbies / interests', 'bricks-child' ),
			'private'        => __( 'Private details (ID, address, emergency contact…)', 'bricks-child' ),
		);
	}
}
