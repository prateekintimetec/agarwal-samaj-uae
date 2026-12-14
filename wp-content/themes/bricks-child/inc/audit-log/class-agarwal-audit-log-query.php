<?php
/**
 * Admin Activity Log (Module 7) — read-only query / filter builder over
 * wp_agarwal_audit_log.
 *
 * -------------------------------------------------------------------------
 * READ-ONLY. This class never writes to wp_agarwal_audit_log (the write path
 * is Foundation's agarwal_log_activity()). It builds ONE prepared SELECT with
 * WHERE clauses against the audit-log table and resolves the actor display
 * name + a best-effort object link in PHP (a cheap get_userdata() lookup, WP
 * caches it) rather than JOINing the users table into every query.
 *
 * -------------------------------------------------------------------------
 * ACCESS  (build plan Section 2 — "reused for the audit log (admin-only)",
 * enforced server-side in the data layer, not just a hidden menu)
 * -------------------------------------------------------------------------
 * run() / export_rows() return WP_Error('forbidden') for any user without
 * `manage_options` — so a non-admin hitting the CSV export URL directly gets
 * nothing. The pure builders (build_where / build_sql) carry no gate so they
 * stay unit-testable.
 *
 * -------------------------------------------------------------------------
 * FILTER / COLUMN SET IS A DERIVED DEFAULT
 * -------------------------------------------------------------------------
 * No BRD enumerating the exact viewer fields is in this repo (see build plan
 * Section 148). The chosen set — actor, module, action, object_type, a
 * created_at date range, and free-text search over `description` — is
 * documented in session-logs/audit-log-viewer.md and flagged for the user to
 * confirm against the real BRD (same discipline Modules F and G used).
 */

defined( 'ABSPATH' ) || exit;

class Agarwal_Audit_Log_Query {

	const CAPABILITY       = 'manage_options';
	const MAX_EXPORT       = 50000;
	const DEFAULT_PER_PAGE = 50;

	/** Sentinel used by the `actor` filter to mean actor_user_id = 0. */
	const ACTOR_SYSTEM = 'system';

	/**
	 * Paginated result set for the on-screen list table.
	 *
	 * @param array $filters Normalised (see sanitize_filters()).
	 * @param array $opts    page, per_page, orderby, order.
	 * @return array|WP_Error { rows: array[], total: int, page: int, per_page: int, pages: int }
	 */
	public static function run( array $filters, array $opts = array() ) {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return new WP_Error( 'forbidden', __( 'You do not have permission to view the activity log.', 'bricks-child' ) );
		}

		$filters = self::sanitize_filters( $filters );

		$page     = max( 1, (int) ( $opts['page'] ?? 1 ) );
		$per_page = (int) ( $opts['per_page'] ?? self::DEFAULT_PER_PAGE );
		$per_page = ( $per_page > 0 && $per_page <= 500 ) ? $per_page : self::DEFAULT_PER_PAGE;

		$total = self::count( $filters );

		$rows = self::fetch(
			$filters,
			array(
				'orderby' => $opts['orderby'] ?? 'timestamp',
				'order'   => $opts['order'] ?? 'desc',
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
	 * The full filtered result set (capped at MAX_EXPORT), for CSV export.
	 *
	 * @return array[]|WP_Error
	 */
	public static function export_rows( array $filters, array $opts = array() ) {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return new WP_Error( 'forbidden', __( 'You do not have permission to export the activity log.', 'bricks-child' ) );
		}

		$filters = self::sanitize_filters( $filters );

		return self::fetch(
			$filters,
			array(
				'orderby' => $opts['orderby'] ?? 'timestamp',
				'order'   => $opts['order'] ?? 'desc',
				'limit'   => self::MAX_EXPORT,
				'offset'  => 0,
			)
		);
	}

	/**
	 * Total matching rows. No gate — callers that expose it must gate.
	 */
	public static function count( array $filters ) {
		global $wpdb;
		$built = self::build_sql( self::sanitize_filters( $filters ), array(), true );
		$sql   = $built['params'] ? $wpdb->prepare( $built['sql'], $built['params'] ) : $built['sql'];
		return (int) $wpdb->get_var( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	/* ------------------------------------------------------------------ *
	 * Filter option sources (for the screen's dropdowns) — reflect the
	 * module / action / object_type values actually present in the log.
	 * ------------------------------------------------------------------ */

	/** @return string[] distinct `module` values, sorted. */
	public static function distinct_modules() {
		return self::distinct_column( 'module' );
	}

	/** @return string[] distinct `action` values, sorted. */
	public static function distinct_actions() {
		return self::distinct_column( 'action' );
	}

	/** @return string[] distinct non-null `object_type` values, sorted. */
	public static function distinct_object_types() {
		return self::distinct_column( 'object_type' );
	}

	private static function distinct_column( $column ) {
		global $wpdb;
		$column = in_array( $column, array( 'module', 'action', 'object_type' ), true ) ? $column : 'module';
		$table  = $wpdb->prefix . 'agarwal_audit_log';
		$vals   = $wpdb->get_col( "SELECT DISTINCT {$column} FROM {$table} WHERE {$column} IS NOT NULL AND {$column} <> '' ORDER BY {$column} ASC" ); // phpcs:ignore WordPress.DB.PreparedSQL
		return array_map( 'strval', (array) $vals );
	}

	/**
	 * Distinct actors present in the log, as [ value => label ] ready for a
	 * <select>. `system` (actor_user_id = 0) is included when present.
	 *
	 * @return array<string,string>
	 */
	public static function actors() {
		global $wpdb;
		$table = $wpdb->prefix . 'agarwal_audit_log';
		$ids   = array_map( 'intval', (array) $wpdb->get_col( "SELECT DISTINCT actor_user_id FROM {$table} ORDER BY actor_user_id ASC" ) );

		$out = array();
		foreach ( $ids as $id ) {
			if ( 0 === $id ) {
				$out[ self::ACTOR_SYSTEM ] = __( 'System', 'bricks-child' );
				continue;
			}
			$user = get_userdata( $id );
			$out[ (string) $id ] = $user
				? sprintf( '%s (#%d)', $user->display_name, $id )
				/* translators: %d: user ID of a deleted WordPress user. */
				: sprintf( __( 'Deleted user #%d', 'bricks-child' ), $id );
		}
		return $out;
	}

	/* ------------------------------------------------------------------ *
	 * SQL
	 * ------------------------------------------------------------------ */

	private static function fetch( array $filters, array $opts ) {
		global $wpdb;
		$built = self::build_sql( $filters, $opts, false );
		$sql   = $built['params'] ? $wpdb->prepare( $built['sql'], $built['params'] ) : $built['sql'];
		$raw   = $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL

		$rows = array();
		foreach ( (array) $raw as $r ) {
			$rows[] = self::shape_row( $r );
		}
		return $rows;
	}

	/**
	 * Build the log SELECT (or COUNT) with a flat placeholder list.
	 *
	 * Pure and side-effect-free so WHERE construction is directly testable.
	 *
	 * @param array $filters    Normalised.
	 * @param array $opts        orderby ('timestamp'), order, limit, offset (ignored when $count_only).
	 * @param bool  $count_only
	 * @return array{sql:string,params:array}
	 */
	public static function build_sql( array $filters, array $opts, $count_only ) {
		global $wpdb;
		$table = $wpdb->prefix . 'agarwal_audit_log';

		list( $where_sql, $params ) = self::build_where( $filters );

		if ( $count_only ) {
			return array(
				'sql'    => "SELECT COUNT(*) FROM {$table} WHERE {$where_sql}",
				'params' => $params,
			);
		}

		$dir = ( isset( $opts['order'] ) && 'asc' === strtolower( (string) $opts['order'] ) ) ? 'ASC' : 'DESC';
		// `timestamp` is the only sortable column; `id` is a stable tiebreaker
		// (monotonic with created_at, so pagination never drops/dupes a row).
		$order = "ORDER BY created_at {$dir}, id {$dir}";

		$limit  = max( 0, (int) ( $opts['limit'] ?? self::DEFAULT_PER_PAGE ) );
		$offset = max( 0, (int) ( $opts['offset'] ?? 0 ) );

		$sql      = "SELECT * FROM {$table} WHERE {$where_sql} {$order} LIMIT %d OFFSET %d";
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
		global $wpdb;

		$f = self::sanitize_filters( $filters );

		$clauses = array( '1=1' );
		$params  = array();

		if ( self::ACTOR_SYSTEM === $f['actor'] ) {
			$clauses[] = 'actor_user_id = 0';
		} elseif ( '' !== $f['actor'] ) {
			$clauses[] = 'actor_user_id = %d';
			$params[]  = (int) $f['actor'];
		}

		if ( '' !== $f['module'] ) {
			$clauses[] = 'module = %s';
			$params[]  = $f['module'];
		}

		if ( '' !== $f['action'] ) {
			$clauses[] = 'action = %s';
			$params[]  = $f['action'];
		}

		if ( '' !== $f['object_type'] ) {
			$clauses[] = 'object_type = %s';
			$params[]  = $f['object_type'];
		}

		if ( '' !== $f['date_from'] ) {
			$clauses[] = 'created_at >= %s';
			$params[]  = $f['date_from'] . ' 00:00:00';
		}
		if ( '' !== $f['date_to'] ) {
			$clauses[] = 'created_at <= %s';
			$params[]  = $f['date_to'] . ' 23:59:59';
		}

		if ( '' !== $f['search'] ) {
			$clauses[] = 'description LIKE %s';
			$params[]  = '%' . $wpdb->esc_like( $f['search'] ) . '%';
		}

		return array( implode( ' AND ', $clauses ), $params );
	}

	/* ------------------------------------------------------------------ *
	 * Normalisation
	 * ------------------------------------------------------------------ */

	/**
	 * Whitelist + type every filter field this module reads. Idempotent.
	 *
	 * @param array $raw Usually (array) $_GET.
	 * @return array
	 */
	public static function sanitize_filters( array $raw ) {
		$actor = '';
		if ( isset( $raw['actor'] ) ) {
			$candidate = is_array( $raw['actor'] ) ? '' : trim( (string) wp_unslash( $raw['actor'] ) );
			if ( self::ACTOR_SYSTEM === $candidate ) {
				$actor = self::ACTOR_SYSTEM;
			} elseif ( ctype_digit( $candidate ) && (int) $candidate > 0 ) {
				$actor = (string) (int) $candidate;
			}
		}

		return array(
			'actor'       => $actor,
			'module'      => isset( $raw['module'] ) && ! is_array( $raw['module'] ) ? sanitize_key( wp_unslash( $raw['module'] ) ) : '',
			'action'      => isset( $raw['action'] ) && ! is_array( $raw['action'] ) ? sanitize_key( wp_unslash( $raw['action'] ) ) : '',
			'object_type' => isset( $raw['object_type'] ) && ! is_array( $raw['object_type'] ) ? sanitize_key( wp_unslash( $raw['object_type'] ) ) : '',
			'date_from'   => self::clean_date_input( $raw['date_from'] ?? '' ),
			'date_to'     => self::clean_date_input( $raw['date_to'] ?? '' ),
			'search'      => isset( $raw['s'] ) && ! is_array( $raw['s'] )
				? sanitize_text_field( wp_unslash( $raw['s'] ) )
				: ( isset( $raw['search'] ) && ! is_array( $raw['search'] ) ? sanitize_text_field( wp_unslash( $raw['search'] ) ) : '' ),
		);
	}

	/** Accept only a strict Y-m-d string; anything else becomes ''. */
	private static function clean_date_input( $value ) {
		if ( is_array( $value ) ) {
			return '';
		}
		$value = trim( (string) wp_unslash( $value ) );
		if ( '' === $value ) {
			return '';
		}
		$d = DateTime::createFromFormat( 'Y-m-d', $value );
		return ( $d && $d->format( 'Y-m-d' ) === $value ) ? $value : '';
	}

	/* ------------------------------------------------------------------ *
	 * Row shaping
	 * ------------------------------------------------------------------ */

	/**
	 * Turn a raw DB row into display-ready values: actor name (+ profile
	 * link), a best-effort object link, and a pretty-printed meta blob.
	 *
	 * @param array $r
	 * @return array
	 */
	public static function shape_row( array $r ) {
		$actor_id = (int) ( $r['actor_user_id'] ?? 0 );
		$obj_type = isset( $r['object_type'] ) && '' !== (string) $r['object_type'] ? (string) $r['object_type'] : null;
		$obj_id   = isset( $r['object_id'] ) && null !== $r['object_id'] && '' !== (string) $r['object_id'] ? (int) $r['object_id'] : null;

		list( $actor_name, $actor_link ) = self::resolve_actor( $actor_id );
		list( $obj_label, $obj_link )    = self::resolve_object( $obj_type, $obj_id );

		$meta_raw    = isset( $r['meta_json'] ) && null !== $r['meta_json'] ? (string) $r['meta_json'] : '';
		$meta_pretty = self::pretty_json( $meta_raw );

		$meta_decoded = json_decode( $meta_raw, true );
		$meta_decoded = is_array( $meta_decoded ) ? $meta_decoded : array();

		$module = (string) ( $r['module'] ?? '' );
		$action = (string) ( $r['action'] ?? '' );

		$humanize_ok    = class_exists( 'Agarwal_Audit_Log_Humanize' );
		$module_label   = $humanize_ok ? Agarwal_Audit_Log_Humanize::module( $module ) : $module;
		$action_label   = $humanize_ok ? Agarwal_Audit_Log_Humanize::action( $action ) : $action;
		$obj_type_label = $humanize_ok ? Agarwal_Audit_Log_Humanize::object_type( (string) $obj_type ) : (string) $obj_type;
		$meta_rows      = $humanize_ok ? Agarwal_Audit_Log_Humanize::meta_rows( $meta_decoded ) : array();

		// Re-label the object using the friendly type name ("Membership request #42").
		if ( '' !== $obj_label && null !== $obj_type && '' !== $obj_type_label ) {
			$obj_label = null !== $obj_id ? sprintf( '%s #%d', $obj_type_label, $obj_id ) : $obj_type_label;
		}

		return array(
			'id'                => (int) ( $r['id'] ?? 0 ),
			'created_at'        => (string) ( $r['created_at'] ?? '' ),
			'timestamp_display' => self::format_timestamp( $r['created_at'] ?? '' ),
			'actor_user_id'     => $actor_id,
			'actor_name'        => $actor_name,
			'actor_link'        => $actor_link,
			'module'            => $module,
			'module_label'      => $module_label,
			'action'            => $action,
			'action_label'      => $action_label,
			'object_type'       => (string) ( $obj_type ?? '' ),
			'object_type_label' => $obj_type_label,
			'object_id'         => $obj_id,
			'object_label'      => $obj_label,
			'object_link'       => $obj_link,
			'description'       => (string) ( $r['description'] ?? '' ),
			'meta'              => $meta_decoded,
			'meta_json'         => $meta_raw,
			'meta_pretty'       => $meta_pretty,
			'meta_rows'         => $meta_rows,
		);
	}

	/** @return array{0:string,1:?string} [ display name, profile edit URL|null ] */
	private static function resolve_actor( $actor_id ) {
		if ( 0 === (int) $actor_id ) {
			return array( __( 'System', 'bricks-child' ), null );
		}
		$user = get_userdata( (int) $actor_id );
		if ( ! $user ) {
			/* translators: %d: user ID of a deleted WordPress user. */
			return array( sprintf( __( 'Deleted user #%d', 'bricks-child' ), (int) $actor_id ), null );
		}
		$link = function_exists( 'get_edit_user_link' ) ? get_edit_user_link( (int) $actor_id ) : '';
		return array( $user->display_name, $link ?: null );
	}

	/**
	 * Best-effort link to the underlying object. Only the cases where a
	 * wp-admin destination trivially exists are linked; everything else is
	 * plain "type #id" text.
	 *
	 * @return array{0:string,1:?string} [ label, URL|null ]
	 */
	private static function resolve_object( $type, $id ) {
		if ( null === $type ) {
			return array( '', null );
		}

		$label = null !== $id ? sprintf( '%s #%d', $type, $id ) : $type;

		if ( null === $id ) {
			return array( $label, null );
		}

		switch ( $type ) {
			case 'user':
				$link = get_edit_user_link( $id );
				return array( $label, $link ?: null );

			case 'membership_request':
				// No per-row screen; link to the requests list.
				return array(
					$label,
					admin_url( 'admin.php?page=agarwal-membership-requests' ),
				);

			default:
				return array( $label, null );
		}
	}

	/** Site-timezone timestamp. created_at is stored via current_time('mysql'). */
	private static function format_timestamp( $mysql ) {
		$mysql = (string) $mysql;
		if ( '' === $mysql || 0 === strpos( $mysql, '0000-00-00' ) ) {
			return '';
		}
		return mysql2date( 'Y-m-d H:i:s', $mysql );
	}

	/** Pretty-print a JSON string; return '' if it isn't decodable JSON. */
	public static function pretty_json( $raw ) {
		$raw = (string) $raw;
		if ( '' === $raw ) {
			return '';
		}
		$decoded = json_decode( $raw, true );
		if ( null === $decoded && JSON_ERROR_NONE !== json_last_error() ) {
			return $raw; // Not valid JSON — show it verbatim rather than hide it.
		}
		return (string) wp_json_encode( $decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
	}
}
