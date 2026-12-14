<?php

use PHPUnit\Framework\TestCase;

/**
 * Registration rules for events. Cleanup is scoped to the rows this test
 * creates; it never truncates shared tables (the audit log holds real demo data).
 */
final class EventRegistrationsTest extends TestCase {

	private array $post_ids = array();
	private array $user_ids = array();
	private array $unit_ids = array();

	protected function tearDown(): void {
		global $wpdb;

		foreach ( $this->post_ids as $event_id ) {
			$reg_ids = $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM ' . Agarwal_Event_Registrations::table() . ' WHERE event_id = %d', $event_id ) );
			foreach ( $reg_ids as $rid ) {
				$wpdb->delete( Agarwal_Event_Registrations::attendees_table(), array( 'registration_id' => $rid ) );
				$wpdb->delete( $wpdb->prefix . 'agarwal_audit_log', array( 'object_type' => 'event_registration', 'object_id' => $rid ) );
			}
			$wpdb->delete( Agarwal_Event_Registrations::table(), array( 'event_id' => $event_id ) );
			wp_delete_post( $event_id, true );
		}
		foreach ( $this->unit_ids as $id ) {
			$wpdb->delete( Agarwal_Family::table_members(), array( 'family_unit_id' => $id ) );
			$wpdb->delete( Agarwal_Family::table_units(), array( 'id' => $id ) );
		}
		foreach ( $this->user_ids as $uid ) {
			wp_delete_user( $uid );
		}

		$this->post_ids = array();
		$this->user_ids = array();
		$this->unit_ids = array();
		parent::tearDown();
	}

	private function make_event( string $ymd = '', bool $exclusive = false, $cost = null ): int {
		$id = wp_insert_post( array( 'post_type' => 'event', 'post_status' => 'publish', 'post_title' => 'Test Event ' . wp_generate_password( 5, false ) ) );
		if ( '' !== $ymd ) {
			update_post_meta( $id, 'event_date', $ymd );
		}
		update_post_meta( $id, 'exclusive_to_paid_members', $exclusive ? array( 'Yes' ) : array( 'No' ) );
		if ( null !== $cost ) {
			update_post_meta( $id, 'event_cost', $cost );
		}
		$this->post_ids[] = $id;
		return $id;
	}

	private function make_user( string $role = 'non_paid_member' ): int {
		$id = wp_insert_user( array(
			'user_login' => 'evt_test_' . wp_generate_password( 8, false ),
			'user_email' => 'evt-' . wp_generate_password( 6, false ) . '@example.com',
			'user_pass'  => wp_generate_password(),
			'role'       => $role,
			'first_name' => 'Test',
			'last_name'  => 'User' . wp_generate_password( 4, false ),
		) );
		$this->user_ids[] = $id;
		return $id;
	}

	/** A complete non-member registration payload. */
	private function visitor( array $overrides = array() ): array {
		return array_merge( array(
			'name'         => 'Asha Gupta',
			'email'        => 'asha-' . wp_generate_password( 5, false ) . '@example.com',
			'phone'        => '0501234567',
			'emirate'      => 'Dubai',
			'gotra'        => agarwal_get_gotras()[0],
			'native_city'  => 'Jaipur',
			'native_state' => agarwal_get_india_states()[0],
		), $overrides );
	}

	private function guest( array $overrides = array() ): array {
		return array_merge( array( 'name' => 'Ravi', 'phone' => '0559876543', 'email' => '', 'relation' => 'friend', 'age_group' => 'adult' ), $overrides );
	}

	private function member_data( int $user_id, array $overrides = array() ): array {
		return array_merge( array(
			'user_id' => $user_id,
			'name'    => 'Member',
			'email'   => 'member-' . wp_generate_password( 5, false ) . '@example.com',
			'phone'   => '0501112222',
		), $overrides );
	}

	private function ts( string $local ): int {
		return ( new DateTimeImmutable( $local, new DateTimeZone( 'Asia/Dubai' ) ) )->getTimestamp();
	}

	// ------------------------------------------------------------- window

	public function test_open_until_end_of_event_day_in_dubai_time() {
		$event = $this->make_event( '20261031' );

		$this->assertTrue( Agarwal_Event_Registrations::is_open( $event, $this->ts( '2026-10-31 23:59:59' ) ) );
		$this->assertFalse( Agarwal_Event_Registrations::is_open( $event, $this->ts( '2026-11-01 00:00:00' ) ) );
	}

	public function test_open_the_whole_event_day_even_after_it_starts() {
		$event = $this->make_event( '20261031' );
		update_post_meta( $event, 'start_time', '10:00:00' );

		$this->assertTrue( Agarwal_Event_Registrations::is_open( $event, $this->ts( '2026-10-31 18:00:00' ) ) );
	}

	public function test_event_without_a_date_never_closes() {
		$this->assertTrue( Agarwal_Event_Registrations::is_open( $this->make_event(), $this->ts( '2030-01-01 00:00:00' ) ) );
	}

	// ------------------------------------------------------------- access

	public function test_open_event_is_open_to_logged_out_visitors() {
		$event = $this->make_event( '20990101' );
		$this->assertSame( Agarwal_Event_Registrations::ACCESS_OPEN, Agarwal_Event_Registrations::access_state( $event, 0 ) );
	}

	public function test_exclusive_event_asks_logged_out_visitors_to_log_in() {
		$event = $this->make_event( '20990101', true );
		$this->assertSame( Agarwal_Event_Registrations::ACCESS_LOGIN, Agarwal_Event_Registrations::access_state( $event, 0 ) );
	}

	public function test_exclusive_event_sends_non_paid_members_to_become_a_member() {
		$event = $this->make_event( '20990101', true );
		$this->assertSame( Agarwal_Event_Registrations::ACCESS_NEEDS_PLAN, Agarwal_Event_Registrations::access_state( $event, $this->make_user( 'non_paid_member' ) ) );
	}

	public function test_exclusive_event_is_open_to_paid_members() {
		$event = $this->make_event( '20990101', true );
		$this->assertSame( Agarwal_Event_Registrations::ACCESS_OPEN, Agarwal_Event_Registrations::access_state( $event, $this->make_user( 'paid_member' ) ) );
	}

	public function test_a_ticked_No_choice_alone_is_not_exclusive() {
		$event = $this->make_event( '20990101', false );
		$this->assertFalse( Agarwal_Event_Registrations::is_exclusive( $event ) );
	}

	public function test_closed_wins_over_membership() {
		$event = $this->make_event( '20200101', true );
		$this->assertSame( Agarwal_Event_Registrations::ACCESS_CLOSED, Agarwal_Event_Registrations::access_state( $event, $this->make_user( 'paid_member' ) ) );
	}

	// -------------------------------------------------------- registering

	public function test_non_member_can_register_with_a_complete_guest() {
		$event = $this->make_event( '20990101' );

		$id = Agarwal_Event_Registrations::register( $event, $this->visitor( array(
			'email'  => 'ASHA@example.com',
			'guests' => array( $this->guest(), array( 'name' => '', 'phone' => '', 'email' => '', 'relation' => '', 'age_group' => '' ) ),
		) ) );

		$this->assertIsInt( $id );
		$row       = Agarwal_Event_Registrations::get( $id );
		$attendees = Agarwal_Event_Registrations::get_attendees( $id );

		$this->assertCount( 2, $attendees, 'A completely blank guest row is ignored' );
		$this->assertSame( 'guest', $attendees[1]->type );
		$this->assertSame( 'friend', $attendees[1]->relation );
		$this->assertSame( 'adult', $attendees[1]->age_group );
		$this->assertSame( '0559876543', $attendees[1]->phone );
		$this->assertSame( 'asha@example.com', $row->email, 'Email is normalised' );
		$this->assertSame( 'Dubai', $row->emirate );
		$this->assertSame( Agarwal_Event_Registrations::STATUS_REGISTERED, $row->status );
		$this->assertSame( Agarwal_Event_Registrations::PAY_FREE, $row->payment_status );
		$this->assertSame( 2, Agarwal_Event_Registrations::headcount( $event ) );
	}

	public function test_non_member_must_give_community_details() {
		$event = $this->make_event( '20990101' );

		foreach ( array( 'emirate', 'gotra', 'native_city', 'native_state' ) as $field ) {
			$result = Agarwal_Event_Registrations::register( $event, $this->visitor( array( $field => '' ) ) );
			$this->assertInstanceOf( WP_Error::class, $result, "$field is required" );
			$this->assertSame( $field, $result->get_error_code() );
		}
	}

	public function test_mobile_is_required_for_everyone() {
		$event  = $this->make_event( '20990101' );
		$result = Agarwal_Event_Registrations::register( $event, $this->visitor( array( 'phone' => '' ) ) );

		$this->assertSame( 'phone', $result->get_error_code() );
	}

	public function test_member_does_not_need_to_give_community_details() {
		$event = $this->make_event( '20990101' );
		$user  = $this->make_user( 'paid_member' );

		$this->assertIsInt( Agarwal_Event_Registrations::register( $event, $this->member_data( $user ) ) );
	}

	public function test_a_started_guest_row_must_be_complete() {
		$event = $this->make_event( '20990101' );

		foreach ( array( 'name', 'phone', 'relation', 'age_group' ) as $missing ) {
			$result = Agarwal_Event_Registrations::register( $event, $this->visitor( array( 'guests' => array( $this->guest( array( $missing => '' ) ) ) ) ) );
			$this->assertInstanceOf( WP_Error::class, $result, "Guest $missing is required" );
			$this->assertSame( 'guest', $result->get_error_code() );
		}
	}

	public function test_guest_relations_include_the_family_relations() {
		$event = $this->make_event( '20990101' );

		foreach ( Agarwal_Family::selectable_relation_labels() as $slug => $label ) {
			$this->assertArrayHasKey( $slug, Agarwal_Event_Registrations::guest_relations() );
		}

		$id = Agarwal_Event_Registrations::register( $event, $this->visitor( array( 'guests' => array( $this->guest( array( 'relation' => 'wife' ) ) ) ) ) );
		$this->assertIsInt( $id );
		$this->assertSame( 'wife', Agarwal_Event_Registrations::get_attendees( $id )[1]->relation );
	}

	public function test_guest_email_is_optional_but_must_be_valid_when_given() {
		$event = $this->make_event( '20990101' );

		$this->assertIsInt( Agarwal_Event_Registrations::register( $event, $this->visitor( array( 'guests' => array( $this->guest( array( 'email' => 'ravi@example.com' ) ) ) ) ) ) );

		$bad = Agarwal_Event_Registrations::register( $event, $this->visitor( array( 'guests' => array( $this->guest( array( 'email' => 'nope' ) ) ) ) ) );
		$this->assertSame( 'guest', $bad->get_error_code() );
	}

	public function test_family_is_never_added_unless_ticked_and_carries_a_relation() {
		$event   = $this->make_event( '20990101' );
		$primary = $this->make_user( 'paid_member' );
		$spouse  = $this->make_user( 'paid_member' );
		$other   = $this->make_user( 'paid_member' );

		$unit             = Agarwal_Family::create_unit( $primary );
		$this->unit_ids[] = $unit;
		Agarwal_Family::add_member( $unit, $spouse, Agarwal_Family::RELATION_WIFE );

		// Nothing ticked: only the registrant.
		$alone = Agarwal_Event_Registrations::register( $event, $this->member_data( $primary ) );
		$this->assertCount( 1, Agarwal_Event_Registrations::get_attendees( $alone ) );
		Agarwal_Event_Registrations::cancel( $alone, $primary );

		// Ticked: spouse comes along with a relation label; a stranger is ignored.
		$id = Agarwal_Event_Registrations::register( $event, $this->member_data( $primary, array( 'family_user_ids' => array( $spouse, $other ) ) ) );
		$attendees = Agarwal_Event_Registrations::get_attendees( $id );

		$this->assertCount( 2, $attendees );
		$this->assertSame( (string) $spouse, $attendees[1]->user_id );
		$this->assertSame( 'Wife', $attendees[1]->relation );
	}

	public function test_a_family_member_is_covered_and_sees_the_registration() {
		$event   = $this->make_event( '20990101' );
		$primary = $this->make_user( 'paid_member' );
		$spouse  = $this->make_user( 'paid_member' );

		$unit             = Agarwal_Family::create_unit( $primary );
		$this->unit_ids[] = $unit;
		Agarwal_Family::add_member( $unit, $spouse, Agarwal_Family::RELATION_WIFE );

		$this->assertNull( Agarwal_Event_Registrations::find_covering_user( $event, $spouse ) );

		$id = Agarwal_Event_Registrations::register( $event, $this->member_data( $primary, array( 'family_user_ids' => array( $spouse ) ) ) );

		$this->assertSame( (string) $id, (string) Agarwal_Event_Registrations::find_covering_user( $event, $spouse )->id );
		$this->assertNull( Agarwal_Event_Registrations::find_for_user( $event, $spouse ), 'But they did not register themselves' );
	}

	public function test_duplicate_email_is_rejected() {
		$event = $this->make_event( '20990101' );
		$data  = $this->visitor( array( 'email' => 'dup@example.com' ) );

		$this->assertIsInt( Agarwal_Event_Registrations::register( $event, $data ) );
		$second = Agarwal_Event_Registrations::register( $event, $data );

		$this->assertInstanceOf( WP_Error::class, $second );
		$this->assertSame( 'duplicate', $second->get_error_code() );
	}

	public function test_registration_after_the_event_day_is_rejected() {
		$event  = $this->make_event( '20200101' );
		$result = Agarwal_Event_Registrations::register( $event, $this->visitor() );

		$this->assertSame( 'closed', $result->get_error_code() );
	}

	public function test_exclusive_event_rejects_a_non_paid_user() {
		$event  = $this->make_event( '20990101', true );
		$result = Agarwal_Event_Registrations::register( $event, $this->member_data( $this->make_user( 'non_paid_member' ) ) );

		$this->assertSame( 'members_only', $result->get_error_code() );
	}

	public function test_attendee_cap_is_enforced() {
		$event  = $this->make_event( '20990101' );
		$guests = array_fill( 0, Agarwal_Event_Registrations::MAX_ATTENDEES, $this->guest() );
		$result = Agarwal_Event_Registrations::register( $event, $this->visitor( array( 'guests' => $guests ) ) );

		$this->assertSame( 'too_many', $result->get_error_code() );
	}

	public function test_invalid_email_is_rejected() {
		$result = Agarwal_Event_Registrations::register( $this->make_event( '20990101' ), $this->visitor( array( 'email' => 'not-an-email' ) ) );
		$this->assertSame( 'email', $result->get_error_code() );
	}

	// ------------------------------------------------------------ payment

	public function test_cost_zero_or_empty_means_free() {
		$this->assertFalse( Agarwal_Event_Registrations::is_paid_event( $this->make_event( '20990101' ) ) );
		$this->assertFalse( Agarwal_Event_Registrations::is_paid_event( $this->make_event( '20990101', false, '0' ) ) );
		$this->assertTrue( Agarwal_Event_Registrations::is_paid_event( $this->make_event( '20990101', false, '50' ) ) );
	}

	public function test_paid_event_registration_is_pending_and_priced_per_person() {
		$event = $this->make_event( '20990101', false, '50' );

		$id  = Agarwal_Event_Registrations::register( $event, $this->visitor( array( 'guests' => array( $this->guest(), $this->guest( array( 'name' => 'Meena' ) ) ) ) ) );
		$row = Agarwal_Event_Registrations::get( $id );

		$this->assertSame( Agarwal_Event_Registrations::STATUS_PENDING, $row->status );
		$this->assertSame( Agarwal_Event_Registrations::PAY_PENDING, $row->payment_status );
		$this->assertEquals( 150, $row->amount, 'Three people at 50 each, members and guests alike' );
		$this->assertSame( 0, Agarwal_Event_Registrations::headcount( $event ), 'A pending registration holds no seat' );
		$this->assertCount( 0, Agarwal_Event_Registrations::for_event( $event ) );
	}

	public function test_members_pay_the_same_per_person_price() {
		$event = $this->make_event( '20990101', false, '50' );
		$id    = Agarwal_Event_Registrations::register( $event, $this->member_data( $this->make_user( 'paid_member' ) ) );

		$this->assertEquals( 50, Agarwal_Event_Registrations::get( $id )->amount );
	}

	public function test_mark_paid_confirms_once_and_only_once() {
		$event = $this->make_event( '20990101', false, '50' );
		$id    = Agarwal_Event_Registrations::register( $event, $this->visitor() );

		$this->assertTrue( Agarwal_Event_Registrations::mark_paid( $id, 'cs_test_1', 'pi_1' ), 'First call makes the transition' );
		$this->assertFalse( Agarwal_Event_Registrations::mark_paid( $id, 'cs_test_1', 'pi_1' ), 'Webhook + browser return must not double-confirm' );

		$row = Agarwal_Event_Registrations::get( $id );
		$this->assertSame( Agarwal_Event_Registrations::STATUS_REGISTERED, $row->status );
		$this->assertSame( Agarwal_Event_Registrations::PAY_PAID, $row->payment_status );
		$this->assertSame( 1, Agarwal_Event_Registrations::headcount( $event ) );
		$this->assertEquals( 50, Agarwal_Event_Registrations::revenue( $event ) );
	}

	public function test_a_pending_registration_can_be_resubmitted_with_new_details() {
		$event = $this->make_event( '20990101', false, '50' );
		$data  = $this->visitor( array( 'email' => 'again@example.com' ) );

		$first  = Agarwal_Event_Registrations::register( $event, $data );
		$second = Agarwal_Event_Registrations::register( $event, array_merge( $data, array( 'guests' => array( $this->guest() ) ) ) );

		$this->assertSame( $first, $second, 'Same pending row is reused' );
		$this->assertEquals( 100, Agarwal_Event_Registrations::get( $second )->amount );
		$this->assertCount( 2, Agarwal_Event_Registrations::get_attendees( $second ) );
	}

	public function test_webhook_event_confirms_a_pending_registration() {
		$event = $this->make_event( '20990101', false, '50' );
		$id    = Agarwal_Event_Registrations::register( $event, $this->visitor() );

		$payload = json_decode( wp_json_encode( array(
			'type' => 'checkout.session.completed',
			'data' => array( 'object' => array(
				'id'             => 'cs_test_wh',
				'payment_status' => 'paid',
				'payment_intent' => 'pi_wh',
				'metadata'       => array( 'type' => 'event_registration', 'registration_id' => (string) $id ),
			) ),
		) ) );

		$this->assertTrue( Agarwal_Event_Payments::handle_webhook_event( false, $payload ) );
		$this->assertSame( Agarwal_Event_Registrations::STATUS_REGISTERED, Agarwal_Event_Registrations::get( $id )->status );
	}

	public function test_webhook_ignores_membership_checkouts() {
		$payload = json_decode( wp_json_encode( array(
			'type' => 'checkout.session.completed',
			'data' => array( 'object' => array( 'id' => 'cs_x', 'subscription' => 'sub_1', 'metadata' => array( 'user_id' => '5', 'plan_id' => 'individual_annual' ) ) ),
		) ) );

		$this->assertFalse( Agarwal_Event_Payments::handle_webhook_event( false, $payload ), 'Left for membership sync to handle' );
	}

	public function test_paid_registration_cannot_be_self_cancelled() {
		$event = $this->make_event( '20990101', false, '50' );
		$user  = $this->make_user( 'paid_member' );
		$id    = Agarwal_Event_Registrations::register( $event, $this->member_data( $user ) );
		Agarwal_Event_Registrations::mark_paid( $id, 'cs_t', 'pi_t' );

		$result = Agarwal_Event_Registrations::cancel( $id, $user );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'paid_cancel', $result->get_error_code() );
	}

	// ------------------------------------------------------------- cancel

	public function test_owner_can_cancel_a_free_registration_and_then_register_again() {
		$event = $this->make_event( '20990101' );
		$user  = $this->make_user( 'paid_member' );
		$data  = $this->member_data( $user );

		$id = Agarwal_Event_Registrations::register( $event, $data );
		$this->assertTrue( Agarwal_Event_Registrations::cancel( $id, $user ) );
		$this->assertNull( Agarwal_Event_Registrations::find_for_user( $event, $user ) );
		$this->assertSame( 0, Agarwal_Event_Registrations::headcount( $event ) );

		$this->assertIsInt( Agarwal_Event_Registrations::register( $event, $data ), 'A cancelled slot can be taken again' );
	}

	public function test_someone_else_cannot_cancel() {
		$event = $this->make_event( '20990101' );
		$owner = $this->make_user( 'paid_member' );
		$id    = Agarwal_Event_Registrations::register( $event, $this->member_data( $owner ) );

		$this->assertInstanceOf( WP_Error::class, Agarwal_Event_Registrations::cancel( $id, $this->make_user( 'paid_member' ) ) );
	}
}
