<?php

use PHPUnit\Framework\TestCase;

/**
 * Module 7's risk surface is the read-only filter/query builder over
 * wp_agarwal_audit_log: that each filter (actor incl. System, module, action,
 * object_type, created_at range, description search) translates into the
 * correct WHERE, that the date-range boundaries are inclusive, that the
 * free-text search escapes LIKE metacharacters, that the default sort is
 * newest-first, and that shape_row() resolves the actor / object / meta.
 *
 * Rows are seeded directly (not via other modules) and every assertion is
 * scoped to a per-test random token embedded in the description, so the suite
 * never depends on — or disturbs — other audit rows in the dev DB.
 */
final class AuditLogQueryTest extends TestCase {

	private string $tok = '';
	private array $user_ids = array();
	private int $admin_id = 0;

	protected function setUp(): void {
		parent::setUp();
		$this->tok      = 'auditlogtest_' . wp_generate_password( 10, false );
		$this->admin_id = $this->make_user( 'administrator' );
		wp_set_current_user( $this->admin_id );
	}

	protected function tearDown(): void {
		global $wpdb;
		$wpdb->query(
			$wpdb->prepare( "DELETE FROM {$wpdb->prefix}agarwal_audit_log WHERE description LIKE %s", '%' . $wpdb->esc_like( $this->tok ) . '%' )
		);
		foreach ( $this->user_ids as $id ) {
			wp_delete_user( $id );
		}
		$this->user_ids = array();
		wp_set_current_user( 0 );
		parent::tearDown();
	}

	// -- fixtures ---------------------------------------------------------

	private function make_user( string $role = 'administrator' ): int {
		$id = wp_insert_user(
			array(
				'user_login'   => 'agarwal_al_' . wp_generate_password( 8, false ),
				'user_email'   => 'al-' . wp_generate_password( 6, false ) . '@example.com',
				'user_pass'    => wp_generate_password(),
				'display_name' => 'AL ' . wp_generate_password( 4, false ),
				'role'         => $role,
			)
		);
		$this->user_ids[] = $id;
		return $id;
	}

	/** Insert one audit row; $desc is auto-prefixed with the test token. */
	private function seed( array $over = array(), string $desc = 'entry' ): int {
		global $wpdb;
		$row = array_merge(
			array(
				'actor_user_id' => 0,
				'module'        => 'membership-requests',
				'action'        => 'approved',
				'object_type'   => 'membership_request',
				'object_id'     => 5,
				'meta_json'     => null,
				'created_at'    => current_time( 'mysql' ),
			),
			$over,
			array( 'description' => $this->tok . ' ' . $desc )
		);
		$wpdb->insert( $wpdb->prefix . 'agarwal_audit_log', $row );
		return (int) $wpdb->insert_id;
	}

	/** IDs returned by run(), scoped to this test's token. */
	private function ids( array $filters ): array {
		$filters['search'] = isset( $filters['search'] ) ? $this->tok . ' ' . $filters['search'] : $this->tok;
		$res = Agarwal_Audit_Log_Query::run( $filters, array( 'per_page' => 200 ) );
		$this->assertIsArray( $res );
		return array_map( static fn( $r ) => $r['id'], $res['rows'] );
	}

	// -- filters --------------------------------------------------------

	public function test_actor_filter_including_system(): void {
		$alice = $this->make_user();
		$a = $this->seed( array( 'actor_user_id' => $alice ) );
		$s = $this->seed( array( 'actor_user_id' => 0 ) );

		$this->assertSame( array( $a ), $this->ids( array( 'actor' => (string) $alice ) ) );
		$this->assertSame( array( $s ), $this->ids( array( 'actor' => 'system' ) ) );
	}

	public function test_module_filter(): void {
		$mr = $this->seed( array( 'module' => 'membership-requests' ) );
		$pay = $this->seed( array( 'module' => 'payments' ) );

		$this->assertSame( array( $pay ), $this->ids( array( 'module' => 'payments' ) ) );
	}

	public function test_action_filter(): void {
		$appr = $this->seed( array( 'action' => 'approved' ) );
		$rej  = $this->seed( array( 'action' => 'rejected' ) );

		$this->assertSame( array( $rej ), $this->ids( array( 'action' => 'rejected' ) ) );
	}

	public function test_object_type_filter(): void {
		$u = $this->seed( array( 'object_type' => 'user' ) );
		$m = $this->seed( array( 'object_type' => 'membership' ) );

		$this->assertSame( array( $u ), $this->ids( array( 'object_type' => 'user' ) ) );
	}

	public function test_date_range_boundaries_are_inclusive(): void {
		$on_15  = $this->seed( array( 'created_at' => '2026-03-15 12:00:00' ) );
		$on_10  = $this->seed( array( 'created_at' => '2026-03-10 00:00:00' ) );
		$on_20  = $this->seed( array( 'created_at' => '2026-03-20 23:59:59' ) );
		$before = $this->seed( array( 'created_at' => '2026-03-09 23:59:59' ) );
		$after  = $this->seed( array( 'created_at' => '2026-03-21 00:00:00' ) );

		$got = $this->ids( array( 'date_from' => '2026-03-10', 'date_to' => '2026-03-20' ) );
		sort( $got );
		$expected = array( $on_15, $on_10, $on_20 );
		sort( $expected );

		$this->assertSame( $expected, $got );
		$this->assertNotContains( $before, $got );
		$this->assertNotContains( $after, $got );
	}

	public function test_from_after_to_yields_nothing_without_error(): void {
		$this->seed( array( 'created_at' => '2026-03-15 12:00:00' ) );
		$this->assertSame( array(), $this->ids( array( 'date_from' => '2026-06-01', 'date_to' => '2026-01-01' ) ) );
	}

	public function test_description_search_escapes_like_metacharacters(): void {
		$pct  = $this->seed( array(), 'pct X%Y' );
		$this->seed( array(), 'pct XZY' );

		$got = $this->ids( array( 'search' => 'pct X%Y' ) );
		$this->assertSame( array( $pct ), $got, '% must be treated literally, not as a wildcard' );

		$us = $this->seed( array(), 'us a_b' );
		$this->seed( array(), 'us axb' );

		$got = $this->ids( array( 'search' => 'us a_b' ) );
		$this->assertSame( array( $us ), $got, '_ must be treated literally, not as a single-char wildcard' );
	}

	// -- WHERE-clause shape (direct) -----------------------------------

	public function test_build_where_uses_placeholders_for_every_supplied_value(): void {
		list( $where, $params ) = Agarwal_Audit_Log_Query::build_where(
			array( 'actor' => '7', 'module' => 'payments', 'action' => 'export', 'object_type' => 'user', 'date_from' => '2026-01-01', 'date_to' => '2026-02-01', 's' => 'hello' )
		);

		$this->assertStringContainsString( 'actor_user_id = %d', $where );
		$this->assertStringContainsString( 'module = %s', $where );
		$this->assertStringContainsString( 'action = %s', $where );
		$this->assertStringContainsString( 'object_type = %s', $where );
		$this->assertStringContainsString( 'created_at >= %s', $where );
		$this->assertStringContainsString( 'created_at <= %s', $where );
		$this->assertStringContainsString( 'description LIKE %s', $where );
		$this->assertSame( substr_count( $where, '%s' ) + substr_count( $where, '%d' ), count( $params ) );
		$this->assertContains( 7, $params );
		$this->assertContains( '2026-01-01 00:00:00', $params );
		$this->assertContains( '2026-02-01 23:59:59', $params );
	}

	public function test_build_where_system_actor_uses_literal_zero_not_a_param(): void {
		list( $where, $params ) = Agarwal_Audit_Log_Query::build_where( array( 'actor' => 'system' ) );
		$this->assertStringContainsString( 'actor_user_id = 0', $where );
		$this->assertNotContains( 0, $params );
	}

	public function test_empty_filters_build_a_safe_where(): void {
		list( $where, $params ) = Agarwal_Audit_Log_Query::build_where( array() );
		$this->assertSame( '1=1', $where );
		$this->assertSame( array(), $params );
	}

	// -- sort + pagination --------------------------------------------

	public function test_default_sort_is_newest_first(): void {
		$old = $this->seed( array( 'created_at' => '2026-01-01 00:00:00' ), 'old' );
		$new = $this->seed( array( 'created_at' => '2026-09-01 00:00:00' ), 'new' );

		$res  = Agarwal_Audit_Log_Query::run( array( 'search' => $this->tok ), array( 'per_page' => 200 ) );
		$rows = array_values( array_filter( $res['rows'], fn( $r ) => in_array( $r['id'], array( $old, $new ), true ) ) );

		$this->assertSame( $new, $rows[0]['id'] );
		$this->assertSame( $old, $rows[1]['id'] );
	}

	public function test_ascending_sort_flips_the_order(): void {
		$old = $this->seed( array( 'created_at' => '2026-01-01 00:00:00' ), 'old' );
		$new = $this->seed( array( 'created_at' => '2026-09-01 00:00:00' ), 'new' );

		$res  = Agarwal_Audit_Log_Query::run( array( 'search' => $this->tok ), array( 'per_page' => 200, 'order' => 'asc' ) );
		$rows = array_values( array_filter( $res['rows'], fn( $r ) => in_array( $r['id'], array( $old, $new ), true ) ) );

		$this->assertSame( $old, $rows[0]['id'] );
		$this->assertSame( $new, $rows[1]['id'] );
	}

	public function test_pagination_reports_totals(): void {
		for ( $i = 0; $i < 5; $i++ ) {
			$this->seed();
		}
		$res = Agarwal_Audit_Log_Query::run( array( 'search' => $this->tok ), array( 'per_page' => 2, 'page' => 1 ) );

		$this->assertSame( 5, $res['total'] );
		$this->assertCount( 2, $res['rows'] );
		$this->assertSame( 3, $res['pages'] );
	}

	// -- sanitisation ------------------------------------------------

	public function test_sanitize_filters_rejects_a_bad_date_and_a_non_numeric_actor(): void {
		$f = Agarwal_Audit_Log_Query::sanitize_filters(
			array( 'date_from' => '2026-13-99', 'date_to' => 'yesterday', 'actor' => 'root', 'module' => 'Weird Module!' )
		);
		$this->assertSame( '', $f['date_from'] );
		$this->assertSame( '', $f['date_to'] );
		$this->assertSame( '', $f['actor'] );
		$this->assertSame( 'weirdmodule', $f['module'] );
	}

	public function test_sanitize_filters_keeps_system_and_numeric_actor(): void {
		$this->assertSame( 'system', Agarwal_Audit_Log_Query::sanitize_filters( array( 'actor' => 'system' ) )['actor'] );
		$this->assertSame( '42', Agarwal_Audit_Log_Query::sanitize_filters( array( 'actor' => '42' ) )['actor'] );
		$this->assertSame( '', Agarwal_Audit_Log_Query::sanitize_filters( array( 'actor' => '0' ) )['actor'] );
	}

	// -- row shaping -----------------------------------------------

	public function test_shape_row_resolves_system_real_and_deleted_actors(): void {
		$sys = Agarwal_Audit_Log_Query::shape_row( array( 'id' => 1, 'actor_user_id' => 0, 'created_at' => '2026-03-01 10:00:00' ) );
		$this->assertSame( 'System', $sys['actor_name'] );
		$this->assertNull( $sys['actor_link'] );

		$real = Agarwal_Audit_Log_Query::shape_row( array( 'id' => 2, 'actor_user_id' => $this->admin_id, 'created_at' => '2026-03-01 10:00:00' ) );
		$this->assertSame( get_userdata( $this->admin_id )->display_name, $real['actor_name'] );
		$this->assertNotEmpty( $real['actor_link'] );

		$ghost_id = $this->make_user();
		wp_delete_user( $ghost_id );
		array_pop( $this->user_ids );
		$ghost = Agarwal_Audit_Log_Query::shape_row( array( 'id' => 3, 'actor_user_id' => $ghost_id, 'created_at' => '2026-03-01 10:00:00' ) );
		$this->assertStringContainsString( (string) $ghost_id, $ghost['actor_name'] );
		$this->assertNull( $ghost['actor_link'] );
	}

	public function test_shape_row_links_user_and_membership_request_objects_only(): void {
		// object_label is humanised ("Member #N", "Payment #4") for display —
		// the machine object_type is still available separately.
		$u = Agarwal_Audit_Log_Query::shape_row( array( 'id' => 1, 'actor_user_id' => 0, 'object_type' => 'user', 'object_id' => $this->admin_id, 'created_at' => '2026-03-01 10:00:00' ) );
		$this->assertSame( 'Member #' . $this->admin_id, $u['object_label'] );
		$this->assertSame( 'user', $u['object_type'] );
		$this->assertSame( 'Member', $u['object_type_label'] );
		$this->assertNotEmpty( $u['object_link'] );

		$mr = Agarwal_Audit_Log_Query::shape_row( array( 'id' => 2, 'actor_user_id' => 0, 'object_type' => 'membership_request', 'object_id' => 9, 'created_at' => '2026-03-01 10:00:00' ) );
		$this->assertStringContainsString( 'agarwal-membership-requests', $mr['object_link'] );
		$this->assertSame( 'Membership request #9', $mr['object_label'] );

		$pay = Agarwal_Audit_Log_Query::shape_row( array( 'id' => 3, 'actor_user_id' => 0, 'object_type' => 'payment', 'object_id' => 4, 'created_at' => '2026-03-01 10:00:00' ) );
		$this->assertSame( 'Payment #4', $pay['object_label'] );
		$this->assertNull( $pay['object_link'] );

		$none = Agarwal_Audit_Log_Query::shape_row( array( 'id' => 4, 'actor_user_id' => 0, 'created_at' => '2026-03-01 10:00:00' ) );
		$this->assertSame( '', $none['object_label'] );
	}

	public function test_shape_row_pretty_prints_meta_json(): void {
		$row = Agarwal_Audit_Log_Query::shape_row(
			array( 'id' => 1, 'actor_user_id' => 0, 'created_at' => '2026-03-01 10:00:00', 'meta_json' => '{"format":"csv","row_count":12}' )
		);
		$this->assertStringContainsString( "\n", $row['meta_pretty'] );
		$this->assertStringContainsString( '"format": "csv"', $row['meta_pretty'] );

		$bad = Agarwal_Audit_Log_Query::shape_row(
			array( 'id' => 2, 'actor_user_id' => 0, 'created_at' => '2026-03-01 10:00:00', 'meta_json' => 'not json' )
		);
		$this->assertSame( 'not json', $bad['meta_pretty'] );

		$empty = Agarwal_Audit_Log_Query::shape_row( array( 'id' => 3, 'actor_user_id' => 0, 'created_at' => '2026-03-01 10:00:00' ) );
		$this->assertSame( '', $empty['meta_pretty'] );
	}

	public function test_distinct_option_sources_reflect_seeded_rows(): void {
		$this->seed( array( 'module' => 'zzz-audit-probe', 'action' => 'zzz-probe-action', 'object_type' => 'zzz_probe_obj' ) );

		$this->assertContains( 'zzz-audit-probe', Agarwal_Audit_Log_Query::distinct_modules() );
		$this->assertContains( 'zzz-probe-action', Agarwal_Audit_Log_Query::distinct_actions() );
		$this->assertContains( 'zzz_probe_obj', Agarwal_Audit_Log_Query::distinct_object_types() );
	}
}
