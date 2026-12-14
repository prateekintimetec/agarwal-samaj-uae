<?php

use PHPUnit\Framework\TestCase;

final class ProfileTest extends TestCase {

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

	/**
	 * A user who reached onboarding the normal way — i.e. via an approved
	 * membership request, so their gotra is already stored (Module B's
	 * approve() writes `_agarwal_profile_gotra`). Pass $with_gotra = false to
	 * simulate an account created outside the request flow.
	 */
	private function make_user( $with_gotra = true ) {
		$id = wp_insert_user(
			array(
				'user_login' => 'agarwal_profile_test_' . wp_generate_password( 8, false ),
				'user_email' => 'profile-' . wp_generate_password( 6, false ) . '@example.com',
				'user_pass'  => wp_generate_password(),
				'role'       => 'non_paid_member',
			)
		);
		$this->user_ids[] = $id;

		if ( $with_gotra ) {
			$this->seed_request_gotra( $id, 'Garg' );
		}

		return $id;
	}

	/**
	 * Matches the live Google Form's required registrant fields. Gotra is no
	 * longer submitted here — it's captured at membership-request time (Module
	 * B) and shown read-only on this step. Tests that need a stored gotra set
	 * the `_agarwal_profile_gotra` meta directly, mirroring what
	 * Agarwal_Membership_Requests::approve() does.
	 */
	private function valid_payload() {
		return array(
			'mobile_number'         => '0501234567',
			'date_of_birth'         => '1990-05-15',
			'uae_emirate'           => 'Dubai',
			'native_city'           => 'Jaipur',
			'native_state'          => 'Rajasthan',
			'current_status'        => 'salaried',
			'designation_role'      => 'Engineer',
			'company_name'          => 'Acme LLC',
		);
	}

	private function seed_request_gotra( $user_id, $gotra = 'Garg' ) {
		update_user_meta( $user_id, Agarwal_Profile::META_PREFIX . 'gotra', $gotra );
	}

	public function test_save_rejects_missing_required_fields() {
		$user_id = $this->make_user();
		$result  = Agarwal_Profile::save( $user_id, array() );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'validation_failed', $result->get_error_code() );
		$this->assertArrayHasKey( 'mobile_number', $result->get_error_data() );
		// Account-sourced (name) is never a required field — it's never
		// legitimately missing, so it must never appear as an outstanding item.
		$this->assertArrayNotHasKey( 'full_name_emirates_id', $result->get_error_data() );
	}

	public function test_save_ignores_a_submitted_name_and_never_stores_it_as_meta() {
		$user_id = $this->make_user();
		$payload = $this->valid_payload();
		// A tampered/stale POST value for the account-sourced field — must
		// never be validated, stored, or surfaced back from get().
		$payload['full_name_emirates_id'] = 'Someone Else Entirely';

		$result = Agarwal_Profile::save( $user_id, $payload );
		$this->assertTrue( $result );
		$this->assertArrayNotHasKey( 'full_name_emirates_id', Agarwal_Profile::get( $user_id ) );
		$this->assertSame( '', get_user_meta( $user_id, Agarwal_Profile::META_PREFIX . 'full_name_emirates_id', true ) );
	}

	public function test_account_full_name_reads_first_and_last_name_from_the_account() {
		$user_id = $this->make_user();
		wp_update_user( array( 'ID' => $user_id, 'first_name' => 'Ravi', 'last_name' => 'Agarwal' ) );

		$this->assertSame( 'Ravi Agarwal', Agarwal_Profile::account_full_name( $user_id ) );
	}

	public function test_account_full_name_falls_back_to_display_name_when_no_first_last_name() {
		$user_id = $this->make_user();
		wp_update_user( array( 'ID' => $user_id, 'display_name' => 'Fallback Display Name' ) );

		$this->assertSame( 'Fallback Display Name', Agarwal_Profile::account_full_name( $user_id ) );
	}

	public function test_save_rejects_invalid_select_option() {
		$user_id = $this->make_user();
		$payload = $this->valid_payload();
		$payload['current_status'] = 'not-a-real-option';

		$result = Agarwal_Profile::save( $user_id, $payload );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertArrayHasKey( 'current_status', $result->get_error_data() );
	}

	public function test_save_rejects_non_uae_mobile_number() {
		$user_id = $this->make_user();
		$payload = $this->valid_payload();
		$payload['mobile_number'] = '+14155551234';

		$result = Agarwal_Profile::save( $user_id, $payload );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertArrayHasKey( 'mobile_number', $result->get_error_data() );
	}

	public function test_save_normalizes_mobile_number_to_e164() {
		$user_id = $this->make_user();
		$result  = Agarwal_Profile::save( $user_id, $this->valid_payload() );

		$this->assertTrue( $result );
		$values = Agarwal_Profile::get( $user_id );
		$this->assertSame( '+971501234567', $values['mobile_number'] );
	}

	public function test_save_keeps_request_time_gotra_and_dynamic_native_state() {
		$user_id = $this->make_user();
		$this->seed_request_gotra( $user_id, 'Garg' );

		$result = Agarwal_Profile::save( $user_id, $this->valid_payload() );

		$this->assertTrue( $result );
		$values = Agarwal_Profile::get( $user_id );
		$this->assertSame( 'Garg', $values['gotra'], 'The gotra stored at request time is still readable from the profile' );
		$this->assertSame( 'Rajasthan', $values['native_state'] );
		$this->assertTrue( Agarwal_Profile::is_complete( $user_id ) );
	}

	public function test_save_ignores_a_submitted_gotra_when_one_is_already_stored() {
		$user_id = $this->make_user();
		$this->seed_request_gotra( $user_id, 'Garg' );

		$payload          = $this->valid_payload();
		$payload['gotra'] = 'Bansal'; // A tampered/stale value in the POST — must not stick.

		$result = Agarwal_Profile::save( $user_id, $payload );
		$this->assertTrue( $result );
		$this->assertSame( 'Garg', Agarwal_Profile::get( $user_id )['gotra'] );
	}

	public function test_save_still_asks_for_gotra_when_none_was_stored() {
		// An account that reached onboarding without going through the request
		// flow (no gotra pre-stored) — the info step falls back to asking.
		$user_id = $this->make_user( false );

		$missing = Agarwal_Profile::save( $user_id, $this->valid_payload() );
		$this->assertInstanceOf( WP_Error::class, $missing );
		$this->assertArrayHasKey( 'gotra', $missing->get_error_data() );

		$payload          = $this->valid_payload();
		$payload['gotra'] = 'NotAGotra';
		$invalid          = Agarwal_Profile::save( $user_id, $payload );
		$this->assertInstanceOf( WP_Error::class, $invalid );
		$this->assertArrayHasKey( 'gotra', $invalid->get_error_data() );

		$payload['gotra'] = 'Singhal';
		$ok               = Agarwal_Profile::save( $user_id, $payload );
		$this->assertTrue( $ok );
		$this->assertSame( 'Singhal', Agarwal_Profile::get( $user_id )['gotra'] );
	}

	public function test_save_does_not_advance_onboarding_step() {
		// Saving "Your Information" only stores the fields — advancing past
		// this step requires a successful OTP verify, not just saving.
		$user_id = $this->make_user();
		Agarwal_Profile::save( $user_id, $this->valid_payload() );

		$this->assertSame( Agarwal_Onboarding_State::STEP_INFO, Agarwal_Onboarding_State::get_step( $user_id ) );
	}

	public function test_optional_field_left_blank_does_not_fail_validation() {
		$user_id = $this->make_user();
		$payload = $this->valid_payload();
		$payload['linkedin_url'] = '';

		$result = Agarwal_Profile::save( $user_id, $payload );
		$this->assertTrue( $result );
	}
}
