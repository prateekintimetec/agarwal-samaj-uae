<?php

use PHPUnit\Framework\TestCase;

final class CreateRequestTest extends TestCase {

	private array $ids = array();

	protected function tearDown(): void {
		global $wpdb;
		foreach ( $this->ids as $id ) {
			$wpdb->delete( Agarwal_Membership_Requests::table(), array( 'id' => $id ) );
		}
		$this->ids = array();
		$wpdb->query( "DELETE FROM {$wpdb->prefix}agarwal_audit_log" );
		parent::tearDown();
	}

	public function test_creates_pending_request() {
		$id = Agarwal_Membership_Requests::create( 'Jane', 'Doe', 'Garg', 'jane@example.com' );
		$this->assertIsInt( $id );
		$this->ids[] = $id;

		$row = Agarwal_Membership_Requests::get( $id );
		$this->assertSame( 'Jane', $row->first_name );
		$this->assertSame( 'Doe', $row->last_name );
		$this->assertSame( 'Garg', $row->gotra );
		$this->assertSame( 'jane@example.com', $row->email );
		$this->assertSame( Agarwal_Membership_Requests::STATUS_PENDING, $row->status );
	}

	public function test_rejects_invalid_email() {
		$result = Agarwal_Membership_Requests::create( 'Bad', 'Email', 'Garg', 'not-an-email' );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'invalid_email', $result->get_error_code() );
	}

	public function test_rejects_empty_first_or_last_name() {
		$no_first = Agarwal_Membership_Requests::create( '', 'Doe', 'Garg', 'valid@example.com' );
		$this->assertInstanceOf( WP_Error::class, $no_first );
		$this->assertSame( 'invalid_name', $no_first->get_error_code() );

		$no_last = Agarwal_Membership_Requests::create( 'Jane', '', 'Garg', 'valid@example.com' );
		$this->assertInstanceOf( WP_Error::class, $no_last );
		$this->assertSame( 'invalid_name', $no_last->get_error_code() );
	}

	public function test_rejects_gotra_not_in_the_shared_list() {
		$result = Agarwal_Membership_Requests::create( 'Jane', 'Doe', 'NotAGotra', 'valid@example.com' );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'invalid_gotra', $result->get_error_code() );
	}

	public function test_gotra_options_come_from_the_shared_foundation_dataset() {
		$this->assertSame( agarwal_get_gotras(), Agarwal_Membership_Requests::gotra_options() );
		$this->assertContains( 'Garg', Agarwal_Membership_Requests::gotra_options() );
		$this->assertCount( 18, Agarwal_Membership_Requests::gotra_options() );
	}

	public function test_blocks_duplicate_while_pending() {
		$id1 = Agarwal_Membership_Requests::create( 'First', 'Person', 'Garg', 'dup@example.com' );
		$this->ids[] = $id1;

		$result = Agarwal_Membership_Requests::create( 'Second', 'Person', 'Bansal', 'dup@example.com' );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'duplicate_request', $result->get_error_code() );
	}

	public function test_allows_resubmission_after_rejection() {
		$id1 = Agarwal_Membership_Requests::create( 'First', 'Attempt', 'Garg', 'resubmit@example.com' );
		$this->ids[] = $id1;

		Agarwal_Membership_Requests::reject( $id1, 1, 'no reason' );

		$id2 = Agarwal_Membership_Requests::create( 'Second', 'Attempt', 'Garg', 'resubmit@example.com' );
		$this->assertIsInt( $id2, 'A new request should be allowed once the prior one was rejected' );
		$this->ids[] = $id2;
	}

	public function test_logs_activity_on_submission() {
		$id = Agarwal_Membership_Requests::create( 'Logged', 'User', 'Mittal', 'logged@example.com' );
		$this->ids[] = $id;

		global $wpdb;
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$wpdb->prefix}agarwal_audit_log WHERE module = %s AND action = %s AND object_id = %d",
				'membership-requests',
				'submitted',
				$id
			)
		);

		$this->assertNotNull( $row );
	}
}
