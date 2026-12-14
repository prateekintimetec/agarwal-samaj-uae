<?php
/**
 * Reports: server-side filter/JOIN query builder for Membership Reports (F).
 *
 * READ-ONLY. Builds ONE prepared SQL statement with WHERE clauses + JOINs
 * against the custom tables (build plan Section 5 Phase F is explicit that
 * performance matters — we filter in SQL, never "load everything then filter
 * in PHP").
 *
 * -------------------------------------------------------------------------
 * ROW MODEL (documented + flagged in session-logs/reports.md)
 * -------------------------------------------------------------------------
 * The report's unit is a COVERED PERSON by default: every WP user who is
 * either linked into a family unit (wp_agarwal_family_members) OR holds a
 * member role (paid_member / non_paid_member). Membership attributes (plan,
 * status, start/end date, auto-renew) are resolved from that person's
 * HOUSEHOLD PRIMARY's single wp_agarwal_memberships row — family members have
 * no row of their own, their coverage is role-only (see Module C session
 * log). A solo member is their own primary.
 *
 * `scope = households` collapses this to one row per primary / solo member.
 *
 * -------------------------------------------------------------------------
 * ACCESS
 * -------------------------------------------------------------------------
 * run() / export_rows() enforce `manage_options` IN THE DATA LAYER — a
 * non-admin hitting an export URL directly gets a WP_Error, not rows. The
 * pure builder (build_sql) has no gate so it stays unit-testable.
 */

defined( 'ABSPATH' ) || exit;

class Agarwal_Reports_Query {

	const CAPABILITY   = 'manage_options';
	const MAX_EXPORT   = 50000;
	const DEFAULT_PER_PAGE = 50;

	/**
	 * Paginated result set for the on-screen table.
	 *
	 * @param array $filters Normalised (see Agarwal_Reports_Fields::sanitize_filters()).
	 * @param array $opts    page, per_page, orderby, order.
	 * @return array|WP_Error { rows: array[], total: int, page: int, per_page: int, pages: int }
	 */
	public static function run( array $filters, array $opts = array() ) {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return new WP_Error( 'forbidden', __( 'You do not have permission to view membership reports.', 'bricks-child' ) );
		}

		$page     = max( 1, (int) ( $opts['page'] ?? 1 ) );
		$per_page = (int) ( $opts['per_page'] ?? self::DEFAULT_PER_PAGE );
		$per_page = ( $per_page > 0 && $per_page <= 500 ) ? $per_page : self::DEFAULT_PER_PAGE;

		$total = self::count( $filters );

		$rows = self::fetch(
			$filters,
			array(
				'orderby' => $opts['orderby'] ?? 'name',
				'order'   => $opts['order'] ?? 'asc',
				'limit'   => $per_page,
				'offset'  => ( $page - 1 ) * $per_page,
			)
		);

		return array(
			'rows'     => $rows,
			'total'    => $total,
			'page'     => $page,
			'per_page' => $per_page,
			'pages'    => (int) ceil( $total / $per_page ),
		);
	}

	/**
	 * The full filtered result set (capped), for CSV / print export.
	 *
	 * @return array[]|WP_Error
	 */
	public static function export_rows( array $filters, array $opts = array() ) {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return new WP_Error( 'forbidden', __( 'You do not have permission to export membership reports.', 'bricks-child' ) );
		}

		return self::fetch(
			$filters,
			array(
				'orderby' => $opts['orderby'] ?? 'name',
				'order'   => $opts['order'] ?? 'asc',
				'limit'   => self::MAX_EXPORT,
				'offset'  => 0,
			)
		);
	}

	/**
	 * Total matching rows (no gate — callers that expose it must gate).
	 */
	public static function count( array $filters ) {
		global $wpdb;
		$built = self::build_sql( $filters, array(), true );
		$sql   = $built['params'] ? $wpdb->prepare( $built['sql'], $built['params'] ) : $built['sql'];
		return (int) $wpdb->get_var( $sql );
	}

	/**
	 * Run the SELECT and normalise every row into display-ready values.
	 *
	 * @return array[]
	 */
	private static function fetch( array $filters, array $opts ) {
		global $wpdb;
		$built = self::build_sql( $filters, $opts, false );
		$sql   = $built['params'] ? $wpdb->prepare( $built['sql'], $built['params'] ) : $built['sql'];
		$raw   = $wpdb->get_results( $sql, ARRAY_A );

		$rows = array();
		foreach ( (array) $raw as $r ) {
			$rows[] = self::shape_row( $r );
		}
		return $rows;
	}

	/**
	 * Build the report SQL with a flat placeholder list.
	 *
	 * Pure and side-effect-free so the WHERE-clause construction is directly
	 * unit-testable. Returns [ 'sql' => string, 'params' => array ].
	 *
	 * @param array $filters
	 * @param array $opts   orderby, order, limit, offset (ignored when $count_only).
	 * @param bool  $count_only
	 * @return array{sql:string,params:array}
	 */
	public static function build_sql( array $filters, array $opts, $count_only ) {
		global $wpdb;

		$users   = $wpdb->users;
		$umeta   = $wpdb->usermeta;
		$fm      = $wpdb->prefix . 'agarwal_family_members';
		$fu      = $wpdb->prefix . 'agarwal_family_units';
		$memb    = $wpdb->prefix . 'agarwal_memberships';
		$req     = $wpdb->prefix . 'agarwal_membership_requests';
		$cap_key = $wpdb->prefix . 'capabilities';

		$params = array();

		// -- the "people" universe: family-linked users + member-role users --
		$people = "SELECT DISTINCT user_id FROM {$fm}
			UNION
			SELECT user_id FROM {$umeta}
				WHERE meta_key = %s AND ( meta_value LIKE %s OR meta_value LIKE %s )";
		$params[] = $cap_key;
		$params[] = '%' . $wpdb->esc_like( '"paid_member"' ) . '%';
		$params[] = '%' . $wpdb->esc_like( '"non_paid_member"' ) . '%';

		$primary_expr = 'COALESCE(fu.primary_user_id, people.user_id)';

		$from = "FROM ( {$people} ) people
			INNER JOIN {$users} u ON u.ID = people.user_id
			LEFT JOIN {$fm} fm ON fm.user_id = people.user_id
			LEFT JOIN {$fu} fu ON fu.id = fm.family_unit_id
			LEFT JOIN {$users} pu ON pu.ID = {$primary_expr}
			LEFT JOIN ( SELECT family_unit_id, COUNT(*) AS cnt FROM {$fm} GROUP BY family_unit_id ) fsize
				ON fsize.family_unit_id = fu.id
			LEFT JOIN {$memb} m ON m.id = (
				SELECT m2.id FROM {$memb} m2 WHERE m2.user_id = {$primary_expr} ORDER BY m2.id DESC LIMIT 1
			)
			LEFT JOIN {$umeta} um_emirate ON um_emirate.user_id = people.user_id AND um_emirate.meta_key = %s
			LEFT JOIN {$umeta} um_state   ON um_state.user_id   = people.user_id AND um_state.meta_key   = %s
			LEFT JOIN {$umeta} um_city    ON um_city.user_id    = people.user_id AND um_city.meta_key    = %s
			LEFT JOIN {$umeta} um_gotra   ON um_gotra.user_id   = people.user_id AND um_gotra.meta_key   = %s
			LEFT JOIN {$umeta} um_status  ON um_status.user_id  = people.user_id AND um_status.meta_key  = %s
			LEFT JOIN {$umeta} um_gender  ON um_gender.user_id  = people.user_id AND um_gender.meta_key  = %s
			LEFT JOIN {$umeta} um_dob     ON um_dob.user_id     = people.user_id AND um_dob.meta_key     = %s
			LEFT JOIN {$umeta} um_act     ON um_act.user_id     = people.user_id AND um_act.meta_key     = %s
			LEFT JOIN {$req} req ON req.id = (
				SELECT r2.id FROM {$req} r2 WHERE r2.email = u.user_email AND r2.status = 'approved'
				ORDER BY r2.decided_at DESC, r2.id DESC LIMIT 1
			)";
		array_push(
			$params,
			Agarwal_Reports_Fields::META_EMIRATE,
			Agarwal_Reports_Fields::META_STATE,
			Agarwal_Reports_Fields::META_CITY,
			Agarwal_Reports_Fields::META_GOTRA,
			Agarwal_Reports_Fields::META_STATUS,
			Agarwal_Reports_Fields::META_GENDER,
			Agarwal_Reports_Fields::META_DOB,
			Agarwal_Reports_Fields::META_ACTIVATION
		);

		list( $where_sql, $where_params ) = self::build_where( $filters );
		$params = array_merge( $params, $where_params );

		if ( $count_only ) {
			$sql = "SELECT COUNT(*) {$from} WHERE {$where_sql}";
			return array( 'sql' => $sql, 'params' => $params );
		}

		$select = "SELECT
			people.user_id,
			u.display_name AS name,
			u.user_email AS email,
			u.user_registered AS member_since,
			COALESCE(fm.relation, 'self') AS relation,
			fu.id AS family_unit_id,
			pu.display_name AS primary_name,
			{$primary_expr} AS primary_user_id,
			COALESCE(fsize.cnt, 1) AS family_size,
			m.id AS membership_id,
			m.plan AS plan,
			m.status AS membership_status,
			m.start_date AS start_date,
			m.end_date AS end_date,
			m.auto_renew AS auto_renew,
			um_emirate.meta_value AS uae_emirate,
			um_state.meta_value AS native_state,
			um_city.meta_value AS native_city,
			um_gotra.meta_value AS gotra,
			um_status.meta_value AS current_status,
			um_gender.meta_value AS gender,
			um_dob.meta_value AS date_of_birth,
			um_act.meta_value AS activation_status,
			req.decided_at AS approved_at";

		$order = self::build_orderby( $opts );

		$limit  = max( 0, (int) ( $opts['limit'] ?? self::DEFAULT_PER_PAGE ) );
		$offset = max( 0, (int) ( $opts['offset'] ?? 0 ) );

		$sql = "{$select} {$from} WHERE {$where_sql} {$order} LIMIT %d OFFSET %d";
		$params[] = $limit;
		$params[] = $offset;

		return array( 'sql' => $sql, 'params' => $params );
	}

	/**
	 * Translate a normalised filter array into a WHERE fragment (without the
	 * leading WHERE) + its flat params. Exposed for unit tests.
	 *
	 * @return array{0:string,1:array}
	 */
	public static function build_where( array $filters ) {
		$f = wp_parse_args(
			$filters,
			array(
				'scope' => 'people', 'membership_status' => array(), 'plan' => array(),
				'uae_emirate' => array(), 'native_state' => array(), 'gotra' => array(),
				'current_status' => array(), 'gender' => array(), 'relation' => array(),
				'auto_renew' => '', 'activation_status' => '', 'native_city' => '', 'search' => '',
				'start_date_from' => '', 'start_date_to' => '', 'end_date_from' => '', 'end_date_to' => '',
				'approved_from' => '', 'approved_to' => '', 'age_min' => '', 'age_max' => '',
				'family_size_min' => '', 'family_size_max' => '',
			)
		);

		$clauses = array( '1=1' );
		$params  = array();

		if ( 'households' === $f['scope'] ) {
			$clauses[] = "( fm.relation = 'self' OR fm.relation IS NULL )";
		}

		// -- membership status (multi; `none` == no household membership row) --
		if ( ! empty( $f['membership_status'] ) ) {
			$statuses = array();
			$has_none = false;
			foreach ( $f['membership_status'] as $s ) {
				if ( 'none' === $s ) {
					$has_none = true;
					continue;
				}
				foreach ( Agarwal_Reports_Fields::status_aliases( $s ) as $alias ) {
					$statuses[] = $alias;
				}
			}
			$or = array();
			if ( $statuses ) {
				$or[]   = 'm.status IN (' . implode( ',', array_fill( 0, count( $statuses ), '%s' ) ) . ')';
				$params = array_merge( $params, $statuses );
			}
			if ( $has_none ) {
				$or[] = 'm.id IS NULL';
			}
			if ( $or ) {
				$clauses[] = '( ' . implode( ' OR ', $or ) . ' )';
			}
		}

		self::in_clause( $clauses, $params, 'm.plan', $f['plan'] );
		self::in_clause( $clauses, $params, 'um_emirate.meta_value', $f['uae_emirate'] );
		self::in_clause( $clauses, $params, 'um_state.meta_value', $f['native_state'] );
		self::in_clause( $clauses, $params, 'um_gotra.meta_value', $f['gotra'] );
		self::in_clause( $clauses, $params, 'um_status.meta_value', $f['current_status'] );
		self::in_clause( $clauses, $params, 'um_gender.meta_value', $f['gender'] );
		self::in_clause( $clauses, $params, "COALESCE(fm.relation, 'self')", $f['relation'] );

		if ( 'yes' === $f['auto_renew'] ) {
			$clauses[] = 'm.auto_renew = 1';
		} elseif ( 'no' === $f['auto_renew'] ) {
			$clauses[] = '( m.auto_renew = 0 OR m.id IS NULL )';
		}

		if ( 'deactivated' === $f['activation_status'] ) {
			$clauses[] = "um_act.meta_value = 'deactivated'";
		} elseif ( 'active' === $f['activation_status'] ) {
			$clauses[] = "( um_act.meta_value IS NULL OR um_act.meta_value <> 'deactivated' )";
		}

		if ( '' !== $f['native_city'] ) {
			global $wpdb;
			$clauses[] = 'um_city.meta_value LIKE %s';
			$params[]  = '%' . $wpdb->esc_like( $f['native_city'] ) . '%';
		}

		if ( '' !== $f['search'] ) {
			global $wpdb;
			$like      = '%' . $wpdb->esc_like( $f['search'] ) . '%';
			$clauses[] = '( u.display_name LIKE %s OR u.user_email LIKE %s )';
			$params[]  = $like;
			$params[]  = $like;
		}

		self::date_range( $clauses, $params, 'm.start_date', $f['start_date_from'], $f['start_date_to'] );
		self::date_range( $clauses, $params, 'm.end_date', $f['end_date_from'], $f['end_date_to'] );
		self::date_range( $clauses, $params, 'req.decided_at', $f['approved_from'], $f['approved_to'], true );

		// -- age range -> DOB bounds (inclusive) --
		if ( '' !== $f['age_min'] ) {
			$clauses[] = 'um_dob.meta_value <> %s AND um_dob.meta_value <= %s';
			$params[]  = '';
			$params[]  = gmdate( 'Y-m-d', strtotime( '-' . (int) $f['age_min'] . ' years', self::today_ts() ) );
		}
		if ( '' !== $f['age_max'] ) {
			$clauses[] = 'um_dob.meta_value <> %s AND um_dob.meta_value >= %s';
			$params[]  = '';
			$params[]  = gmdate( 'Y-m-d', strtotime( '-' . ( (int) $f['age_max'] + 1 ) . ' years +1 day', self::today_ts() ) );
		}

		if ( '' !== $f['family_size_min'] ) {
			$clauses[] = 'COALESCE(fsize.cnt, 1) >= %d';
			$params[]  = (int) $f['family_size_min'];
		}
		if ( '' !== $f['family_size_max'] ) {
			$clauses[] = 'COALESCE(fsize.cnt, 1) <= %d';
			$params[]  = (int) $f['family_size_max'];
		}

		return array( implode( ' AND ', $clauses ), $params );
	}

	// -- WHERE helpers ----------------------------------------------------

	private static function in_clause( array &$clauses, array &$params, $column, array $values ) {
		if ( empty( $values ) ) {
			return;
		}
		$clauses[] = "{$column} IN (" . implode( ',', array_fill( 0, count( $values ), '%s' ) ) . ')';
		foreach ( $values as $v ) {
			$params[] = (string) $v;
		}
	}

	private static function date_range( array &$clauses, array &$params, $column, $from, $to, $datetime = false ) {
		if ( '' !== $from ) {
			$clauses[] = "{$column} >= %s";
			$params[]  = $datetime ? $from . ' 00:00:00' : $from;
		}
		if ( '' !== $to ) {
			$clauses[] = "{$column} <= %s";
			$params[]  = $datetime ? $to . ' 23:59:59' : $to;
		}
	}

	private static function build_orderby( array $opts ) {
		$map     = Agarwal_Reports_Fields::orderby_map();
		$key     = isset( $opts['orderby'] ) && isset( $map[ $opts['orderby'] ] ) ? $opts['orderby'] : 'name';
		$expr    = $map[ $key ];
		$dir     = ( isset( $opts['order'] ) && 'desc' === strtolower( (string) $opts['order'] ) ) ? 'DESC' : 'ASC';
		// Stable tiebreaker so pagination never drops/duplicates a row.
		return "ORDER BY {$expr} {$dir}, people.user_id ASC";
	}

	private static function today_ts() {
		return (int) current_time( 'timestamp' );
	}

	/**
	 * Turn a raw DB row into display-ready values (labels resolved, dates
	 * cleaned, age computed). Keys match Agarwal_Reports_Fields::columns()
	 * plus a few structural extras.
	 */
	private static function shape_row( array $r ) {
		$status_labels = Agarwal_Reports_Fields::membership_statuses();
		$plan_labels   = Agarwal_Reports_Fields::plans();
		$relation_lbls = Agarwal_Reports_Fields::relations();
		$occ_labels    = Agarwal_Reports_Fields::current_statuses();
		$gender_labels = Agarwal_Reports_Fields::genders();

		$dob   = self::clean_date( $r['date_of_birth'] ?? '' );
		$rel   = (string) ( $r['relation'] ?? 'self' );
		$occ   = (string) ( $r['current_status'] ?? '' );
		$gen   = (string) ( $r['gender'] ?? '' );
		$plan_ = (string) ( $r['plan'] ?? '' );

		$has_membership = ! empty( $r['membership_id'] );
		$status_key     = $has_membership ? (string) $r['membership_status'] : 'none';
		if ( 'canceled' === $status_key ) {
			$status_key = 'cancelled';
		}

		return array(
			'user_id'           => (int) $r['user_id'],
			'name'              => (string) $r['name'],
			'email'             => (string) $r['email'],
			'relation'          => 'self' === $rel
				? __( 'Primary / solo', 'bricks-child' )
				: ( $relation_lbls[ $rel ] ?? ucfirst( $rel ) ),
			'relation_key'      => $rel,
			'primary_name'      => (string) ( $r['primary_name'] ?? '' ),
			'primary_user_id'   => (int) ( $r['primary_user_id'] ?? 0 ),
			'family_unit_id'    => $r['family_unit_id'] ? (int) $r['family_unit_id'] : null,
			'family_size'       => (int) ( $r['family_size'] ?? 1 ),
			'membership_status' => isset( $status_labels[ $status_key ] ) ? $status_labels[ $status_key ] : ucfirst( $status_key ),
			'membership_status_key' => $status_key,
			'plan'              => $has_membership
				? ( $plan_labels[ $plan_ ] ?? $plan_ )
				: '',
			'start_date'        => self::clean_date( $r['start_date'] ?? '' ),
			'end_date'          => self::clean_date( $r['end_date'] ?? '' ),
			'auto_renew'        => $has_membership ? ( (int) $r['auto_renew'] === 1 ? __( 'Yes', 'bricks-child' ) : __( 'No', 'bricks-child' ) ) : '',
			'uae_emirate'       => (string) ( $r['uae_emirate'] ?? '' ),
			'native_city'       => (string) ( $r['native_city'] ?? '' ),
			'native_state'      => (string) ( $r['native_state'] ?? '' ),
			'gotra'             => (string) ( $r['gotra'] ?? '' ),
			'current_status'    => $occ_labels[ $occ ] ?? $occ,
			'gender'            => $gender_labels[ $gen ] ?? $gen,
			'age'              => null !== $dob ? (string) self::age_from_dob( $dob ) : '',
			'date_of_birth'    => $dob,
			'activation_status' => ( 'deactivated' === ( $r['activation_status'] ?? '' ) )
				? __( 'Deactivated', 'bricks-child' )
				: __( 'Active', 'bricks-child' ),
			'member_since'      => self::clean_date( isset( $r['member_since'] ) ? substr( (string) $r['member_since'], 0, 10 ) : '' ),
			'approved_at'       => self::clean_date( isset( $r['approved_at'] ) ? substr( (string) $r['approved_at'], 0, 10 ) : '' ),
		);
	}

	private static function clean_date( $value ) {
		$value = (string) $value;
		if ( '' === $value || 0 === strpos( $value, '0000-00-00' ) ) {
			return null;
		}
		return $value;
	}

	private static function age_from_dob( $dob ) {
		try {
			$birth = new DateTime( $dob );
			$now   = new DateTime( gmdate( 'Y-m-d', self::today_ts() ) );
			return (int) $birth->diff( $now )->y;
		} catch ( Exception $e ) {
			return 0;
		}
	}
}
