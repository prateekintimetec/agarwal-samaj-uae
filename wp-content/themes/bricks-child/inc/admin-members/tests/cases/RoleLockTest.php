<?php

use PHPUnit\Framework\TestCase;

/**
 * Member-role assignment lock: both member roles are hidden from admin role
 * selectors, and manual grants from a user-admin screen are reverted + logged.
 */
final class RoleLockTest extends TestCase {

	private array $user_ids = array();
	private ?string $orig_pagenow;

	protected function setUp(): void {
		parent::setUp();
		$this->orig_pagenow = $GLOBALS['pagenow'] ?? null;
	}

	protected function tearDown(): void {
		global $wpdb;

		$GLOBALS['pagenow'] = $this->orig_pagenow;
		set_current_screen( 'front' );

		foreach ( $this->user_ids as $id ) {
			wp_delete_user( $id );
		}
		$this->user_ids = array();
		$wpdb->query( "DELETE FROM {$wpdb->prefix}agarwal_audit_log WHERE module = 'admin-members'" );

		parent::tearDown();
	}

	private function make_user( string $role = 'non_paid_member' ): int {
		$id = wp_insert_user(
			array(
				'user_login'   => 'rl_' . wp_generate_password( 8, false ),
				'user_email'   => 'rl_' . wp_generate_password( 6, false ) . '@example.test',
				'user_pass'    => wp_generate_password( 16 ),
				'display_name' => 'Role Lock Test',
				'role'         => $role,
			)
		);
		$this->user_ids[] = $id;
		return $id;
	}

	/** Simulate being on a manual wp-admin user-management screen. */
	private function enter_admin_user_screen( string $pagenow = 'user-edit.php' ): void {
		$GLOBALS['pagenow'] = $pagenow;
		set_current_screen( 'user-edit' );
	}

	private function audit_actions(): array {
		global $wpdb;
		return $wpdb->get_col(
			"SELECT action FROM {$wpdb->prefix}agarwal_audit_log WHERE module = 'admin-members'"
		);
	}

	/* ------------------------------------------------------------------ *
	 * Layer 1 — editable_roles
	 * ------------------------------------------------------------------ */

	public function test_member_roles_are_removed_from_editable_roles(): void {
		$editable = get_editable_roles();

		$this->assertArrayNotHasKey( 'paid_member', $editable );
		$this->assertArrayNotHasKey( 'non_paid_member', $editable );
	}

	public function test_core_roles_remain_editable(): void {
		$editable = get_editable_roles();

		$this->assertArrayHasKey( 'administrator', $editable );
		$this->assertArrayHasKey( 'subscriber', $editable );
	}

	/* ------------------------------------------------------------------ *
	 * Layer 2 — set_user_role / add_user_role guard
	 * ------------------------------------------------------------------ */

	public function test_manual_admin_grant_of_paid_member_is_reverted(): void {
		$id   = $this->make_user( 'non_paid_member' );
		$user = new WP_User( $id );

		$this->enter_admin_user_screen( 'user-edit.php' );
		$user->set_role( 'paid_member' );

		$fresh = new WP_User( $id );
		$this->assertContains( 'non_paid_member', (array) $fresh->roles, 'role should have been reverted' );
		$this->assertNotContains( 'paid_member', (array) $fresh->roles );
		$this->assertContains( 'blocked_role_grant', $this->audit_actions() );
	}

	public function test_manual_admin_grant_of_non_paid_member_is_reverted(): void {
		$id   = $this->make_user( 'subscriber' );
		$user = new WP_User( $id );

		$this->enter_admin_user_screen( 'user-new.php' );
		$user->set_role( 'non_paid_member' );

		$fresh = new WP_User( $id );
		$this->assertContains( 'subscriber', (array) $fresh->roles );
		$this->assertNotContains( 'non_paid_member', (array) $fresh->roles );
		$this->assertContains( 'blocked_role_grant', $this->audit_actions() );
	}

	public function test_paid_to_non_paid_downgrade_is_allowed_even_from_admin_screen(): void {
		$id   = $this->make_user( 'paid_member' );
		$user = new WP_User( $id );

		$this->enter_admin_user_screen( 'user-edit.php' );
		$user->set_role( 'non_paid_member' );

		$fresh = new WP_User( $id );
		$this->assertContains( 'non_paid_member', (array) $fresh->roles, 'paid → non-paid reduction must stand' );
		$this->assertEmpty( $this->audit_actions() );
	}

	public function test_removing_a_member_role_is_not_blocked(): void {
		$id   = $this->make_user( 'paid_member' );
		$user = new WP_User( $id );

		$this->enter_admin_user_screen( 'user-edit.php' );
		$user->set_role( 'subscriber' );

		$fresh = new WP_User( $id );
		$this->assertContains( 'subscriber', (array) $fresh->roles );
		$this->assertNotContains( 'paid_member', (array) $fresh->roles );
		$this->assertEmpty( $this->audit_actions() );
	}

	public function test_frontend_grant_is_allowed_module_c_path(): void {
		$id   = $this->make_user( 'non_paid_member' );
		$user = new WP_User( $id );

		// No admin screen — simulates Module C's Stripe webhook / checkout return.
		$GLOBALS['pagenow'] = 'index.php';
		set_current_screen( 'front' );
		$user->set_role( 'paid_member' );

		$fresh = new WP_User( $id );
		$this->assertContains( 'paid_member', (array) $fresh->roles, 'payment-flow promotion must stand' );
		$this->assertEmpty( $this->audit_actions() );
	}

	public function test_admin_post_context_is_allowed_module_b_path(): void {
		$id   = $this->make_user( 'subscriber' );
		$user = new WP_User( $id );

		// Module B's approval handler runs under admin-post.php (is_admin() true,
		// but not a manual user-management screen).
		$GLOBALS['pagenow'] = 'admin-post.php';
		set_current_screen( 'front' );
		$user->set_role( 'non_paid_member' );

		$fresh = new WP_User( $id );
		$this->assertContains( 'non_paid_member', (array) $fresh->roles, 'approval-flow grant must stand' );
		$this->assertEmpty( $this->audit_actions() );
	}

	public function test_sanctioned_filter_can_force_allow(): void {
		$id   = $this->make_user( 'non_paid_member' );
		$user = new WP_User( $id );

		$cb = static fn() => true;
		add_filter( 'agarwal_sanctioned_role_grant', $cb, 10, 1 );

		$this->enter_admin_user_screen( 'user-edit.php' );
		$user->set_role( 'paid_member' );

		remove_filter( 'agarwal_sanctioned_role_grant', $cb, 10 );

		$fresh = new WP_User( $id );
		$this->assertContains( 'paid_member', (array) $fresh->roles );
	}

	public function test_out_of_band_cli_grant_is_logged_but_not_reverted(): void {
		$id   = $this->make_user( 'non_paid_member' );
		$user = new WP_User( $id );

		// Not an admin screen and not sanctioned-by-filter: e.g. a WP-CLI call.
		$GLOBALS['pagenow'] = 'index.php';
		set_current_screen( 'front' );

		$force_manual = static fn() => false; // emulate "not sanctioned"
		add_filter( 'agarwal_sanctioned_role_grant', $force_manual, 10, 1 );
		$user->set_role( 'paid_member' );
		remove_filter( 'agarwal_sanctioned_role_grant', $force_manual, 10 );

		$fresh = new WP_User( $id );
		$this->assertContains( 'paid_member', (array) $fresh->roles, 'out-of-band grant is recorded, not fought' );
		$this->assertContains( 'unsanctioned_role_grant', $this->audit_actions() );
	}

	public function test_designated_admin_can_set_member_roles_from_users_screen(): void {
		$admin = $this->make_user( 'administrator' );
		$id    = $this->make_user( 'administrator' );
		add_filter( 'agarwal_paid_upgrade_admin', static fn() => $admin );
		wp_set_current_user( $admin );
		$this->enter_admin_user_screen();

		$this->assertArrayHasKey( 'paid_member', apply_filters( 'editable_roles', wp_roles()->roles ) );

		( new WP_User( $id ) )->set_role( 'non_paid_member' );
		$this->assertSame( array( 'non_paid_member' ), array_values( ( new WP_User( $id ) )->roles ) );

		remove_all_filters( 'agarwal_paid_upgrade_admin' );
		wp_set_current_user( 0 );
	}
}
