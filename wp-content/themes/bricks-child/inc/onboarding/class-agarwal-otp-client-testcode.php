<?php
/**
 * Onboarding: opt-in "test code" wrapper around the real OTP client.
 *
 * Active ONLY when wp-config.php defines AGARWAL_OTP_TEST_CODE (see
 * Agarwal_OTP::get_client()). While active, that code is accepted as a valid
 * OTP for ANY phone number, so the whole registration flow can be walked
 * through when the real WhatsApp delivery isn't working yet (e.g. the
 * provider's Meta verification is still pending). A real code still works too.
 *
 * send() still attempts the real send but never reports its failure, so the
 * flow isn't blocked by a delivery problem.
 *
 * SECURITY: with this defined, anyone who knows the code can verify any phone
 * number. It must never be defined in production wp-config.php.
 */

defined( 'ABSPATH' ) || exit;

class Agarwal_OTP_Client_TestCode implements Agarwal_OTP_Client_Interface {

	/** @var Agarwal_OTP_Client_Interface */
	private $inner;

	public function __construct( Agarwal_OTP_Client_Interface $inner ) {
		$this->inner = $inner;
	}

	public static function is_enabled() {
		return defined( 'AGARWAL_OTP_TEST_CODE' ) && '' !== trim( (string) AGARWAL_OTP_TEST_CODE );
	}

	public function send( $phone ) {
		$this->inner->send( $phone ); // Result deliberately ignored, see class docblock.
		return true;
	}

	public function check( $phone, $code ) {
		if ( hash_equals( trim( (string) AGARWAL_OTP_TEST_CODE ), trim( (string) $code ) ) ) {
			return true;
		}

		return $this->inner->check( $phone, $code );
	}
}
