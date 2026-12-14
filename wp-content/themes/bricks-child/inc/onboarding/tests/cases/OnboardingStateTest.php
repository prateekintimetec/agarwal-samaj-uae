<?php

use PHPUnit\Framework\TestCase;

final class OnboardingStateTest extends TestCase {

	private array $user_ids = array();
	private array $unit_ids = array();

	protected function tearDown(): void {
		global $wpdb;
		foreach ( $this->unit_ids as $id ) {
			$wpdb->delete( Agarwal_Family::table_members(), array( 'family_unit_id' => $id ) );
			$wpdb->delete( Agarwal_Family::table_units(), array( 'id' => $id ) );
		}
		foreach ( $this->user_ids as $uid ) {
			wp_delete_user( $uid );
		}
		$this->user_ids = array();
		$this->unit_ids = array();
		parent::tearDown();
	}

	private function make_user() {
		$id = wp_insert_user(
			array(
				'user_login' => 'agarwal_state_test_' . wp_generate_password( 8, false ),
				'user_email' => 'state-' . wp_generate_password( 6, false ) . '@example.com',
				'user_pass'  => wp_generate_password(),
				'role'       => 'non_paid_member',
			)
		);
		$this->user_ids[] = $id;
		return $id;
	}

	public function test_new_user_defaults_to_info_step() {
		$user_id = $this->make_user();
		$this->assertSame( Agarwal_Onboarding_State::STEP_INFO, Agarwal_Onboarding_State::get_step( $user_id ) );
	}

	public function test_advance_to_moves_forward() {
		$user_id = $this->make_user();
		$this->assertTrue( Agarwal_Onboarding_State::advance_to( $user_id, Agarwal_Onboarding_State::STEP_INFO ) );
		$this->assertSame( Agarwal_Onboarding_State::STEP_INFO, Agarwal_Onboarding_State::get_step( $user_id ) );
	}

	public function test_advance_to_refuses_to_move_backward() {
		$user_id = $this->make_user();
		Agarwal_Onboarding_State::advance_to( $user_id, Agarwal_Onboarding_State::STEP_PLAN );

		$result = Agarwal_Onboarding_State::advance_to( $user_id, Agarwal_Onboarding_State::STEP_FAMILY );
		$this->assertFalse( $result );
		$this->assertSame( Agarwal_Onboarding_State::STEP_PLAN, Agarwal_Onboarding_State::get_step( $user_id ), 'advance_to() must not silently rewind a stale/replayed request' );
	}

	public function test_set_step_moves_backward_unlike_advance_to() {
		$user_id = $this->make_user();
		Agarwal_Onboarding_State::advance_to( $user_id, Agarwal_Onboarding_State::STEP_PLAN );

		$result = Agarwal_Onboarding_State::set_step( $user_id, Agarwal_Onboarding_State::STEP_INFO );
		$this->assertTrue( $result );
		$this->assertSame( Agarwal_Onboarding_State::STEP_INFO, Agarwal_Onboarding_State::get_step( $user_id ), 'set_step() is deliberate navigation (a real Back click) and must be able to move backward' );
	}

	public function test_set_step_rejects_unknown_step() {
		$user_id = $this->make_user();
		$result  = Agarwal_Onboarding_State::set_step( $user_id, 'not_a_real_step' );
		$this->assertFalse( $result );
		$this->assertSame( Agarwal_Onboarding_State::STEP_INFO, Agarwal_Onboarding_State::get_step( $user_id ) );
	}

	// -- edit mode (manual-testing fixes batch 3, item B) --

	public function test_start_editing_refuses_a_still_mid_onboarding_user() {
		$user_id = $this->make_user();
		Agarwal_Onboarding_State::advance_to( $user_id, Agarwal_Onboarding_State::STEP_FAMILY );

		$result = Agarwal_Onboarding_State::start_editing( $user_id );

		$this->assertFalse( $result );
		$this->assertFalse( Agarwal_Onboarding_State::is_editing( $user_id ) );
	}

	public function test_start_editing_succeeds_for_a_complete_user() {
		$user_id = $this->make_user();
		Agarwal_Onboarding_State::set_step( $user_id, Agarwal_Onboarding_State::STEP_COMPLETE );

		$result = Agarwal_Onboarding_State::start_editing( $user_id );

		$this->assertTrue( $result );
		$this->assertTrue( Agarwal_Onboarding_State::is_editing( $user_id ) );
	}

	public function test_entering_edit_mode_never_changes_the_step_or_is_complete() {
		$user_id = $this->make_user();
		Agarwal_Onboarding_State::set_step( $user_id, Agarwal_Onboarding_State::STEP_COMPLETE );

		Agarwal_Onboarding_State::start_editing( $user_id );

		$this->assertSame( Agarwal_Onboarding_State::STEP_COMPLETE, Agarwal_Onboarding_State::get_step( $user_id ), 'edit mode must not make a finished registration look unfinished to CTA/dashboard gating' );
		$this->assertTrue( Agarwal_Onboarding_State::is_complete( $user_id ) );
	}

	public function test_stop_editing_clears_the_flag() {
		$user_id = $this->make_user();
		Agarwal_Onboarding_State::set_step( $user_id, Agarwal_Onboarding_State::STEP_COMPLETE );
		Agarwal_Onboarding_State::start_editing( $user_id );

		Agarwal_Onboarding_State::stop_editing( $user_id );

		$this->assertFalse( Agarwal_Onboarding_State::is_editing( $user_id ) );
	}

	public function test_a_new_user_is_not_editing_by_default() {
		$user_id = $this->make_user();
		$this->assertFalse( Agarwal_Onboarding_State::is_editing( $user_id ) );
	}

	// -- registration_owner_id() / is_registration_owner_complete() (family-member-profiles) --

	public function test_registration_owner_id_is_self_for_a_solo_or_primary_user() {
		$user_id = $this->make_user();
		$this->assertSame( $user_id, Agarwal_Onboarding_State::registration_owner_id( $user_id ) );

		$unit_id = Agarwal_Family::create_unit( $user_id );
		$this->assertIsInt( $unit_id );
		$this->unit_ids[] = $unit_id;
		$this->assertSame( $user_id, Agarwal_Onboarding_State::registration_owner_id( $user_id ), 'the primary is their own registration owner' );
	}

	public function test_registration_owner_id_resolves_to_the_primary_for_a_non_primary() {
		$primary = $this->make_user();
		$unit_id = Agarwal_Family::create_unit( $primary );
		$this->unit_ids[] = $unit_id;
		$son     = $this->make_user();
		Agarwal_Family::add_member( $unit_id, $son, Agarwal_Family::RELATION_SON );

		$this->assertSame( $primary, Agarwal_Onboarding_State::registration_owner_id( $son ) );
	}

	public function test_is_registration_owner_complete_reflects_the_primarys_own_step_for_a_non_primary() {
		$primary = $this->make_user();
		$unit_id = Agarwal_Family::create_unit( $primary );
		$this->unit_ids[] = $unit_id;
		$son     = $this->make_user();
		Agarwal_Family::add_member( $unit_id, $son, Agarwal_Family::RELATION_SON );

		$this->assertFalse( Agarwal_Onboarding_State::is_registration_owner_complete( $son ), 'primary has not finished registration yet' );

		Agarwal_Onboarding_State::set_step( $primary, Agarwal_Onboarding_State::STEP_COMPLETE );

		$this->assertTrue( Agarwal_Onboarding_State::is_registration_owner_complete( $son ), 'the son\'s own step never advances, but the primary\'s does' );
		$this->assertSame( Agarwal_Onboarding_State::STEP_INFO, Agarwal_Onboarding_State::get_step( $son ), 'the dependent\'s own literal step is untouched' );
	}

	public function test_start_editing_refuses_a_non_primary_while_the_primarys_registration_is_incomplete() {
		$primary = $this->make_user();
		$unit_id = Agarwal_Family::create_unit( $primary );
		$this->unit_ids[] = $unit_id;
		$daughter = $this->make_user();
		Agarwal_Family::add_member( $unit_id, $daughter, Agarwal_Family::RELATION_DAUGHTER );

		$result = Agarwal_Onboarding_State::start_editing( $daughter );

		$this->assertFalse( $result );
		$this->assertFalse( Agarwal_Onboarding_State::is_editing( $daughter ) );
	}

	public function test_start_editing_succeeds_for_a_non_primary_once_the_primary_is_complete() {
		$primary = $this->make_user();
		$unit_id = Agarwal_Family::create_unit( $primary );
		$this->unit_ids[] = $unit_id;
		$daughter = $this->make_user();
		Agarwal_Family::add_member( $unit_id, $daughter, Agarwal_Family::RELATION_DAUGHTER );
		Agarwal_Onboarding_State::set_step( $primary, Agarwal_Onboarding_State::STEP_COMPLETE );

		$result = Agarwal_Onboarding_State::start_editing( $daughter );

		$this->assertTrue( $result );
		$this->assertTrue( Agarwal_Onboarding_State::is_editing( $daughter ) );
	}
}
