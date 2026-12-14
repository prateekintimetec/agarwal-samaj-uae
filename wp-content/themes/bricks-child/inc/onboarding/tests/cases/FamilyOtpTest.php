<?php

use PHPUnit\Framework\TestCase;

/**
 * Agarwal_Family_Otp — phone-keyed OTP verification for a family member who
 * has no WP account yet (unlike Agarwal_OTP, which keys state to a user id).
 * Same send/verify shape as OtpTest, no user involved anywhere here.
 *
 * Each test uses its own phone number rather than reusing '0501234567' the
 * way OtpTest does — OtpTest's storage is keyed to a fresh user id per test,
 * so the same phone number across tests never collides, but this class's
 * verified state is keyed to the phone number ITSELF (that's the whole
 * point — a family member has no user id yet when this runs), so reusing a
 * literal number across tests would leak a still-live "verified" transient
 * from one test into the next.
 */
final class FamilyOtpTest extends TestCase {

	public function test_send_then_verify_with_correct_code_marks_the_phone_verified() {
		$phone = Agarwal_Family_Otp::send( '0501111101' );
		$this->assertSame( '+971501111101', $phone );
		$this->assertFalse( Agarwal_Family_Otp::is_verified( $phone ), 'sending alone does not verify' );

		$code = Agarwal_OTP_Client_Fake::get_last_code( $phone );
		$this->assertNotNull( $code );

		$result = Agarwal_Family_Otp::verify( $phone, $code );
		$this->assertTrue( $result );
		$this->assertTrue( Agarwal_Family_Otp::is_verified( $phone ) );
	}

	public function test_verify_with_wrong_code_fails_and_leaves_the_phone_unverified() {
		$phone = Agarwal_Family_Otp::send( '0501111102' );

		$result = Agarwal_Family_Otp::verify( $phone, '000000' );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'invalid_code', $result->get_error_code() );
		$this->assertFalse( Agarwal_Family_Otp::is_verified( $phone ) );
	}

	public function test_send_rejects_a_non_uae_number() {
		$result = Agarwal_Family_Otp::send( '+14155551234' );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'invalid_phone', $result->get_error_code() );
	}

	public function test_is_verified_is_false_for_a_phone_that_was_never_sent_a_code() {
		$this->assertFalse( Agarwal_Family_Otp::is_verified( '0501111103' ) );
	}

	public function test_is_verified_is_false_for_garbage_input() {
		$this->assertFalse( Agarwal_Family_Otp::is_verified( 'not-a-phone' ) );
	}

	public function test_verification_is_scoped_to_the_exact_phone_number() {
		$phone_a = Agarwal_Family_Otp::send( '0501111104' );
		Agarwal_Family_Otp::verify( $phone_a, Agarwal_OTP_Client_Fake::get_last_code( $phone_a ) );

		$this->assertTrue( Agarwal_Family_Otp::is_verified( $phone_a ) );
		$this->assertFalse( Agarwal_Family_Otp::is_verified( '0501111105' ), 'a different phone must not read as verified' );
	}

	public function test_two_different_phones_can_be_verified_independently() {
		$phone_a = Agarwal_Family_Otp::send( '0501111106' );
		$phone_b = Agarwal_Family_Otp::send( '0501111107' );

		Agarwal_Family_Otp::verify( $phone_a, Agarwal_OTP_Client_Fake::get_last_code( $phone_a ) );

		$this->assertTrue( Agarwal_Family_Otp::is_verified( $phone_a ) );
		$this->assertFalse( Agarwal_Family_Otp::is_verified( $phone_b ), 'verifying one phone must not verify another' );
	}
}
