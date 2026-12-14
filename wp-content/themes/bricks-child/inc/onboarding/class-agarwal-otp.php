<?php
/**
 * Onboarding: OTP verification orchestrator.
 *
 * UAE-phone-number validation, pending/verified state tracking (as user
 * meta), and dispatch to whichever OTP client is active. HTTP-agnostic.
 */

defined( 'ABSPATH' ) || exit;

class Agarwal_OTP {

	const META_PENDING_PHONE  = '_agarwal_otp_pending_phone';
	const META_VERIFIED_PHONE = '_agarwal_phone_verified_number';

	/**
	 * @return Agarwal_OTP_Client_Interface Real WhatsApp client if configured,
	 *         otherwise the fake client (so local dev never breaks). A
	 *         filter lets tests inject their own.
	 */
	public static function get_client() {
		$client = null;

		if ( Agarwal_OTP_Client_WhatsApp::is_configured() ) {
			$client = new Agarwal_OTP_Client_WhatsApp();
		} else {
			$client = new Agarwal_OTP_Client_Fake();
		}

		// Opt-in test code (wp-config.php AGARWAL_OTP_TEST_CODE) — never defined in production.
		if ( Agarwal_OTP_Client_TestCode::is_enabled() ) {
			$client = new Agarwal_OTP_Client_TestCode( $client );
		}

		return apply_filters( 'agarwal_otp_client', $client );
	}

	/**
	 * Normalize a UAE phone number to E.164 (+971XXXXXXXXX, 9 digits after
	 * the country code). Accepts local (05XXXXXXXX), bare country-code
	 * (971XXXXXXXXX), and already-E.164 (+971XXXXXXXXX) input.
	 *
	 * @return string|WP_Error
	 */
	public static function normalize_uae_phone( $raw ) {
		$digits = preg_replace( '/\D/', '', (string) $raw );

		if ( '0' === substr( $digits, 0, 1 ) ) {
			$digits = '971' . substr( $digits, 1 );
		} elseif ( '971' !== substr( $digits, 0, 3 ) ) {
			$digits = '971' . $digits;
		}

		$e164 = '+' . $digits;

		if ( ! preg_match( '/^\+9715[0-9]{8}$/', $e164 ) ) {
			return new WP_Error( 'invalid_phone', __( 'Please enter a valid UAE mobile number.', 'bricks-child' ) );
		}

		return $e164;
	}

	/**
	 * Send (or resend) an OTP to a UAE phone number for a given user.
	 *
	 * @return string|WP_Error The normalized phone number on success.
	 */
	public static function send( $user_id, $raw_phone ) {
		$phone = self::normalize_uae_phone( $raw_phone );
		if ( is_wp_error( $phone ) ) {
			return $phone;
		}

		$result = self::get_client()->send( $phone );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		update_user_meta( $user_id, self::META_PENDING_PHONE, $phone );

		agarwal_log_activity(
			'onboarding',
			'otp_sent',
			array(
				'actor_user_id' => $user_id,
				'object_type'   => 'user',
				'object_id'     => $user_id,
				'description'   => sprintf( 'OTP sent to %s', $phone ),
			)
		);

		return $phone;
	}

	/**
	 * Verify a submitted OTP against the pending phone for this user.
	 *
	 * @return true|WP_Error
	 */
	public static function verify( $user_id, $code ) {
		$phone = get_user_meta( $user_id, self::META_PENDING_PHONE, true );

		if ( ! $phone ) {
			return new WP_Error( 'no_pending_otp', __( 'Please request a verification code first.', 'bricks-child' ) );
		}

		$result = self::get_client()->check( $phone, $code );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		update_user_meta( $user_id, self::META_VERIFIED_PHONE, $phone );
		delete_user_meta( $user_id, self::META_PENDING_PHONE );

		agarwal_log_activity(
			'onboarding',
			'otp_verified',
			array(
				'actor_user_id' => $user_id,
				'object_type'   => 'user',
				'object_id'     => $user_id,
				'description'   => sprintf( 'Phone %s verified', $phone ),
			)
		);

		return true;
	}

	/**
	 * @return bool True if this exact phone number is already verified for this user.
	 */
	public static function is_verified( $user_id, $phone ) {
		$verified = get_user_meta( $user_id, self::META_VERIFIED_PHONE, true );
		return $verified && $verified === $phone;
	}

	/**
	 * @return string|null The phone this user has an OTP outstanding for, if any.
	 */
	public static function get_pending_phone( $user_id ) {
		$phone = get_user_meta( $user_id, self::META_PENDING_PHONE, true );
		return $phone ? $phone : null;
	}

	/**
	 * Cancel a pending OTP without verifying it — used by the "Back to
	 * Family Details" link so a user can re-edit before requesting a new
	 * code, rather than being stuck on the OTP screen.
	 */
	public static function cancel_pending( $user_id ) {
		delete_user_meta( $user_id, self::META_PENDING_PHONE );
	}
}
