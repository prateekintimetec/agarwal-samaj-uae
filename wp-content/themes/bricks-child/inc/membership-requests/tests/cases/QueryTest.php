<?php

use PHPUnit\Framework\TestCase;

final class QueryTest extends TestCase {

	private array $ids = array();

	protected function setUp(): void {
		parent::setUp();

		$this->ids[] = Agarwal_Membership_Requests::create( 'Alice', 'Sharma', 'Garg', 'alice@example.com' );
		$this->ids[] = Agarwal_Membership_Requests::create( 'Bob', 'Gupta', 'Bansal', 'bob@example.com' );
		$id3          = Agarwal_Membership_Requests::create( 'Carol', 'Agarwal', 'Mittal', 'carol@example.com' );
		$this->ids[]  = $id3;
		Agarwal_Membership_Requests::reject( $id3, 1, 'test setup' );
	}

	protected function tearDown(): void {
		global $wpdb;
		foreach ( $this->ids as $id ) {
			$wpdb->delete( Agarwal_Membership_Requests::table(), array( 'id' => $id ) );
		}
		$this->ids = array();
		$wpdb->query( "DELETE FROM {$wpdb->prefix}agarwal_audit_log" );
		parent::tearDown();
	}

	public function test_filters_by_status() {
		$pending = Agarwal_Membership_Requests::query( array( 'status' => Agarwal_Membership_Requests::STATUS_PENDING ) );
		$emails  = wp_list_pluck( $pending, 'email' );

		$this->assertContains( 'alice@example.com', $emails );
		$this->assertContains( 'bob@example.com', $emails );
		$this->assertNotContains( 'carol@example.com', $emails );
	}

	public function test_search_matches_first_name_last_name_gotra_or_email() {
		$by_first = Agarwal_Membership_Requests::query( array( 'search' => 'Alice' ) );
		$by_last  = Agarwal_Membership_Requests::query( array( 'search' => 'Sharma' ) );
		$by_gotra = Agarwal_Membership_Requests::query( array( 'search' => 'Bansal' ) );
		$by_email = Agarwal_Membership_Requests::query( array( 'search' => 'bob@example.com' ) );

		$this->assertCount( 1, $by_first );
		$this->assertSame( 'alice@example.com', $by_first[0]->email );

		$this->assertCount( 1, $by_last );
		$this->assertSame( 'alice@example.com', $by_last[0]->email );

		$this->assertCount( 1, $by_gotra );
		$this->assertSame( 'bob@example.com', $by_gotra[0]->email );

		$this->assertCount( 1, $by_email );
		$this->assertSame( 'bob@example.com', $by_email[0]->email );
	}

	public function test_count_respects_filters() {
		$this->assertSame( 2, Agarwal_Membership_Requests::count( array( 'status' => Agarwal_Membership_Requests::STATUS_PENDING ) ) );
		$this->assertSame( 1, Agarwal_Membership_Requests::count( array( 'status' => Agarwal_Membership_Requests::STATUS_REJECTED ) ) );
	}

	public function test_has_active_request_ignores_rejected() {
		$this->assertFalse( Agarwal_Membership_Requests::has_active_request( 'carol@example.com' ) );
		$this->assertTrue( Agarwal_Membership_Requests::has_active_request( 'alice@example.com' ) );
	}
}
