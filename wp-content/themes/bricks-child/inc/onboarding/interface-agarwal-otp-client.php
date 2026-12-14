<?php
/**
 * Onboarding: OTP client contract.
 *
 * Lets Agarwal_OTP work against either the real WhatsApp client
 * or a fake/local one without changing any calling code — this is what
 * "build against a stubbed/mocked client" actually means here.
 */

defined( 'ABSPATH' ) || exit;

interface Agarwal_OTP_Client_Interface {

	/**
	 * Start verification for a phone number (send an OTP).
	 *
	 * @param string $phone E.164 phone number, e.g. +9715XXXXXXXX.
	 * @return true|WP_Error
	 */
	public function send( $phone );

	/**
	 * Check a submitted OTP code against a pending verification.
	 *
	 * @param string $phone E.164 phone number.
	 * @param string $code  User-submitted code.
	 * @return true|WP_Error WP_Error( 'invalid_code' ) on mismatch/expiry.
	 */
	public function check( $phone, $code );
}
