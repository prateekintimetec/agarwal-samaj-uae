<?php
/**
 * Admin menu, page rendering, and activate/deactivate action handlers for
 * Admin Membership Management (Module E).
 */

defined( 'ABSPATH' ) || exit;

class Agarwal_Members_Admin {

	const CAPABILITY = 'manage_options'; // Native administrator only, per build plan Section 1.
	const PAGE_SLUG  = 'agarwal-members';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'register_menu' ) );
		add_action( 'admin_post_agarwal_activate_member', array( __CLASS__, 'handle_activate' ) );
		add_action( 'admin_post_agarwal_deactivate_member', array( __CLASS__, 'handle_deactivate' ) );
		add_action( 'admin_post_' . Agarwal_Paid_Upgrade::ACTION, array( __CLASS__, 'handle_mark_paid' ) );
	}

	public static function register_menu() {
		add_menu_page(
			__( 'Members', 'bricks-child' ),
			__( 'Members', 'bricks-child' ),
			self::CAPABILITY,
			self::PAGE_SLUG,
			array( __CLASS__, 'render_page' ),
			'dashicons-id',
			27
		);
	}

	public static function render_page() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'bricks-child' ) );
		}

		$view = isset( $_GET['view'] ) ? sanitize_key( wp_unslash( $_GET['view'] ) ) : 'list';

		echo '<div class="wrap"><h1 class="wp-heading-inline">' . esc_html__( 'Members', 'bricks-child' ) . '</h1>';
		if ( Agarwal_Paid_Upgrade::user_can_upgrade( get_current_user_id() ) ) {
			printf( ' <a href="%s" class="page-title-action">%s</a>', esc_url( Agarwal_Member_Import_Admin::url() ), esc_html__( 'Import members', 'bricks-child' ) );
		}
		echo '<hr class="wp-header-end">';

		self::render_admin_notice();

		if ( 'deactivate' === $view && isset( $_GET['user'] ) ) {
			self::render_deactivate_form( (int) $_GET['user'] );
		} else {
			self::render_list();
		}

		echo '</div>';
	}

	private static function render_admin_notice() {
		if ( ! isset( $_GET['agarwal_notice'] ) ) {
			return;
		}

		$notice = sanitize_key( wp_unslash( $_GET['agarwal_notice'] ) );

		$messages = array(
			'activated'          => array( 'success', __( 'Member reactivated. They can log in again.', 'bricks-child' ) ),
			'deactivated'        => array( 'success', __( 'Member deactivated, together with any family members under them. Their active sessions were ended and they can no longer log in.', 'bricks-child' ) ),
			'already_active'     => array( 'error', __( 'That member is already active.', 'bricks-child' ) ),
			'already_deactivated' => array( 'error', __( 'That member is already deactivated.', 'bricks-child' ) ),
			'not_a_member'       => array( 'error', __( 'Only paid or non-paid members can be deactivated here.', 'bricks-child' ) ),
			'not_found'          => array( 'error', __( 'That user account does not exist.', 'bricks-child' ) ),
			'marked_paid'        => array( 'success', __( 'Member marked as paid.', 'bricks-child' ) ),
			'not_non_paid'       => array( 'error', __( 'Only non-paid members can be marked as paid.', 'bricks-child' ) ),
			'not_allowed'        => array( 'error', __( 'You are not allowed to mark members as paid.', 'bricks-child' ) ),
			'not_primary'        => array( 'error', __( 'Family members become paid together with their primary member. Mark the primary member as paid instead.', 'bricks-child' ) ),
		);

		if ( ! isset( $messages[ $notice ] ) ) {
			return;
		}

		list( $type, $text ) = $messages[ $notice ];
		printf( '<div class="notice notice-%s is-dismissible"><p>%s</p></div>', esc_attr( $type ), esc_html( $text ) );
	}

	private static function render_list() {
		Agarwal_Welcome_Emails_Admin::render_panel();

		$table = new Agarwal_Members_List_Table();
		$table->prepare_items();

		echo '<form method="get">';
		echo '<input type="hidden" name="page" value="' . esc_attr( self::PAGE_SLUG ) . '">';
		// Keep the status view selected when submitting a search.
		if ( isset( $_GET['status'] ) ) {
			echo '<input type="hidden" name="status" value="' . esc_attr( sanitize_key( wp_unslash( $_GET['status'] ) ) ) . '">';
		}
		$table->views();
		$table->search_box( __( 'Search members', 'bricks-child' ), 'agarwal-member-search' );
		$table->display();
		echo '</form>';
	}

	private static function render_deactivate_form( $user_id ) {
		$user = get_user_by( 'id', $user_id );

		if ( ! $user ) {
			echo '<p>' . esc_html__( 'That user account does not exist.', 'bricks-child' ) . '</p>';
			return;
		}

		?>
		<h2><?php printf( esc_html__( 'Deactivate member: %s', 'bricks-child' ), esc_html( $user->display_name ? $user->display_name : $user->user_login ) ); ?></h2>
		<p><?php esc_html_e( 'The member will be signed out of all devices and blocked from logging in. Their role and membership records are left unchanged, so you can reactivate them later.', 'bricks-child' ); ?></p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="agarwal_deactivate_member">
			<input type="hidden" name="user" value="<?php echo esc_attr( $user_id ); ?>">
			<?php wp_nonce_field( 'agarwal_deactivate_member_' . $user_id ); ?>
			<p>
				<label for="agarwal_deactivate_reason"><?php esc_html_e( 'Reason (optional, recorded in the activity log):', 'bricks-child' ); ?></label><br>
				<textarea id="agarwal_deactivate_reason" name="reason" rows="4" cols="60"></textarea>
			</p>
			<?php submit_button( __( 'Deactivate Member', 'bricks-child' ), 'primary delete' ); ?>
			<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::PAGE_SLUG ) ); ?>" class="button"><?php esc_html_e( 'Cancel', 'bricks-child' ); ?></a>
		</form>
		<?php
	}

	public static function handle_activate() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'bricks-child' ), 403 );
		}

		$user_id = isset( $_GET['user'] ) ? (int) $_GET['user'] : 0;

		if ( ! wp_verify_nonce( isset( $_GET['_wpnonce'] ) ? wp_unslash( $_GET['_wpnonce'] ) : '', 'agarwal_activate_member_' . $user_id ) ) {
			wp_die( esc_html__( 'Security check failed.', 'bricks-child' ), 403 );
		}

		$result = Agarwal_Member_Status::activate( $user_id, get_current_user_id() );
		if ( true === $result ) {
			Agarwal_Member_Status::cascade_to_family( $user_id, get_current_user_id(), 'activate' );
		}
		$notice = is_wp_error( $result ) ? self::error_to_notice_code( $result ) : 'activated';

		wp_safe_redirect( self::back_url( $notice ) );
		exit;
	}

	public static function handle_deactivate() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'bricks-child' ), 403 );
		}

		$user_id = isset( $_POST['user'] ) ? (int) $_POST['user'] : 0;

		if ( ! isset( $_POST['_wpnonce'] ) || ! wp_verify_nonce( wp_unslash( $_POST['_wpnonce'] ), 'agarwal_deactivate_member_' . $user_id ) ) {
			wp_die( esc_html__( 'Security check failed.', 'bricks-child' ), 403 );
		}

		$reason = isset( $_POST['reason'] ) ? wp_unslash( $_POST['reason'] ) : '';
		$result = Agarwal_Member_Status::deactivate( $user_id, get_current_user_id(), $reason );
		if ( true === $result ) {
			Agarwal_Member_Status::cascade_to_family( $user_id, get_current_user_id(), 'deactivate', $reason );
		}
		$notice = is_wp_error( $result ) ? self::error_to_notice_code( $result ) : 'deactivated';

		wp_safe_redirect( self::back_url( $notice ) );
		exit;
	}

	public static function handle_mark_paid() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'bricks-child' ), 403 );
		}

		$user_id = isset( $_GET['user'] ) ? (int) $_GET['user'] : 0;

		if ( ! wp_verify_nonce( isset( $_GET['_wpnonce'] ) ? wp_unslash( $_GET['_wpnonce'] ) : '', Agarwal_Paid_Upgrade::ACTION . '_' . $user_id ) ) {
			wp_die( esc_html__( 'Security check failed.', 'bricks-child' ), 403 );
		}

		$result = Agarwal_Paid_Upgrade::upgrade( $user_id, get_current_user_id() );
		$notice = is_wp_error( $result ) ? self::error_to_notice_code( $result ) : 'marked_paid';

		wp_safe_redirect( self::back_url( $notice ) );
		exit;
	}

	private static function back_url( $notice ) {
		return admin_url( 'admin.php?page=' . self::PAGE_SLUG . '&agarwal_notice=' . rawurlencode( $notice ) );
	}

	private static function error_to_notice_code( WP_Error $error ) {
		$code    = $error->get_error_code();
		$allowed = array( 'already_active', 'already_deactivated', 'not_a_member', 'not_found', 'not_non_paid', 'not_allowed', 'not_primary' );
		return in_array( $code, $allowed, true ) ? $code : 'not_found';
	}
}
