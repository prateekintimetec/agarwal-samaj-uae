<?php

use PHPUnit\Framework\TestCase;

final class RolesTest extends TestCase {

	public function test_custom_roles_are_registered() {
		$this->assertNotNull( get_role( 'non_paid_member' ) );
		$this->assertNotNull( get_role( 'paid_member' ) );
	}

	public function test_administrator_role_untouched() {
		$admin = get_role( 'administrator' );
		$this->assertNotNull( $admin );
		$this->assertTrue( $admin->has_cap( 'manage_options' ) );
	}

	public function test_reregistering_roles_preserves_user_assignment() {
		$user_id = wp_insert_user(
			array(
				'user_login' => 'agarwal_phpunit_' . wp_generate_password( 6, false ),
				'user_pass'  => wp_generate_password(),
				'user_email' => 'phpunit+' . time() . '@example.com',
				'role'       => 'non_paid_member',
			)
		);
		$this->assertIsInt( $user_id );

		Agarwal_Foundation_Roles::register_roles();

		$user = new WP_User( $user_id );
		$this->assertContains( 'non_paid_member', $user->roles );

		wp_delete_user( $user_id );
	}

	public function test_paid_member_role_capabilities() {
		$role = get_role( 'paid_member' );
		$this->assertArrayHasKey( 'read', $role->capabilities );
	}
}
