<?php

use PHPUnit\Framework\TestCase;

/**
 * The build plan (Section 2) requires the audit log to be admin-only and
 * enforced server-side in the data layer, not just by hiding the menu. These
 * tests pin that: a non-admin gets a WP_Error from BOTH query entry points —
 * so a non-admin hitting the CSV export URL directly gets nothing.
 */
final class AuditLogAccessTest extends TestCase {

	private array $user_ids = array();

	protected function tearDown(): void {
		foreach ( $this->user_ids as $id ) {
			wp_delete_user( $id );
		}
		$this->user_ids = array();
		wp_set_current_user( 0 );
		parent::tearDown();
	}

	private function make_user( string $role ): int {
		$id = wp_insert_user(
			array(
				'user_login' => 'agarwal_alacc_' . wp_generate_password( 8, false ),
				'user_email' => 'alacc-' . wp_generate_password( 6, false ) . '@example.com',
				'user_pass'  => wp_generate_password(),
				'role'       => $role,
			)
		);
		$this->user_ids[] = $id;
		return $id;
	}

	public function test_logged_out_request_is_denied(): void {
		wp_set_current_user( 0 );
		$this->assertInstanceOf( WP_Error::class, Agarwal_Audit_Log_Query::run( array() ) );
		$this->assertInstanceOf( WP_Error::class, Agarwal_Audit_Log_Query::export_rows( array() ) );
	}

	public function test_paid_member_cannot_run_or_export(): void {
		wp_set_current_user( $this->make_user( 'paid_member' ) );

		$run = Agarwal_Audit_Log_Query::run( array() );
		$this->assertInstanceOf( WP_Error::class, $run );
		$this->assertSame( 'forbidden', $run->get_error_code() );

		$export = Agarwal_Audit_Log_Query::export_rows( array() );
		$this->assertInstanceOf( WP_Error::class, $export );
		$this->assertSame( 'forbidden', $export->get_error_code() );
	}

	public function test_editor_without_manage_options_cannot_export(): void {
		wp_set_current_user( $this->make_user( 'editor' ) );
		$this->assertInstanceOf( WP_Error::class, Agarwal_Audit_Log_Query::run( array() ) );
		$this->assertInstanceOf( WP_Error::class, Agarwal_Audit_Log_Query::export_rows( array() ) );
	}

	public function test_administrator_can_run_and_export(): void {
		wp_set_current_user( $this->make_user( 'administrator' ) );

		$run = Agarwal_Audit_Log_Query::run( array() );
		$this->assertIsArray( $run );
		$this->assertArrayHasKey( 'rows', $run );

		$export = Agarwal_Audit_Log_Query::export_rows( array() );
		$this->assertIsArray( $export );
	}
}
