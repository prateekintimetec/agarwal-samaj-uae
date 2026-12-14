<?php
/**
 * Onboarding: open (self-serve) registration — no admin approval gate.
 *
 * Replaces the old "request membership -> admin approves -> emailed link to
 * set a password" entry. A visitor gives their name, email and UAE mobile
 * number and verifies the mobile by WhatsApp OTP; then an account is created
 * straight away (role non_paid_member), they're logged in and dropped into
 * the normal registration flow (Your Info -> Family -> Plan/payment).
 *
 * The phone is verified BEFORE any account exists, so (like
 * Agarwal_Family_Otp) verification is keyed to the phone number, not a user
 * id: a successful check mints a single-use token (transient) that the final
 * "Continue Registration" submit must present.
 *
 * Email ownership is confirmed by WordPress' own set-password email, sent on
 * signup (SMTP via the site's mailer). Using that link both verifies the
 * address and lets the member set a password for later logins — see
 * mark_email_verified(). It deliberately does NOT block registration or
 * payment, so the email step can't cost conversions.
 *
 * HTTP-agnostic; Agarwal_Request_Form owns the AJAX/admin-post layer.
 */

defined( 'ABSPATH' ) || exit;

class Agarwal_Quick_Registration {

	const TOKEN_PREFIX = 'agarwal_join_tok_';
	const TOKEN_TTL    = 30 * MINUTE_IN_SECONDS;

	const META_SELF_REGISTERED = '_agarwal_self_registered';
	const META_EMAIL_VERIFIED  = '_agarwal_email_verified';

	/** WhatsApp messages cost money and are an abuse target — cap sends. */
	const MAX_SENDS_PER_PHONE = 5;
	const MAX_SENDS_PER_IP    = 15;
	const SEND_WINDOW         = HOUR_IN_SECONDS;
	const RESEND_COOLDOWN     = 30;

	public static function init() {
		// Priority 5: must run before Agarwal_Password_Reset_Redirect (10),
		// which redirects and exits inside this same hook.
		add_action( 'after_password_reset', array( __CLASS__, 'mark_email_verified' ), 5, 1 );
	}

	/** Whether mobile numbers are verified by WhatsApp OTP (see Agarwal_WhatsApp_Switch; a missing switch means "on"). */
	public static function whatsapp_enabled() {
		return ! class_exists( 'Agarwal_WhatsApp_Switch' ) || Agarwal_WhatsApp_Switch::enabled();
	}

	/** Using a password-reset link proves the person controls the email. */
	public static function mark_email_verified( $user ) {
		if ( $user instanceof WP_User ) {
			update_user_meta( $user->ID, self::META_EMAIL_VERIFIED, 1 );
		}
	}

	public static function is_email_verified( $user_id ) {
		return (bool) get_user_meta( $user_id, self::META_EMAIL_VERIFIED, true );
	}

	/**
	 * Whether this person must still confirm their email before paying: payments
	 * are on, WhatsApp verification is off (so email is the only ownership
	 * check), and they self-registered without having used an emailed link yet.
	 * Accounts that predate open registration, and family members the primary
	 * added, are not held to it.
	 */
	public static function needs_email_verification( $user_id ) {
		if ( self::whatsapp_enabled() ) {
			return false;
		}
		if ( class_exists( 'Agarwal_Onboarding_State' ) && ! Agarwal_Onboarding_State::payment_step_enabled() ) {
			return false;
		}

		return (bool) get_user_meta( $user_id, self::META_SELF_REGISTERED, true ) && ! self::is_email_verified( $user_id );
	}

	/**
	 * Send a WhatsApp OTP to a not-yet-registered mobile number.
	 *
	 * @return string|WP_Error The normalized phone number on success.
	 */
	public static function send_code( $raw_phone ) {
		if ( ! self::whatsapp_enabled() ) {
			return new WP_Error( 'whatsapp_disabled', __( 'Mobile verification is not available right now.', 'bricks-child' ) );
		}

		$phone = Agarwal_OTP::normalize_uae_phone( $raw_phone );
		if ( is_wp_error( $phone ) ) {
			return $phone;
		}

		if ( self::phone_in_use( $phone ) ) {
			return new WP_Error( 'phone_in_use', __( 'This mobile number is already registered. Please log in to continue your registration.', 'bricks-child' ) );
		}

		$limited = self::check_send_limits( $phone );
		if ( is_wp_error( $limited ) ) {
			return $limited;
		}

		$sent = Agarwal_OTP::get_client()->send( $phone );
		if ( is_wp_error( $sent ) ) {
			return $sent;
		}

		self::record_send( $phone );

		return $phone;
	}

	/**
	 * Check the code; on success mint the single-use token the final submit needs.
	 *
	 * @return string|WP_Error The token.
	 */
	public static function verify_code( $raw_phone, $code ) {
		if ( ! self::whatsapp_enabled() ) {
			return new WP_Error( 'whatsapp_disabled', __( 'Mobile verification is not available right now.', 'bricks-child' ) );
		}

		$phone = Agarwal_OTP::normalize_uae_phone( $raw_phone );
		if ( is_wp_error( $phone ) ) {
			return $phone;
		}

		$checked = Agarwal_OTP::get_client()->check( $phone, $code );
		if ( is_wp_error( $checked ) ) {
			return $checked;
		}

		$token = wp_generate_password( 32, false, false );
		set_transient( self::TOKEN_PREFIX . $token, $phone, self::TOKEN_TTL );

		return $token;
	}

	/**
	 * Create the account for a phone that was verified via verify_code().
	 *
	 * @return int|WP_Error New user id. Error codes: invalid_name, invalid_email,
	 *                      invalid_phone, phone_not_verified, email_exists, phone_in_use.
	 */
	public static function register( $first_name, $last_name, $email, $raw_phone, $token ) {
		$first_name = sanitize_text_field( $first_name );
		$last_name  = sanitize_text_field( $last_name );
		$email      = sanitize_email( $email );

		if ( '' === $first_name || '' === $last_name ) {
			return new WP_Error( 'invalid_name', __( 'Please enter your first and last name.', 'bricks-child' ) );
		}

		if ( ! is_email( $email ) ) {
			return new WP_Error( 'invalid_email', __( 'Please enter a valid email address.', 'bricks-child' ) );
		}

		$phone = Agarwal_OTP::normalize_uae_phone( $raw_phone );
		if ( is_wp_error( $phone ) ) {
			return $phone;
		}

		// With WhatsApp verification off the number is taken as typed (unverified);
		// email confirmation is the ownership check instead.
		$whatsapp = self::whatsapp_enabled();
		if ( $whatsapp ) {
			$stored = is_string( $token ) && '' !== $token ? get_transient( self::TOKEN_PREFIX . $token ) : false;
			if ( ! is_string( $stored ) || ! hash_equals( $stored, $phone ) ) {
				return new WP_Error( 'phone_not_verified', __( 'Please verify your mobile number first.', 'bricks-child' ) );
			}
		}

		// Whoever just proved they control this phone may take over an earlier,
		// abandoned signup on it (typo'd email, never confirmed, never paid)
		// instead of being locked out by it.
		// An unverified number proves nothing, so with WhatsApp off a number never
		// blocks a signup and never lets anyone take over someone else's.
		$owner   = $whatsapp ? self::phone_owner_id( $phone ) : 0;
		$reclaim = ( $owner && self::is_reclaimable( $owner ) ) ? $owner : 0;

		if ( $owner && ! $reclaim ) {
			return new WP_Error( 'phone_in_use', __( 'This mobile number is already registered. Please log in to continue your registration.', 'bricks-child' ) );
		}

		$email_owner = email_exists( $email );
		if ( $email_owner && (int) $email_owner !== $reclaim ) {
			return new WP_Error( 'email_exists', __( 'An account with this email already exists. Please log in, or use "Lost your password?" on the login form.', 'bricks-child' ) );
		}

		if ( $reclaim ) {
			$user_id = self::restart_signup( $reclaim, $first_name, $last_name, $email );
		} else {
			$user_id = wp_insert_user(
				array(
					'user_login'   => self::generate_username( $email ),
					'user_email'   => $email,
					'first_name'   => $first_name,
					'last_name'    => $last_name,
					'display_name' => trim( $first_name . ' ' . $last_name ),
					'user_pass'    => wp_generate_password( 24 ),
					'role'         => 'non_paid_member',
				)
			);
		}

		if ( is_wp_error( $user_id ) ) {
			return new WP_Error( 'db_error', __( 'We could not create your account. Please try again.', 'bricks-child' ) );
		}

		// The verified number is both the profile's mobile number and the
		// "verified phone" the Info step checks, so the registrant is never
		// asked to verify it a second time.
		update_user_meta( $user_id, Agarwal_Profile::META_PREFIX . 'mobile_number', $phone );
		if ( $whatsapp ) {
			update_user_meta( $user_id, Agarwal_OTP::META_VERIFIED_PHONE, $phone );
			delete_transient( self::TOKEN_PREFIX . $token );
		} else {
			// A restarted signup may carry a verified number from before.
			delete_user_meta( $user_id, Agarwal_OTP::META_VERIFIED_PHONE );
		}
		update_user_meta( $user_id, self::META_SELF_REGISTERED, 1 );

		agarwal_log_activity(
			'onboarding',
			'self_registered',
			array(
				'actor_user_id' => $user_id,
				'object_type'   => 'user',
				'object_id'     => $user_id,
				'description'   => sprintf( 'New member %s %s <%s> registered; phone %s %s', $first_name, $last_name, $email, $phone, $whatsapp ? 'verified by WhatsApp' : 'not verified (WhatsApp verification off)' ),
			)
		);

		do_action( 'agarwal_self_registered', $user_id );

		return $user_id;
	}

	/** @return int User id of the account holding this E.164 number (verified, or on a profile), or 0. */
	public static function phone_owner_id( $phone ) {
		$users = get_users(
			array(
				'fields'     => 'ID',
				'number'     => 1,
				'meta_query' => array(
					'relation' => 'OR',
					array(
						'key'   => Agarwal_OTP::META_VERIFIED_PHONE,
						'value' => $phone,
					),
					array(
						'key'   => Agarwal_Profile::META_PREFIX . 'mobile_number',
						'value' => $phone,
					),
				),
			)
		);

		return $users ? (int) $users[0] : 0;
	}

	/**
	 * An unfinished self-signup nobody ever confirmed: self-registered, email
	 * never confirmed, no active membership, registration not complete. Safe
	 * to hand over to whoever proves they own the phone.
	 */
	public static function is_reclaimable( $user_id ) {
		if ( ! get_user_meta( $user_id, self::META_SELF_REGISTERED, true ) || self::is_email_verified( $user_id ) ) {
			return false;
		}
		if ( class_exists( 'Agarwal_Membership' ) && Agarwal_Membership::has_active( $user_id ) ) {
			return false;
		}
		return ! Agarwal_Onboarding_State::is_complete( $user_id );
	}

	/** @return bool Whether this number is held by an account that is NOT reclaimable (so signup must be refused). */
	public static function phone_in_use( $phone ) {
		if ( ! self::whatsapp_enabled() ) {
			return false;
		}
		$owner = self::phone_owner_id( $phone );
		return $owner && ! self::is_reclaimable( $owner );
	}

	/**
	 * Overwrite an abandoned signup with the newly submitted details. The
	 * password is rotated, which also kills any set-password link already
	 * emailed to the old (possibly mistyped, possibly someone else's) address.
	 *
	 * @return int|WP_Error
	 */
	private static function restart_signup( $user_id, $first_name, $last_name, $email ) {
		add_filter( 'send_email_change_email', '__return_false' );
		$result = wp_update_user(
			array(
				'ID'           => $user_id,
				'user_email'   => $email,
				'first_name'   => $first_name,
				'last_name'    => $last_name,
				'display_name' => trim( $first_name . ' ' . $last_name ),
			)
		);
		remove_filter( 'send_email_change_email', '__return_false' );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		wp_set_password( wp_generate_password( 24 ), $user_id );

		return (int) $user_id;
	}

	/**
	 * Fix a mistyped email on a self-registered account whose email was never
	 * confirmed. Rotates the password (so a link sent to the old address stops
	 * working); the caller must re-issue the auth cookie and re-send the
	 * set-password email.
	 *
	 * @return true|WP_Error
	 */
	public static function change_unverified_email( $user_id, $raw_email ) {
		if ( ! get_user_meta( $user_id, self::META_SELF_REGISTERED, true ) || self::is_email_verified( $user_id ) ) {
			return new WP_Error( 'email_locked', __( 'Your email address is already confirmed and can\'t be changed here.', 'bricks-child' ) );
		}

		$email = sanitize_email( $raw_email );
		if ( ! is_email( $email ) ) {
			return new WP_Error( 'invalid_email', __( 'Please enter a valid email address.', 'bricks-child' ) );
		}

		$other = email_exists( $email );
		if ( $other && (int) $other !== (int) $user_id ) {
			return new WP_Error( 'email_exists', __( 'An account with this email already exists.', 'bricks-child' ) );
		}

		add_filter( 'send_email_change_email', '__return_false' );
		$result = wp_update_user( array( 'ID' => $user_id, 'user_email' => $email ) );
		remove_filter( 'send_email_change_email', '__return_false' );

		if ( is_wp_error( $result ) ) {
			return new WP_Error( 'db_error', __( 'We could not update your email. Please try again.', 'bricks-child' ) );
		}

		wp_set_password( wp_generate_password( 24 ), $user_id );

		agarwal_log_activity(
			'onboarding',
			'email_changed_unverified',
			array(
				'actor_user_id' => $user_id,
				'object_type'   => 'user',
				'object_id'     => $user_id,
				'description'   => sprintf( 'Unconfirmed email changed to %s', $email ),
			)
		);

		return true;
	}

	// -- send limits ------------------------------------------------------

	private static function ip_key() {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : 'unknown';
		return 'agarwal_join_ip_' . md5( $ip );
	}

	private static function phone_key( $phone ) {
		return 'agarwal_join_ph_' . md5( $phone );
	}

	private static function check_send_limits( $phone ) {
		$phone_state = get_transient( self::phone_key( $phone ) );
		if ( is_array( $phone_state ) ) {
			$wait = self::RESEND_COOLDOWN - ( time() - (int) $phone_state['last'] );
			if ( $wait > 0 ) {
				/* translators: %d: seconds */
				return new WP_Error( 'otp_cooldown', sprintf( __( 'Please wait %d seconds before requesting another code.', 'bricks-child' ), $wait ) );
			}
			if ( (int) $phone_state['count'] >= self::MAX_SENDS_PER_PHONE ) {
				return new WP_Error( 'otp_rate_limited', __( 'Too many codes requested for this number. Please try again in an hour.', 'bricks-child' ) );
			}
		}

		if ( (int) get_transient( self::ip_key() ) >= self::MAX_SENDS_PER_IP ) {
			return new WP_Error( 'otp_rate_limited', __( 'Too many codes requested. Please try again later.', 'bricks-child' ) );
		}

		return true;
	}

	private static function record_send( $phone ) {
		$state = get_transient( self::phone_key( $phone ) );
		$count = is_array( $state ) ? (int) $state['count'] : 0;
		set_transient( self::phone_key( $phone ), array( 'count' => $count + 1, 'last' => time() ), self::SEND_WINDOW );
		set_transient( self::ip_key(), (int) get_transient( self::ip_key() ) + 1, self::SEND_WINDOW );
	}

	private static function generate_username( $email ) {
		$base     = sanitize_user( current( explode( '@', $email ) ), true );
		$base     = '' !== $base ? $base : 'member';
		$username = $base;
		$suffix   = 1;

		while ( username_exists( $username ) ) {
			$username = $base . $suffix;
			++$suffix;
		}

		return $username;
	}
}
