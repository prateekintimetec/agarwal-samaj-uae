<?php

use PHPUnit\Framework\TestCase;

final class StateMachineTest extends TestCase {

	private array $request_ids = array();
	private array $user_ids    = array();

	protected function setUp(): void {
		parent::setUp();
		// Prevent test emails from actually attempting delivery.
		add_filter( 'pre_wp_mail', '__return_true' );
	}

	protected function tearDown(): void {
		remove_filter( 'pre_wp_mail', '__return_true' );

		global $wpdb;
		foreach ( $this->request_ids as $id ) {
			$wpdb->delete( Agarwal_Membership_Requests::table(), array( 'id' => $id ) );
		}
		foreach ( $this->user_ids as $uid ) {
			wp_delete_user( $uid );
		}
		$this->request_ids = array();
		$this->user_ids    = array();
		$wpdb->query( "DELETE FROM {$wpdb->prefix}agarwal_audit_log" );
		parent::tearDown();
	}

	private function make_request( $email, $first = 'State', $last = 'Machine', $gotra = 'Mittal' ) {
		$id = Agarwal_Membership_Requests::create( $first, $last, $gotra, $email );
		$this->request_ids[] = $id;
		return $id;
	}

	public function test_approve_creates_user_with_non_paid_member_role() {
		$id = $this->make_request( 'approve-me@example.com' );

		$result = Agarwal_Membership_Requests::approve( $id, 1 );
		$this->assertTrue( $result );

		$row = Agarwal_Membership_Requests::get( $id );
		$this->assertSame( Agarwal_Membership_Requests::STATUS_APPROVED, $row->status );
		$this->assertSame( 1, (int) $row->decided_by );
		$this->assertNotEmpty( $row->decided_at );

		$user = get_user_by( 'email', 'approve-me@example.com' );
		$this->assertNotFalse( $user );
		$this->user_ids[] = $user->ID;
		$this->assertContains( 'non_paid_member', $user->roles );
	}

	public function test_approve_carries_first_last_name_and_gotra_onto_the_account() {
		$id = $this->make_request( 'carry-forward@example.com', 'Rohit', 'Bansal', 'Bansal' );

		Agarwal_Membership_Requests::approve( $id, 1 );

		$user = get_user_by( 'email', 'carry-forward@example.com' );
		$this->assertNotFalse( $user );
		$this->user_ids[] = $user->ID;

		// WP native user fields (also feed the password-setup email greeting).
		$this->assertSame( 'Rohit', get_user_meta( $user->ID, 'first_name', true ) );
		$this->assertSame( 'Bansal', get_user_meta( $user->ID, 'last_name', true ) );
		$this->assertSame( 'Rohit Bansal', $user->display_name );

		// Gotra under the exact key Module C's Agarwal_Profile reads/writes.
		$this->assertSame( 'Bansal', get_user_meta( $user->ID, '_agarwal_profile_gotra', true ) );
	}

	public function test_approve_reuses_existing_user_by_email() {
		$existing_id = wp_insert_user(
			array(
				'user_login' => 'agarwal_existing_' . wp_generate_password( 6, false ),
				'user_email' => 'existing@example.com',
				'user_pass'  => wp_generate_password(),
				'role'       => 'subscriber',
			)
		);
		$this->user_ids[] = $existing_id;

		$id = $this->make_request( 'existing@example.com' );
		Agarwal_Membership_Requests::approve( $id, 1 );

		$user = get_user_by( 'email', 'existing@example.com' );
		$this->assertSame( $existing_id, $user->ID, 'Should reuse the existing user rather than creating a duplicate' );
	}

	public function test_cannot_approve_twice() {
		$id = $this->make_request( 'twice@example.com' );
		Agarwal_Membership_Requests::approve( $id, 1 );

		$user = get_user_by( 'email', 'twice@example.com' );
		if ( $user ) {
			$this->user_ids[] = $user->ID;
		}

		$second = Agarwal_Membership_Requests::approve( $id, 1 );
		$this->assertInstanceOf( WP_Error::class, $second );
		$this->assertSame( 'invalid_state', $second->get_error_code() );
	}

	public function test_cannot_reject_an_already_approved_request() {
		$id = $this->make_request( 'approved-then-reject@example.com' );
		Agarwal_Membership_Requests::approve( $id, 1 );

		$user = get_user_by( 'email', 'approved-then-reject@example.com' );
		if ( $user ) {
			$this->user_ids[] = $user->ID;
		}

		$result = Agarwal_Membership_Requests::reject( $id, 1, 'too late' );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'invalid_state', $result->get_error_code() );
	}

	public function test_reject_stores_remark_and_does_not_create_user() {
		$id = $this->make_request( 'rejected@example.com' );

		$result = Agarwal_Membership_Requests::reject( $id, 1, 'Incomplete information' );
		$this->assertTrue( $result );

		$row = Agarwal_Membership_Requests::get( $id );
		$this->assertSame( Agarwal_Membership_Requests::STATUS_REJECTED, $row->status );
		$this->assertSame( 'Incomplete information', $row->remark );

		$this->assertFalse( get_user_by( 'email', 'rejected@example.com' ) );
	}

	public function test_approve_nonexistent_request_returns_not_found() {
		$result = Agarwal_Membership_Requests::approve( 999999, 1 );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'not_found', $result->get_error_code() );
	}
}
