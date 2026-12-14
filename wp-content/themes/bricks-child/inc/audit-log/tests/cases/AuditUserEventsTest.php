<?php

use PHPUnit\Framework\TestCase;

/**
 * Users & accounts event listener (audit-log-expansion): profile-field diff,
 * password-event attribution (self vs admin-triggered), and the dedup
 * boundary with Module E's Agarwal_Role_Lock for locked-role grants.
 */
final class AuditUserEventsTest extends TestCase {

	private array $user_ids = array();

	protected function setUp(): void {
		parent::setUp();
		Agarwal_Audit_User_Events::init();
	}

	protected function tearDown(): void {
		global $wpdb;

		remove_action( 'user_register', array( 'Agarwal_Audit_User_Events', 'on_user_register' ), 10 );
		remove_action( 'profile_update', array( 'Agarwal_Audit_User_Events', 'on_profile_update' ), 10 );
		remove_action( 'set_user_role', array( 'Agarwal_Audit_User_Events', 'on_set_user_role' ), 20 );
		remove_action( 'add_user_role', array( 'Agarwal_Audit_User_Events', 'on_add_user_role' ), 10 );
		remove_action( 'remove_user_role', array( 'Agarwal_Audit_User_Events', 'on_remove_user_role' ), 10 );
		remove_action( 'delete_user', array( 'Agarwal_Audit_User_Events', 'on_delete_user_pre' ), 10 );
		remove_action( 'deleted_user', array( 'Agarwal_Audit_User_Events', 'on_deleted_user' ), 10 );
		remove_action( 'retrieve_password', array( 'Agarwal_Audit_User_Events', 'on_retrieve_password' ), 10 );
		remove_action( 'after_password_reset', array( 'Agarwal_Audit_User_Events', 'on_after_password_reset' ), 10 );

		wp_set_current_user( 0 );

		foreach ( $this->user_ids as $id ) {
			wp_delete_user( $id );
		}
		$this->user_ids = array();

		$wpdb->query( "DELETE FROM {$wpdb->prefix}agarwal_audit_log WHERE module = 'users'" );
		parent::tearDown();
	}

	private function make_user( string $role = 'subscriber' ): WP_User {
		$id = wp_insert_user(
			array(
				'user_login'   => 'au_' . wp_generate_password( 8, false ),
				'user_email'   => 'au_' . wp_generate_password( 6, false ) . '@example.test',
				'user_pass'    => wp_generate_password( 16 ),
				'display_name' => 'Audit User Test',
				'role'         => $role,
			)
		);
		$this->user_ids[] = $id;
		return get_userdata( $id );
	}

	private function rows_for( int $user_id, ?string $action = null ): array {
		global $wpdb;
		if ( $action ) {
			return $wpdb->get_results(
				$wpdb->prepare(
					"SELECT * FROM {$wpdb->prefix}agarwal_audit_log WHERE module = 'users' AND object_id = %d AND action = %s ORDER BY id ASC",
					$user_id,
					$action
				),
				ARRAY_A
			);
		}
		return $wpdb->get_results(
			$wpdb->prepare( "SELECT * FROM {$wpdb->prefix}agarwal_audit_log WHERE module = 'users' AND object_id = %d ORDER BY id ASC", $user_id ),
			ARRAY_A
		);
	}

	/* ------------------------------------------------------------------ *
	 * user_updated field diff
	 * ------------------------------------------------------------------ */

	public function test_display_name_change_logs_user_updated_with_only_that_field() {
		$user = $this->make_user();

		wp_update_user( array( 'ID' => $user->ID, 'display_name' => 'New Display Name' ) );

		$rows = $this->rows_for( $user->ID, 'user_updated' );
		$this->assertCount( 1, $rows );

		$meta = json_decode( $rows[0]['meta_json'], true );
		$this->assertSame( array( 'display_name' ), $meta['fields_changed'] );
		$this->assertSame( 'Audit User Test', $meta['old_display_name'] );
		$this->assertSame( 'New Display Name', $meta['new_display_name'] );
	}

	public function test_unrelated_profile_field_change_logs_nothing() {
		$user   = $this->make_user(); // Already logs its own user_created row.
		$before = count( $this->rows_for( $user->ID ) );

		wp_update_user( array( 'ID' => $user->ID, 'description' => 'Just a bio update.' ) );

		$this->assertCount( $before, $this->rows_for( $user->ID ) );
	}

	public function test_email_change_logs_dedicated_email_changed_not_user_updated() {
		$user     = $this->make_user();
		$old_mail = $user->user_email;

		wp_update_user( array( 'ID' => $user->ID, 'user_email' => 'changed-' . $old_mail ) );

		$email_rows   = $this->rows_for( $user->ID, 'email_changed' );
		$updated_rows = $this->rows_for( $user->ID, 'user_updated' );

		$this->assertCount( 1, $email_rows );
		$this->assertCount( 0, $updated_rows, 'an email-only change should not also produce a generic user_updated row' );

		$meta = json_decode( $email_rows[0]['meta_json'], true );
		$this->assertSame( $old_mail, $meta['old_email'] );
		$this->assertSame( 'changed-' . $old_mail, $meta['new_email'] );
	}

	/* ------------------------------------------------------------------ *
	 * Password events
	 * ------------------------------------------------------------------ */

	public function test_self_password_change_from_profile_screen_never_logs_the_hash() {
		$user = $this->make_user();
		wp_set_current_user( $user->ID );

		wp_update_user( array( 'ID' => $user->ID, 'user_pass' => 'a-brand-new-password-123' ) );

		$rows = $this->rows_for( $user->ID, 'password_changed' );
		$this->assertCount( 1, $rows );

		$this->assertStringNotContainsString( 'a-brand-new-password-123', (string) $rows[0]['meta_json'] );
		$this->assertStringNotContainsString( 'a-brand-new-password-123', (string) $rows[0]['description'] );

		$meta = json_decode( $rows[0]['meta_json'], true );
		$this->assertTrue( $meta['self_service'] );
	}

	public function test_retrieve_password_is_self_service_when_logged_out() {
		$target = $this->make_user();
		wp_set_current_user( 0 );

		do_action( 'retrieve_password', $target->user_login );

		$rows = $this->rows_for( $target->ID, 'password_reset_requested' );
		$this->assertCount( 1, $rows );
		$this->assertSame( (int) $target->ID, (int) $rows[0]['actor_user_id'] );
	}

	public function test_retrieve_password_is_admin_triggered_when_an_admin_resets_someone_elses() {
		$admin  = $this->make_user( 'administrator' );
		$target = $this->make_user();

		wp_set_current_user( $admin->ID );
		do_action( 'retrieve_password', $target->user_login );

		$sent_rows      = $this->rows_for( $target->ID, 'password_reset_sent_for_user' );
		$requested_rows = $this->rows_for( $target->ID, 'password_reset_requested' );

		$this->assertCount( 1, $sent_rows );
		$this->assertCount( 0, $requested_rows );

		$this->assertSame( (int) $admin->ID, (int) $sent_rows[0]['actor_user_id'] );
		$meta = json_decode( $sent_rows[0]['meta_json'], true );
		$this->assertSame( (int) $admin->ID, (int) $meta['admin_user_id'] );
		$this->assertSame( (int) $target->ID, (int) $meta['target_user_id'] );
	}

	public function test_retrieve_password_for_own_account_while_logged_in_is_self_service() {
		$user = $this->make_user( 'administrator' );
		wp_set_current_user( $user->ID );

		do_action( 'retrieve_password', $user->user_login );

		$this->assertCount( 1, $this->rows_for( $user->ID, 'password_reset_requested' ) );
		$this->assertCount( 0, $this->rows_for( $user->ID, 'password_reset_sent_for_user' ) );
	}

	public function test_after_password_reset_logs_completed_attributed_to_the_target() {
		$user = $this->make_user();

		do_action( 'after_password_reset', $user, 'irrelevant-new-pass' );

		$rows = $this->rows_for( $user->ID, 'password_reset_completed' );
		$this->assertCount( 1, $rows );
		$this->assertSame( (int) $user->ID, (int) $rows[0]['actor_user_id'] );
		$this->assertStringNotContainsString( 'irrelevant-new-pass', (string) $rows[0]['meta_json'] );
	}

	/* ------------------------------------------------------------------ *
	 * Role changes + the Role_Lock dedup boundary
	 * ------------------------------------------------------------------ */

	public function test_ordinary_role_change_is_logged() {
		$user = $this->make_user( 'subscriber' );

		$wp_user = new WP_User( $user->ID );
		$wp_user->set_role( 'editor' );

		$rows = $this->rows_for( $user->ID, 'role_changed' );
		$this->assertCount( 1, $rows );

		$meta = json_decode( $rows[0]['meta_json'], true );
		$this->assertSame( array( 'subscriber' ), $meta['old_roles'] );
		$this->assertSame( array( 'editor' ), $meta['new_roles'] );
	}

	public function test_grant_of_a_locked_member_role_is_not_double_logged_here() {
		// Module E's Agarwal_Role_Lock already narrates this exact transition
		// (blocked_role_grant / unsanctioned_role_grant) — this listener must
		// defer to it rather than also writing a role_changed row.
		$user = $this->make_user( 'non_paid_member' );

		$wp_user = new WP_User( $user->ID );
		$wp_user->set_role( 'paid_member' );

		$this->assertSame( array(), $this->rows_for( $user->ID, 'role_changed' ) );
	}

	public function test_allowed_reduction_from_paid_to_non_paid_member_is_logged() {
		$user = $this->make_user( 'paid_member' );

		$wp_user = new WP_User( $user->ID );
		$wp_user->set_role( 'non_paid_member' );

		$this->assertCount( 1, $this->rows_for( $user->ID, 'role_changed' ) );
	}

	/* ------------------------------------------------------------------ *
	 * Deletion
	 * ------------------------------------------------------------------ */

	public function test_user_deletion_captures_login_and_email() {
		$user  = $this->make_user();
		$login = $user->user_login;
		$mail  = $user->user_email;
		$id    = $user->ID;

		wp_delete_user( $id );
		$this->user_ids = array_diff( $this->user_ids, array( $id ) );

		global $wpdb;
		$row = $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM {$wpdb->prefix}agarwal_audit_log WHERE module = 'users' AND action = 'user_deleted' AND object_id = %d", $id ),
			ARRAY_A
		);

		$this->assertNotNull( $row );
		$meta = json_decode( $row['meta_json'], true );
		$this->assertSame( $login, $meta['user_login'] );
		$this->assertSame( $mail, $meta['user_email'] );

		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}agarwal_audit_log WHERE id = %d", $row['id'] ) );
	}
}
