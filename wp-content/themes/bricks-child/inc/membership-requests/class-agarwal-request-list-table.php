<?php
/**
 * Admin listing/search for membership requests (native WP_List_Table).
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

class Agarwal_Request_List_Table extends WP_List_Table {

	public function __construct() {
		parent::__construct(
			array(
				'singular' => 'membership_request',
				'plural'   => 'membership_requests',
				'ajax'     => false,
			)
		);
	}

	public function get_columns() {
		return array(
			'first_name' => __( 'First Name', 'bricks-child' ),
			'last_name'  => __( 'Last Name', 'bricks-child' ),
			'gotra'      => __( 'Gotra', 'bricks-child' ),
			'email'      => __( 'Email', 'bricks-child' ),
			'status'     => __( 'Status', 'bricks-child' ),
			'quick_actions' => __( 'Actions', 'bricks-child' ),
			'created_at' => __( 'Requested', 'bricks-child' ),
			'decided_at' => __( 'Decided', 'bricks-child' ),
		);
	}

	public function get_sortable_columns() {
		return array(
			'first_name' => array( 'first_name', false ),
			'last_name'  => array( 'last_name', false ),
			'gotra'      => array( 'gotra', false ),
			'email'      => array( 'email', false ),
			'status'     => array( 'status', false ),
			'created_at' => array( 'created_at', true ),
		);
	}

	/**
	 * Which column carries the row-action links + gets the bold treatment.
	 */
	protected function get_primary_column_name() {
		return 'first_name';
	}

	protected function get_views() {
		$current = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : '';
		$base    = remove_query_arg( 'status' );

		$counts = array(
			''                                       => Agarwal_Membership_Requests::count(),
			Agarwal_Membership_Requests::STATUS_PENDING  => Agarwal_Membership_Requests::count( array( 'status' => Agarwal_Membership_Requests::STATUS_PENDING ) ),
			Agarwal_Membership_Requests::STATUS_APPROVED => Agarwal_Membership_Requests::count( array( 'status' => Agarwal_Membership_Requests::STATUS_APPROVED ) ),
			Agarwal_Membership_Requests::STATUS_REJECTED => Agarwal_Membership_Requests::count( array( 'status' => Agarwal_Membership_Requests::STATUS_REJECTED ) ),
		);

		$labels = array(
			''       => __( 'All', 'bricks-child' ),
			Agarwal_Membership_Requests::STATUS_PENDING  => __( 'Pending', 'bricks-child' ),
			Agarwal_Membership_Requests::STATUS_APPROVED => __( 'Approved', 'bricks-child' ),
			Agarwal_Membership_Requests::STATUS_REJECTED => __( 'Rejected', 'bricks-child' ),
		);

		$views = array();
		foreach ( $labels as $status => $label ) {
			$url             = '' === $status ? $base : add_query_arg( 'status', $status, $base );
			$class           = ( $current === $status ) ? ' class="current"' : '';
			$views[ $status ] = sprintf(
				'<a href="%s"%s>%s <span class="count">(%d)</span></a>',
				esc_url( $url ),
				$class,
				esc_html( $label ),
				$counts[ $status ]
			);
		}

		return $views;
	}

	public function prepare_items() {
		$per_page     = 20;
		$current_page = $this->get_pagenum();
		$status       = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : '';
		$search       = isset( $_REQUEST['s'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['s'] ) ) : '';
		$orderby      = isset( $_GET['orderby'] ) ? sanitize_key( wp_unslash( $_GET['orderby'] ) ) : 'created_at';
		$order        = isset( $_GET['order'] ) ? sanitize_key( wp_unslash( $_GET['order'] ) ) : 'desc';

		$args = array(
			'status'  => $status,
			'search'  => $search,
			'number'  => $per_page,
			'offset'  => ( $current_page - 1 ) * $per_page,
			'orderby' => $orderby,
			'order'   => $order,
		);

		$this->items = Agarwal_Membership_Requests::query( $args );

		$total = Agarwal_Membership_Requests::count( array( 'status' => $status, 'search' => $search ) );

		$this->_column_headers = array( $this->get_columns(), array(), $this->get_sortable_columns() );

		$this->set_pagination_args(
			array(
				'total_items' => $total,
				'per_page'    => $per_page,
				'total_pages' => (int) ceil( $total / $per_page ),
			)
		);
	}

	protected function column_default( $item, $column_name ) {
		switch ( $column_name ) {
			case 'created_at':
			case 'decided_at':
				return $item->$column_name ? esc_html( mysql2date( 'Y-m-d H:i', $item->$column_name ) ) : '&#8212;';
			case 'status':
				return esc_html( ucfirst( $item->status ) );
			default:
				return esc_html( $item->$column_name );
		}
	}

	/** Nonce'd admin-post.php URL that approves this request in one click. */
	private function approve_url( $item ) {
		return wp_nonce_url(
			add_query_arg(
				array( 'action' => 'agarwal_approve_request', 'id' => $item->id ),
				admin_url( 'admin-post.php' )
			),
			'agarwal_approve_request_' . $item->id
		);
	}

	/** URL of the reject-with-remark sub-view for this request. */
	private function reject_url( $item ) {
		return add_query_arg(
			array( 'page' => 'agarwal-membership-requests', 'view' => 'reject', 'id' => $item->id ),
			admin_url( 'admin.php' )
		);
	}

	/**
	 * Email + a warning note when this (pending) request's email was
	 * rejected before, so an admin reviewing a re-registration sees the
	 * history without opening the reject form.
	 */
	protected function column_email( $item ) {
		$out = esc_html( $item->email );

		if ( Agarwal_Membership_Requests::STATUS_PENDING === $item->status ) {
			$prior = Agarwal_Membership_Requests::previous_rejection( $item->email, $item->id );

			if ( $prior ) {
				$out .= sprintf(
					'<br><span class="description" style="color:#b32d2e;">%s</span>',
					esc_html(
						sprintf(
							/* translators: 1: date of the earlier rejection, 2: the reason given */
							__( 'Previously rejected on %1$s: "%2$s"', 'bricks-child' ),
							mysql2date( 'Y-m-d', $prior->decided_at ),
							$prior->remark
						)
					)
				);
			}
		}

		return $out;
	}

	protected function column_first_name( $item ) {
		$actions = array();

		if ( Agarwal_Membership_Requests::STATUS_PENDING === $item->status ) {
			// NB: the action keys become the row-action <span> class names.
			// Avoid the bare `approve` / `reject` keys — WP core's admin CSS
			// ships `.approve { display: none }` (it's for comment moderation,
			// only shown on `.unapproved` rows), which would hide our Approve
			// link on this non-comment list table. Prefix to dodge that.
			$actions['agarwal-approve'] = sprintf(
				'<a href="%s" onclick="return confirm(\'%s\');">%s</a>',
				esc_url( $this->approve_url( $item ) ),
				esc_js( __( 'Approve this request and create the member account?', 'bricks-child' ) ),
				esc_html__( 'Approve', 'bricks-child' )
			);
			$actions['agarwal-reject'] = sprintf( '<a href="%s">%s</a>', esc_url( $this->reject_url( $item ) ), esc_html__( 'Reject', 'bricks-child' ) );
		}

		return sprintf( '<strong>%s</strong>%s', esc_html( $item->first_name ), $this->row_actions( $actions ) );
	}

	/**
	 * Dedicated always-visible Approve / Reject buttons (WP core only shows the
	 * row-action links above on hover — the site owner reported not finding
	 * them). Same nonce'd admin-post targets + reject-remark sub-view.
	 */
	protected function column_quick_actions( $item ) {
		if ( Agarwal_Membership_Requests::STATUS_PENDING !== $item->status ) {
			return '<span aria-hidden="true">&#8212;</span>';
		}

		return sprintf(
			'<a class="button button-primary button-small" href="%s" onclick="return confirm(\'%s\');">%s</a> '
			. '<a class="button button-small" href="%s">%s</a>',
			esc_url( $this->approve_url( $item ) ),
			esc_js( __( 'Approve this request and create the member account?', 'bricks-child' ) ),
			esc_html__( 'Approve', 'bricks-child' ),
			esc_url( $this->reject_url( $item ) ),
			esc_html__( 'Reject', 'bricks-child' )
		);
	}

	public function no_items() {
		esc_html_e( 'No membership requests found.', 'bricks-child' );
	}
}
