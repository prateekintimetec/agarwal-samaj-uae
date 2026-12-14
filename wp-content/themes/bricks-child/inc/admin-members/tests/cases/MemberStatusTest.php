<?php

use PHPUnit\Framework\TestCase;

/**
 * Activate/deactivate state changes, guard rails, and audit instrumentation.
 */
final class MemberStatusTest extends TestCase {

	private array $user_ids = array();

	protected function tearDown(): void {
		global $wpdb;

		foreach ( $this->user_ids as $id ) {
			wp_delete_user( $id );
		}
		$this->user_ids = array();

		$wpdb->query( "DELETE FROM {$wpdb->prefix}agarwal_audit_log WHERE module = 'admin-members'" );

		parent::tearDown();
	}

	private function make_user( string $role = 'non_paid_member', ?string $email = null ): int {
		$email = $email ?: 'member_' . wp_generate_password( 6, false ) . '@example.test';
		$id    = wp_insert_user(
			array(
				'user_login'   => 'u_' . wp_generate_password( 8, false ),
				'user_email'   => $email,
				'user_pass'    => wp_generate_password( 16 ),
				'display_name' => 'Test Member',
				'role'         => $role,
			)
		);
		$this->assertIsInt( $id, 'user creation failed' );
		$this->user_ids[] = $id;
		return $id;
	}

	private function audit_rows( string $action ): array {
		global $wpdb;
		return $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$wpdb->prefix}agarwal_audit_log WHERE module = 'admin-members' AND action = %s",
				$action
			)
		);
	}

	public function test_default_status_is_active(): void {
		$id = $this->make_user();
		$this->assertSame( Agarwal_Member_Status::STATUS_ACTIVE, Agarwal_Member_Status::get_status( $id ) );
		$this->assertFalse( Agarwal_Member_Status::is_deactivated( $id ) );
	}

	public function test_deactivate_sets_flag_and_logs(): void {
		$id  = $this->make_user( 'paid_member' );
		$res = Agarwal_Member_Status::deactivate( $id, 1, 'Non-payment follow-up' );

		$this->assertTrue( $res );
		$this->assertTrue( Agarwal_Member_Status::is_deactivated( $id ) );
		$this->assertSame( 'deactivated', get_user_meta( $id, Agarwal_Member_Status::META_KEY, true ) );

		$rows = $this->audit_rows( 'deactivated' );
		$this->assertCount( 1, $rows );
		$this->assertSame( (string) $id, (string) $rows[0]->object_id );
		$this->assertSame( 'user', $rows[0]->object_type );
		$meta = json_decode( $rows[0]->meta_json, true );
		$this->assertSame( 'Non-payment follow-up', $meta['reason'] );
		$this->assertContains( 'paid_member', $meta['roles'] );
	}

	public function test_role_is_not_changed_by_deactivate(): void {
		$id = $this->make_user( 'paid_member' );
		Agarwal_Member_Status::deactivate( $id, 1 );

		$user = get_user_by( 'id', $id );
		$this->assertContains( 'paid_member', (array) $user->roles, 'deactivate must leave the WP role untouched' );
	}

	public function test_activate_restores_and_logs(): void {
		$id = $this->make_user();
		Agarwal_Member_Status::deactivate( $id, 1 );

		$res = Agarwal_Member_Status::activate( $id, 1 );

		$this->assertTrue( $res );
		$this->assertFalse( Agarwal_Member_Status::is_deactivated( $id ) );
		$this->assertSame( '', get_user_meta( $id, Agarwal_Member_Status::META_KEY, true ), 'active is stored as meta absence' );
		$this->assertCount( 1, $this->audit_rows( 'activated' ) );
	}

	public function test_cannot_deactivate_twice(): void {
		$id = $this->make_user();
		Agarwal_Member_Status::deactivate( $id, 1 );

		$res = Agarwal_Member_Status::deactivate( $id, 1 );
		$this->assertInstanceOf( WP_Error::class, $res );
		$this->assertSame( 'already_deactivated', $res->get_error_code() );
	}

	public function test_cannot_activate_when_already_active(): void {
		$id  = $this->make_user();
		$res = Agarwal_Member_Status::activate( $id, 1 );
		$this->assertInstanceOf( WP_Error::class, $res );
		$this->assertSame( 'already_active', $res->get_error_code() );
	}

	public function test_cannot_deactivate_a_non_member(): void {
		$id  = $this->make_user( 'subscriber' );
		$res = Agarwal_Member_Status::deactivate( $id, 1 );
		$this->assertInstanceOf( WP_Error::class, $res );
		$this->assertSame( 'not_a_member', $res->get_error_code() );
	}

	public function test_cannot_deactivate_a_missing_user(): void {
		$res = Agarwal_Member_Status::deactivate( 99999999, 1 );
		$this->assertInstanceOf( WP_Error::class, $res );
		$this->assertSame( 'not_found', $res->get_error_code() );
	}

	public function test_is_member_recognises_both_member_roles(): void {
		$non_paid = $this->make_user( 'non_paid_member' );
		$paid     = $this->make_user( 'paid_member' );
		$sub      = $this->make_user( 'subscriber' );

		$this->assertTrue( Agarwal_Member_Status::is_member( $non_paid ) );
		$this->assertTrue( Agarwal_Member_Status::is_member( $paid ) );
		$this->assertFalse( Agarwal_Member_Status::is_member( $sub ) );
	}
}
