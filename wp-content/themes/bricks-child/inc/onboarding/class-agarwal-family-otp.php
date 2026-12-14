<?php
/**
 * Onboarding: OTP verification for a FAMILY MEMBER's mobile number.
 *
 * A sibling of Agarwal_OTP, not a wrapper around it — that class keys
 * pending/verified state to a WP user id, but a family member has no
 * account yet at the point they're being added (their account is created
 * during the same form submission that this verification must gate). So
 * this class keys verification to the phone number itself, via a short-lived
 * transient, and only reuses Agarwal_OTP for the parts that are already
 * phone-string-generic: normalize_uae_phone() and get_client() (so this
 * automatically uses WhatsApp when configured, the Fake dev client otherwise —
 * no separate messaging integration).
 */

defined( 'ABSPATH' ) || exit;

class Agarwal_Family_Otp {

	const TRANSIENT_PREFIX = 'agarwal_family_otp_verified_';
	const TTL              = 30 * MINUTE_IN_SECONDS;

	/**
	 * @return string|WP_Error The normalized phone number on success.
	 */
	public static function send( $raw_phone ) {
		$phone = Agarwal_OTP::normalize_uae_phone( $raw_phone );
		if ( is_wp_error( $phone ) ) {
			return $phone;
		}

		$result = Agarwal_OTP::get_client()->send( $phone );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return $phone;
	}

	/**
	 * @return true|WP_Error
	 */
	public static function verify( $raw_phone, $code ) {
		$phone = Agarwal_OTP::normalize_uae_phone( $raw_phone );
		if ( is_wp_error( $phone ) ) {
			return $phone;
		}

		$result = Agarwal_OTP::get_client()->check( $phone, $code );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		set_transient( self::transient_key( $phone ), 1, self::TTL );

		return true;
	}

	/**
	 * @return bool True if this exact phone number was verified within the
	 *              last self::TTL seconds. Invalid input is never "verified".
	 */
	public static function is_verified( $raw_phone ) {
		$phone = Agarwal_OTP::normalize_uae_phone( $raw_phone );
		if ( is_wp_error( $phone ) ) {
			return false;
		}

		return (bool) get_transient( self::transient_key( $phone ) );
	}

	private static function transient_key( $phone ) {
		return self::TRANSIENT_PREFIX . md5( $phone );
	}
}
