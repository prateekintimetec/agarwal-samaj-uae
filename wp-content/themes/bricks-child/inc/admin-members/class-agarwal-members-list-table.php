<?php
/**
 * Admin listing / search / filter for members (native WP_List_Table).
 *
 * Mirrors the pattern Module B established in
 * inc/membership-requests/class-agarwal-request-list-table.php (status
 * views, search box, per-row actions) for consistency — no code shared or
 * imported across module boundaries.
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

class Agarwal_Members_List_Table extends WP_List_Table {

	public function __construct() {
		parent::__construct(
			array(
				'singular' => 'member',
				'plural'   => 'members',
				'ajax'     => false,
			)
		);
	}

	public function get_columns() {
		return array(
			'cb'              => '<input type="checkbox" />',
			'first_name'      => __( 'First Name', 'bricks-child' ),
			'last_name'       => __( 'Last Name', 'bricks-child' ),
			'gotra'           => __( 'Gotra', 'bricks-child' ),
			'email'           => __( 'Email', 'bricks-child' ),
			'role'            => __( 'Role', 'bricks-child' ),
			// One plain-language column replacing the old "Status" +
			// "Membership" pair (see Agarwal_Member_Membership_Context).
			'member_state'    => __( 'Member state', 'bricks-child' ),
			'welcome'         => __( 'Welcome email', 'bricks-child' ),
			'user_registered' => __( 'Registered', 'bricks-child' ),
		);
	}

	protected function get_bulk_actions() {
		return array(
			Agarwal_Welcome_Emails_Admin::BULK_SEND   => __( 'Send welcome email (set password)', 'bricks-child' ),
			Agarwal_Welcome_Emails_Admin::BULK_RESEND => __( 'Resend welcome email', 'bricks-child' ),
		);
	}

	protected function column_cb( $item ) {
		return sprintf( '<input type="checkbox" name="member[]" value="%d" />', (int) $item->ID );
	}

	public function get_sortable_columns() {
		return array(
			// first/last name aren't first-class WP_User_Query orderby columns;
			// display_name is the closest and drives the default sort.
			'first_name'      => array( 'display_name', true ),
			'email'           => array( 'user_email', false ),
			'user_registered' => array( 'user_registered', false ),
		);
	}

	protected function get_primary_column_name() {
		return 'first_name';
	}

	/**
	 * Status view links (All / Active / Deactivated) with counts. Preserves
	 * the current role filter when switching status views.
	 */
	protected function get_views() {
		$current = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : '';
		$role    = isset( $_GET['role'] ) ? sanitize_key( wp_unslash( $_GET['role'] ) ) : '';

		$base = remove_query_arg( array( 'status', 'paged' ) );
		if ( $role ) {
			$base = add_query_arg( 'role', $role, $base );
		}

		$role_arg = $role ? array( 'role' => $role ) : array();

		$counts = array(
			''                                        => Agarwal_Member_Status::count( $role_arg ),
			Agarwal_Member_Status::STATUS_ACTIVE       => Agarwal_Member_Status::count( $role_arg + array( 'status' => Agarwal_Member_Status::STATUS_ACTIVE ) ),
			Agarwal_Member_Status::STATUS_DEACTIVATED  => Agarwal_Member_Status::count( $role_arg + array( 'status' => Agarwal_Member_Status::STATUS_DEACTIVATED ) ),
		);

		$labels = array(
			''                                       => __( 'All', 'bricks-child' ),
			Agarwal_Member_Status::STATUS_ACTIVE      => __( 'Active', 'bricks-child' ),
			Agarwal_Member_Status::STATUS_DEACTIVATED => __( 'Deactivated', 'bricks-child' ),
		);

		$views = array();
		foreach ( $labels as $status => $label ) {
			$url              = '' === $status ? $base : add_query_arg( 'status', $status, $base );
			$class            = ( $current === $status ) ? ' class="current"' : '';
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

	/**
	 * Role dropdown filter, rendered in the tablenav.
	 */
	protected function extra_tablenav( $which ) {
		if ( 'top' !== $which ) {
			return;
		}

		$current = isset( $_GET['role'] ) ? sanitize_key( wp_unslash( $_GET['role'] ) ) : '';

		$role_labels = array();
		foreach ( Agarwal_Member_Status::member_roles() as $slug ) {
			$role_obj              = get_role( $slug );
			$name                  = translate_user_role( ucfirst( str_replace( '_', ' ', $slug ) ) );
			$role_labels[ $slug ]  = $name;
			unset( $role_obj );
		}

		echo '<div class="alignleft actions">';
		echo '<label class="screen-reader-text" for="filter-by-role">' . esc_html__( 'Filter by role', 'bricks-child' ) . '</label>';
		echo '<select name="role" id="filter-by-role">';
		printf(
			'<option value=""%s>%s</option>',
			selected( $current, '', false ),
			esc_html__( 'All roles', 'bricks-child' )
		);
		foreach ( $role_labels as $slug => $label ) {
			printf(
				'<option value="%s"%s>%s</option>',
				esc_attr( $slug ),
				selected( $current, $slug, false ),
				esc_html( $label )
			);
		}
		echo '</select>';
		submit_button( __( 'Filter', 'bricks-child' ), '', 'filter_action', false );
		echo '</div>';
	}

	public function prepare_items() {
		$per_page     = 20;
		$current_page = $this->get_pagenum();

		$status  = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : '';
		$role    = isset( $_GET['role'] ) ? sanitize_key( wp_unslash( $_GET['role'] ) ) : '';
		$search  = isset( $_REQUEST['s'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['s'] ) ) : '';
		$orderby = isset( $_GET['orderby'] ) ? sanitize_key( wp_unslash( $_GET['orderby'] ) ) : 'display_name';
		$order   = isset( $_GET['order'] ) ? sanitize_key( wp_unslash( $_GET['order'] ) ) : 'asc';

		$filters = array(
			'status'  => $status,
			'role'    => $role,
			'search'  => $search,
			'orderby' => $orderby,
			'order'   => $order,
		);

		$this->items = Agarwal_Member_Status::query(
			$filters + array(
				'number' => $per_page,
				'offset' => ( $current_page - 1 ) * $per_page,
			)
		);

		$total = Agarwal_Member_Status::count( $filters );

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
			case 'last_name':
				$last = get_user_meta( $item->ID, 'last_name', true );
				return $last ? esc_html( $last ) : '&#8212;';

			case 'gotra':
				$gotra = get_user_meta( $item->ID, '_agarwal_profile_gotra', true );
				return $gotra ? esc_html( $gotra ) : '&#8212;';

			case 'email':
				return esc_html( $item->user_email );

			case 'member_state':
				$state = Agarwal_Member_Membership_Context::effective_state_for_user( $item->ID );
				$colors = array(
					Agarwal_Member_Membership_Context::STATE_DEACTIVATED => '#b32d2e',
					Agarwal_Member_Membership_Context::STATE_ACTIVE      => '#1a7f37',
					Agarwal_Member_Membership_Context::STATE_OVERDUE     => '#bd8600',
					Agarwal_Member_Membership_Context::STATE_ENDED       => '#8a6d3b',
					Agarwal_Member_Membership_Context::STATE_PENDING     => '#646970',
				);
				$color = $colors[ $state['slug'] ] ?? '#646970';
				$weight = Agarwal_Member_Membership_Context::STATE_DEACTIVATED === $state['slug'] ? '600' : '400';
				return sprintf(
					'<span style="color:%s;font-weight:%s;">%s</span>',
					esc_attr( $color ),
					esc_attr( $weight ),
					esc_html( $state['label'] )
				);

			case 'role':
				$family_label = Agarwal_Family_Role_Label::label_for( $item->ID );
				if ( '' !== $family_label ) {
					return esc_html( $family_label );
				}
				$roles = array_intersect( Agarwal_Member_Status::member_roles(), (array) $item->roles );
				$names = array_map(
					static function ( $slug ) {
						return translate_user_role( ucfirst( str_replace( '_', ' ', $slug ) ) );
					},
					$roles
				);
				return esc_html( $names ? implode( ', ', $names ) : '—' );

			case 'welcome':
				return Agarwal_Welcome_Emails_Admin::column_text( $item->ID );

			case 'user_registered':
				return $item->user_registered
					? esc_html( mysql2date( 'Y-m-d', $item->user_registered ) )
					: '&#8212;';

			default:
				return '';
		}
	}

	/**
	 * First-name column carries the row actions (Activate / Deactivate).
	 * Falls back to the display name / login for legacy accounts that have no
	 * `first_name` meta.
	 */
	protected function column_first_name( $item ) {
		$first = get_user_meta( $item->ID, 'first_name', true );
		$name  = $first ? $first : ( $item->display_name ? $item->display_name : $item->user_login );
		$deactivated = Agarwal_Member_Status::is_deactivated( $item->ID );

		$actions = array();

		$actions['edit'] = sprintf(
			'<a href="%s">%s</a>',
			esc_url( get_edit_user_link( $item->ID ) ),
			esc_html__( 'Edit user', 'bricks-child' )
		);

		if ( $deactivated ) {
			$activate_url = wp_nonce_url(
				add_query_arg(
					array( 'action' => 'agarwal_activate_member', 'user' => $item->ID ),
					admin_url( 'admin-post.php' )
				),
				'agarwal_activate_member_' . $item->ID
			);
			$actions['activate'] = sprintf(
				'<a href="%s" onclick="return confirm(\'%s\');">%s</a>',
				esc_url( $activate_url ),
				esc_js( __( 'Reactivate this member and allow them to log in again?', 'bricks-child' ) ),
				esc_html__( 'Activate', 'bricks-child' )
			);
		} else {
			$deactivate_url = add_query_arg(
				array( 'page' => Agarwal_Members_Admin::PAGE_SLUG, 'view' => 'deactivate', 'user' => $item->ID ),
				admin_url( 'admin.php' )
			);
			$actions['deactivate'] = sprintf(
				'<a href="%s" style="color:#b32d2e;">%s</a>',
				esc_url( $deactivate_url ),
				esc_html__( 'Deactivate', 'bricks-child' )
			);
		}

		// Only the one administrator named in wp-config.php sees this.
		if ( in_array( 'non_paid_member', (array) $item->roles, true ) && Agarwal_Paid_Upgrade::user_can_upgrade( get_current_user_id() ) && Agarwal_Paid_Upgrade::is_primary_or_solo( $item->ID ) ) {
			$paid_url = wp_nonce_url(
				add_query_arg(
					array( 'action' => Agarwal_Paid_Upgrade::ACTION, 'user' => $item->ID ),
					admin_url( 'admin-post.php' )
				),
				Agarwal_Paid_Upgrade::ACTION . '_' . $item->ID
			);
			$actions['mark_paid'] = sprintf(
				'<a href="%s" onclick="return confirm(\'%s\');">%s</a>',
				esc_url( $paid_url ),
				esc_js( __( 'Mark this member as paid? If they are the primary member, their whole family becomes paid too.', 'bricks-child' ) ),
				esc_html__( 'Mark as paid', 'bricks-child' )
			);
		}

		return sprintf( '<strong>%s</strong>%s', esc_html( $name ), $this->row_actions( $actions ) );
	}

	public function no_items() {
		esc_html_e( 'No members found.', 'bricks-child' );
	}
}
