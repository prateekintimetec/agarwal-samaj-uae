<?php
/**
 * Admin Membership Management: "your account has been created, set your
 * password" emails for members loaded by the bulk import.
 *
 * Imported members have an account but no password. This sends each household's
 * PRIMARY (or a solo member) a welcome email with a one-time set-password link,
 * in the same plain, organisation-voice style as the site's other welcome
 * emails. Family members get nothing: the primary manages them after logging in.
 *
 * Sending is a queue, not a blast. Marking members "queued" costs nothing; a
 * WP-Cron job then sends batch_size() emails every hour, so a brand-new
 * domain does not suddenly push hundreds of messages and trip spam filters.
 * The set-password key is created at the moment of sending (not when queued),
 * so its validity window starts when the email goes out.
 *
 * State lives in user meta: `_agarwal_welcome_status` (queued | sent | failed),
 * `_agarwal_welcome_at`, `_agarwal_welcome_attempts`. A member already marked
 * sent is skipped unless the admin explicitly chooses Resend.
 */

defined( 'ABSPATH' ) || exit;

class Agarwal_Welcome_Emails {

	const META_STATUS   = '_agarwal_welcome_status';
	const META_AT       = '_agarwal_welcome_at';
	const META_ATTEMPTS = '_agarwal_welcome_attempts';
	const META_CLAIMED  = '_agarwal_welcome_claimed_at';

	/** A claimed member not finished after this long is put back in the queue (the batch that claimed it died). */
	const CLAIM_TIMEOUT = 10 * MINUTE_IN_SECONDS;

	const STATUS_QUEUED  = 'queued';
	/** Claimed by one running batch; stops the cron job and "send now" emailing the same member twice. */
	const STATUS_SENDING = 'sending';
	const STATUS_SENT   = 'sent';
	const STATUS_FAILED = 'failed';

	const CRON_HOOK     = 'agarwal_welcome_email_batch';
	const CRON_SCHEDULE = 'hourly';
	const MAX_ATTEMPTS  = 3;

	const CONTACT_EMAIL = 'uaeagarwalsamaj@gmail.com';

	public static function init() {
		add_action( self::CRON_HOOK, array( __CLASS__, 'send_batch' ) );
		add_action( 'admin_init', array( __CLASS__, 'ensure_scheduled' ) );
	}

	/** Emails sent per run (every hour). */
	public static function batch_size() {
		return max( 1, (int) apply_filters( 'agarwal_welcome_batch_size', 5 ) );
	}

	/** Keep cron running while anything is queued; stop it when the queue is empty. */
	public static function ensure_scheduled() {
		$scheduled = wp_next_scheduled( self::CRON_HOOK );
		// An event left over from an earlier interval is replaced with the current one.
		if ( $scheduled && wp_get_schedule( self::CRON_HOOK ) !== self::CRON_SCHEDULE ) {
			wp_clear_scheduled_hook( self::CRON_HOOK );
			$scheduled = false;
		}
		if ( $scheduled || ! ( self::count( self::STATUS_QUEUED ) || self::count( self::STATUS_SENDING ) ) ) {
			return;
		}
		wp_schedule_event( time() + 60, self::CRON_SCHEDULE, self::CRON_HOOK );
	}

	/* --------------------------------------------------------------------- *
	 * Eligibility + queueing
	 * --------------------------------------------------------------------- */

	/** @return string '' if this user may be emailed, otherwise why not: not_member | dependent | no_email | deactivated. */
	public static function ineligible_reason( $user_id ) {
		$user = get_userdata( (int) $user_id );
		if ( ! $user || ! Agarwal_Member_Status::is_member( $user ) ) {
			return 'not_member';
		}
		if ( ! Agarwal_Paid_Upgrade::is_primary_or_solo( $user->ID ) ) {
			return 'dependent';
		}
		if ( ! is_email( $user->user_email ) ) {
			return 'no_email';
		}
		if ( Agarwal_Member_Status::is_deactivated( $user->ID ) ) {
			return 'deactivated';
		}
		return '';
	}

	public static function status_of( $user_id ) {
		$status = (string) get_user_meta( (int) $user_id, self::META_STATUS, true );
		return in_array( $status, array( self::STATUS_QUEUED, self::STATUS_SENDING, self::STATUS_SENT, self::STATUS_FAILED ), true ) ? $status : '';
	}

	/**
	 * Queue emails for these users.
	 *
	 * @param int[] $user_ids
	 * @param bool  $resend  Also re-queue people already marked sent.
	 * @return array<string,int> queued, already_sent, already_queued, dependent, no_email, deactivated, not_member
	 */
	public static function enqueue( array $user_ids, $resend = false ) {
		$out = array( 'queued' => 0, 'already_sent' => 0, 'already_queued' => 0, 'dependent' => 0, 'no_email' => 0, 'deactivated' => 0, 'not_member' => 0 );

		foreach ( array_unique( array_map( 'intval', $user_ids ) ) as $id ) {
			$reason = self::ineligible_reason( $id );
			if ( '' !== $reason ) {
				++$out[ $reason ];
				continue;
			}

			$status = self::status_of( $id );
			if ( self::STATUS_QUEUED === $status || self::STATUS_SENDING === $status ) {
				++$out['already_queued'];
				continue;
			}
			if ( self::STATUS_SENT === $status && ! $resend ) {
				++$out['already_sent'];
				continue;
			}

			update_user_meta( $id, self::META_STATUS, self::STATUS_QUEUED );
			delete_user_meta( $id, self::META_ATTEMPTS );
			++$out['queued'];
		}

		if ( $out['queued'] ) {
			self::ensure_scheduled();
		}

		return $out;
	}

	/**
	 * IDs of every primary/solo member who could be emailed and has not been
	 * (never queued, or failed). One pass of set maths rather than a query per
	 * member, because the Members page asks for this on every load.
	 *
	 * @return int[]
	 */
	public static function unsent_eligible_ids() {
		global $wpdb;

		$members = get_users( array( 'role__in' => Agarwal_Member_Status::member_roles(), 'fields' => array( 'ID', 'user_email' ) ) );
		if ( ! $members ) {
			return array();
		}

		$dependents  = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT user_id FROM ' . Agarwal_Family::table_members() . ' WHERE relation <> %s', Agarwal_Family::RELATION_SELF ) ) );
		$deactivated = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT user_id FROM {$wpdb->usermeta} WHERE meta_key = %s AND meta_value = %s", Agarwal_Member_Status::META_KEY, Agarwal_Member_Status::STATUS_DEACTIVATED ) ) );
		$done        = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT user_id FROM {$wpdb->usermeta} WHERE meta_key = %s AND meta_value IN (%s, %s, %s)", self::META_STATUS, self::STATUS_QUEUED, self::STATUS_SENDING, self::STATUS_SENT ) ) );
		$skip        = array_flip( array_merge( $dependents, $deactivated, $done ) );

		$ids = array();
		foreach ( $members as $m ) {
			if ( ! isset( $skip[ (int) $m->ID ] ) && is_email( $m->user_email ) ) {
				$ids[] = (int) $m->ID;
			}
		}

		return $ids;
	}

	public static function count( $status ) {
		$q = new WP_User_Query( array( 'meta_key' => self::META_STATUS, 'meta_value' => $status, 'fields' => 'ID', 'number' => 1, 'count_total' => true ) );
		return (int) $q->get_total();
	}

	/** Take everyone back out of the queue (sent / failed history is kept). */
	public static function cancel_queued() {
		$ids = get_users( array( 'meta_key' => self::META_STATUS, 'meta_value' => self::STATUS_QUEUED, 'fields' => 'ID' ) );
		foreach ( $ids as $id ) {
			delete_user_meta( $id, self::META_STATUS );
		}
		wp_clear_scheduled_hook( self::CRON_HOOK );
		return count( $ids );
	}

	/* --------------------------------------------------------------------- *
	 * Sending
	 * --------------------------------------------------------------------- */

	/**
	 * Send the next batch of queued emails.
	 *
	 * @return array{sent: int, failed: int, remaining: int}
	 */
	public static function send_batch( $limit = 0 ) {
		$limit = $limit > 0 ? (int) $limit : self::batch_size();
		self::release_stale_claims();
		$ids   = get_users( array( 'meta_key' => self::META_STATUS, 'meta_value' => self::STATUS_QUEUED, 'fields' => 'ID', 'number' => $limit, 'orderby' => 'ID', 'order' => 'ASC' ) );
		$out   = array( 'sent' => 0, 'failed' => 0, 'remaining' => 0 );

		foreach ( $ids as $id ) {
			// Claim first. The cron job and "send next batch now" can run at the
			// same moment; only the run that wins this update emails the member.
			if ( ! self::claim( $id ) ) {
				continue;
			}

			// Re-check at send time: they may have been deactivated or removed since queueing.
			if ( '' !== self::ineligible_reason( $id ) ) {
				delete_user_meta( $id, self::META_STATUS );
				delete_user_meta( $id, self::META_CLAIMED );
				continue;
			}

			if ( self::send_one( get_userdata( $id ) ) ) {
				++$out['sent'];
			} else {
				++$out['failed'];
			}
		}

		$out['remaining'] = self::count( self::STATUS_QUEUED );
		// Keep cron alive while another run still holds a claim, so a stale one
		// (that run died) is released and re-sent instead of stranded.
		if ( ! $out['remaining'] && ! self::count( self::STATUS_SENDING ) ) {
			wp_clear_scheduled_hook( self::CRON_HOOK );
		}

		return $out;
	}

	/**
	 * Atomically move one member from queued to sending.
	 *
	 * A single conditional UPDATE, so of two simultaneous runs exactly one sees
	 * a changed row.
	 *
	 * @return bool Whether this run now owns the member.
	 */
	private static function claim( $user_id ) {
		global $wpdb;

		$changed = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->usermeta} SET meta_value = %s WHERE user_id = %d AND meta_key = %s AND meta_value = %s",
				self::STATUS_SENDING,
				(int) $user_id,
				self::META_STATUS,
				self::STATUS_QUEUED
			)
		);
		wp_cache_delete( (int) $user_id, 'user_meta' );

		if ( (int) $changed < 1 ) {
			return false;
		}

		update_user_meta( (int) $user_id, self::META_CLAIMED, time() );
		return true;
	}

	/** Put members back in the queue if the run that claimed them never finished. */
	private static function release_stale_claims() {
		$stale = get_users(
			array(
				'meta_key'   => self::META_STATUS,
				'meta_value' => self::STATUS_SENDING,
				'fields'     => 'ID',
			)
		);

		foreach ( $stale as $id ) {
			$claimed = (int) get_user_meta( $id, self::META_CLAIMED, true );
			if ( $claimed && ( time() - $claimed ) < self::CLAIM_TIMEOUT ) {
				continue;
			}
			update_user_meta( $id, self::META_STATUS, self::STATUS_QUEUED );
			delete_user_meta( $id, self::META_CLAIMED );
		}
	}

	private static function send_one( WP_User $user ) {
		$link = self::reset_link( $user );
		$sent = false;

		if ( $link ) {
			$sent = wp_mail( $user->user_email, self::subject(), self::body( $user, $link ) );
		}

		if ( $sent ) {
			update_user_meta( $user->ID, self::META_STATUS, self::STATUS_SENT );
			update_user_meta( $user->ID, self::META_AT, time() );
			delete_user_meta( $user->ID, self::META_ATTEMPTS );
			delete_user_meta( $user->ID, self::META_CLAIMED );
			agarwal_log_activity(
				'admin-members',
				'welcome_email_sent',
				array(
					'object_type' => 'user',
					'object_id'   => $user->ID,
					'description' => sprintf( 'Welcome / set-password email sent to member #%d (%s).', $user->ID, $user->user_email ),
				)
			);
			return true;
		}

		$attempts = (int) get_user_meta( $user->ID, self::META_ATTEMPTS, true ) + 1;
		update_user_meta( $user->ID, self::META_ATTEMPTS, $attempts );
		delete_user_meta( $user->ID, self::META_CLAIMED );
		// Back to the queue for another try (it was claimed as 'sending').
		update_user_meta( $user->ID, self::META_STATUS, self::STATUS_QUEUED );
		if ( $attempts >= self::MAX_ATTEMPTS ) {
			update_user_meta( $user->ID, self::META_STATUS, self::STATUS_FAILED );
			agarwal_log_activity(
				'admin-members',
				'welcome_email_failed',
				array(
					'object_type' => 'user',
					'object_id'   => $user->ID,
					'description' => sprintf( 'Welcome email to member #%d (%s) failed after %d attempts.', $user->ID, $user->user_email, $attempts ),
				)
			);
		}

		return false;
	}

	/** A fresh one-time link to WordPress's own set-password screen. */
	private static function reset_link( WP_User $user ) {
		$key = get_password_reset_key( $user );
		if ( is_wp_error( $key ) ) {
			return '';
		}
		return network_site_url( 'wp-login.php?action=rp&key=' . $key . '&login=' . rawurlencode( $user->user_login ), 'login' );
	}

	public static function subject() {
		return __( 'Your Agarwal Samaj, UAE account has been created', 'bricks-child' );
	}

	public static function body( WP_User $user, $link ) {
		$name  = $user->first_name ? $user->first_name : $user->display_name;
		$site  = preg_replace( '/^www\./', '', (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		$hours = max( 1, (int) round( (int) apply_filters( 'password_reset_expiration', DAY_IN_SECONDS ) / HOUR_IN_SECONDS ) );

		return sprintf(
			/* translators: 1: member name, 2: website, 3: set-password link, 4: hours the link works, 5: contact email */
			__(
				"Dear %1\$s,\n\nWelcome to Agarwal Samaj, UAE. Your account has been created on %2\$s.\n\nPlease create a new password using the link below, then log in to complete your profile:\n\n%3\$s\n\nOnce you are in, you can check your details, correct anything that is not right, and add your family members to your membership.\n\nThis link works for %4\$d hours. If it has expired, choose \"Lost your password?\" on the login page and we will send you a new one.\n\nIf you did not expect this email or need help, contact us at %5\$s.\n\nWarm regards,\nAgarwal Samaj, UAE",
				'bricks-child'
			),
			$name,
			$site,
			$link,
			$hours,
			self::CONTACT_EMAIL
		);
	}
}
