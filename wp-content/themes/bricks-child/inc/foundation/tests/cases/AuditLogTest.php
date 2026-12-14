<?php

use PHPUnit\Framework\TestCase;

final class AuditLogTest extends TestCase {

	private array $inserted_ids = array();

	protected function tearDown(): void {
		global $wpdb;
		$table = $wpdb->prefix . 'agarwal_audit_log';
		foreach ( $this->inserted_ids as $id ) {
			$wpdb->delete( $table, array( 'id' => $id ) );
		}
		$this->inserted_ids = array();
		parent::tearDown();
	}

	public function test_inserts_row_with_defaults() {
		$id = agarwal_log_activity( 'test-module', 'test-action' );
		$this->assertNotFalse( $id );
		$this->inserted_ids[] = $id;

		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}agarwal_audit_log WHERE id = %d", $id ), ARRAY_A );

		$this->assertSame( 'test-module', $row['module'] );
		$this->assertSame( 'test-action', $row['action'] );
		$this->assertSame( '0', (string) $row['actor_user_id'] );
		$this->assertNull( $row['meta_json'] );
	}

	public function test_inserts_row_with_full_args() {
		$id = agarwal_log_activity(
			'membership-requests',
			'approved',
			array(
				'actor_user_id' => 1,
				'object_type'   => 'membership_request',
				'object_id'     => 99,
				'description'   => 'Approved by admin',
				'meta'          => array( 'ip' => '127.0.0.1' ),
			)
		);
		$this->inserted_ids[] = $id;

		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}agarwal_audit_log WHERE id = %d", $id ), ARRAY_A );

		$this->assertSame( 'membership_request', $row['object_type'] );
		$this->assertSame( '99', (string) $row['object_id'] );
		$this->assertSame( 'Approved by admin', $row['description'] );
		$this->assertSame( array( 'ip' => '127.0.0.1' ), json_decode( $row['meta_json'], true ) );
	}

	public function test_sanitizes_module_and_action() {
		$id = agarwal_log_activity( 'Weird Module Name!', 'Some Action!!' );
		$this->inserted_ids[] = $id;

		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}agarwal_audit_log WHERE id = %d", $id ), ARRAY_A );

		$this->assertSame( sanitize_key( 'Weird Module Name!' ), $row['module'] );
		$this->assertSame( sanitize_key( 'Some Action!!' ), $row['action'] );
	}
}
