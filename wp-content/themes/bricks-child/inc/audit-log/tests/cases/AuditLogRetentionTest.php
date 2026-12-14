<?php

use PHPUnit\Framework\TestCase;

/**
 * Retention purge (audit-log-expansion): rows older than the cutoff are
 * deleted, newer rows are kept, `<= 0` keeps everything, and a batched purge
 * actually terminates (both by running out of rows and by hitting the
 * per-run batch cap).
 *
 * Rows are inserted directly (bypassing agarwal_log_activity(), which always
 * stamps "now") so `created_at` can be pinned to an exact test timestamp.
 */
final class AuditLogRetentionTest extends TestCase {

	private array $seen_ids = array();

	protected function tearDown(): void {
		global $wpdb;
		if ( $this->seen_ids ) {
			$in = implode( ',', array_map( 'intval', $this->seen_ids ) );
			$wpdb->query( "DELETE FROM {$wpdb->prefix}agarwal_audit_log WHERE id IN ({$in})" );
		}
		$this->seen_ids = array();
		parent::tearDown();
	}

	/** Same "local timestamp" basis purge() uses (current_time('timestamp'), not GMT). */
	private function insert_row( int $days_old ): int {
		global $wpdb;
		$table      = $wpdb->prefix . 'agarwal_audit_log';
		$created_at = gmdate( 'Y-m-d H:i:s', current_time( 'timestamp' ) - ( $days_old * DAY_IN_SECONDS ) );

		$wpdb->insert(
			$table,
			array(
				'actor_user_id' => 0,
				'module'        => 'retention-test',
				'action'        => 'seed',
				'created_at'    => $created_at,
			),
			array( '%d', '%s', '%s', '%s' )
		);
		$id = (int) $wpdb->insert_id;
		$this->seen_ids[] = $id;
		return $id;
	}

	private function exists( int $id ): bool {
		global $wpdb;
		return null !== $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}agarwal_audit_log WHERE id = %d", $id ) );
	}

	public function test_rows_older_than_cutoff_are_deleted_and_newer_rows_are_kept() {
		$old = $this->insert_row( 400 );
		$new = $this->insert_row( 10 );

		$deleted = Agarwal_Audit_Log_Retention::purge( 365 );

		$this->assertSame( 1, $deleted );
		$this->assertFalse( $this->exists( $old ) );
		$this->assertTrue( $this->exists( $new ) );
	}

	public function test_retention_days_zero_or_negative_keeps_everything() {
		$old = $this->insert_row( 5000 );

		$deleted_zero     = Agarwal_Audit_Log_Retention::purge( 0 );
		$deleted_negative = Agarwal_Audit_Log_Retention::purge( -30 );

		$this->assertSame( 0, $deleted_zero );
		$this->assertSame( 0, $deleted_negative );
		$this->assertTrue( $this->exists( $old ) );
	}

	public function test_a_row_exactly_at_the_cutoff_boundary_is_kept() {
		global $wpdb;
		$table = $wpdb->prefix . 'agarwal_audit_log';

		// Same instant the purge computes as its cutoff would use `<`, so a
		// row created a few seconds AFTER that instant must survive.
		$created_at = gmdate( 'Y-m-d H:i:s', current_time( 'timestamp' ) - ( 365 * DAY_IN_SECONDS ) + 5 );
		$wpdb->insert( $table, array( 'actor_user_id' => 0, 'module' => 'retention-test', 'action' => 'seed', 'created_at' => $created_at ), array( '%d', '%s', '%s', '%s' ) );
		$id = (int) $wpdb->insert_id;
		$this->seen_ids[] = $id;

		Agarwal_Audit_Log_Retention::purge( 365 );

		$this->assertTrue( $this->exists( $id ) );
	}

	public function test_batched_purge_deletes_all_matching_rows_across_multiple_batches() {
		$ids = array();
		for ( $i = 0; $i < 25; $i++ ) {
			$ids[] = $this->insert_row( 400 );
		}

		$deleted = Agarwal_Audit_Log_Retention::purge( 365, 10 ); // batch size 10 -> 3 batches

		$this->assertSame( 25, $deleted );
		foreach ( $ids as $id ) {
			$this->assertFalse( $this->exists( $id ) );
		}
	}

	public function test_the_per_run_batch_cap_stops_the_loop_instead_of_running_unbounded() {
		$ids = array();
		for ( $i = 0; $i < 30; $i++ ) {
			$ids[] = $this->insert_row( 400 );
		}

		$deleted = Agarwal_Audit_Log_Retention::purge( 365, 10, 2 ); // batch size 10, cap 2 batches -> at most 20

		$this->assertSame( 20, $deleted );

		$remaining = 0;
		foreach ( $ids as $id ) {
			if ( $this->exists( $id ) ) {
				++$remaining;
			}
		}
		$this->assertSame( 10, $remaining, 'the cap must stop the loop, leaving the rest for the next run' );
	}
}
