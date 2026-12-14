<?php
/**
 * Admin Activity Log (Module 7) — native WP_List_Table over the shaped rows
 * from Agarwal_Audit_Log_Query.
 *
 * Read-only. Sortable by timestamp only (default: newest first). meta_json is
 * shown per-row in an expandable <details> block, never dumped raw in a column.
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

class Agarwal_Audit_Log_List_Table extends WP_List_Table {

	const PER_PAGE = 50;

	/** @var array Normalised filters in effect (from sanitize_filters()). */
	private $filters = array();

	/** @var int Total matching rows. */
	private $total = 0;

	public function __construct() {
		parent::__construct(
			array(
				'singular' => 'activity_log_entry',
				'plural'   => 'activity_log_entries',
				'ajax'     => false,
			)
		);
	}

	public function get_columns() {
		// Non-technical column names (the DB columns keep their real names —
		// this is display only). Actor -> User, Module -> Area,
		// Action -> Activity, Object -> Related to.
		return array(
			'timestamp'   => __( 'Date &amp; time', 'bricks-child' ),
			'actor'       => __( 'User', 'bricks-child' ),
			'module'      => __( 'Area', 'bricks-child' ),
			'action'      => __( 'Activity', 'bricks-child' ),
			'object'      => __( 'Related to', 'bricks-child' ),
			'description' => __( 'Description', 'bricks-child' ),
			'details'     => __( 'Details', 'bricks-child' ),
		);
	}

	public function get_sortable_columns() {
		// Timestamp only — the build brief pins this. `true` => the initial
		// view is this column, descending.
		return array(
			'timestamp' => array( 'timestamp', true ),
		);
	}

	protected function get_primary_column_name() {
		return 'timestamp';
	}

	/** Read request state → query the data layer. */
	public function prepare_items() {
		$this->filters = Agarwal_Audit_Log_Query::sanitize_filters( (array) $_GET ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		$order = ( isset( $_GET['order'] ) && 'asc' === strtolower( (string) wp_unslash( $_GET['order'] ) ) ) ? 'asc' : 'desc'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		$result = Agarwal_Audit_Log_Query::run(
			$this->filters,
			array(
				'page'     => $this->get_pagenum(),
				'per_page' => self::PER_PAGE,
				'orderby'  => 'timestamp',
				'order'    => $order,
			)
		);

		if ( is_wp_error( $result ) ) {
			$this->items = array();
			$this->_column_headers = array( $this->get_columns(), array(), $this->get_sortable_columns() );
			$this->set_pagination_args( array( 'total_items' => 0, 'per_page' => self::PER_PAGE, 'total_pages' => 0 ) );
			return;
		}

		$this->items           = $result['rows'];
		$this->total           = $result['total'];
		$this->_column_headers = array( $this->get_columns(), array(), $this->get_sortable_columns() );

		$this->set_pagination_args(
			array(
				'total_items' => $result['total'],
				'per_page'    => self::PER_PAGE,
				'total_pages' => $result['pages'],
			)
		);
	}

	protected function column_default( $item, $column_name ) {
		switch ( $column_name ) {
			case 'module':
				return esc_html( $item['module_label'] ?? $item['module'] );
			case 'action':
				return esc_html( $item['action_label'] ?? $item['action'] );
			case 'description':
				return '' !== $item['description'] ? esc_html( $item['description'] ) : '&#8212;';
			default:
				return '&#8212;';
		}
	}

	protected function column_timestamp( $item ) {
		return $item['timestamp_display']
			? '<strong>' . esc_html( $item['timestamp_display'] ) . '</strong>'
			: '&#8212;';
	}

	protected function column_actor( $item ) {
		$name = esc_html( $item['actor_name'] );
		if ( ! empty( $item['actor_link'] ) ) {
			return sprintf( '<a href="%s">%s</a>', esc_url( $item['actor_link'] ), $name );
		}
		return $name;
	}

	protected function column_object( $item ) {
		if ( '' === $item['object_label'] ) {
			return '&#8212;';
		}
		$label = esc_html( $item['object_label'] );
		if ( ! empty( $item['object_link'] ) ) {
			return sprintf( '<a href="%s">%s</a>', esc_url( $item['object_link'] ), $label );
		}
		return $label;
	}

	protected function column_details( $item ) {
		$rows = isset( $item['meta_rows'] ) && is_array( $item['meta_rows'] ) ? $item['meta_rows'] : array();

		// Fall back to the raw-ish pretty blob only when the meta didn't decode
		// to an array (shouldn't happen for our own rows, but never hide data).
		if ( ! $rows ) {
			if ( '' === $item['meta_pretty'] ) {
				return '<span class="agarwal-audit-nometa">&#8212;</span>';
			}
			return sprintf(
				'<details class="agarwal-audit-meta"><summary>%s</summary><pre>%s</pre></details>',
				esc_html__( 'View', 'bricks-child' ),
				esc_html( $item['meta_pretty'] )
			);
		}

		$list = '';
		foreach ( $rows as $label => $value ) {
			$list .= sprintf(
				'<div class="agarwal-audit-meta__row"><dt>%s</dt><dd>%s</dd></div>',
				esc_html( $label ),
				esc_html( $value )
			);
		}

		return sprintf(
			'<details class="agarwal-audit-meta"><summary>%s</summary><dl class="agarwal-audit-meta__list">%s</dl></details>',
			esc_html__( 'View', 'bricks-child' ),
			$list
		);
	}

	public function no_items() {
		esc_html_e( 'No activity log entries match these filters.', 'bricks-child' );
	}
}
