<?php

use PHPUnit\Framework\TestCase;

final class OtpTest extends TestCase {

	private array $user_ids = array();

	protected function tearDown(): void {
		global $wpdb;
		foreach ( $this->user_ids as $uid ) {
			wp_delete_user( $uid );
		}
		$this->user_ids = array();
		$wpdb->query( "DELETE FROM {$wpdb->prefix}agarwal_audit_log" );
		parent::tearDown();
	}

	private function make_user() {
		$id = wp_insert_user(
			array(
				'user_login' => 'agarwal_otp_test_' . wp_generate_password( 8, false ),
				'user_email' => 'otp-' . wp_generate_password( 6, false ) . '@example.com',
				'user_pass'  => wp_generate_password(),
				'role'       => 'non_paid_member',
			)
		);
		$this->user_ids[] = $id;
		return $id;
	}

	public function test_normalize_accepts_local_e164_and_bare_country_code() {
		$this->assertSame( '+971501234567', Agarwal_OTP::normalize_uae_phone( '0501234567' ) );
		$this->assertSame( '+971501234567', Agarwal_OTP::normalize_uae_phone( '+971501234567' ) );
		$this->assertSame( '+971501234567', Agarwal_OTP::normalize_uae_phone( '971501234567' ) );
	}

	public function test_normalize_rejects_non_uae_number() {
		$result = Agarwal_OTP::normalize_uae_phone( '+14155551234' );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'invalid_phone', $result->get_error_code() );
	}

	public function test_send_then_verify_with_correct_code_succeeds() {
		$user_id = $this->make_user();

		$phone = Agarwal_OTP::send( $user_id, '0501234567' );
		$this->assertSame( '+971501234567', $phone );
		$this->assertSame( $phone, Agarwal_OTP::get_pending_phone( $user_id ) );

		$code   = Agarwal_OTP_Client_Fake::get_last_code( $phone );
		$this->assertNotNull( $code );

		$result = Agarwal_OTP::verify( $user_id, $code );
		$this->assertTrue( $result );
		$this->assertTrue( Agarwal_OTP::is_verified( $user_id, $phone ) );
		$this->assertNull( Agarwal_OTP::get_pending_phone( $user_id ), 'Pending phone should be cleared after verification' );
	}

	public function test_verify_with_wrong_code_fails_and_leaves_pending_state_intact() {
		$user_id = $this->make_user();
		$phone   = Agarwal_OTP::send( $user_id, '0501234567' );

		$result = Agarwal_OTP::verify( $user_id, '000000' );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'invalid_code', $result->get_error_code() );
		$this->assertFalse( Agarwal_OTP::is_verified( $user_id, $phone ) );
		$this->assertSame( $phone, Agarwal_OTP::get_pending_phone( $user_id ), 'A wrong code should not clear the pending phone' );
	}

	public function test_verify_without_a_pending_send_fails() {
		$user_id = $this->make_user();
		$result  = Agarwal_OTP::verify( $user_id, '123456' );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'no_pending_otp', $result->get_error_code() );
	}

	public function test_is_verified_is_false_for_a_different_phone() {
		$user_id = $this->make_user();
		$phone   = Agarwal_OTP::send( $user_id, '0501234567' );
		$code    = Agarwal_OTP_Client_Fake::get_last_code( $phone );
		Agarwal_OTP::verify( $user_id, $code );

		$this->assertFalse( Agarwal_OTP::is_verified( $user_id, '+971529999999' ) );
	}

	public function test_cancel_pending_clears_the_pending_phone_without_verifying_it() {
		$user_id = $this->make_user();
		$phone   = Agarwal_OTP::send( $user_id, '0501234567' );
		$this->assertSame( $phone, Agarwal_OTP::get_pending_phone( $user_id ) );

		Agarwal_OTP::cancel_pending( $user_id );

		$this->assertNull( Agarwal_OTP::get_pending_phone( $user_id ) );
		$this->assertFalse( Agarwal_OTP::is_verified( $user_id, $phone ), 'Cancelling must not verify the phone' );
	}
}
