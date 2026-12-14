<?php

use PHPUnit\Framework\TestCase;

/**
 * The `authenticate` login gate: a deactivated member cannot authenticate.
 */
final class AuthenticateTest extends TestCase {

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

	private function make_user( string $role = 'paid_member' ): WP_User {
		$id = wp_insert_user(
			array(
				'user_login'   => 'a_' . wp_generate_password( 8, false ),
				'user_email'   => 'auth_' . wp_generate_password( 6, false ) . '@example.test',
				'user_pass'    => wp_generate_password( 16 ),
				'display_name' => 'Auth Member',
				'role'         => $role,
			)
		);
		$this->user_ids[] = $id;
		return get_user_by( 'id', $id );
	}

	public function test_passthrough_for_active_member(): void {
		$user = $this->make_user();
		$out  = Agarwal_Member_Status::filter_authenticate( $user, $user->user_login, 'irrelevant' );
		$this->assertSame( $user, $out );
	}

	public function test_blocks_deactivated_member(): void {
		$user = $this->make_user();
		Agarwal_Member_Status::deactivate( $user->ID, 1 );

		$out = Agarwal_Member_Status::filter_authenticate( $user, $user->user_login, 'irrelevant' );

		$this->assertInstanceOf( WP_Error::class, $out );
		$this->assertSame( 'agarwal_member_deactivated', $out->get_error_code() );
	}

	public function test_does_not_touch_an_incoming_wp_error(): void {
		$err = new WP_Error( 'invalid_username', 'nope' );
		$out = Agarwal_Member_Status::filter_authenticate( $err, 'x', 'y' );
		$this->assertSame( $err, $out );
	}

	public function test_reactivated_member_can_authenticate_again(): void {
		$user = $this->make_user();
		Agarwal_Member_Status::deactivate( $user->ID, 1 );
		Agarwal_Member_Status::activate( $user->ID, 1 );

		$out = Agarwal_Member_Status::filter_authenticate( $user, $user->user_login, 'irrelevant' );
		$this->assertSame( $user, $out );
	}

	public function test_end_to_end_wp_authenticate_rejects_deactivated(): void {
		$password = wp_generate_password( 16 );
		$id       = wp_insert_user(
			array(
				'user_login' => 'e2e_' . wp_generate_password( 8, false ),
				'user_email' => 'e2e_' . wp_generate_password( 6, false ) . '@example.test',
				'user_pass'  => $password,
				'role'       => 'non_paid_member',
			)
		);
		$this->user_ids[] = $id;
		$user             = get_user_by( 'id', $id );

		// Sanity: credentials work before deactivation.
		$ok = wp_authenticate( $user->user_login, $password );
		$this->assertInstanceOf( WP_User::class, $ok );

		Agarwal_Member_Status::deactivate( $id, 1 );

		$blocked = wp_authenticate( $user->user_login, $password );
		$this->assertInstanceOf( WP_Error::class, $blocked );
		$this->assertContains( 'agarwal_member_deactivated', $blocked->get_error_codes() );
	}
}
