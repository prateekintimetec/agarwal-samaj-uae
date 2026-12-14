<?php

use PHPUnit\Framework\TestCase;

/**
 * agarwal_hide_admin_bar_for_non_admins() is hooked on after_setup_theme,
 * which has already fired by the time PHPUnit's bootstrap finishes loading
 * WordPress — so this calls the named function directly (after switching the
 * current user) rather than trying to re-fire the hook.
 */
final class AdminBarTest extends TestCase {

	private array $user_ids = array();

	protected function tearDown(): void {
		foreach ( $this->user_ids as $uid ) {
			wp_delete_user( $uid );
		}
		$this->user_ids = array();
		wp_set_current_user( 0 );
		unset( $GLOBALS['show_admin_bar'] );
		parent::tearDown();
	}

	private function make_user( string $role ): int {
		$id = wp_insert_user(
			array(
				'user_login' => 'agarwal_adminbar_' . wp_generate_password( 8, false ),
				'user_email' => 'adminbar-' . wp_generate_password( 6, false ) . '@example.com',
				'user_pass'  => wp_generate_password(),
				'role'       => $role,
			)
		);
		$this->user_ids[] = $id;
		return $id;
	}

	public function test_administrator_keeps_the_admin_bar() {
		wp_set_current_user( $this->make_user( 'administrator' ) );
		unset( $GLOBALS['show_admin_bar'] );

		agarwal_hide_admin_bar_for_non_admins();

		$this->assertArrayNotHasKey( 'show_admin_bar', $GLOBALS, 'an administrator is never told to hide the bar' );
	}

	public function test_paid_member_has_the_admin_bar_hidden() {
		wp_set_current_user( $this->make_user( 'paid_member' ) );

		agarwal_hide_admin_bar_for_non_admins();

		$this->assertFalse( $GLOBALS['show_admin_bar'] );
	}

	public function test_non_paid_member_has_the_admin_bar_hidden() {
		wp_set_current_user( $this->make_user( 'non_paid_member' ) );

		agarwal_hide_admin_bar_for_non_admins();

		$this->assertFalse( $GLOBALS['show_admin_bar'] );
	}

	public function test_logged_out_visitor_has_the_admin_bar_hidden() {
		wp_set_current_user( 0 );

		agarwal_hide_admin_bar_for_non_admins();

		$this->assertFalse( $GLOBALS['show_admin_bar'] );
	}
}
