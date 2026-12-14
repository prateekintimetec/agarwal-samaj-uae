<?php
/**
 * Transactional emails for the request/approval workflow.
 *
 * The set-password email (sent after approval, and on open self-registration) is WP core's native new-user/password-setup
 * notification (triggered in Agarwal_Membership_Requests::approve() and
 * Agarwal_Family_Registration::register(), both via
 * wp_new_user_notification( $user_id, null, 'user' )) — this class rewrites
 * its subject/body via the `wp_new_user_notification_email` filter rather
 * than reimplementing password-reset-key generation, so WP's own reset link
 * is preserved exactly. The submission-confirmation and rejection emails are
 * sent directly, hooked onto the state machine's action hooks rather than
 * called inline, so email delivery failures never block the DB state change.
 *
 * Every email reads as a message from the organisation (greeting, plain
 * statement of what happened, a way to reach us, a sign-off) rather than a
 * bare system notice.
 */

defined( 'ABSPATH' ) || exit;

class Agarwal_Request_Emails {

	const CONTACT_EMAIL = 'uaeagarwalsamaj@gmail.com';

	public static function init() {
		add_action( 'agarwal_membership_request_created', array( __CLASS__, 'send_confirmation' ), 10, 4 );
		add_action( 'agarwal_membership_request_rejected', array( __CLASS__, 'send_rejection' ), 10, 3 );
		add_filter( 'wp_new_user_notification_email', array( __CLASS__, 'filter_approval_email' ), 10, 3 );
	}

	// -----------------------------------------------------------------
	//  Request confirmation
	// -----------------------------------------------------------------

	public static function send_confirmation( $id, $first_name, $last_name, $email ) {
		wp_mail( $email, self::confirmation_subject(), self::confirmation_body( $first_name ) );
	}

	private static function confirmation_subject() {
		return __( "We've received your membership request", 'bricks-child' );
	}

	private static function confirmation_body( $first_name ) {
		return sprintf(
			/* translators: 1: requester first name, 2: contact email address */
			__(
				"Dear %1\$s,\n\nThank you for applying for membership with Agarwal Samaj, UAE.\n\nOur team is reviewing your request and will get back to you shortly. You don't need to do anything else for now.\n\nIf you have any questions in the meantime, reach us at %2\$s.\n\nWarm regards,\nAgarwal Samaj, UAE",
				'bricks-child'
			),
			$first_name,
			self::CONTACT_EMAIL
		);
	}

	// -----------------------------------------------------------------
	//  Rejection
	// -----------------------------------------------------------------

	public static function send_rejection( $id, $request, $remark ) {
		wp_mail( $request->email, self::rejection_subject(), self::rejection_body( $request->first_name, $remark ) );
	}

	private static function rejection_subject() {
		return __( 'An update on your membership request', 'bricks-child' );
	}

	private static function rejection_body( $first_name, $remark ) {
		$body = sprintf(
			/* translators: %s: requester first name */
			__(
				"Dear %s,\n\nThank you for your interest in joining Agarwal Samaj, UAE. After reviewing your request, we're unable to approve it at this time.",
				'bricks-child'
			),
			$first_name
		);

		$remark = trim( (string) $remark );
		if ( '' !== $remark ) {
			$body .= "\n\n" . sanitize_textarea_field( $remark );
		}

		$body .= "\n\n" . sprintf(
			/* translators: %s: contact email address */
			__( 'If you have questions about this decision, or would like to apply again in the future, write to us at %s.', 'bricks-child' ),
			self::CONTACT_EMAIL
		);

		$body .= "\n\n" . self::sign_off();

		return $body;
	}

	// -----------------------------------------------------------------
	//  Approval / set-password (WP core's own email, rewritten in place)
	// -----------------------------------------------------------------

	/**
	 * @param array   $email    { to, subject, message, headers } — WP core's own array, built around a
	 *                          password-reset-key link in $email['message'].
	 * @param WP_User $user     The newly-created member.
	 * @param string  $blogname Site title (unused — the copy names the org directly).
	 * @return array
	 */
	public static function filter_approval_email( $email, $user, $blogname ) {
		if ( ! preg_match( '~https?://\S+~', (string) $email['message'], $matches ) ) {
			// No link found (unexpected shape) — leave WP's default email alone
			// rather than send a broken one with no way to set a password.
			return $email;
		}

		$reset_link = $matches[0];
		$name       = $user->first_name ? $user->first_name : $user->display_name;
		$primary    = self::primary_for_family_member( $user->ID );

		if ( $primary ) {
			$email['subject'] = __( "You've been added to an Agarwal Samaj, UAE family membership", 'bricks-child' );
			$email['message'] = sprintf(
				/* translators: 1: family member's name, 2: primary member's name, 3: password-set link, 4: contact email address */
				__(
					"Dear %1\$s,\n\n%2\$s has added you as a family member on their Agarwal Samaj, UAE membership.\n\nTo access your own profile, please set your password using the link below:\n\n%3\$s\n\nIf you didn't expect this email or need help, contact us at %4\$s.\n\nWarm regards,\nAgarwal Samaj, UAE",
					'bricks-child'
				),
				$name,
				$primary->first_name ? $primary->first_name : $primary->display_name,
				$reset_link,
				self::CONTACT_EMAIL
			);

			return $email;
		}

		if ( get_user_meta( $user->ID, Agarwal_Quick_Registration::META_SELF_REGISTERED, true ) ) {
			$email['subject'] = __( 'Welcome to Agarwal Samaj, UAE — confirm your email', 'bricks-child' );
			$email['message'] = sprintf(
				/* translators: 1: member's name, 2: password-set link, 3: registration page URL, 4: contact email address */
				__(
					"Dear %1\$s,\n\nWelcome to Agarwal Samaj, UAE. Your registration has started and your mobile number is verified.\n\nPlease confirm your email address and set your password using the link below. You'll need the password to log in again later:\n\n%2\$s\n\nYou can continue your registration at any time here:\n\n%3\$s\n\nIf you didn't expect this email or need help, contact us at %4\$s.\n\nWarm regards,\nAgarwal Samaj, UAE",
					'bricks-child'
				),
				$name,
				$reset_link,
				Agarwal_Membership_CTA::register_url(),
				self::CONTACT_EMAIL
			);

			return $email;
		}

		$email['subject'] = __( 'Welcome to Agarwal Samaj, UAE — set your password', 'bricks-child' );
		$email['message'] = sprintf(
			/* translators: 1: member's name, 2: password-set link, 3: contact email address */
			__(
				"Dear %1\$s,\n\nWelcome to Agarwal Samaj, UAE. We're glad to have you with us.\n\nYour membership account has been approved. To finish setting up your account, please set your password using the link below:\n\n%2\$s\n\nOnce your password is set, you'll be able to log in and complete your registration.\n\nIf you didn't expect this email or need help, contact us at %3\$s.\n\nWarm regards,\nAgarwal Samaj, UAE",
				'bricks-child'
			),
			$name,
			$reset_link,
			self::CONTACT_EMAIL
		);

		return $email;
	}

	/**
	 * @param int $user_id
	 * @return WP_User|null The family's primary member, or null if $user_id
	 *                      isn't a non-primary member of any family unit.
	 */
	private static function primary_for_family_member( $user_id ) {
		if ( ! class_exists( 'Agarwal_Family' ) ) {
			return null;
		}

		$unit = Agarwal_Family::get_unit_for_user( $user_id );

		if ( ! $unit || (int) $unit->primary_user_id === (int) $user_id ) {
			return null;
		}

		$primary = get_user_by( 'id', $unit->primary_user_id );

		return $primary ? $primary : null;
	}

	// -----------------------------------------------------------------

	private static function sign_off() {
		return __( 'Warm regards,', 'bricks-child' ) . "\n" . __( 'Agarwal Samaj, UAE', 'bricks-child' );
	}
}
