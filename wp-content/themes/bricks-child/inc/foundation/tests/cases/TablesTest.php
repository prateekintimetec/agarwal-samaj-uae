<?php

use PHPUnit\Framework\TestCase;

final class TablesTest extends TestCase {

	public function test_all_tables_exist() {
		global $wpdb;
		foreach ( Agarwal_Foundation_Tables::get_table_names() as $table ) {
			$exists = (bool) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
			$this->assertTrue( $exists, "Table $table should exist" );
		}
	}

	public function test_audit_log_schema_matches_spec() {
		global $wpdb;
		$table   = $wpdb->prefix . 'agarwal_audit_log';
		$columns = $wpdb->get_col( "DESCRIBE $table", 0 );

		$expected = array( 'id', 'actor_user_id', 'module', 'action', 'object_type', 'object_id', 'description', 'meta_json', 'created_at' );

		$this->assertSame( $expected, $columns );
	}

	public function test_memberships_schema_matches_spec() {
		global $wpdb;
		$table   = $wpdb->prefix . 'agarwal_memberships';
		$columns = $wpdb->get_col( "DESCRIBE $table", 0 );

		$expected = array( 'id', 'user_id', 'plan', 'status', 'stripe_subscription_id', 'start_date', 'end_date', 'auto_renew', 'created_at' );

		$this->assertSame( $expected, $columns );
	}

	public function test_membership_requests_schema_matches_spec() {
		global $wpdb;
		$table   = $wpdb->prefix . 'agarwal_membership_requests';
		$columns = $wpdb->get_col( "DESCRIBE $table", 0 );

		// v1.1.0: `name` split into first_name/last_name, `gotra` added.
		$expected = array( 'id', 'first_name', 'last_name', 'gotra', 'email', 'status', 'remark', 'decided_by', 'decided_at', 'created_at' );

		$this->assertSame( $expected, $columns );
		$this->assertNotContains( 'name', $columns, 'The legacy `name` column should have been dropped by the v1.1.0 migration' );
	}

	public function test_schema_version_is_current_after_boot() {
		// maybe_upgrade() runs on after_setup_theme during the test bootstrap;
		// by now the stored version should be current (migrations applied).
		$this->assertSame( Agarwal_Foundation_Tables::DB_VERSION, get_option( Agarwal_Foundation_Tables::DB_VERSION_OPTION ) );
	}

	public function test_create_tables_is_idempotent() {
		global $wpdb;

		Agarwal_Foundation_Tables::create_tables();
		$error_after_first = $wpdb->last_error;

		Agarwal_Foundation_Tables::create_tables();
		$error_after_second = $wpdb->last_error;

		$this->assertSame( '', $error_after_first );
		$this->assertSame( '', $error_after_second );

		foreach ( Agarwal_Foundation_Tables::get_table_names() as $table ) {
			$exists = (bool) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
			$this->assertTrue( $exists, "Table $table should still exist after re-running the migration" );
		}
	}

	public function test_migration_does_not_drop_existing_rows() {
		global $wpdb;
		$table = $wpdb->prefix . 'agarwal_audit_log';

		$wpdb->insert(
			$table,
			array(
				'actor_user_id' => 0,
				'module'        => 'test',
				'action'        => 'idempotency_probe',
				'created_at'    => current_time( 'mysql' ),
			)
		);
		$id = $wpdb->insert_id;

		Agarwal_Foundation_Tables::create_tables();

		$still_there = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $table WHERE id = %d", $id ) );
		$this->assertEquals( $id, $still_there );

		$wpdb->delete( $table, array( 'id' => $id ) );
	}
}
