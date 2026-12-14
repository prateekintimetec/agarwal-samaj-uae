<?php
/**
 * Reports: the filter-field registry, option sources, result-column set, and
 * raw-input sanitisation for the Membership Reports screen (Module F).
 *
 * Owns nothing in the database — Module F is READ-ONLY over every wp_agarwal_*
 * table and all `_agarwal_profile_*` meta (orchestration doc Section 2). This
 * class is HTTP-agnostic: it turns a raw associative array (typically $_GET)
 * into a normalised, whitelisted filter array that Agarwal_Reports_Query can
 * translate straight into prepared SQL.
 *
 * ---------------------------------------------------------------------------
 * The ~11 report fields are NOT enumerated in any document in this repo — the
 * build plan (Section 5 Phase F: "11-field filterable report, CSV/PDF export")
 * references a source BRD / estimation doc that isn't present. The field set
 * below is DERIVED from the actual data model and is flagged in
 * session-logs/reports.md for the user to confirm against the real BRD.
 *
 * Core 11 (membership + demographic facets that the data model actually
 * supports): membership status, plan, membership start-date range, membership
 * end/renewal-date range, auto-renew, Emirate of residence, native state in
 * India, Gotra, current status / occupation, gender, age range (from DOB).
 *
 * Additional facets included because they are cheap and clearly useful, also
 * flagged for confirmation: native city (text), family relation, family size
 * range, request-approval-date range, account activation status (Module E),
 * free-text name/email search, and a person-vs-household row-model toggle.
 * ---------------------------------------------------------------------------
 */

defined( 'ABSPATH' ) || exit;

class Agarwal_Reports_Fields {

	/** Profile meta keys this report reads (all `_agarwal_profile_*`). */
	const META_EMIRATE  = '_agarwal_profile_uae_emirate';
	const META_STATE    = '_agarwal_profile_native_state';
	const META_CITY     = '_agarwal_profile_native_city';
	const META_GOTRA    = '_agarwal_profile_gotra';
	const META_STATUS   = '_agarwal_profile_current_status';
	const META_GENDER   = '_agarwal_profile_gender';
	const META_DOB      = '_agarwal_profile_date_of_birth';

	/** Module E's per-user activation flag (user meta; absent = active). */
	const META_ACTIVATION = 'agarwal_member_status';

	/**
	 * Membership-status filter choices. `none` = the person's household has no
	 * membership row at all. `cancelled` matches both spellings Stripe / the
	 * sync layer can store (`cancelled` on delete, `canceled` passthrough).
	 *
	 * @return array<string,string> value => label
	 */
	public static function membership_statuses() {
		return array(
			'active'    => __( 'Active', 'bricks-child' ),
			'trialing'  => __( 'Trial', 'bricks-child' ),
			'past_due'  => __( 'Payment overdue', 'bricks-child' ),
			'unpaid'    => __( 'Unpaid', 'bricks-child' ),
			'cancelled' => __( 'Cancelled', 'bricks-child' ),
			'expired'   => __( 'Expired', 'bricks-child' ),
			'incomplete' => __( 'Incomplete', 'bricks-child' ),
			'none'      => __( 'No membership on file', 'bricks-child' ),
		);
	}

	/** Statuses that need both US/UK spellings matched in SQL. */
	public static function status_aliases( $status ) {
		if ( 'cancelled' === $status ) {
			return array( 'cancelled', 'canceled' );
		}
		return array( $status );
	}

	/**
	 * @return array<string,string> plan id => label (from the payments module,
	 *                               with a graceful fallback).
	 */
	public static function plans() {
		$out = array();
		if ( class_exists( 'Agarwal_Plans' ) ) {
			foreach ( Agarwal_Plans::all() as $plan ) {
				$out[ $plan['id'] ] = $plan['name'];
			}
		}
		return $out;
	}

	/** @return array<string,string> emirate => emirate */
	public static function emirates() {
		$list = function_exists( 'agarwal_get_uae_emirates' ) ? agarwal_get_uae_emirates() : array();
		return array_combine( $list, $list ) ?: array();
	}

	/** @return array<string,string> state => state */
	public static function india_states() {
		$list = function_exists( 'agarwal_get_india_states' ) ? agarwal_get_india_states() : array();
		return $list ? array_combine( $list, $list ) : array();
	}

	/** @return array<string,string> gotra => gotra */
	public static function gotras() {
		$list = function_exists( 'agarwal_get_gotras' ) ? agarwal_get_gotras() : array();
		return $list ? array_combine( $list, $list ) : array();
	}

	/**
	 * Current-status / occupation options — mirrors the `current_status` field
	 * defined by Agarwal_Profile_Fields (read from there when available so the
	 * two never drift).
	 *
	 * @return array<string,string> key => label
	 */
	public static function current_statuses() {
		if ( class_exists( 'Agarwal_Profile_Fields' ) ) {
			$opts = Agarwal_Profile_Fields::get_options( 'current_status' );
			if ( $opts ) {
				return $opts;
			}
		}
		return array(
			'business_owner' => __( 'Business Owner', 'bricks-child' ),
			'salaried'       => __( 'Salaried Professional', 'bricks-child' ),
			'consultant'     => __( 'Consultant/Freelancer', 'bricks-child' ),
			'homemaker'      => __( 'Homemaker', 'bricks-child' ),
			'student'        => __( 'Student', 'bricks-child' ),
			'not_in_school'  => __( 'Not yet in school', 'bricks-child' ),
			'retired'        => __( 'Retired', 'bricks-child' ),
			'other'          => __( 'Others', 'bricks-child' ),
		);
	}

	/** @return array<string,string> */
	public static function genders() {
		return array(
			'male'   => __( 'Male', 'bricks-child' ),
			'female' => __( 'Female', 'bricks-child' ),
			'other'  => __( 'Other', 'bricks-child' ),
		);
	}

	/**
	 * Family-relation filter choices. `self` here means "the household primary
	 * / a solo member". The other six are the onboarding relation set.
	 *
	 * @return array<string,string>
	 */
	public static function relations() {
		$out = array( 'self' => __( 'Primary / solo member', 'bricks-child' ) );
		if ( class_exists( 'Agarwal_Family' ) ) {
			foreach ( Agarwal_Family::selectable_relation_labels() as $slug => $label ) {
				$out[ $slug ] = $label;
			}
		}
		return $out;
	}

	/** @return array<string,string> */
	public static function activation_statuses() {
		return array(
			'active'      => __( 'Active', 'bricks-child' ),
			'deactivated' => __( 'Deactivated', 'bricks-child' ),
		);
	}

	/** @return array<string,string> row-model scope */
	public static function scopes() {
		return array(
			'people'     => __( 'One row per covered person', 'bricks-child' ),
			'households' => __( 'One row per household (primary / solo only)', 'bricks-child' ),
		);
	}

	/**
	 * Columns shown in the results table and written to CSV / the print view,
	 * in order. key => label.
	 *
	 * @return array<string,string>
	 */
	public static function columns() {
		return array(
			'name'              => __( 'Name', 'bricks-child' ),
			'email'             => __( 'Email', 'bricks-child' ),
			'relation'          => __( 'Relation', 'bricks-child' ),
			'primary_name'      => __( 'Household primary', 'bricks-child' ),
			'family_size'       => __( 'Family size', 'bricks-child' ),
			'membership_status' => __( 'Membership status', 'bricks-child' ),
			'plan'              => __( 'Plan', 'bricks-child' ),
			'start_date'        => __( 'Started', 'bricks-child' ),
			'end_date'          => __( 'Renews / expires', 'bricks-child' ),
			'auto_renew'        => __( 'Auto-renew', 'bricks-child' ),
			'uae_emirate'       => __( 'Emirate', 'bricks-child' ),
			'native_city'       => __( 'Native city', 'bricks-child' ),
			'native_state'      => __( 'Native state', 'bricks-child' ),
			'gotra'             => __( 'Gotra', 'bricks-child' ),
			'current_status'    => __( 'Current status', 'bricks-child' ),
			'gender'            => __( 'Gender', 'bricks-child' ),
			'age'               => __( 'Age', 'bricks-child' ),
			'activation_status' => __( 'Account', 'bricks-child' ),
			'member_since'      => __( 'Member since', 'bricks-child' ),
			'approved_at'       => __( 'Request approved', 'bricks-child' ),
		);
	}

	/**
	 * Sortable columns => the SQL expression / alias to ORDER BY.
	 *
	 * @return array<string,string>
	 */
	public static function orderby_map() {
		return array(
			'name'              => 'u.display_name',
			'email'             => 'u.user_email',
			'relation'          => 'relation',
			'membership_status' => 'membership_status',
			'plan'              => 'plan',
			'start_date'        => 'start_date',
			'end_date'          => 'end_date',
			'age'               => 'date_of_birth',
			'member_since'      => 'u.user_registered',
			'approved_at'       => 'approved_at',
		);
	}

	/**
	 * Normalise a raw associative array (usually $_GET) into a whitelisted
	 * filter array. Unknown keys are dropped; multi-value fields are filtered
	 * to their known option set; dates are validated to Y-m-d; ints are
	 * clamped >= 0.
	 *
	 * @param array $raw
	 * @return array
	 */
	public static function sanitize_filters( array $raw ) {
		$f = array();

		$f['scope'] = ( isset( $raw['scope'] ) && 'households' === $raw['scope'] ) ? 'households' : 'people';

		$f['membership_status'] = self::pick_many( $raw, 'membership_status', self::membership_statuses() );
		$f['plan']              = self::pick_many( $raw, 'plan', self::plans() );
		$f['uae_emirate']       = self::pick_many( $raw, 'uae_emirate', self::emirates() );
		$f['native_state']      = self::pick_many( $raw, 'native_state', self::india_states() );
		$f['gotra']             = self::pick_many( $raw, 'gotra', self::gotras() );
		$f['current_status']    = self::pick_many( $raw, 'current_status', self::current_statuses() );
		$f['gender']            = self::pick_many( $raw, 'gender', self::genders() );
		$f['relation']          = self::pick_many( $raw, 'relation', self::relations() );

		$f['auto_renew']        = self::pick_one( $raw, 'auto_renew', array( 'yes', 'no' ) );
		$f['activation_status'] = self::pick_one( $raw, 'activation_status', array_keys( self::activation_statuses() ) );

		$f['native_city'] = isset( $raw['native_city'] ) ? sanitize_text_field( wp_unslash( $raw['native_city'] ) ) : '';
		$f['search']      = isset( $raw['search'] ) ? sanitize_text_field( wp_unslash( $raw['search'] ) ) : '';

		$f['start_date_from'] = self::date( $raw, 'start_date_from' );
		$f['start_date_to']   = self::date( $raw, 'start_date_to' );
		$f['end_date_from']   = self::date( $raw, 'end_date_from' );
		$f['end_date_to']     = self::date( $raw, 'end_date_to' );
		$f['approved_from']   = self::date( $raw, 'approved_from' );
		$f['approved_to']     = self::date( $raw, 'approved_to' );

		$f['age_min']         = self::uint( $raw, 'age_min' );
		$f['age_max']         = self::uint( $raw, 'age_max' );
		$f['family_size_min'] = self::uint( $raw, 'family_size_min' );
		$f['family_size_max'] = self::uint( $raw, 'family_size_max' );

		return $f;
	}

	/** True if any actual filtering (beyond the scope toggle) is in effect. */
	public static function has_active_filters( array $f ) {
		foreach ( $f as $key => $value ) {
			if ( 'scope' === $key ) {
				continue;
			}
			if ( is_array( $value ) ? ! empty( $value ) : ( '' !== (string) $value && null !== $value ) ) {
				return true;
			}
		}
		return false;
	}

	// -- raw-input helpers --------------------------------------------------

	private static function pick_many( array $raw, $key, array $allowed ) {
		$vals = isset( $raw[ $key ] ) ? (array) wp_unslash( $raw[ $key ] ) : array();
		$vals = array_map( 'strval', $vals );
		return array_values( array_intersect( $vals, array_map( 'strval', array_keys( $allowed ) ) ) );
	}

	private static function pick_one( array $raw, $key, array $allowed ) {
		$val = isset( $raw[ $key ] ) ? (string) wp_unslash( $raw[ $key ] ) : '';
		return in_array( $val, $allowed, true ) ? $val : '';
	}

	private static function date( array $raw, $key ) {
		$val = isset( $raw[ $key ] ) ? trim( (string) wp_unslash( $raw[ $key ] ) ) : '';
		return preg_match( '/^\d{4}-\d{2}-\d{2}$/', $val ) ? $val : '';
	}

	private static function uint( array $raw, $key ) {
		if ( ! isset( $raw[ $key ] ) || '' === trim( (string) $raw[ $key ] ) ) {
			return '';
		}
		$n = (int) $raw[ $key ];
		return $n >= 0 ? $n : '';
	}
}
