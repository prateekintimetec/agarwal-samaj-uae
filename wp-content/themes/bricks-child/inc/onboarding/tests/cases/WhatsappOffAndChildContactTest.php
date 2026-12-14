<?php

use PHPUnit\Framework\TestCase;

/**
 * WhatsApp verification switched off, email confirmation before payment, and
 * optional email/phone for a Son/Daughter. Cleanup is scoped to this test's own
 * users (never blanket-deletes the audit log).
 */
final class WhatsappOffAndChildContactTest extends TestCase {

	private array $user_ids = array();
	private array $unit_ids = array();

	protected function setUp(): void {
		parent::setUp();
		add_filter( 'pre_wp_mail', '__return_true' );
		add_filter( 'agarwal_payments_enabled', '__return_true' ); // the theme's real switch is off by default
	}

	protected function tearDown(): void {
		global $wpdb;
		remove_all_filters( 'agarwal_whatsapp_verification_enabled' );
		remove_all_filters( 'wp_mail' );
		remove_filter( 'agarwal_payments_enabled', '__return_true' );
		remove_filter( 'pre_wp_mail', '__return_true' );
		foreach ( $this->unit_ids as $id ) {
			$wpdb->delete( Agarwal_Family::table_members(), array( 'family_unit_id' => $id ) );
			$wpdb->delete( Agarwal_Family::table_units(), array( 'id' => $id ) );
		}
		foreach ( $this->user_ids as $uid ) {
			$wpdb->delete( $wpdb->prefix . 'agarwal_audit_log', array( 'actor_user_id' => $uid ) );
			$wpdb->delete( $wpdb->prefix . 'agarwal_audit_log', array( 'object_id' => $uid, 'object_type' => 'user' ) );
			wp_delete_user( $uid );
		}
		$this->user_ids = array();
		$this->unit_ids = array();
		parent::tearDown();
	}

	private function whatsapp( bool $on ): void {
		remove_all_filters( 'agarwal_whatsapp_verification_enabled' );
		add_filter( 'agarwal_whatsapp_verification_enabled', $on ? '__return_true' : '__return_false' );
	}

	private function make_primary(): int {
		$id = wp_insert_user(
			array(
				'user_login' => 'agarwal_wa_' . wp_generate_password( 8, false ),
				'user_email' => 'wa-' . wp_generate_password( 6, false ) . '@example.com',
				'user_pass'  => wp_generate_password(),
				'role'       => 'non_paid_member',
			)
		);
		$this->user_ids[] = $id;
		return $id;
	}

	private function child_row( string $relation, array $over = array() ): array {
		return array_merge(
			array(
				'first_name'     => 'Kid' . wp_generate_password( 4, false ),
				'last_name'      => 'Agarwal',
				'email'          => '',
				'mobile_number'  => '',
				'relation'       => $relation,
				'dob'            => '2015-05-05',
				'gender'         => 'daughter' === $relation ? 'female' : 'male',
				'current_status' => 'student',
			),
			$over
		);
	}

	public function test_son_and_daughter_may_have_no_email_or_phone() {
		$primary = $this->make_primary();
		$result  = Agarwal_Family_Registration::register( $primary, array( $this->child_row( 'son' ), $this->child_row( 'daughter' ) ) );

		$this->assertIsInt( $result );
		$this->unit_ids[] = $result;
		foreach ( Agarwal_Family::get_members( $result ) as $m ) {
			$this->user_ids[] = (int) $m->user_id;
		}
		$this->assertCount( 3, Agarwal_Family::get_members( $result ) );
	}

	public function test_primary_can_edit_a_member_but_not_change_the_relationship() {
		$primary = $this->make_primary();
		$unit    = Agarwal_Family_Registration::register( $primary, array( $this->child_row( 'son', array( 'first_name' => 'Old' ) ) ) );
		$this->assertIsInt( $unit );
		$this->unit_ids[] = $unit;
		$son = 0;
		foreach ( Agarwal_Family::get_members( $unit ) as $m ) {
			$this->user_ids[] = (int) $m->user_id;
			if ( 'son' === $m->relation ) {
				$son = (int) $m->user_id;
			}
		}

		$edit = $this->child_row( 'daughter', array( 'first_name' => 'Renamed', 'email' => 'son-' . wp_generate_password( 5, false ) . '@example.com', 'gender' => 'male' ) );
		$this->assertTrue( Agarwal_Family_Registration::update_member( $primary, $son, $edit ) );
		$this->assertSame( 'Renamed', get_userdata( $son )->first_name );
		$this->assertSame( $edit['email'], get_userdata( $son )->user_email );
		foreach ( Agarwal_Family::get_members( $unit ) as $m ) {
			if ( (int) $m->user_id === $son ) {
				$this->assertSame( 'son', $m->relation, 'relationship stays fixed' );
			}
		}

		$other = $this->make_primary();
		$denied = Agarwal_Family_Registration::update_member( $other, $son, $edit );
		$this->assertInstanceOf( WP_Error::class, $denied );
		$this->assertSame( 'not_primary', $denied->get_error_code() );
	}

	public function test_deactivating_a_primary_deactivates_the_family_and_reactivating_restores_it() {
		$primary = $this->make_primary();
		$unit    = Agarwal_Family_Registration::register( $primary, array( $this->child_row( 'son' ) ) );
		$this->unit_ids[] = $unit;
		$son = 0;
		foreach ( Agarwal_Family::get_members( $unit ) as $m ) {
			$this->user_ids[] = (int) $m->user_id;
			if ( 'son' === $m->relation ) {
				$son = (int) $m->user_id;
			}
		}

		$this->assertTrue( Agarwal_Member_Status::deactivate( $primary, 1 ) );
		$this->assertSame( array( $son ), Agarwal_Member_Status::cascade_to_family( $primary, 1, 'deactivate' ) );
		$this->assertTrue( Agarwal_Member_Status::is_deactivated( $son ) );

		$this->assertTrue( Agarwal_Member_Status::activate( $primary, 1 ) );
		Agarwal_Member_Status::cascade_to_family( $primary, 1, 'activate' );
		$this->assertFalse( Agarwal_Member_Status::is_deactivated( $son ) );

		// A dependent alone never drags the primary with it.
		Agarwal_Member_Status::deactivate( $son, 1 );
		$this->assertSame( array(), Agarwal_Member_Status::cascade_to_family( $son, 1, 'deactivate' ) );
		$this->assertFalse( Agarwal_Member_Status::is_deactivated( $primary ) );
	}

	public function test_a_wife_still_needs_email_and_phone() {
		$primary = $this->make_primary();

		$no_email = Agarwal_Family_Registration::register( $primary, array( $this->child_row( 'wife', array( 'mobile_number' => '0501234567', 'gender' => 'female' ) ) ) );
		$this->assertInstanceOf( WP_Error::class, $no_email );
		$this->assertSame( 'invalid_member', $no_email->get_error_code() );

		$no_phone = Agarwal_Family_Registration::register( $primary, array( $this->child_row( 'wife', array( 'email' => 'wife-' . wp_generate_password( 5, false ) . '@example.com', 'gender' => 'female' ) ) ) );
		$this->assertInstanceOf( WP_Error::class, $no_phone );
		$this->assertSame( 'invalid_member_phone', $no_phone->get_error_code() );
	}

	public function test_a_child_with_a_bad_phone_is_still_rejected() {
		$primary = $this->make_primary();
		$result  = Agarwal_Family_Registration::register( $primary, array( $this->child_row( 'son', array( 'mobile_number' => '12345' ) ) ) );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'invalid_member_phone', $result->get_error_code() );
	}

	public function test_signup_without_whatsapp_needs_no_token_and_leaves_phone_unverified() {
		$this->whatsapp( false );
		$email   = 'join-' . wp_generate_password( 6, false ) . '@example.com';
		$user_id = Agarwal_Quick_Registration::register( 'Asha', 'Agarwal', $email, '0509998877', '' );

		$this->assertIsInt( $user_id );
		$this->user_ids[] = $user_id;
		$this->assertSame( '+971509998877', get_user_meta( $user_id, Agarwal_Profile::META_PREFIX . 'mobile_number', true ) );
		$this->assertSame( '', get_user_meta( $user_id, Agarwal_OTP::META_VERIFIED_PHONE, true ) );
	}

	public function test_signup_with_whatsapp_on_still_requires_the_token() {
		$this->whatsapp( true );
		$result = Agarwal_Quick_Registration::register( 'Asha', 'Agarwal', 'tok-' . wp_generate_password( 6, false ) . '@example.com', '0509998866', '' );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'phone_not_verified', $result->get_error_code() );
	}

	public function test_otp_endpoints_refuse_while_whatsapp_is_off() {
		$this->whatsapp( false );
		$this->assertSame( 'whatsapp_disabled', Agarwal_Quick_Registration::send_code( '0509998855' )->get_error_code() );
		$this->assertSame( 'whatsapp_disabled', Agarwal_Quick_Registration::verify_code( '0509998855', '123456' )->get_error_code() );
	}

	public function test_unverified_phone_does_not_block_a_second_signup_with_the_same_number() {
		$this->whatsapp( false );
		$a = Agarwal_Quick_Registration::register( 'A', 'One', 'dupa-' . wp_generate_password( 6, false ) . '@example.com', '0507776655', '' );
		$b = Agarwal_Quick_Registration::register( 'B', 'Two', 'dupb-' . wp_generate_password( 6, false ) . '@example.com', '0507776655', '' );
		$this->assertIsInt( $a );
		$this->assertIsInt( $b );
		$this->user_ids[] = $a;
		$this->user_ids[] = $b;
		$this->assertNotSame( $a, $b );
	}

	public function test_email_must_be_confirmed_before_payment_only_when_whatsapp_is_off() {
		$this->whatsapp( false );
		$user_id = Agarwal_Quick_Registration::register( 'Asha', 'Agarwal', 'gate-' . wp_generate_password( 6, false ) . '@example.com', '0506665544', '' );
		$this->user_ids[] = $user_id;

		$this->assertTrue( Agarwal_Quick_Registration::needs_email_verification( $user_id ) );
		$checkout = Agarwal_Checkout::start( $user_id, 'family_annual' );
		$this->assertInstanceOf( WP_Error::class, $checkout );
		$this->assertSame( 'email_not_verified', $checkout->get_error_code() );

		$this->whatsapp( true );
		$this->assertFalse( Agarwal_Quick_Registration::needs_email_verification( $user_id ) );
	}

	public function test_confirmation_link_round_trip_marks_email_verified() {
		$this->whatsapp( false );
		$user_id = Agarwal_Quick_Registration::register( 'Asha', 'Agarwal', 'link-' . wp_generate_password( 6, false ) . '@example.com', '0505554433', '' );
		$this->user_ids[] = $user_id;

		$captured = '';
		add_filter(
			'wp_mail',
			static function ( $args ) use ( &$captured ) {
				$captured = $args['message'];
				return $args;
			}
		);
		$this->assertTrue( Agarwal_Email_Verification::send( $user_id ) );
		$again = Agarwal_Email_Verification::send( $user_id );
		$this->assertInstanceOf( WP_Error::class, $again );
		$this->assertSame( 'email_verification_throttled', $again->get_error_code() );
		delete_transient( 'agarwal_emailverify_' . $user_id );

		$this->assertSame( 1, preg_match( '/agarwal_verify_email=([A-Za-z0-9]+)(?:&|&amp;|&#038;)uid=(\d+)/', $captured, $m ) );
		$this->assertFalse( Agarwal_Email_Verification::verify( $user_id, 'wrongtoken' ) );
		$this->assertTrue( Agarwal_Email_Verification::verify( (int) $m[2], $m[1] ) );
		$this->assertTrue( Agarwal_Quick_Registration::is_email_verified( $user_id ) );
		$this->assertFalse( Agarwal_Quick_Registration::needs_email_verification( $user_id ) );
		$this->assertFalse( Agarwal_Email_Verification::verify( $user_id, $m[1] ), 'a link works once' );
	}
}
