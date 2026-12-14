<?php

use PHPUnit\Framework\TestCase;

final class FamilyRegistrationTest extends TestCase {

	private array $user_ids       = array();
	private array $unit_ids       = array();
	private array $membership_ids = array();

	protected function tearDown(): void {
		global $wpdb;
		foreach ( $this->membership_ids as $id ) {
			$wpdb->delete( $wpdb->prefix . 'agarwal_memberships', array( 'id' => $id ) );
		}
		foreach ( $this->unit_ids as $id ) {
			$wpdb->delete( Agarwal_Family::table_members(), array( 'family_unit_id' => $id ) );
			$wpdb->delete( Agarwal_Family::table_units(), array( 'id' => $id ) );
		}
		foreach ( $this->user_ids as $uid ) {
			wp_delete_user( $uid );
		}
		$this->user_ids       = array();
		$this->unit_ids       = array();
		$this->membership_ids = array();
		$wpdb->query( "DELETE FROM {$wpdb->prefix}agarwal_audit_log" );
		remove_filter( 'pre_wp_mail', '__return_true' );
		parent::tearDown();
	}

	protected function setUp(): void {
		parent::setUp();
		add_filter( 'pre_wp_mail', '__return_true' );
	}

	private function make_primary() {
		$id = wp_insert_user(
			array(
				'user_login' => 'agarwal_famreg_' . wp_generate_password( 8, false ),
				'user_email' => 'famreg-' . wp_generate_password( 6, false ) . '@example.com',
				'user_pass'  => wp_generate_password(),
				'role'       => 'non_paid_member',
			)
		);
		$this->user_ids[] = $id;
		return $id;
	}

	/**
	 * A fresh, unique UAE phone number already OTP-verified via the real
	 * send/verify flow (Fake client, same pattern as OtpTest) — the shape
	 * validate_members() now requires for every family member row.
	 */
	private static int $phone_counter = 0;
	private function verified_phone(): string {
		self::$phone_counter++;
		$raw   = '05' . str_pad( (string) self::$phone_counter, 8, '0', STR_PAD_LEFT );
		$phone = Agarwal_Family_Otp::send( $raw );
		Agarwal_Family_Otp::verify( $phone, Agarwal_OTP_Client_Fake::get_last_code( $phone ) );
		return $phone;
	}

	public function test_register_rejects_duplicate_member_emails() {
		$primary = $this->make_primary();

		$result = Agarwal_Family_Registration::register(
			$primary,
			array(
				array( 'first_name' => 'A', 'last_name' => 'Kumar', 'email' => 'dup@example.com', 'relation' => 'wife', 'mobile_number' => $this->verified_phone() ),
				array( 'first_name' => 'B', 'last_name' => 'Kumar', 'email' => 'dup@example.com', 'relation' => 'son', 'mobile_number' => $this->verified_phone() ),
			)
		);

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'duplicate_email', $result->get_error_code() );
	}

	public function test_register_allows_many_family_members_with_no_cap() {
		$primary = $this->make_primary();
		$members = array();
		$relations = array( 'son', 'son', 'son', 'daughter', 'daughter', 'father', 'mother' );
		foreach ( $relations as $i => $relation ) {
			$members[] = array( 'first_name' => "Member$i", 'last_name' => 'Test', 'email' => "m{$i}-" . wp_generate_password( 4, false ) . '@example.com', 'relation' => $relation, 'mobile_number' => $this->verified_phone() );
		}

		$unit_id = Agarwal_Family_Registration::register( $primary, $members );
		$this->assertIsInt( $unit_id );
		$this->unit_ids[] = $unit_id;

		$linked = Agarwal_Family::get_members( $unit_id );
		$this->assertCount( 8, $linked, 'self + 7 members, no cap' );
		foreach ( $linked as $m ) {
			if ( 'self' !== $m->relation ) {
				$this->user_ids[] = (int) $m->user_id;
			}
		}
	}

	public function test_register_rejects_a_member_with_no_relation() {
		$primary = $this->make_primary();

		$result = Agarwal_Family_Registration::register(
			$primary,
			array( array( 'first_name' => 'Nameless', 'last_name' => 'Relation', 'email' => 'norel@example.com', 'relation' => '' ) )
		);

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'invalid_relation', $result->get_error_code() );
	}

	public function test_register_rejects_an_unknown_relation() {
		$primary = $this->make_primary();

		$result = Agarwal_Family_Registration::register(
			$primary,
			array( array( 'first_name' => 'Distant', 'last_name' => 'Cousin', 'email' => 'cousin@example.com', 'relation' => 'cousin' ) )
		);

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'invalid_relation', $result->get_error_code() );
	}

	public function test_register_with_no_members_creates_family_unit_with_just_self() {
		$primary = $this->make_primary();

		$unit_id = Agarwal_Family_Registration::register( $primary, array() );
		$this->assertIsInt( $unit_id );
		$this->unit_ids[] = $unit_id;

		$members = Agarwal_Family::get_members( $unit_id );
		$this->assertCount( 1, $members );
		$this->assertSame( 'self', $members[0]->relation );
		$this->assertSame( Agarwal_Onboarding_State::STEP_PLAN, Agarwal_Onboarding_State::get_step( $primary ) );
	}

	public function test_register_creates_logins_and_stores_dob_plus_gender_derived_from_relation() {
		$primary = $this->make_primary();

		$wife_email = 'wife-' . wp_generate_password( 6, false ) . '@example.com';
		$son_email  = 'son-' . wp_generate_password( 6, false ) . '@example.com';

		$wife_phone = $this->verified_phone();
		$son_phone  = $this->verified_phone();

		$unit_id = Agarwal_Family_Registration::register(
			$primary,
			array(
				// No 'gender' key submitted — it must be derived from 'relation'.
				array( 'first_name' => 'Wife', 'last_name' => 'Name', 'email' => $wife_email, 'relation' => 'wife', 'dob' => '1992-03-10', 'mobile_number' => $wife_phone ),
				array( 'first_name' => 'Son', 'last_name' => 'Name', 'email' => $son_email, 'relation' => 'son', 'dob' => '2015-07-01', 'mobile_number' => $son_phone ),
			)
		);
		$this->assertIsInt( $unit_id );
		$this->unit_ids[] = $unit_id;

		$members = Agarwal_Family::get_members( $unit_id );
		$this->assertCount( 3, $members, 'self + wife + son' );
		$this->assertSame( 'self', $members[0]->relation, 'self is ordered first' );

		$wife_user = get_user_by( 'email', $wife_email );
		$this->assertNotFalse( $wife_user );
		$this->user_ids[] = $wife_user->ID;
		$this->assertContains( 'non_paid_member', $wife_user->roles );
		$this->assertSame( 'Wife', get_user_meta( $wife_user->ID, 'first_name', true ), 'first name stored on the account' );
		$this->assertSame( 'Name', get_user_meta( $wife_user->ID, 'last_name', true ), 'last name stored on the account' );
		$this->assertSame( 'Wife Name', $wife_user->display_name, 'display name is "First Last"' );
		$this->assertSame( '1992-03-10', get_user_meta( $wife_user->ID, Agarwal_Profile::META_PREFIX . 'date_of_birth', true ) );
		$this->assertSame( 'female', get_user_meta( $wife_user->ID, Agarwal_Profile::META_PREFIX . 'gender', true ), 'wife -> female' );
		$this->assertSame( $wife_phone, get_user_meta( $wife_user->ID, Agarwal_Profile::META_PREFIX . 'mobile_number', true ), 'the verified mobile number is stored on the new account' );

		$son_user = get_user_by( 'email', $son_email );
		$this->assertNotFalse( $son_user );
		$this->user_ids[] = $son_user->ID;
		$this->assertSame( '2015-07-01', get_user_meta( $son_user->ID, Agarwal_Profile::META_PREFIX . 'date_of_birth', true ) );
		$this->assertSame( 'male', get_user_meta( $son_user->ID, Agarwal_Profile::META_PREFIX . 'gender', true ), 'son -> male' );

		$this->assertSame( Agarwal_Onboarding_State::STEP_PLAN, Agarwal_Onboarding_State::get_step( $primary ) );
	}

	public function test_register_copies_the_primarys_gotra_onto_each_new_member() {
		$primary = $this->make_primary();
		update_user_meta( $primary, Agarwal_Profile::META_PREFIX . 'gotra', 'Garg' );

		$wife_email = 'gotra-wife-' . wp_generate_password( 6, false ) . '@example.com';
		$unit_id    = Agarwal_Family_Registration::register(
			$primary,
			array( array( 'first_name' => 'Wife', 'last_name' => 'Name', 'email' => $wife_email, 'relation' => 'wife', 'mobile_number' => $this->verified_phone() ) )
		);
		$this->assertIsInt( $unit_id );
		$this->unit_ids[] = $unit_id;

		$wife_user = get_user_by( 'email', $wife_email );
		$this->user_ids[] = $wife_user->ID;

		$this->assertSame( 'Garg', get_user_meta( $wife_user->ID, Agarwal_Profile::META_PREFIX . 'gotra', true ), 'a family shares one Gotra — inherited from the primary, not asked' );
	}

	public function test_register_leaves_gotra_blank_when_the_primary_has_none_stored() {
		$primary = $this->make_primary();
		// No gotra stored for the primary (e.g. an account created outside the request flow).

		$son_email = 'gotra-none-' . wp_generate_password( 6, false ) . '@example.com';
		$unit_id   = Agarwal_Family_Registration::register(
			$primary,
			array( array( 'first_name' => 'Son', 'last_name' => 'Name', 'email' => $son_email, 'relation' => 'son', 'mobile_number' => $this->verified_phone() ) )
		);
		$this->unit_ids[] = $unit_id;

		$son_user         = get_user_by( 'email', $son_email );
		$this->user_ids[] = $son_user->ID;

		$this->assertSame( '', get_user_meta( $son_user->ID, Agarwal_Profile::META_PREFIX . 'gotra', true ) );
	}

	public function test_add_members_also_copies_the_primarys_gotra() {
		$primary = $this->make_primary();
		update_user_meta( $primary, Agarwal_Profile::META_PREFIX . 'gotra', 'Bansal' );
		$unit_id = Agarwal_Family::create_unit( $primary );
		$this->unit_ids[] = $unit_id;

		$email  = 'gotra-add-' . wp_generate_password( 6, false ) . '@example.com';
		$result = Agarwal_Family_Registration::add_members(
			$primary,
			array( array( 'first_name' => 'Late', 'last_name' => 'Arrival', 'email' => $email, 'relation' => 'daughter', 'mobile_number' => $this->verified_phone() ) )
		);
		$this->assertIsArray( $result );
		$this->user_ids[] = $result[0];

		$this->assertSame( 'Bansal', get_user_meta( $result[0], Agarwal_Profile::META_PREFIX . 'gotra', true ) );
	}

	public function test_register_reuses_existing_user_by_email_instead_of_duplicating() {
		$primary = $this->make_primary();

		$existing_id = wp_insert_user(
			array(
				'user_login' => 'agarwal_existing_member_' . wp_generate_password( 6, false ),
				'user_email' => 'existing-family@example.com',
				'user_pass'  => wp_generate_password(),
				'role'       => 'subscriber',
			)
		);
		$this->user_ids[] = $existing_id;

		$unit_id = Agarwal_Family_Registration::register(
			$primary,
			array( array( 'first_name' => 'Existing', 'last_name' => 'Member', 'email' => 'existing-family@example.com', 'relation' => 'wife', 'mobile_number' => $this->verified_phone() ) )
		);
		$this->unit_ids[] = $unit_id;

		$members = Agarwal_Family::get_members( $unit_id );
		$wife    = current( array_filter( $members, fn( $m ) => 'wife' === $m->relation ) );
		$this->assertSame( $existing_id, (int) $wife->user_id );
		$this->assertSame( 'Existing Member', get_userdata( $existing_id )->display_name, 'reused account gets the "First Last" display name' );
	}

	// -- add_members(): post-registration "add a family member" (manual-testing fixes batch 3, item B) --

	private function membership_row_for_user( $user_id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}agarwal_memberships WHERE user_id = %d", $user_id ) );
	}

	private function activate_membership( $user_id, $plan_id ) {
		Agarwal_Membership_Sync::handle_event(
			json_decode(
				wp_json_encode(
					array(
						'type' => 'checkout.session.completed',
						'data' => array(
							'object' => array(
								'id'           => 'cs_famreg_' . wp_generate_password( 6, false ),
								'subscription' => 'sub_famreg_' . wp_generate_password( 6, false ),
								'metadata'     => array( 'user_id' => (string) $user_id, 'plan_id' => $plan_id ),
							),
						),
					)
				)
			)
		);
		$row = $this->membership_row_for_user( $user_id );
		if ( $row ) {
			$this->membership_ids[] = $row->id;
		}
	}

	public function test_add_members_rejects_a_non_primary_user() {
		$primary = $this->make_primary();
		$unit_id = Agarwal_Family::create_unit( $primary );
		$this->unit_ids[] = $unit_id;

		$spouse = $this->make_primary();
		Agarwal_Family::add_member( $unit_id, $spouse, 'wife' );

		$result = Agarwal_Family_Registration::add_members(
			$spouse,
			array( array( 'first_name' => 'New', 'last_name' => 'Kid', 'email' => 'newkid@example.com', 'relation' => 'son' ) )
		);

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'not_primary', $result->get_error_code() );
	}

	public function test_add_members_rejects_a_user_with_no_family_unit_at_all() {
		$user_id = $this->make_primary();

		$result = Agarwal_Family_Registration::add_members(
			$user_id,
			array( array( 'first_name' => 'New', 'last_name' => 'Kid', 'email' => 'nounit@example.com', 'relation' => 'son' ) )
		);

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'not_primary', $result->get_error_code() );
	}

	public function test_add_members_rejects_an_empty_list() {
		$primary = $this->make_primary();
		$unit_id = Agarwal_Family::create_unit( $primary );
		$this->unit_ids[] = $unit_id;

		$result = Agarwal_Family_Registration::add_members( $primary, array() );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'no_members', $result->get_error_code() );
	}

	public function test_add_members_links_a_new_member_into_the_existing_unit() {
		$primary = $this->make_primary();
		$unit_id = Agarwal_Family::create_unit( $primary );
		$this->unit_ids[] = $unit_id;

		$email  = 'addmember-' . wp_generate_password( 6, false ) . '@example.com';
		$result = Agarwal_Family_Registration::add_members(
			$primary,
			array( array( 'first_name' => 'Late', 'last_name' => 'Arrival', 'email' => $email, 'relation' => 'daughter', 'mobile_number' => $this->verified_phone() ) )
		);

		$this->assertIsArray( $result );
		$this->assertCount( 1, $result );
		$this->user_ids[] = $result[0];

		$members = Agarwal_Family::get_members( $unit_id );
		$this->assertCount( 2, $members, 'self + the newly added member' );

		$new_user = get_user_by( 'email', $email );
		$this->assertNotFalse( $new_user );
		$this->assertContains( 'non_paid_member', $new_user->roles, 'no active membership yet -> stays non_paid_member' );
	}

	public function test_add_members_immediately_promotes_the_new_member_when_the_primary_is_already_active() {
		$primary = $this->make_primary();
		$unit_id = Agarwal_Family::create_unit( $primary );
		$this->unit_ids[] = $unit_id;
		$this->activate_membership( $primary, 'family_annual' );

		$email  = 'immediate-' . wp_generate_password( 6, false ) . '@example.com';
		$result = Agarwal_Family_Registration::add_members(
			$primary,
			array( array( 'first_name' => 'Immediate', 'last_name' => 'Access', 'email' => $email, 'relation' => 'son', 'mobile_number' => $this->verified_phone() ) )
		);

		$this->assertIsArray( $result );
		$new_user_id      = $result[0];
		$this->user_ids[] = $new_user_id;

		$this->assertContains( 'paid_member', get_userdata( $new_user_id )->roles, 'fanned out immediately, not on the next webhook' );
	}

	public function test_add_members_is_blocked_when_the_active_plan_is_individual() {
		$primary = $this->make_primary();
		$unit_id = Agarwal_Family::create_unit( $primary );
		$this->unit_ids[] = $unit_id;
		$this->activate_membership( $primary, 'individual_annual' );

		$result = Agarwal_Family_Registration::add_members(
			$primary,
			array( array( 'first_name' => 'Blocked', 'last_name' => 'Add', 'email' => 'blocked@example.com', 'relation' => 'wife' ) )
		);

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'individual_plan_blocks_family', $result->get_error_code() );

		$members = Agarwal_Family::get_members( $unit_id );
		$this->assertCount( 1, $members, 'nobody was linked — the block happens before any account is created' );
	}

	public function test_add_members_allowed_when_the_active_plan_is_family() {
		$primary = $this->make_primary();
		$unit_id = Agarwal_Family::create_unit( $primary );
		$this->unit_ids[] = $unit_id;
		$this->activate_membership( $primary, 'family_annual' );

		$result = Agarwal_Family_Registration::add_members(
			$primary,
			array( array( 'first_name' => 'Allowed', 'last_name' => 'Add', 'email' => 'allowed@example.com', 'relation' => 'wife', 'mobile_number' => $this->verified_phone() ) )
		);

		$this->assertIsArray( $result );
		$this->user_ids[] = $result[0];
	}

	// -- Family-member mobile OTP verification --

	public function test_register_rejects_a_member_whose_phone_was_never_verified() {
		$primary = $this->make_primary();

		$result = Agarwal_Family_Registration::register(
			$primary,
			array( array( 'first_name' => 'Unverified', 'last_name' => 'Phone', 'email' => 'unverified@example.com', 'relation' => 'wife', 'mobile_number' => '0509999999' ) )
		);

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'unverified_member_phone', $result->get_error_code() );
	}

	public function test_register_rejects_a_member_with_an_invalid_phone_number() {
		$primary = $this->make_primary();

		$result = Agarwal_Family_Registration::register(
			$primary,
			array( array( 'first_name' => 'Bad', 'last_name' => 'Phone', 'email' => 'badphone@example.com', 'relation' => 'wife', 'mobile_number' => 'not-a-phone' ) )
		);

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'invalid_member_phone', $result->get_error_code() );
	}

	public function test_add_members_rejects_a_member_whose_phone_was_never_verified() {
		$primary = $this->make_primary();
		$unit_id = Agarwal_Family::create_unit( $primary );
		$this->unit_ids[] = $unit_id;

		$result = Agarwal_Family_Registration::add_members(
			$primary,
			array( array( 'first_name' => 'Unverified', 'last_name' => 'Add', 'email' => 'unverified-add@example.com', 'relation' => 'son', 'mobile_number' => '0508888888' ) )
		);

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'unverified_member_phone', $result->get_error_code() );

		$members = Agarwal_Family::get_members( $unit_id );
		$this->assertCount( 1, $members, 'nobody was linked — the block happens before any account is created' );
	}
}
