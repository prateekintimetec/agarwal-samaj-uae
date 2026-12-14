<?php
/**
 * Admin menu, page rendering, and approve/reject action handlers.
 */

defined( 'ABSPATH' ) || exit;

class Agarwal_Request_Admin {

	const CAPABILITY = 'manage_options'; // Native administrator only, per build plan Section 1.
	const PAGE_SLUG  = 'agarwal-membership-requests';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'register_menu' ) );
		add_action( 'admin_post_agarwal_approve_request', array( __CLASS__, 'handle_approve' ) );
		add_action( 'admin_post_agarwal_reject_request', array( __CLASS__, 'handle_reject' ) );
	}

	/**
	 * Registration is open (no approval step), so there is no menu item any more.
	 * The page itself stays registered but unlisted (null parent) so old requests
	 * remain reachable by URL, e.g. from the activity log's links.
	 */
	public static function register_menu() {
		add_submenu_page(
			null,
			__( 'Membership Requests', 'bricks-child' ),
			__( 'Membership Requests', 'bricks-child' ),
			self::CAPABILITY,
			self::PAGE_SLUG,
			array( __CLASS__, 'render_page' )
		);
	}

	public static function render_page() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'bricks-child' ) );
		}

		$view = isset( $_GET['view'] ) ? sanitize_key( wp_unslash( $_GET['view'] ) ) : 'list';

		echo '<div class="wrap"><h1>' . esc_html__( 'Membership Requests', 'bricks-child' ) . '</h1>';

		self::render_admin_notice();

		if ( 'reject' === $view && isset( $_GET['id'] ) ) {
			self::render_reject_form( (int) $_GET['id'] );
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
			'approved'      => array( 'success', __( 'Membership request approved. The applicant has been emailed a link to set their password.', 'bricks-child' ) ),
			'rejected'      => array( 'success', __( 'Membership request rejected and the applicant notified.', 'bricks-child' ) ),
			'invalid_state'  => array( 'error', __( 'That request has already been decided.', 'bricks-child' ) ),
			'not_found'      => array( 'error', __( 'Membership request not found.', 'bricks-child' ) ),
			'missing_remark' => array( 'error', __( 'Please provide a reason for rejecting this request.', 'bricks-child' ) ),
			'user_error'     => array( 'error', __( 'Could not create the member account. See the error below.', 'bricks-child' ) ),
		);

		if ( ! isset( $messages[ $notice ] ) ) {
			return;
		}

		list( $type, $text ) = $messages[ $notice ];
		printf( '<div class="notice notice-%s is-dismissible"><p>%s</p></div>', esc_attr( $type ), esc_html( $text ) );
	}

	private static function render_list() {
		$table = new Agarwal_Request_List_Table();
		$table->prepare_items();
		echo '<form method="get">';
		echo '<input type="hidden" name="page" value="' . esc_attr( self::PAGE_SLUG ) . '">';
		$table->views();
		$table->search_box( __( 'Search requests', 'bricks-child' ), 'agarwal-request-search' );
		$table->display();
		echo '</form>';
	}

	private static function render_reject_form( $id ) {
		$request = Agarwal_Membership_Requests::get( $id );

		if ( ! $request ) {
			echo '<p>' . esc_html__( 'Membership request not found.', 'bricks-child' ) . '</p>';
			return;
		}

		$prior = Agarwal_Membership_Requests::previous_rejection( $request->email, $id );
		?>
		<h2><?php printf( esc_html__( 'Reject request from %s', 'bricks-child' ), esc_html( trim( $request->first_name . ' ' . $request->last_name ) ) ); ?></h2>
		<?php if ( $prior ) : ?>
			<div class="notice notice-warning inline">
				<p>
					<?php
					printf(
						/* translators: 1: date of the earlier rejection, 2: the reason given */
						esc_html__( 'This email was previously rejected on %1$s: "%2$s"', 'bricks-child' ),
						esc_html( mysql2date( 'Y-m-d', $prior->decided_at ) ),
						esc_html( $prior->remark )
					);
					?>
				</p>
			</div>
		<?php endif; ?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="agarwal_reject_request">
			<input type="hidden" name="id" value="<?php echo esc_attr( $id ); ?>">
			<?php wp_nonce_field( 'agarwal_reject_request_' . $id ); ?>
			<div class="notice notice-info inline">
				<p><?php esc_html_e( 'This reason will be emailed directly to the applicant. Do not include internal or private remarks here.', 'bricks-child' ); ?></p>
			</div>
			<p>
				<label for="agarwal_reject_remark"><?php esc_html_e( 'Reason (required):', 'bricks-child' ); ?></label><br>
				<textarea id="agarwal_reject_remark" name="remark" rows="4" cols="60" required></textarea>
			</p>
			<?php submit_button( __( 'Reject Request', 'bricks-child' ), 'primary delete' ); ?>
			<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::PAGE_SLUG ) ); ?>" class="button"><?php esc_html_e( 'Cancel', 'bricks-child' ); ?></a>
		</form>
		<?php
	}

	public static function handle_approve() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'bricks-child' ), 403 );
		}

		$id = isset( $_GET['id'] ) ? (int) $_GET['id'] : 0;

		if ( ! wp_verify_nonce( isset( $_GET['_wpnonce'] ) ? wp_unslash( $_GET['_wpnonce'] ) : '', 'agarwal_approve_request_' . $id ) ) {
			wp_die( esc_html__( 'Security check failed.', 'bricks-child' ), 403 );
		}

		$result = Agarwal_Membership_Requests::approve( $id, get_current_user_id() );

		$notice = is_wp_error( $result ) ? self::error_to_notice_code( $result ) : 'approved';

		wp_safe_redirect( admin_url( 'admin.php?page=' . self::PAGE_SLUG . '&agarwal_notice=' . $notice ) );
		exit;
	}

	public static function handle_reject() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'bricks-child' ), 403 );
		}

		$id = isset( $_POST['id'] ) ? (int) $_POST['id'] : 0;

		if ( ! isset( $_POST['_wpnonce'] ) || ! wp_verify_nonce( wp_unslash( $_POST['_wpnonce'] ), 'agarwal_reject_request_' . $id ) ) {
			wp_die( esc_html__( 'Security check failed.', 'bricks-child' ), 403 );
		}

		$remark = isset( $_POST['remark'] ) ? wp_unslash( $_POST['remark'] ) : '';
		$result = Agarwal_Membership_Requests::reject( $id, get_current_user_id(), $remark );

		if ( is_wp_error( $result ) && 'missing_remark' === $result->get_error_code() ) {
			// Send them back to the same form rather than the list, so they
			// don't have to re-find the request to retry.
			wp_safe_redirect( admin_url( 'admin.php?page=' . self::PAGE_SLUG . '&view=reject&id=' . $id . '&agarwal_notice=missing_remark' ) );
			exit;
		}

		$notice = is_wp_error( $result ) ? self::error_to_notice_code( $result ) : 'rejected';

		wp_safe_redirect( admin_url( 'admin.php?page=' . self::PAGE_SLUG . '&agarwal_notice=' . $notice ) );
		exit;
	}

	private static function error_to_notice_code( WP_Error $error ) {
		$code = $error->get_error_code();
		return in_array( $code, array( 'invalid_state', 'not_found', 'missing_remark' ), true ) ? $code : 'user_error';
	}
}
