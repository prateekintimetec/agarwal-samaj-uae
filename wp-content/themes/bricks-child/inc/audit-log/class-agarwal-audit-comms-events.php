<?php
/**
 * Admin Activity Log expansion — email & media event listener.
 *
 * `wp_mail` is a FILTER, not an action — hooked here purely to observe and
 * log, `$args` is always returned unchanged. It runs on every outgoing
 * email the site sends, so the skip-check (OTP exclusion) runs FIRST and
 * cheaply, before anything is written — see the Performance note in the
 * session brief.
 *
 * OTP-email exclusion: no email-based OTP exists in this codebase yet (OTP
 * is WhatsApp-only — see inc/onboarding/class-agarwal-otp-client-*.php)
 * but the guard is in place for when/if it does. It matches on a documented
 * subject-substring list AND exposes `agarwal_audit_skip_email` so any
 * future code can opt a message out without a subject match at all.
 *
 * module 'email' | 'media'.
 */

defined( 'ABSPATH' ) || exit;

class Agarwal_Audit_Comms_Events {

	const MODULE_EMAIL = 'email';
	const MODULE_MEDIA = 'media';

	/**
	 * Case-insensitive substrings that mark an email as an OTP / verification
	 * code message (never logged, since the code itself is sensitive and the
	 * event is already captured by `onboarding / otp_sent`). Update this list
	 * if an email-based OTP is added and its subject text differs.
	 */
	const OTP_SUBJECT_MARKERS = array(
		'verification code',
		'your otp',
		'one-time password',
		'one time password',
	);

	public static function init() {
		add_filter( 'wp_mail', array( __CLASS__, 'on_wp_mail' ), 10, 1 );
		add_action( 'add_attachment', array( __CLASS__, 'on_add_attachment' ), 10, 1 );
		add_action( 'delete_attachment', array( __CLASS__, 'on_delete_attachment' ), 10, 2 );
	}

	/* ------------------------------------------------------------------ *
	 * Email
	 * ------------------------------------------------------------------ */

	/**
	 * @param array $args { to, subject, message, headers, attachments, embeds }
	 * @return array $args, unchanged.
	 */
	public static function on_wp_mail( $args ) {
		$subject = (string) ( $args['subject'] ?? '' );

		if ( self::is_otp_email( $subject, $args ) ) {
			return $args;
		}

		$to = $args['to'] ?? '';
		$to = is_array( $to ) ? implode( ', ', $to ) : (string) $to;

		$actor = get_current_user_id();
		$sent_by = ( 0 === $actor )
			? ( function_exists( 'wp_doing_cron' ) && wp_doing_cron() ? 'System / cron' : 'System' )
			: null;

		agarwal_log_activity(
			self::MODULE_EMAIL,
			'email_sent',
			array(
				'actor_user_id' => $actor,
				'object_type'   => 'email',
				'description'   => sprintf(
					'Email sent to %s: "%s"%s',
					$to,
					$subject,
					$sent_by ? ' (' . $sent_by . ')' : ''
				),
				'meta'          => array(
					'recipients' => is_array( $args['to'] ?? null ) ? array_values( $args['to'] ) : array( $to ),
					'subject'    => $subject,
					'trigger'    => $sent_by ?: 'user',
				),
			)
		);

		return $args;
	}

	/**
	 * @param string $subject
	 * @param array  $args
	 */
	private static function is_otp_email( $subject, array $args ) {
		$subject_lc = strtolower( $subject );
		foreach ( self::OTP_SUBJECT_MARKERS as $marker ) {
			if ( false !== strpos( $subject_lc, $marker ) ) {
				return true;
			}
		}

		/**
		 * Let other code exempt a specific outgoing email from the activity
		 * log without needing a subject match (e.g. a future email-based OTP
		 * with different wording).
		 *
		 * @param bool  $skip Default false.
		 * @param array $args The wp_mail() $args array.
		 */
		return (bool) apply_filters( 'agarwal_audit_skip_email', false, $args );
	}

	/* ------------------------------------------------------------------ *
	 * Media
	 * ------------------------------------------------------------------ */

	public static function on_add_attachment( $post_id ) {
		$post = get_post( $post_id );
		if ( ! $post ) {
			return;
		}

		agarwal_log_activity(
			self::MODULE_MEDIA,
			'media_uploaded',
			array(
				'object_type' => 'attachment',
				'object_id'   => $post_id,
				'description' => sprintf( 'Media uploaded: %s', $post->post_title ?: basename( (string) get_attached_file( $post_id ) ) ),
				'meta'        => array(
					'filename' => basename( (string) get_attached_file( $post_id ) ),
					'mime'     => $post->post_mime_type,
				),
			)
		);
	}

	public static function on_delete_attachment( $post_id, $post = null ) {
		if ( ! $post instanceof WP_Post ) {
			$post = get_post( $post_id );
		}
		if ( ! $post ) {
			return;
		}

		agarwal_log_activity(
			self::MODULE_MEDIA,
			'media_deleted',
			array(
				'object_type' => 'attachment',
				'object_id'   => $post_id,
				'description' => sprintf( 'Media deleted: %s', $post->post_title ?: basename( (string) get_attached_file( $post_id ) ) ),
				'meta'        => array(
					'filename' => basename( (string) get_attached_file( $post_id ) ),
					'mime'     => $post->post_mime_type,
				),
			)
		);
	}
}
