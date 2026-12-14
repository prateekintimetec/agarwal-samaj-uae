<?php

use PHPUnit\Framework\TestCase;

/**
 * The manual-test-fixes pass added an authentication-event listener so the
 * Activity Log records sign-in / sign-out / failed sign-in. These tests fire
 * the real WP hooks (wp_login / wp_logout / wp_login_failed) through
 * Agarwal_Audit_Log_Auth_Events::init() and assert the row that lands in
 * wp_agarwal_audit_log — actor, module, action, object, and (for a failed
 * attempt) actor 0 with the attempted username only in meta.
 */
final class AuditLogAuthEventsTest extends TestCase {

	private array $user_ids = array();
	private array $seen_ids = array();

	protected function setUp(): void {
		parent::setUp();
		Agarwal_Audit_Log_Auth_Events::init();
	}

	protected function tearDown(): void {
		global $wpdb;
		remove_action( 'wp_login', array( 'Agarwal_Audit_Log_Auth_Events', 'on_login' ), 10 );
		remove_action( 'wp_logout', array( 'Agarwal_Audit_Log_Auth_Events', 'on_logout' ), 10 );
		remove_action( 'wp_login_failed', array( 'Agarwal_Audit_Log_Auth_Events', 'on_login_failed' ), 10 );

		if ( $this->seen_ids ) {
			$in = implode( ',', array_map( 'intval', $this->seen_ids ) );
			$wpdb->query( "DELETE FROM {$wpdb->prefix}agarwal_audit_log WHERE id IN ({$in})" );
		}
		foreach ( $this->user_ids as $id ) {
			wp_delete_user( $id );
		}
		$this->user_ids = array();
		parent::tearDown();
	}

	private function make_user(): WP_User {
		$id = wp_insert_user(
			array(
				'user_login'   => 'agarwal_auth_' . wp_generate_password( 8, false ),
				'user_email'   => 'auth-' . wp_generate_password( 6, false ) . '@example.com',
				'user_pass'    => wp_generate_password(),
				'display_name' => 'Auth Test User',
				'role'         => 'non_paid_member',
			)
		);
		$this->user_ids[] = $id;
		return get_userdata( $id );
	}

	/** Newest audit row for a module/action pair. */
	private function latest_row( string $module, string $action ): ?object {
		global $wpdb;
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$wpdb->prefix}agarwal_audit_log WHERE module = %s AND action = %s ORDER BY id DESC LIMIT 1",
				$module,
				$action
			)
		);
		if ( $row ) {
			$this->seen_ids[] = (int) $row->id;
		}
		return $row;
	}

	public function test_wp_login_logs_a_login_row_attributed_to_the_user() {
		$user = $this->make_user();

		do_action( 'wp_login', $user->user_login, $user );

		$row = $this->latest_row( 'auth', 'login' );
		$this->assertNotNull( $row );
		$this->assertSame( (int) $user->ID, (int) $row->actor_user_id );
		$this->assertSame( 'user', $row->object_type );
		$this->assertSame( (int) $user->ID, (int) $row->object_id );
		$this->assertStringContainsString( $user->user_email, (string) $row->description );
	}

	public function test_wp_logout_logs_a_logout_row_for_the_given_user_id() {
		$user = $this->make_user();

		do_action( 'wp_logout', $user->ID );

		$row = $this->latest_row( 'auth', 'logout' );
		$this->assertNotNull( $row );
		$this->assertSame( (int) $user->ID, (int) $row->actor_user_id );
		$this->assertSame( 'user', $row->object_type );
		$this->assertSame( (int) $user->ID, (int) $row->object_id );
	}

	public function test_wp_login_failed_logs_actor_0_with_username_in_meta_only() {
		$attempted = 'someone_' . wp_generate_password( 6, false );

		do_action( 'wp_login_failed', $attempted, new WP_Error( 'invalid_username', 'nope' ) );

		$row = $this->latest_row( 'auth', 'login_failed' );
		$this->assertNotNull( $row );
		$this->assertSame( 0, (int) $row->actor_user_id, 'a failed attempt is never attributed to an account' );

		$meta = json_decode( (string) $row->meta_json, true );
		$this->assertIsArray( $meta );
		$this->assertSame( $attempted, $meta['attempted_username'] );
		$this->assertStringNotContainsString( $attempted, (string) $row->object_type );
	}

	public function test_login_and_logout_rows_are_humanised_for_display() {
		$user = $this->make_user();
		do_action( 'wp_login', $user->user_login, $user );

		$row    = $this->latest_row( 'auth', 'login' );
		$shaped = Agarwal_Audit_Log_Query::shape_row( (array) $row );

		$this->assertSame( 'Authentication', $shaped['module_label'] );
		$this->assertSame( 'Signed in', $shaped['action_label'] );
		$this->assertSame( 'Member', $shaped['object_type_label'] );
	}
}
