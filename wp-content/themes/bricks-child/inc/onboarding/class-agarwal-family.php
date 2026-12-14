<?php
/**
 * Onboarding: family unit + family member linking rules.
 *
 * Owns wp_agarwal_family_units / wp_agarwal_family_members (tables created
 * by the Foundation module). Each family member is an independent WP user,
 * linked here via family_unit_id. Kept HTTP-agnostic so it's directly
 * unit-testable and reusable from the registration flow.
 */

defined( 'ABSPATH' ) || exit;

class Agarwal_Family {

	const RELATION_SELF     = 'self';
	const RELATION_HUSBAND  = 'husband';
	const RELATION_WIFE     = 'wife';
	const RELATION_SON      = 'son';
	const RELATION_DAUGHTER = 'daughter';
	const RELATION_FATHER   = 'father';
	const RELATION_MOTHER   = 'mother';

	/**
	 * The six relationships a registrant can pick for a family member on the
	 * onboarding Family step, slug => display label. `self` is reserved for
	 * the primary registrant's own row and is never selectable here.
	 *
	 * There is deliberately NO per-relation count limit and no overall cap on
	 * how many members a unit may link (site-owner decision) — a fair-use
	 * notice on the form covers misuse instead. See the module session log.
	 */
	const SELECTABLE_RELATIONS = array(
		self::RELATION_HUSBAND,
		self::RELATION_WIFE,
		self::RELATION_SON,
		self::RELATION_DAUGHTER,
		self::RELATION_FATHER,
		self::RELATION_MOTHER,
	);

	const ALLOWED_RELATIONS = array(
		self::RELATION_SELF,
		self::RELATION_HUSBAND,
		self::RELATION_WIFE,
		self::RELATION_SON,
		self::RELATION_DAUGHTER,
		self::RELATION_FATHER,
		self::RELATION_MOTHER,
	);

	/**
	 * Gender is derived from the chosen relationship rather than asked for
	 * separately on the form, then stored under the same
	 * `_agarwal_profile_gender` user-meta key Agarwal_Profile uses — so
	 * nothing downstream that reads that key has to change.
	 */
	const RELATION_GENDER = array(
		self::RELATION_HUSBAND  => 'male',
		self::RELATION_SON      => 'male',
		self::RELATION_FATHER   => 'male',
		self::RELATION_WIFE     => 'female',
		self::RELATION_DAUGHTER => 'female',
		self::RELATION_MOTHER   => 'female',
	);

	/**
	 * @return string 'male' | 'female' | '' (for 'self' / unknown).
	 */
	public static function gender_for_relation( $relation ) {
		return self::RELATION_GENDER[ $relation ] ?? '';
	}

	/**
	 * @return array<string,string> slug => translated label, for the Family-step dropdown.
	 */
	public static function selectable_relation_labels() {
		return array(
			self::RELATION_HUSBAND  => __( 'Husband', 'bricks-child' ),
			self::RELATION_WIFE     => __( 'Wife', 'bricks-child' ),
			self::RELATION_SON      => __( 'Son', 'bricks-child' ),
			self::RELATION_DAUGHTER => __( 'Daughter', 'bricks-child' ),
			self::RELATION_FATHER   => __( 'Father', 'bricks-child' ),
			self::RELATION_MOTHER   => __( 'Mother', 'bricks-child' ),
		);
	}

	public static function table_units() {
		global $wpdb;
		return $wpdb->prefix . 'agarwal_family_units';
	}

	public static function table_members() {
		global $wpdb;
		return $wpdb->prefix . 'agarwal_family_members';
	}

	/**
	 * Create a new family unit for a primary member and link them as 'self'.
	 * A user may only ever be the primary of one family unit.
	 *
	 * @return int|WP_Error Family unit ID, or WP_Error( 'already_in_family' ).
	 */
	public static function create_unit( $primary_user_id ) {
		global $wpdb;

		if ( self::get_unit_for_user( $primary_user_id ) ) {
			return new WP_Error( 'already_in_family', __( 'This user is already linked to a family unit.', 'bricks-child' ) );
		}

		$inserted = $wpdb->insert(
			self::table_units(),
			array(
				'primary_user_id' => (int) $primary_user_id,
				'created_at'      => current_time( 'mysql' ),
			),
			array( '%d', '%s' )
		);

		if ( ! $inserted ) {
			return new WP_Error( 'db_error', __( 'Could not create the family unit. Please try again.', 'bricks-child' ) );
		}

		$unit_id = (int) $wpdb->insert_id;

		$member = self::add_member( $unit_id, $primary_user_id, self::RELATION_SELF );
		if ( is_wp_error( $member ) ) {
			$wpdb->delete( self::table_units(), array( 'id' => $unit_id ), array( '%d' ) );
			return $member;
		}

		return $unit_id;
	}

	/**
	 * Link a WP user into a family unit under a given relation. The only
	 * structural rules left are: the relation must be a known value, a unit
	 * has exactly one 'self' (the primary), and a user may belong to only
	 * one family unit. There is no per-relation count limit and no overall
	 * cap on how many members a unit can link (site-owner decision).
	 *
	 * @return int|WP_Error New family_members row ID, or WP_Error.
	 */
	public static function add_member( $family_unit_id, $user_id, $relation ) {
		global $wpdb;

		if ( ! in_array( $relation, self::ALLOWED_RELATIONS, true ) ) {
			return new WP_Error( 'invalid_relation', __( 'Please choose a valid relationship for each family member.', 'bricks-child' ) );
		}

		if ( self::get_unit_for_user( $user_id ) ) {
			return new WP_Error( 'already_in_family', __( 'This user is already linked to a family unit.', 'bricks-child' ) );
		}

		if ( self::RELATION_SELF === $relation && self::get_relation_counts( $family_unit_id )[ self::RELATION_SELF ] >= 1 ) {
			return new WP_Error( 'self_exists', __( 'This family unit already has a primary (self) member.', 'bricks-child' ) );
		}

		$inserted = $wpdb->insert(
			self::table_members(),
			array(
				'family_unit_id' => (int) $family_unit_id,
				'user_id'        => (int) $user_id,
				'relation'       => $relation,
				'created_at'     => current_time( 'mysql' ),
			),
			array( '%d', '%d', '%s', '%s' )
		);

		if ( ! $inserted ) {
			return new WP_Error( 'db_error', __( 'Could not link this family member. Please try again.', 'bricks-child' ) );
		}

		$id = (int) $wpdb->insert_id;

		agarwal_log_activity(
			'onboarding',
			'family_member_linked',
			array(
				'object_type' => 'family_member',
				'object_id'   => $id,
				'description' => sprintf( 'User #%d linked to family unit #%d as %s', $user_id, $family_unit_id, $relation ),
			)
		);

		return $id;
	}

	/**
	 * @return array<string,int> Current member counts per relation for a unit.
	 */
	public static function get_relation_counts( $family_unit_id ) {
		global $wpdb;

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT relation, COUNT(*) AS c FROM ' . self::table_members() . ' WHERE family_unit_id = %d GROUP BY relation',
				$family_unit_id
			)
		);

		$counts = array_fill_keys( self::ALLOWED_RELATIONS, 0 );
		foreach ( $rows as $row ) {
			$counts[ $row->relation ] = (int) $row->c;
		}

		return $counts;
	}

	/**
	 * @return object|null The family_units row this user belongs to (as primary
	 *                      or any other relation), or null if unlinked.
	 */
	public static function get_unit_for_user( $user_id ) {
		global $wpdb;

		$sql = 'SELECT u.* FROM ' . self::table_units() . ' u
			INNER JOIN ' . self::table_members() . ' m ON m.family_unit_id = u.id
			WHERE m.user_id = %d LIMIT 1';

		return $wpdb->get_row( $wpdb->prepare( $sql, $user_id ) );
	}

	/**
	 * @return object[] Members of a family unit, joined with basic WP user info.
	 */
	public static function get_members( $family_unit_id ) {
		global $wpdb;

		$sql = 'SELECT m.*, u.user_email, u.display_name FROM ' . self::table_members() . ' m
			INNER JOIN ' . $wpdb->users . ' u ON u.ID = m.user_id
			WHERE m.family_unit_id = %d ORDER BY (m.relation = %s) DESC, m.created_at ASC';

		return $wpdb->get_results(
			$wpdb->prepare( $sql, $family_unit_id, self::RELATION_SELF )
		);
	}

	/**
	 * Every WP user id linked to a family unit (primary + all members).
	 *
	 * Used by Agarwal_Membership_Sync to fan a role change (paid_member /
	 * non_paid_member) out across the whole household when the primary's
	 * Stripe subscription activates or is cancelled — the family's *access*
	 * rides on the primary's single membership row, not on rows of their own.
	 *
	 * @return int[]
	 */
	public static function get_member_user_ids( $family_unit_id ) {
		global $wpdb;

		return array_map(
			'intval',
			$wpdb->get_col(
				$wpdb->prepare( 'SELECT user_id FROM ' . self::table_members() . ' WHERE family_unit_id = %d', $family_unit_id )
			)
		);
	}

	/**
	 * @return bool True if the given user is the primary member of a family unit.
	 */
	public static function is_primary( $user_id ) {
		global $wpdb;

		$sql = 'SELECT COUNT(*) FROM ' . self::table_units() . ' WHERE primary_user_id = %d';
		return (int) $wpdb->get_var( $wpdb->prepare( $sql, $user_id ) ) > 0;
	}

	// -----------------------------------------------------------------
	//  Kinship resolver — relations shown relative to whichever profile
	//  is being viewed, not always relative to the primary.
	// -----------------------------------------------------------------

	/**
	 * `wp_agarwal_family_members.relation` is always stored relative to the
	 * PRIMARY. This maps each stored relation to a generation offset from the
	 * primary (+1 = the primary's own parent, 0 = the primary or their
	 * spouse, -1 = the primary's own child) — the basis the resolver below
	 * uses to work out any two members' relation to EACH OTHER, not just to
	 * the primary.
	 */
	const GENERATION = array(
		self::RELATION_SELF     => 0,
		self::RELATION_HUSBAND  => 0,
		self::RELATION_WIFE     => 0,
		self::RELATION_SON      => -1,
		self::RELATION_DAUGHTER => -1,
		self::RELATION_FATHER   => 1,
		self::RELATION_MOTHER   => 1,
	);

	/**
	 * The PRIMARY's own gender is never asked or stored — it's inferred here
	 * for DISPLAY ONLY (never written back as fact) from an opposite-relation
	 * spouse dependent already in the unit: a `wife` dependent implies a male
	 * primary, a `husband` dependent implies a female primary. With neither
	 * (a solo/childless-so-far unit) or both (a data anomaly — two spouse
	 * relations on one unit), the primary's gender is unknown and callers
	 * must fall back to a gender-neutral label ("Parent", "Spouse", …).
	 *
	 * @return string 'male' | 'female' | '' (unknown).
	 */
	public static function infer_primary_gender( $family_unit_id ) {
		$counts      = self::get_relation_counts( (int) $family_unit_id );
		$has_wife    = ! empty( $counts[ self::RELATION_WIFE ] );
		$has_husband = ! empty( $counts[ self::RELATION_HUSBAND ] );

		if ( $has_wife && ! $has_husband ) {
			return 'male';
		}
		if ( $has_husband && ! $has_wife ) {
			return 'female';
		}
		return '';
	}

	/**
	 * Y's (the `$target_relation` member's) relation to X (the
	 * `$viewer_relation` member) — both stored relative to the primary, as
	 * every row in the table is. Only meaningful when X is NOT the primary
	 * (viewing the primary's own profile is unchanged: just use the stored
	 * relation directly, never call this).
	 *
	 * The model: compare X's and Y's generation offsets from the primary
	 * (see GENERATION). Same generation on the "children" tier -> siblings;
	 * same generation on the "parents" tier -> the primary's two parents,
	 * married to each other; the primary/primary's-spouse pair -> spouses of
	 * each other; one generation apart between a "child" tier member and the
	 * primary or the primary's spouse -> parent/child (the primary's spouse
	 * is every one of the primary's children's other parent, not an in-law);
	 * two generations apart -> grandparent/grandchild.
	 *
	 * Deliberately NOT modeled (falls back to a plain "Family member" label
	 * rather than guessing a wrong specific one) — an in-law shape: a
	 * "parent" tier member (the primary's own father/mother) next to a
	 * "spouse" tier member who ISN'T the primary (the primary's spouse) is
	 * one generation apart by the numbers, but is actually a parent-in-law /
	 * child-in-law relationship, which this model does not attempt to name.
	 * Also falls back on a same-generation, non-primary "spouse tier" pair
	 * (two people both stored as the primary's spouse) — a data anomaly, not
	 * a real family shape.
	 *
	 * @param string $viewer_relation stored relation of X (never 'self')
	 * @param string $target_relation stored relation of Y ('self' for the primary)
	 * @param string $primary_gender  'male'|'female'|'' — see infer_primary_gender()
	 * @return string Human-readable relation label.
	 */
	public static function relation_label_for_viewer( $viewer_relation, $target_relation, $primary_gender ) {
		$gen_x        = self::GENERATION[ $viewer_relation ] ?? 0;
		$gen_y        = self::GENERATION[ $target_relation ] ?? 0;
		$is_primary_y = ( self::RELATION_SELF === $target_relation );
		$gender_y     = $is_primary_y ? $primary_gender : self::gender_for_relation( $target_relation );

		$fallback = __( 'Family member', 'bricks-child' );

		// Same generation.
		if ( $gen_x === $gen_y ) {
			if ( -1 === $gen_x ) { // both the primary's children -> siblings
				return self::gendered_relation_label( $gender_y, __( 'Brother', 'bricks-child' ), __( 'Sister', 'bricks-child' ), __( 'Sibling', 'bricks-child' ) );
			}
			if ( 1 === $gen_x ) { // both the primary's own parents -> married to each other
				return self::gendered_relation_label( $gender_y, __( 'Husband', 'bricks-child' ), __( 'Wife', 'bricks-child' ), __( 'Spouse', 'bricks-child' ) );
			}
			if ( $is_primary_y ) { // the primary/spouse pair, viewed from the other
				return self::gendered_relation_label( $gender_y, __( 'Husband', 'bricks-child' ), __( 'Wife', 'bricks-child' ), __( 'Spouse', 'bricks-child' ) );
			}
			return $fallback; // two non-primary "spouse tier" entries — not a modeled shape
		}

		// One generation apart.
		if ( 1 === abs( $gen_x - $gen_y ) ) {
			$one_side_is_child = ( -1 === $gen_x || -1 === $gen_y );
			if ( ! $one_side_is_child && ! $is_primary_y ) {
				return $fallback; // "parent" tier next to a non-primary "spouse" tier member — an in-law shape, not modeled
			}
			if ( $gen_y > $gen_x ) {
				return self::gendered_relation_label( $gender_y, __( 'Father', 'bricks-child' ), __( 'Mother', 'bricks-child' ), __( 'Parent', 'bricks-child' ) );
			}
			return self::gendered_relation_label( $gender_y, __( 'Son', 'bricks-child' ), __( 'Daughter', 'bricks-child' ), __( 'Child', 'bricks-child' ) );
		}

		// Two generations apart.
		if ( 2 === abs( $gen_x - $gen_y ) ) {
			if ( $gen_y > $gen_x ) {
				return self::gendered_relation_label( $gender_y, __( 'Grandfather', 'bricks-child' ), __( 'Grandmother', 'bricks-child' ), __( 'Grandparent', 'bricks-child' ) );
			}
			return self::gendered_relation_label( $gender_y, __( 'Grandson', 'bricks-child' ), __( 'Granddaughter', 'bricks-child' ), __( 'Grandchild', 'bricks-child' ) );
		}

		return $fallback;
	}

	private static function gendered_relation_label( $gender, $male_label, $female_label, $neutral_label ) {
		if ( 'male' === $gender ) {
			return $male_label;
		}
		if ( 'female' === $gender ) {
			return $female_label;
		}
		return $neutral_label;
	}
}
