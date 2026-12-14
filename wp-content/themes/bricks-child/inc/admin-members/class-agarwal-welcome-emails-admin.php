<?php
/**
 * Admin UI for Agarwal_Welcome_Emails, on the Members screen:
 *   - bulk actions "Send welcome email" / "Resend welcome email" on the list,
 *   - a status panel above it (sent / queued / failed) with "queue everyone not
 *     yet emailed", "send next batch now" and "cancel queued".
 * Selecting only queues; the cron job (or "send next batch now") does the sending.
 */

defined( 'ABSPATH' ) || exit;

class Agarwal_Welcome_Emails_Admin {

	const BULK_SEND   = 'agarwal_welcome_send';
	const BULK_RESEND = 'agarwal_welcome_resend';

	const SKIP_LABELS = array(
		'already_sent'   => 'already emailed (use Resend to send again)',
		'already_queued' => 'already in the queue',
		'dependent'      => 'family members (only the primary member is emailed)',
		'no_email'       => 'with no email address',
		'deactivated'    => 'deactivated',
		'not_member'     => 'not members',
	);

	public static function init() {
		add_action( 'load-toplevel_page_' . Agarwal_Members_Admin::PAGE_SLUG, array( __CLASS__, 'handle_bulk' ) );
		add_action( 'admin_post_agarwal_welcome_queue_all', array( __CLASS__, 'handle_queue_all' ) );
		add_action( 'admin_post_agarwal_welcome_send_now', array( __CLASS__, 'handle_send_now' ) );
		add_action( 'admin_post_agarwal_welcome_cancel', array( __CLASS__, 'handle_cancel' ) );
	}

	private static function guard( $nonce_action ) {
		if ( ! current_user_can( Agarwal_Members_Admin::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'bricks-child' ), 403 );
		}
		check_admin_referer( $nonce_action );
	}

	private static function back( array $args = array() ) {
		wp_safe_redirect( add_query_arg( array_merge( array( 'page' => Agarwal_Members_Admin::PAGE_SLUG ), $args ), admin_url( 'admin.php' ) ) );
		exit;
	}

	/** Bulk action chosen on the Members list (runs before any output so it can redirect). */
	public static function handle_bulk() {
		$table  = new Agarwal_Members_List_Table();
		$action = $table->current_action();
		if ( ! in_array( $action, array( self::BULK_SEND, self::BULK_RESEND ), true ) ) {
			return;
		}

		self::guard( 'bulk-members' );

		$ids = isset( $_REQUEST['member'] ) ? array_map( 'intval', (array) wp_unslash( $_REQUEST['member'] ) ) : array();
		if ( ! $ids ) {
			self::back( array( 'welcome_none' => 1 ) );
		}

		self::back( array( 'welcome' => rawurlencode( wp_json_encode( Agarwal_Welcome_Emails::enqueue( $ids, self::BULK_RESEND === $action ) ) ) ) );
	}

	public static function handle_queue_all() {
		self::guard( 'agarwal_welcome_queue_all' );
		self::back( array( 'welcome' => rawurlencode( wp_json_encode( Agarwal_Welcome_Emails::enqueue( Agarwal_Welcome_Emails::unsent_eligible_ids() ) ) ) ) );
	}

	public static function handle_send_now() {
		self::guard( 'agarwal_welcome_send_now' );
		self::back( array( 'welcome_sent' => rawurlencode( wp_json_encode( Agarwal_Welcome_Emails::send_batch() ) ) ) );
	}

	public static function handle_cancel() {
		self::guard( 'agarwal_welcome_cancel' );
		self::back( array( 'welcome_cancelled' => Agarwal_Welcome_Emails::cancel_queued() ) );
	}

	/** Panel shown above the members list. */
	public static function render_panel() {
		self::render_result_notice();

		$sent     = Agarwal_Welcome_Emails::count( Agarwal_Welcome_Emails::STATUS_SENT );
		$queued   = Agarwal_Welcome_Emails::count( Agarwal_Welcome_Emails::STATUS_QUEUED );
		$failed   = Agarwal_Welcome_Emails::count( Agarwal_Welcome_Emails::STATUS_FAILED );
		$unsent   = count( Agarwal_Welcome_Emails::unsent_eligible_ids() );
		$batch    = Agarwal_Welcome_Emails::batch_size();

		if ( ! ( $sent || $queued || $failed || $unsent ) ) {
			return;
		}

		echo '<div class="card" style="max-width:none;margin:12px 0;padding:8px 16px;">';
		echo '<h2 style="margin:6px 0;">' . esc_html__( 'Welcome emails (set-password link)', 'bricks-child' ) . '</h2>';
		printf(
			'<p>%s</p>',
			esc_html( sprintf(
				/* translators: 1: sent, 2: queued, 3: failed, 4: not yet emailed */
				__( '%1$d sent · %2$d queued · %3$d failed · %4$d not yet emailed', 'bricks-child' ),
				$sent,
				$queued,
				$failed,
				$unsent
			) )
		);
		printf(
			'<p class="description">%s</p>',
			esc_html( sprintf(
				/* translators: %d: emails per batch */
				__( 'Emails go to primary members only and are sent %d at a time, every hour, so a new domain is not flooded. Tick members below and choose a bulk action, or queue everyone.', 'bricks-child' ),
				$batch
			) )
		);

		echo '<p>';
		if ( $unsent ) {
			printf(
				'<a class="button button-primary" href="%s" onclick="return confirm(%s);">%s</a> ',
				esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=agarwal_welcome_queue_all' ), 'agarwal_welcome_queue_all' ) ),
				esc_attr( wp_json_encode( sprintf( __( 'Queue the welcome email for %d members?', 'bricks-child' ), $unsent ) ) ),
				esc_html( sprintf( __( 'Queue all not yet emailed (%d)', 'bricks-child' ), $unsent ) )
			);
		}
		if ( $queued ) {
			printf(
				'<a class="button" href="%s">%s</a> <a class="button" href="%s" onclick="return confirm(%s);">%s</a>',
				esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=agarwal_welcome_send_now' ), 'agarwal_welcome_send_now' ) ),
				esc_html( sprintf( __( 'Send next batch now (%d)', 'bricks-child' ), $batch ) ),
				esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=agarwal_welcome_cancel' ), 'agarwal_welcome_cancel' ) ),
				esc_attr( wp_json_encode( __( 'Remove everyone still waiting from the queue?', 'bricks-child' ) ) ),
				esc_html__( 'Cancel queued', 'bricks-child' )
			);
		}
		echo '</p></div>';
	}

	private static function render_result_notice() {
		$notices = array();

		if ( isset( $_GET['welcome_none'] ) ) {
			$notices[] = array( 'warning', __( 'Tick at least one member first.', 'bricks-child' ) );
		}
		if ( isset( $_GET['welcome'] ) ) {
			$r = json_decode( rawurldecode( wp_unslash( $_GET['welcome'] ) ), true );
			if ( is_array( $r ) ) {
				$text = sprintf( _n( '%d member queued for the welcome email.', '%d members queued for the welcome email.', (int) ( $r['queued'] ?? 0 ), 'bricks-child' ), (int) ( $r['queued'] ?? 0 ) );
				$skip = array();
				foreach ( self::SKIP_LABELS as $key => $label ) {
					if ( ! empty( $r[ $key ] ) ) {
						$skip[] = (int) $r[ $key ] . ' ' . $label;
					}
				}
				if ( $skip ) {
					$text .= ' ' . __( 'Skipped:', 'bricks-child' ) . ' ' . implode( '; ', $skip ) . '.';
				}
				$notices[] = array( 'success', $text );
			}
		}
		if ( isset( $_GET['welcome_sent'] ) ) {
			$r = json_decode( rawurldecode( wp_unslash( $_GET['welcome_sent'] ) ), true );
			if ( is_array( $r ) ) {
				$notices[] = array( ! empty( $r['failed'] ) ? 'warning' : 'success', sprintf( __( '%1$d sent, %2$d failed, %3$d still queued.', 'bricks-child' ), (int) $r['sent'], (int) $r['failed'], (int) $r['remaining'] ) );
			}
		}
		if ( isset( $_GET['welcome_cancelled'] ) ) {
			$notices[] = array( 'success', sprintf( __( '%d members removed from the queue.', 'bricks-child' ), (int) $_GET['welcome_cancelled'] ) );
		}

		foreach ( $notices as $n ) {
			printf( '<div class="notice notice-%s is-dismissible"><p>%s</p></div>', esc_attr( $n[0] ), esc_html( $n[1] ) );
		}
	}

	/** Text for the list's "Welcome email" column. */
	public static function column_text( $user_id ) {
		if ( ! Agarwal_Paid_Upgrade::is_primary_or_solo( $user_id ) ) {
			return '&#8212;';
		}

		$status = Agarwal_Welcome_Emails::status_of( $user_id );
		if ( Agarwal_Welcome_Emails::STATUS_SENT === $status ) {
			$at = (int) get_user_meta( $user_id, Agarwal_Welcome_Emails::META_AT, true );
			return esc_html( sprintf( __( 'Sent %s', 'bricks-child' ), $at ? wp_date( 'j M Y', $at ) : '' ) );
		}
		if ( Agarwal_Welcome_Emails::STATUS_QUEUED === $status || Agarwal_Welcome_Emails::STATUS_SENDING === $status ) {
			return '<span style="color:#996800">' . esc_html__( 'Queued', 'bricks-child' ) . '</span>';
		}
		if ( Agarwal_Welcome_Emails::STATUS_FAILED === $status ) {
			return '<span style="color:#b32d2e">' . esc_html__( 'Failed', 'bricks-child' ) . '</span>';
		}
		return '<span style="color:#646970">' . esc_html__( 'Not sent', 'bricks-child' ) . '</span>';
	}
}
