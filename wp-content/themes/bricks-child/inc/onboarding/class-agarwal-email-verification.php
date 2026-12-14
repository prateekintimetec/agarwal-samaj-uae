<?php
/**
 * Onboarding: explicit email confirmation.
 *
 * With WhatsApp verification off (see Agarwal_WhatsApp_Switch), a confirmed
 * email is the only proof a self-registered member owns their contact details,
 * and it must be in place before they can pay (Agarwal_Quick_Registration::
 * needs_email_verification()). This class mails a one-time link and marks the
 * account confirmed when it's followed — the same `_agarwal_email_verified`
 * flag that using the emailed set-password link already sets. Unlike that link,
 * it never touches the member's password.
 *
 * HTTP-agnostic core (send() / verify()); init() wires the link handler and the
 * "send me a link" admin-post endpoint.
 */

defined( 'ABSPATH' ) || exit;

class Agarwal_Email_Verification {

	const META_TOKEN   = '_agarwal_email_verify_token';
	const QUERY_ARG    = 'agarwal_verify_email';
	const TOKEN_TTL    = 3 * DAY_IN_SECONDS;
	const RESEND_DELAY = 60;
	const NONCE_ACTION = 'agarwal_send_email_verification';
	const ACTION       = 'agarwal_send_email_verification';

	public static function init() {
		add_action( 'template_redirect', array( __CLASS__, 'maybe_handle_link' ) );
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'handle_send' ) );
	}

	/**
	 * Email a fresh confirmation link (replacing any earlier one).
	 *
	 * @return true|WP_Error
	 */
	public static function send( $user_id ) {
		$user = get_userdata( $user_id );
		if ( ! $user || ! is_email( $user->user_email ) ) {
			return new WP_Error( 'invalid_email', __( 'We have no valid email address on file for you.', 'bricks-child' ) );
		}

		$throttle = 'agarwal_emailverify_' . (int) $user_id;
		if ( get_transient( $throttle ) ) {
			return new WP_Error( 'email_verification_throttled', __( 'A confirmation email was just sent. Please check your inbox (and spam folder) before requesting another.', 'bricks-child' ) );
		}

		$token = wp_generate_password( 32, false, false );
		update_user_meta(
			$user_id,
			self::META_TOKEN,
			array(
				'hash'    => wp_hash_password( $token ),
				'expires' => time() + self::TOKEN_TTL,
			)
		);

		$link = add_query_arg(
			array(
				self::QUERY_ARG => $token,
				'uid'           => (int) $user_id,
			),
			home_url( '/' )
		);

		$sent = wp_mail(
			$user->user_email,
			sprintf( /* translators: %s: site name */ __( '[%s] Please confirm your email address', 'bricks-child' ), wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) ),
			sprintf(
				/* translators: 1: first name, 2: confirmation link, 3: days */
				__( "Hello %1\$s,\n\nPlease confirm your email address by opening this link:\n\n%2\$s\n\nThe link works for %3\$d days. If you didn't register with Agarwal Samaj UAE, you can ignore this email.", 'bricks-child' ),
				$user->first_name ? $user->first_name : $user->display_name,
				$link,
				(int) ( self::TOKEN_TTL / DAY_IN_SECONDS )
			)
		);

		if ( ! $sent ) {
			return new WP_Error( 'email_verification_failed', __( 'We could not send the confirmation email. Please try again in a few minutes.', 'bricks-child' ) );
		}

		set_transient( $throttle, 1, self::RESEND_DELAY );

		agarwal_log_activity(
			'onboarding',
			'email_verification_sent',
			array(
				'actor_user_id' => $user_id,
				'object_type'   => 'user',
				'object_id'     => $user_id,
				'description'   => sprintf( 'Email confirmation link sent to %s', $user->user_email ),
			)
		);

		return true;
	}

	/**
	 * Check a link's token; on success mark the account's email confirmed.
	 *
	 * @return bool
	 */
	public static function verify( $user_id, $token ) {
		$user_id = (int) $user_id;
		$stored  = $user_id ? get_user_meta( $user_id, self::META_TOKEN, true ) : '';

		if ( ! is_array( $stored ) || empty( $stored['hash'] ) || (int) ( $stored['expires'] ?? 0 ) < time() ) {
			return false;
		}
		if ( ! is_string( $token ) || '' === $token || ! wp_check_password( $token, $stored['hash'] ) ) {
			return false;
		}

		delete_user_meta( $user_id, self::META_TOKEN );
		Agarwal_Quick_Registration::mark_email_verified( get_userdata( $user_id ) );

		agarwal_log_activity(
			'onboarding',
			'email_verified',
			array(
				'actor_user_id' => $user_id,
				'object_type'   => 'user',
				'object_id'     => $user_id,
				'description'   => 'Email address confirmed via emailed link',
			)
		);

		return true;
	}

	/** Landing for the emailed link: confirm, then send the member back to their registration page. */
	public static function maybe_handle_link() {
		if ( empty( $_GET[ self::QUERY_ARG ] ) || ! is_string( $_GET[ self::QUERY_ARG ] ) ) {
			return;
		}

		$ok = self::verify(
			isset( $_GET['uid'] ) ? (int) $_GET['uid'] : 0,
			sanitize_text_field( wp_unslash( $_GET[ self::QUERY_ARG ] ) )
		);

		wp_safe_redirect(
			add_query_arg( 'agarwal_step', $ok ? 'email_verified' : 'email_link_invalid', Agarwal_Membership_CTA::register_url() )
		);
		exit;
	}

	/** "Send me the confirmation email" button on the plan step. */
	public static function handle_send() {
		if ( ! is_user_logged_in() ) {
			wp_die( esc_html__( 'You must be logged in to do this.', 'bricks-child' ), 403 );
		}
		if ( ! isset( $_POST['_wpnonce'] ) || ! wp_verify_nonce( wp_unslash( $_POST['_wpnonce'] ), self::NONCE_ACTION ) ) {
			wp_die( esc_html__( 'Security check failed. Please go back and try again.', 'bricks-child' ), 403 );
		}

		$result = self::send( get_current_user_id() );

		wp_safe_redirect(
			add_query_arg( 'agarwal_step', is_wp_error( $result ) ? $result->get_error_code() : 'email_verification_sent', Agarwal_Membership_CTA::register_url() )
		);
		exit;
	}
}
