<?php
/**
 * Onboarding: fake OTP client for local dev/testing.
 *
 * Used automatically whenever real WhatsApp credentials aren't configured
 * (see Agarwal_OTP::get_client()), so the onboarding flow works end-to-end
 * on a machine with no public URL / no WhatsApp account. "Sends" a code by
 * storing it in a transient and writing it to the debug log, instead of
 * actually messaging anyone.
 */

defined( 'ABSPATH' ) || exit;

class Agarwal_OTP_Client_Fake implements Agarwal_OTP_Client_Interface {

	const TRANSIENT_PREFIX = 'agarwal_otp_fake_';
	const EXPIRY_SECONDS    = 600;

	public function send( $phone ) {
		$code = (string) wp_rand( 100000, 999999 );

		set_transient( self::TRANSIENT_PREFIX . md5( $phone ), $code, self::EXPIRY_SECONDS );

		if ( function_exists( 'error_log' ) ) {
			error_log( sprintf( '[Agarwal OTP fake client] Verification code for %s is %s (dev only, no real WhatsApp message sent)', $phone, $code ) );
		}

		return true;
	}

	public function check( $phone, $code ) {
		$key    = self::TRANSIENT_PREFIX . md5( $phone );
		$stored = get_transient( $key );

		if ( false === $stored ) {
			return new WP_Error( 'invalid_code', __( 'This code has expired. Please request a new one.', 'bricks-child' ) );
		}

		if ( ! hash_equals( (string) $stored, (string) $code ) ) {
			return new WP_Error( 'invalid_code', __( 'That code is incorrect. Please try again.', 'bricks-child' ) );
		}

		delete_transient( $key );

		return true;
	}

	/**
	 * Test/dev helper — read back the last code issued for a phone without
	 * needing to intercept a real message. Not part of the client interface.
	 */
	public static function get_last_code( $phone ) {
		$stored = get_transient( self::TRANSIENT_PREFIX . md5( $phone ) );
		return false === $stored ? null : (string) $stored;
	}
}
