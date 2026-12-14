<?php

use PHPUnit\Framework\TestCase;

/**
 * Search / role / status filtering, counts, and pagination for the member list.
 */
final class QueryTest extends TestCase {

	private static array $user_ids = array();

	public static function setUpBeforeClass(): void {
		self::$user_ids['alice']   = self::make_user( 'Alice Sharma', 'alice.sharma@example.test', 'non_paid_member' );
		self::$user_ids['bob']     = self::make_user( 'Bob Gupta', 'bob.gupta@example.test', 'paid_member' );
		self::$user_ids['carol']   = self::make_user( 'Carol Agarwal', 'carol.agarwal@example.test', 'paid_member' );
		self::$user_ids['dave']    = self::make_user( 'Dave Mittal', 'dave.mittal@example.test', 'non_paid_member' );
		self::$user_ids['sub']     = self::make_user( 'Not A Member', 'outsider@example.test', 'subscriber' );

		// Deactivate two of them.
		Agarwal_Member_Status::deactivate( self::$user_ids['bob'], 1 );
		Agarwal_Member_Status::deactivate( self::$user_ids['dave'], 1 );
	}

	public static function tearDownAfterClass(): void {
		global $wpdb;
		foreach ( self::$user_ids as $id ) {
			wp_delete_user( $id );
		}
		self::$user_ids = array();
		$wpdb->query( "DELETE FROM {$wpdb->prefix}agarwal_audit_log WHERE module = 'admin-members'" );
	}

	private static function make_user( string $name, string $email, string $role ): int {
		return wp_insert_user(
			array(
				'user_login'   => 'q_' . wp_generate_password( 8, false ),
				'user_email'   => $email,
				'user_pass'    => wp_generate_password( 16 ),
				'display_name' => $name,
				'role'         => $role,
			)
		);
	}

	/** @return string[] emails of the result set */
	private function emails( array $users ): array {
		return array_map( static fn( $u ) => $u->user_email, $users );
	}

	public function test_lists_only_members_not_other_roles(): void {
		$emails = $this->emails( Agarwal_Member_Status::query( array( 'number' => -1 ) ) );

		$this->assertContains( 'alice.sharma@example.test', $emails );
		$this->assertContains( 'bob.gupta@example.test', $emails );
		$this->assertNotContains( 'outsider@example.test', $emails, 'subscribers must not appear' );
	}

	public function test_filter_by_role(): void {
		$paid = $this->emails( Agarwal_Member_Status::query( array( 'role' => 'paid_member', 'number' => -1 ) ) );

		$this->assertContains( 'bob.gupta@example.test', $paid );
		$this->assertContains( 'carol.agarwal@example.test', $paid );
		$this->assertNotContains( 'alice.sharma@example.test', $paid );
	}

	public function test_filter_by_status_deactivated(): void {
		$deact = $this->emails(
			Agarwal_Member_Status::query(
				array( 'status' => Agarwal_Member_Status::STATUS_DEACTIVATED, 'number' => -1 )
			)
		);

		$this->assertContains( 'bob.gupta@example.test', $deact );
		$this->assertContains( 'dave.mittal@example.test', $deact );
		$this->assertNotContains( 'alice.sharma@example.test', $deact );
		$this->assertNotContains( 'carol.agarwal@example.test', $deact );
	}

	public function test_filter_by_status_active_includes_never_touched(): void {
		$active = $this->emails(
			Agarwal_Member_Status::query(
				array( 'status' => Agarwal_Member_Status::STATUS_ACTIVE, 'number' => -1 )
			)
		);

		$this->assertContains( 'alice.sharma@example.test', $active );
		$this->assertContains( 'carol.agarwal@example.test', $active );
		$this->assertNotContains( 'bob.gupta@example.test', $active );
		$this->assertNotContains( 'dave.mittal@example.test', $active );
	}

	public function test_search_by_name(): void {
		$hits = $this->emails( Agarwal_Member_Status::query( array( 'search' => 'Sharma', 'number' => -1 ) ) );
		$this->assertContains( 'alice.sharma@example.test', $hits );
		$this->assertNotContains( 'bob.gupta@example.test', $hits );
	}

	public function test_search_by_email(): void {
		$hits = $this->emails( Agarwal_Member_Status::query( array( 'search' => 'carol.agarwal@example.test', 'number' => -1 ) ) );
		$this->assertSame( array( 'carol.agarwal@example.test' ), $hits );
	}

	public function test_combined_role_and_status_filter(): void {
		$hits = $this->emails(
			Agarwal_Member_Status::query(
				array(
					'role'   => 'paid_member',
					'status' => Agarwal_Member_Status::STATUS_DEACTIVATED,
					'number' => -1,
				)
			)
		);
		$this->assertContains( 'bob.gupta@example.test', $hits );
		$this->assertNotContains( 'dave.mittal@example.test', $hits, 'dave is deactivated but non_paid_member' );
		$this->assertNotContains( 'carol.agarwal@example.test', $hits, 'carol is paid_member but active' );
	}

	public function test_count_matches_query_result_size(): void {
		foreach (
			array(
				array( 'status' => Agarwal_Member_Status::STATUS_DEACTIVATED ),
				array( 'role' => 'paid_member' ),
				array( 'role' => 'paid_member', 'status' => Agarwal_Member_Status::STATUS_DEACTIVATED ),
				array(),
			) as $filter
		) {
			$this->assertSame(
				count( Agarwal_Member_Status::query( $filter + array( 'number' => -1 ) ) ),
				Agarwal_Member_Status::count( $filter ),
				'count() must agree with query() row total for ' . wp_json_encode( $filter )
			);
		}
	}

	public function test_pagination_limits_and_offsets(): void {
		$all = Agarwal_Member_Status::query( array( 'number' => -1, 'orderby' => 'user_email', 'order' => 'ASC' ) );
		$this->assertGreaterThanOrEqual( 4, count( $all ) );

		$page1 = Agarwal_Member_Status::query( array( 'number' => 2, 'offset' => 0, 'orderby' => 'user_email', 'order' => 'ASC' ) );
		$page2 = Agarwal_Member_Status::query( array( 'number' => 2, 'offset' => 2, 'orderby' => 'user_email', 'order' => 'ASC' ) );

		$this->assertCount( 2, $page1 );
		$this->assertCount( 2, $page2 );
		$this->assertEmpty( array_intersect( $this->emails( $page1 ), $this->emails( $page2 ) ) );
	}
}
