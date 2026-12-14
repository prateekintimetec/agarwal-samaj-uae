<?php

use PHPUnit\Framework\TestCase;

/**
 * The `after_password_reset` redirect target (manual-testing fixes batch 2,
 * item #6). Only `destination_for()` is exercised — the hook itself calls
 * wp_safe_redirect()+exit, which isn't unit-testable.
 */
final class PasswordResetRedirectTest extends TestCase {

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

	private function make_user( $role = 'non_paid_member' ) {
		$id = wp_insert_user(
			array(
				'user_login' => 'agarwal_pr_test_' . wp_generate_password( 8, false ),
				'user_email' => 'pr-' . wp_generate_password( 6, false ) . '@example.com',
				'user_pass'  => wp_generate_password(),
				'role'       => $role,
			)
		);
		$this->user_ids[] = $id;
		return get_user_by( 'id', $id );
	}

	public function test_member_lands_on_membership_page_with_the_flag() {
		$user = $this->make_user( 'non_paid_member' );

		$to = Agarwal_Password_Reset_Redirect::destination_for( $user );

		$this->assertNotNull( $to );
		$this->assertStringStartsWith( home_url( '/membership/' ), $to );
		$this->assertStringContainsString( Agarwal_Password_Reset_Redirect::FLAG . '=1', $to );
	}

	public function test_administrator_gets_no_override() {
		$admin = $this->make_user( 'administrator' );

		$this->assertNull( Agarwal_Password_Reset_Redirect::destination_for( $admin ) );
	}

	public function test_roleless_onboarding_user_still_gets_the_membership_page() {
		$user = $this->make_user( 'non_paid_member' );
		$user->set_role( '' );
		$user = get_user_by( 'id', $user->ID );

		$to = Agarwal_Password_Reset_Redirect::destination_for( $user );

		$this->assertNotNull( $to );
		$this->assertStringStartsWith( home_url( '/membership/' ), $to );
	}

	public function test_non_wp_user_argument_gets_no_override() {
		$this->assertNull( Agarwal_Password_Reset_Redirect::destination_for( new WP_Error( 'x', 'y' ) ) );
	}
}
