<?php
/**
 * Directory: read-only data assembly + SERVER-SIDE field-visibility projection
 * for the member directory ([agarwal_directory]).  (Module G)
 *
 * READ-ONLY. Owns no database tables. Reads:
 *   - wp_agarwal_memberships   (via a latest-row-per-user subquery — the set of
 *                                directory-eligible people IS the set of
 *                                primary / solo payers with a live membership)
 *   - wp_agarwal_family_units / _members  (household resolution + relational view)
 *   - `_agarwal_profile_*` user meta       (the projected profile fields)
 * Nothing here writes anywhere, and there is deliberately NO AJAX/REST surface
 * — this class is the single path member data can travel, so the projection
 * applied here is the whole enforcement story (build plan Section 2).
 *
 * ---------------------------------------------------------------------------
 * WHO APPEARS  (DERIVED GUESS — flag for BRD confirmation, see session log)
 * ---------------------------------------------------------------------------
 * Primary members only — the build plan Section 2 is explicit: "Only the
 * primary member is surfaced in directory listings, per spec." A family
 * member (spouse/child, a non-`self` row) is NEVER a listing entry; they
 * appear only inside their primary's relational family view — but (see
 * family-member-profiles Section 3) they DO get their own reachable
 * `?member=<id>` single-profile view, gated the same way a primary's is
 * (their household's membership must be active), just resolved through
 * their family unit instead of a membership row of their own. See
 * profile() / eligible_dependent_row().
 *
 * Of the primaries, only those whose membership resolves to ACTIVE (status
 * `active` / `trialing` on their single membership row) are listed. A primary
 * who was approved but never paid, or whose subscription lapsed/cancelled,
 * does NOT appear. Rationale: it is a directory of the *active member
 * community*. If the BRD wants every approved member listed (with a status
 * badge), change self::eligible_people_sql() — no schema, no other module.
 * ---------------------------------------------------------------------------
 *
 * The projection (Agarwal_Directory_Visibility::MATRIX) is applied in
 * project_row() BEFORE any value leaves this class. A field group the viewer's
 * role may not see is never placed in the returned array at all — not in the
 * listing, not in a single-profile view, and not in the search-match set
 * (search only ranges over Agarwal_Directory_Visibility::searchable_fields()).
 */

defined( 'ABSPATH' ) || exit;

class Agarwal_Directory_Data {

	const ACTIVE_STATUSES  = array( 'active', 'trialing' );
	const DEFAULT_PER_PAGE = 24;
	const MAX_PER_PAGE     = 100;

	/**
	 * Profile meta keys the directory reads (all `_agarwal_profile_*`).
	 * Name is deliberately absent — it comes from the WP account
	 * (Agarwal_Profile::account_full_name()), never from profile meta.
	 */
	const META = array(
		'gotra'          => '_agarwal_profile_gotra',
		'emirate'        => '_agarwal_profile_uae_emirate',
		'native_city'    => '_agarwal_profile_native_city',
		'native_state'   => '_agarwal_profile_native_state',
		'current_status' => '_agarwal_profile_current_status',
		'designation'    => '_agarwal_profile_designation_role',
		'industry'       => '_agarwal_profile_industry',
		'company'        => '_agarwal_profile_company_name',
		'linkedin'       => '_agarwal_profile_linkedin_url',
		'dob'            => '_agarwal_profile_date_of_birth',
	);

	// -----------------------------------------------------------------
	//  Public API
	// -----------------------------------------------------------------

	/**
	 * A paginated, per-viewer-projected directory listing.
	 *
	 * @param array    $opts    { search:string, gotra:string, emirate:string,
	 *                            page:int, per_page:int }
	 * @param int|null $viewer_id Defaults to the current user.
	 * @return array {
	 *     role         : string  matrix role the projection used
	 *     entries      : array[] each already projected to the role's fields
	 *     total        : int
	 *     page         : int
	 *     per_page     : int
	 *     pages        : int
	 *     visible_fields   : string[]
	 *     searchable_fields: string[]
	 *     search       : string  (echoed back, sanitised)
	 *     gotra        : string
	 *     emirate      : string
	 * }
	 */
	public static function listing( array $opts = array(), $viewer_id = null ) {
		global $wpdb;

		$role       = Agarwal_Directory_Visibility::role_for_viewer( $viewer_id );
		$searchable = Agarwal_Directory_Visibility::searchable_fields( $role );

		$search   = isset( $opts['search'] ) ? sanitize_text_field( (string) $opts['search'] ) : '';
		$gotra    = isset( $opts['gotra'] ) ? sanitize_text_field( (string) $opts['gotra'] ) : '';
		$emirate  = isset( $opts['emirate'] ) ? sanitize_text_field( (string) $opts['emirate'] ) : '';
		$industry = isset( $opts['industry'] ) ? sanitize_text_field( (string) $opts['industry'] ) : '';
		$page     = max( 1, (int) ( $opts['page'] ?? 1 ) );
		$per_page = (int) ( $opts['per_page'] ?? self::DEFAULT_PER_PAGE );
		$per_page = ( $per_page > 0 && $per_page <= self::MAX_PER_PAGE ) ? $per_page : self::DEFAULT_PER_PAGE;

		// A filter on a field this role may not see is SILENTLY DROPPED, so the
		// result set is byte-identical with or without the param — a hidden
		// field's value can't be probed through a filter any more than a search.
		if ( ! Agarwal_Directory_Visibility::can_see( $role, 'gotra' ) ) {
			$gotra = '';
		}
		if ( ! Agarwal_Directory_Visibility::can_see( $role, 'emirate' ) ) {
			$emirate = '';
		}
		// Industry travels with the "profession" field group (role & company).
		if ( ! Agarwal_Directory_Visibility::can_see( $role, 'profession' ) ) {
			$industry = '';
		}

		list( $where_sql, $params ) = self::build_where( $search, $searchable, $gotra, $emirate, $industry );

		$from = self::from_sql();

		// The default archive lists PRIMARY members only. As soon as anyone
		// searches or filters, matching family members (spouse / children /
		// parents of an eligible household) are included too, each judged on
		// their own details.
		$filtering = ( '' !== $search || '' !== $gotra || '' !== $emirate || '' !== $industry );

		$cols = "{$wpdb->users}.ID AS user_id,
			{$wpdb->users}.display_name,
			{$wpdb->users}.user_email,
			{$wpdb->users}.user_registered,
			fu.id AS family_unit_id,
			COALESCE(fsize.cnt, 1) AS family_size,
			m.plan AS plan,
			m.status AS membership_status";

		$union      = "SELECT {$cols}, 0 AS is_dependent {$from} WHERE {$where_sql}";
		$all_params = $params;

		if ( $filtering ) {
			list( $dep_where_sql, $dep_params ) = self::build_where( $search, $searchable, $gotra, $emirate, $industry );
			$relation_self = class_exists( 'Agarwal_Family' ) ? Agarwal_Family::RELATION_SELF : 'self';
			$union         = "( {$union} ) UNION ALL ( SELECT {$cols}, 1 AS is_dependent " . self::dependent_from_sql() . " WHERE {$dep_where_sql} AND dm.relation <> %s )";
			$all_params    = array_merge( $params, $dep_params, array( $relation_self ) );
		}

		$total = (int) $wpdb->get_var(
			self::maybe_prepare( "SELECT COUNT(*) FROM ( {$union} ) listing_rows", $all_params )
		);

		$offset      = ( $page - 1 ) * $per_page;
		$list_params = array_merge( $all_params, array( $per_page, $offset ) );
		$rows        = $wpdb->get_results(
			self::maybe_prepare(
				"SELECT * FROM ( {$union} ) listing_rows
				ORDER BY display_name ASC, user_id ASC
				LIMIT %d OFFSET %d",
				$list_params
			),
			ARRAY_A
		);

		$entries = array();
		foreach ( (array) $rows as $r ) {
			$entry                 = self::project_row( self::raw_row( (int) $r['user_id'], $r ), $role, false );
			$entry['is_dependent'] = ! empty( $r['is_dependent'] );
			$entries[]             = $entry;
		}

		return array(
			'role'             => $role,
			'entries'          => $entries,
			'total'            => $total,
			'page'             => $page,
			'per_page'         => $per_page,
			'pages'            => $per_page > 0 ? (int) ceil( $total / $per_page ) : 1,
			'visible_fields'   => Agarwal_Directory_Visibility::visible_fields( $role ),
			'searchable_fields' => $searchable,
			'search'           => $search,
			'gotra'            => $gotra,
			'emirate'          => $emirate,
			'industry'         => $industry,
			'includes_family'  => $filtering,
		);
	}

	/**
	 * One member's directory profile, projected for the viewer — a PRIMARY
	 * (unchanged) or, now, a non-primary family member. A dependent is never
	 * a listing entry (the listing stays primaries-only, per the build plan),
	 * but they get their own reachable `?member=<id>` profile view once
	 * their family unit's membership is active — the SAME eligibility gate
	 * a primary is held to, just resolved through their family unit instead
	 * of a membership row of their own (they have none).
	 *
	 * Returns WP_Error('not_in_directory') for ANY id that isn't a
	 * currently-eligible primary or dependent — a lapsed member, a dependent
	 * of an inactive household, a plain WP user, or a non-existent id all get
	 * the SAME error, so the single-profile path can't be used to enumerate
	 * accounts or probe membership state.
	 *
	 * @param int      $member_id A primary's OR a non-primary family member's user id.
	 * @param int|null $viewer_id Defaults to the current user.
	 * @return array|WP_Error
	 */
	public static function profile( $member_id, $viewer_id = null ) {
		$member_id = (int) $member_id;
		$role      = Agarwal_Directory_Visibility::role_for_viewer( $viewer_id );

		$row = self::eligible_primary_row( $member_id );
		if ( ! $row ) {
			$row = self::eligible_dependent_row( $member_id );
		}

		if ( ! $row ) {
			return new WP_Error( 'not_in_directory', __( 'That member is not listed in the directory.', 'bricks-child' ) );
		}

		return self::project_row( self::raw_row( $member_id, $row ), $role, true );
	}

	/** The base listing row for a currently-eligible PRIMARY, or null. Shared by listing()/profile(). */
	private static function eligible_primary_row( $user_id ) {
		global $wpdb;

		$from = self::from_sql();
		list( $where_sql, $params ) = self::build_where( '', array(), '', '' );
		$params[] = $user_id;

		$row = $wpdb->get_row(
			self::maybe_prepare(
				"SELECT {$wpdb->users}.ID AS user_id,
					{$wpdb->users}.display_name,
					{$wpdb->users}.user_email,
					{$wpdb->users}.user_registered,
					fu.id AS family_unit_id,
					COALESCE(fsize.cnt, 1) AS family_size,
					m.plan AS plan,
					m.status AS membership_status
				{$from}
				WHERE {$where_sql} AND {$wpdb->users}.ID = %d
				LIMIT 1",
				$params
			),
			ARRAY_A
		);

		return $row ?: null;
	}

	/**
	 * The base row for a NON-primary family member, built from the PRIMARY's
	 * own eligibility (their account/profile meta is read separately in
	 * raw_row(), keyed by their own id — same as a primary). Null if the
	 * user isn't a non-primary member of any unit, or their household isn't
	 * currently eligible.
	 */
	private static function eligible_dependent_row( $user_id ) {
		if ( ! class_exists( 'Agarwal_Family' ) ) {
			return null;
		}

		$unit = Agarwal_Family::get_unit_for_user( $user_id );
		if ( ! $unit || (int) $unit->primary_user_id === $user_id ) {
			return null; // not in a family unit, or actually the primary (already handled)
		}

		$primary_row = self::eligible_primary_row( (int) $unit->primary_user_id );
		if ( ! $primary_row ) {
			return null; // the household isn't currently eligible
		}

		$dependent = get_userdata( $user_id );
		if ( ! $dependent ) {
			return null;
		}

		return array(
			'display_name'      => $dependent->display_name,
			'user_email'        => $dependent->user_email,
			'user_registered'   => $dependent->user_registered,
			'family_unit_id'    => $primary_row['family_unit_id'],
			'family_size'       => $primary_row['family_size'],
			'plan'              => $primary_row['plan'],
			'membership_status' => $primary_row['membership_status'],
		);
	}

	/**
	 * The field-group tokens a role may see / search — thin pass-throughs so
	 * the shortcode never has to touch the visibility class directly.
	 */
	public static function visible_fields_for_viewer( $viewer_id = null ) {
		return Agarwal_Directory_Visibility::visible_fields( Agarwal_Directory_Visibility::role_for_viewer( $viewer_id ) );
	}

	// -----------------------------------------------------------------
	//  Raw assembly (private — never returned un-projected)
	// -----------------------------------------------------------------

	/**
	 * Pull every field the directory could conceivably show for one member.
	 * NOT role-filtered — project_row() does that. Kept private so nothing can
	 * obtain an un-projected row.
	 *
	 * @param int   $user_id
	 * @param array $base  the JOINed row from listing()/profile() (display_name,
	 *                      family_unit_id, family_size, plan, membership_status…)
	 */
	private static function raw_row( $user_id, array $base ) {
		$m = self::META;

		$get = static function ( $key ) use ( $user_id, $m ) {
			return isset( $m[ $key ] ) ? (string) get_user_meta( $user_id, $m[ $key ], true ) : '';
		};

		// The registrant's real account name, not a separately re-typed value
		// — this used to read `_agarwal_profile_full_name_emirates_id`, which
		// could silently drift from the account and show what looked like a
		// different person across surfaces. See Agarwal_Profile::account_full_name().
		$name = class_exists( 'Agarwal_Profile' ) ? Agarwal_Profile::account_full_name( $user_id ) : '';
		if ( '' === $name ) {
			$name = (string) ( $base['display_name'] ?? '' );
		}

		$city  = $get( 'native_city' );
		$state = $get( 'native_state' );

		$occ_labels = class_exists( 'Agarwal_Profile_Fields' )
			? Agarwal_Profile_Fields::get_options( 'current_status' )
			: array();
		$occ_key = $get( 'current_status' );

		$unit_id = isset( $base['family_unit_id'] ) ? (int) $base['family_unit_id'] : 0;

		return array(
			'user_id'        => (int) $user_id,
			'name'           => $name,
			'gotra'          => $get( 'gotra' ),
			'emirate'        => $get( 'emirate' ),
			'native_city'    => $city,
			'native_state'   => $state,
			'native_place'   => trim( implode( ', ', array_filter( array( $city, $state ) ) ) ),
			'current_status' => isset( $occ_labels[ $occ_key ] ) ? $occ_labels[ $occ_key ] : $occ_key,
			'designation'    => $get( 'designation' ),
			'company'        => $get( 'company' ),
			'industry'       => $get( 'industry' ),
			'linkedin'       => $get( 'linkedin' ),
			'email'          => (string) ( $base['user_email'] ?? '' ),
			'dob'            => $get( 'dob' ),
			'age'            => self::age_from_dob( $get( 'dob' ) ),
			'family_unit_id' => $unit_id,
			'family_size'    => isset( $base['family_size'] ) ? (int) $base['family_size'] : 1,
			'plan'           => (string) ( $base['plan'] ?? '' ),
			'member_since'   => self::clean_date( substr( (string) ( $base['user_registered'] ?? '' ), 0, 10 ) ),
			'hobbies'        => (string) get_user_meta( $user_id, '_agarwal_profile_hobbies', true ),
			'private'        => self::private_fields( $user_id ),
			// For the single-profile view only (see project_row()) — a non-primary
			// family member isn't required to fill in their own profile to get
			// directory access, so their fields can genuinely all be empty; the
			// shortcode shows a placeholder note instead of a blank-looking page.
			'profile_incomplete' => class_exists( 'Agarwal_Profile' ) ? ! Agarwal_Profile::is_complete( $user_id ) : false,
		);
	}

	/** The administrator-only "private" bundle. */
	private static function private_fields( $user_id ) {
		$keys = array(
			'gender'                   => __( 'Gender', 'bricks-child' ),
			'blood_group'              => __( 'Blood group', 'bricks-child' ),
			'marital_status'           => __( 'Marital status', 'bricks-child' ),
			'uae_address'              => __( 'UAE address', 'bricks-child' ),
			'uae_visa_status'          => __( 'UAE visa status', 'bricks-child' ),
			'alternate_contact'        => __( 'Alternate contact', 'bricks-child' ),
			'emergency_contact_name'   => __( 'Emergency contact name', 'bricks-child' ),
			'emergency_contact_number' => __( 'Emergency contact number', 'bricks-child' ),
			'date_of_birth'            => __( 'Date of birth', 'bricks-child' ),
		);

		$out = array();
		foreach ( $keys as $key => $label ) {
			$value = (string) get_user_meta( $user_id, '_agarwal_profile_' . $key, true );
			if ( '' === $value ) {
				continue;
			}
			if ( class_exists( 'Agarwal_Profile_Fields' ) ) {
				$opts = Agarwal_Profile_Fields::get_options( $key );
				if ( isset( $opts[ $value ] ) ) {
					$value = $opts[ $value ];
				}
			}
			$out[] = array( 'key' => $key, 'label' => $label, 'value' => $value );
		}
		return $out;
	}

	// -----------------------------------------------------------------
	//  Projection — the enforcement point
	// -----------------------------------------------------------------

	/**
	 * Reduce a raw row to exactly the field groups the role may see.
	 *
	 * @param array  $raw       from raw_row()
	 * @param string $role      matrix role
	 * @param bool   $full      true for the single-profile view (adds the full
	 *                          relational family member list); false for a
	 *                          listing entry (family is a size only)
	 * @return array
	 */
	private static function project_row( array $raw, $role, $full ) {
		$can = static function ( $field ) use ( $role ) {
			return Agarwal_Directory_Visibility::can_see( $role, $field );
		};

		// `name` is in every role's matrix, but guard anyway.
		$out = array(
			'user_id' => $raw['user_id'],
			'name'    => $can( 'name' ) ? $raw['name'] : '',
		);

		if ( $full ) {
			// Not gated by role — this is UI messaging ("nothing filled in
			// yet"), not a data field, and every role that can reach a
			// single-profile view is already seeing the (empty) name/fields.
			$out['profile_incomplete'] = $raw['profile_incomplete'];
		}

		// Profile picture: single-profile view only (never the listing cards),
		// shown to anyone who can already see the member's name.
		if ( $full && $can( 'name' ) && class_exists( 'Agarwal_Profile_Picture' ) ) {
			$picture_id = Agarwal_Profile_Picture::get_attachment_id( $raw['user_id'] );
			$out['picture_url'] = $picture_id ? (string) wp_get_attachment_image_url( $picture_id, 'medium' ) : '';
		}

		if ( $can( 'gotra' ) ) {
			$out['gotra'] = $raw['gotra'];
		}
		if ( $can( 'emirate' ) ) {
			$out['emirate'] = $raw['emirate'];
		}
		if ( $can( 'native_place' ) ) {
			$out['native_place'] = $raw['native_place'];
			$out['native_city']  = $raw['native_city'];
			$out['native_state'] = $raw['native_state'];
		}
		if ( $can( 'current_status' ) ) {
			$out['current_status'] = $raw['current_status'];
		}
		if ( $can( 'profession' ) ) {
			$out['designation'] = $raw['designation'];
			$out['company']     = $raw['company'];
			$out['industry']    = $raw['industry'];
		}
		if ( $can( 'linkedin' ) ) {
			$out['linkedin'] = $raw['linkedin'];
		}
		if ( $can( 'contact' ) ) {
			$out['email'] = $raw['email'];
		}
		if ( $can( 'age' ) ) {
			$out['age'] = $raw['age'];
		}
		if ( $can( 'hobbies' ) ) {
			$out['hobbies'] = $raw['hobbies'];
		}
		if ( $can( 'family' ) ) {
			$out['family'] = self::family_projection( $raw['family_unit_id'], $raw['family_size'], $full, $raw['user_id'] );
		}
		if ( $can( 'private' ) ) {
			$out['private']      = $raw['private'];
			$out['member_since'] = $raw['member_since'];
			$out['plan']         = $raw['plan'];
			$out['dob']          = $raw['dob'];
		}

		return $out;
	}

	/**
	 * The relational family view — REUSES Module D's standalone assembler
	 * (Agarwal_Dashboard_Data::assemble_family_view()), which Module D left
	 * "standalone + unit-id-keyed for the future Directory module to reuse".
	 * We call it read-only; we never modify it.
	 *
	 * Listing entries get a size only ("Family of 4"); the single-profile view
	 * gets the full member list (names + relation labels) — the "connected in
	 * some form" requirement the site owner asked for, each one linkable to
	 * their own `?member=<id>` profile (`user_id` included) — and, per the
	 * viewpoint-relative kinship model (Section 5), computed relative to
	 * whichever profile ($subject_user_id) is actually being shown, not
	 * always the primary.
	 */
	private static function family_projection( $unit_id, $size, $full, $subject_user_id = 0 ) {
		$unit_id = (int) $unit_id;

		if ( ! $unit_id ) {
			return array( 'in_family' => false, 'size' => 1, 'members' => array() );
		}

		$out = array( 'in_family' => true, 'size' => (int) $size, 'members' => array() );

		if ( $full && class_exists( 'Agarwal_Dashboard_Data' ) ) {
			$view = Agarwal_Dashboard_Data::assemble_family_view( $unit_id, 0, $subject_user_id ?: null );
			foreach ( $view['members'] as $m ) {
				$out['members'][] = array(
					'user_id'        => $m['user_id'],
					'name'           => $m['name'],
					'relation_label' => $m['relation_label'],
					'is_self'        => $m['is_self'],
				);
			}
			$out['size'] = count( $out['members'] ) ?: $out['size'];
		}

		return $out;
	}

	// -----------------------------------------------------------------
	//  SQL building
	// -----------------------------------------------------------------

	/**
	 * The FROM + JOINs shared by listing() and profile(). The eligible-people
	 * set is "latest membership row per user is active/trialing".
	 */
	private static function from_sql() {
		global $wpdb;

		$memb = $wpdb->prefix . 'agarwal_memberships';
		$fm   = $wpdb->prefix . 'agarwal_family_members';
		$fu   = $wpdb->prefix . 'agarwal_family_units';

		return "FROM {$memb} m
			INNER JOIN {$wpdb->users} ON {$wpdb->users}.ID = m.user_id
			LEFT JOIN {$fu} fu ON fu.primary_user_id = m.user_id
			LEFT JOIN ( SELECT family_unit_id, COUNT(*) AS cnt FROM {$fm} GROUP BY family_unit_id ) fsize
				ON fsize.family_unit_id = fu.id";
	}

	/**
	 * WHERE fragment (without leading WHERE) + flat params.
	 *
	 * @param string   $search      raw search term ('' = none)
	 * @param string[] $searchable  field-group tokens the role may search
	 * @param string   $gotra       exact-match gotra filter ('' = none, already gated)
	 * @param string   $emirate     exact-match emirate filter ('' = none, already gated)
	 * @param string   $industry    exact-match industry filter ('' = none, already gated)
	 * @return array{0:string,1:array}
	 */
	private static function build_where( $search, array $searchable, $gotra, $emirate, $industry = '' ) {
		global $wpdb;

		$memb = $wpdb->prefix . 'agarwal_memberships';

		$clauses = array();
		$params  = array();

		// latest row per user …
		$clauses[] = "m.id = ( SELECT m2.id FROM {$memb} m2 WHERE m2.user_id = m.user_id ORDER BY m2.id DESC LIMIT 1 )";
		// … and it is active/trialing
		$clauses[] = 'm.status IN (' . implode( ',', array_fill( 0, count( self::ACTIVE_STATUSES ), '%s' ) ) . ')';
		foreach ( self::ACTIVE_STATUSES as $s ) {
			$params[] = $s;
		}

		if ( '' !== $gotra ) {
			$clauses[] = self::meta_exists_clause( 'gotra', '= %s', $params, $gotra );
		}
		if ( '' !== $emirate ) {
			$clauses[] = self::meta_exists_clause( 'emirate', '= %s', $params, $emirate );
		}
		if ( '' !== $industry ) {
			$clauses[] = self::meta_exists_clause( 'industry', '= %s', $params, $industry );
		}

		if ( '' !== $search && $searchable ) {
			$like  = '%' . $wpdb->esc_like( $search ) . '%';
			$ors   = array();

			// name is a WP column (display_name), never meta
			if ( in_array( 'name', $searchable, true ) ) {
				$ors[]    = "{$wpdb->users}.display_name LIKE %s";
				$params[] = $like;
			}

			$meta_search = array(
				'gotra'          => array( 'gotra' ),
				'emirate'        => array( 'emirate' ),
				'native_place'   => array( 'native_city', 'native_state' ),
				'current_status' => array( 'current_status' ),
				'profession'     => array( 'designation', 'company', 'industry' ),
				'linkedin'       => array( 'linkedin' ),
				'contact'        => array(),
			);
			foreach ( $meta_search as $field => $meta_keys ) {
				if ( ! in_array( $field, $searchable, true ) ) {
					continue;
				}
				foreach ( $meta_keys as $mk ) {
					$ors[] = self::meta_exists_clause( $mk, 'LIKE %s', $params, $like );
				}
			}
			// contact search also covers the account email
			if ( in_array( 'contact', $searchable, true ) ) {
				$ors[]    = "{$wpdb->users}.user_email LIKE %s";
				$params[] = $like;
			}

			if ( $ors ) {
				$clauses[] = '( ' . implode( ' OR ', $ors ) . ' )';
			}
		}

		return array( implode( ' AND ', $clauses ), $params );
	}

	/**
	 * Build a correlated-subquery clause testing a `_agarwal_profile_*` meta
	 * value, pushing the bound value onto $params. Using EXISTS subqueries
	 * (rather than a JOIN per meta key) keeps the statement flat and avoids
	 * row fan-out.
	 *
	 * @param string $meta_key_token key into self::META
	 * @param string $op_placeholder e.g. '= %s' or 'LIKE %s'
	 */
	private static function meta_exists_clause( $meta_key_token, $op_placeholder, array &$params, $value ) {
		global $wpdb;
		$meta_key = self::META[ $meta_key_token ] ?? ( '_agarwal_profile_' . $meta_key_token );

		$params[] = $meta_key;
		$params[] = $value;

		return "EXISTS ( SELECT 1 FROM {$wpdb->usermeta} md
			WHERE md.user_id = {$wpdb->users}.ID AND md.meta_key = %s AND md.meta_value {$op_placeholder} )";
	}

	/**
	 * FROM + JOINs for FAMILY MEMBERS of eligible households: one row per
	 * non-primary family-member link, the member's own account in `users`, and
	 * the household's PRIMARY membership as `m` (so build_where()'s "latest
	 * membership row is active" test gates them exactly like a primary). Pair
	 * with `dm.relation <> 'self'`.
	 */
	private static function dependent_from_sql() {
		global $wpdb;

		$memb = $wpdb->prefix . 'agarwal_memberships';
		$fm   = $wpdb->prefix . 'agarwal_family_members';
		$fu   = $wpdb->prefix . 'agarwal_family_units';

		return "FROM {$fm} dm
			INNER JOIN {$fu} fu ON fu.id = dm.family_unit_id
			INNER JOIN {$memb} m ON m.user_id = fu.primary_user_id
			INNER JOIN {$wpdb->users} ON {$wpdb->users}.ID = dm.user_id
			LEFT JOIN ( SELECT family_unit_id, COUNT(*) AS cnt FROM {$fm} GROUP BY family_unit_id ) fsize
				ON fsize.family_unit_id = fu.id";
	}

	/**
	 * The industries someone in the directory (a listed primary OR a family
	 * member of a listed household) has actually chosen — the filter dropdown's
	 * options, so picking one can never give an empty result. Empty for a role
	 * that can't see the profession group.
	 *
	 * @return string[]
	 */
	public static function industry_options( $viewer_id = null ) {
		global $wpdb;

		$role = Agarwal_Directory_Visibility::role_for_viewer( $viewer_id );
		if ( ! Agarwal_Directory_Visibility::can_see( $role, 'profession' ) ) {
			return array();
		}

		list( $where_sql, $params )         = self::build_where( '', array(), '', '', '' );
		list( $dep_where_sql, $dep_params ) = self::build_where( '', array(), '', '', '' );
		$relation_self                      = class_exists( 'Agarwal_Family' ) ? Agarwal_Family::RELATION_SELF : 'self';

		$sql = "SELECT DISTINCT md.meta_value FROM {$wpdb->usermeta} md
			WHERE md.meta_key = %s AND md.meta_value <> ''
			AND md.user_id IN (
				( SELECT {$wpdb->users}.ID " . self::from_sql() . " WHERE {$where_sql} )
				UNION ALL
				( SELECT {$wpdb->users}.ID " . self::dependent_from_sql() . " WHERE {$dep_where_sql} AND dm.relation <> %s )
			)
			ORDER BY md.meta_value ASC";

		$values = $wpdb->get_col(
			$wpdb->prepare( $sql, array_merge( array( self::META['industry'] ), $params, $dep_params, array( $relation_self ) ) )
		);

		return array_values( array_filter( array_map( 'strval', (array) $values ) ) );
	}

	private static function maybe_prepare( $sql, array $params ) {
		global $wpdb;
		return $params ? $wpdb->prepare( $sql, $params ) : $sql;
	}

	// -----------------------------------------------------------------
	//  helpers
	// -----------------------------------------------------------------

	private static function age_from_dob( $dob ) {
		$dob = (string) $dob;
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $dob ) ) {
			return null;
		}
		try {
			$birth = new DateTime( $dob );
			$now   = new DateTime( gmdate( 'Y-m-d', (int) current_time( 'timestamp' ) ) );
			if ( $birth > $now ) {
				return null;
			}
			return (int) $birth->diff( $now )->y;
		} catch ( Exception $e ) {
			return null;
		}
	}

	private static function clean_date( $value ) {
		$value = (string) $value;
		return ( '' === $value || 0 === strpos( $value, '0000-00-00' ) ) ? null : $value;
	}
}
