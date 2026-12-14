<?php

use PHPUnit\Framework\TestCase;

/** The confirmation email's content (built, not sent). Cleanup is scoped to this test's rows. */
final class EventEmailsTest extends TestCase {

	private int $event_id = 0;
	private array $user_ids = array();

	protected function setUp(): void {
		parent::setUp();
		$this->event_id = wp_insert_post( array( 'post_type' => 'event', 'post_status' => 'publish', 'post_title' => 'Diwali Mela' ) );
		update_post_meta( $this->event_id, 'event_date', '20990101' );
		update_post_meta( $this->event_id, 'start_time', '18:00:00' );
		update_post_meta( $this->event_id, 'end_time', '22:00:00' );
		update_post_meta( $this->event_id, 'location_name', 'Community Hall' );
		update_post_meta( $this->event_id, 'address', 'Al Nahda, Dubai' );
	}

	protected function tearDown(): void {
		global $wpdb;
		foreach ( $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM ' . Agarwal_Event_Registrations::table() . ' WHERE event_id = %d', $this->event_id ) ) as $rid ) {
			$wpdb->delete( Agarwal_Event_Registrations::attendees_table(), array( 'registration_id' => $rid ) );
			$wpdb->delete( $wpdb->prefix . 'agarwal_audit_log', array( 'object_type' => 'event_registration', 'object_id' => $rid ) );
		}
		$wpdb->delete( Agarwal_Event_Registrations::table(), array( 'event_id' => $this->event_id ) );
		wp_delete_post( $this->event_id, true );
		foreach ( $this->user_ids as $uid ) {
			wp_delete_user( $uid );
		}
		parent::tearDown();
	}

	private function visitor_registration( array $extra = array() ) {
		$id = Agarwal_Event_Registrations::register( $this->event_id, array_merge( array(
			'name'         => 'Asha Gupta',
			'email'        => 'asha-' . wp_generate_password( 5, false ) . '@example.com',
			'phone'        => '0501234567',
			'emirate'      => 'Dubai',
			'gotra'        => agarwal_get_gotras()[0],
			'native_city'  => 'Jaipur',
			'native_state' => agarwal_get_india_states()[0],
			'guests'       => array( array( 'name' => 'Ravi', 'phone' => '0559876543', 'relation' => 'friend', 'age_group' => 'adult' ) ),
		), $extra ) );

		return Agarwal_Event_Registrations::get( $id );
	}

	public function test_reads_like_the_rest_of_the_site_emails() {
		$mail = Agarwal_Event_Emails::build( $this->visitor_registration() );

		$this->assertStringContainsString( 'Diwali Mela', $mail['subject'] );
		$this->assertStringStartsWith( 'Dear Asha,', $mail['body'] );
		$this->assertStringContainsString( 'delighted', $mail['body'] );
		$this->assertStringContainsString( 'Warm regards,', $mail['body'] );
		$this->assertStringEndsWith( 'Agarwal Samaj, UAE', $mail['body'] );
		$this->assertStringContainsString( Agarwal_Request_Emails::CONTACT_EMAIL, $mail['body'] );
	}

	public function test_includes_event_details_and_who_is_coming() {
		$body = Agarwal_Event_Emails::build( $this->visitor_registration() )['body'];

		$this->assertStringContainsString( 'Time: 6:00 PM – 10:00 PM', $body );
		$this->assertStringContainsString( 'Venue: Community Hall, Al Nahda, Dubai', $body );
		$this->assertStringContainsString( ' - Asha Gupta', $body );
		$this->assertStringContainsString( ' - Ravi (guest, Friend, Adult)', $body );
	}

	public function test_non_member_is_invited_to_join_and_member_is_thanked() {
		$visitor = Agarwal_Event_Emails::build( $this->visitor_registration() )['body'];
		$this->assertStringContainsString( Agarwal_Membership_CTA::request_url(), $visitor );

		$user_id            = wp_insert_user( array( 'user_login' => 'evt_mail_' . wp_generate_password( 6, false ), 'user_email' => 'm-' . wp_generate_password( 5, false ) . '@example.com', 'user_pass' => wp_generate_password(), 'role' => 'paid_member', 'first_name' => 'Meera', 'last_name' => 'Garg' ) );
		$this->user_ids[]   = $user_id;
		$member_registration = Agarwal_Event_Registrations::get( Agarwal_Event_Registrations::register( $this->event_id, array( 'user_id' => $user_id, 'name' => 'Meera Garg', 'email' => 'meera-' . wp_generate_password( 5, false ) . '@example.com', 'phone' => '0501112222' ) ) );
		$member = Agarwal_Event_Emails::build( $member_registration )['body'];

		$this->assertStringStartsWith( 'Dear Meera,', $member );
		$this->assertStringContainsString( 'valued part of our community', $member );
		$this->assertStringNotContainsString( Agarwal_Membership_CTA::request_url(), $member );
	}

	public function test_paid_registration_says_thank_you_for_the_payment() {
		update_post_meta( $this->event_id, 'event_cost', '50' );
		$registration = $this->visitor_registration();
		Agarwal_Event_Registrations::mark_paid( $registration->id, 'cs_t', 'pi_t' );

		$body = Agarwal_Event_Emails::build( Agarwal_Event_Registrations::get( $registration->id ) )['body'];

		$this->assertStringContainsString( 'We have received your payment of AED 100', $body );
	}

	public function test_free_registration_does_not_mention_payment() {
		$body = Agarwal_Event_Emails::build( $this->visitor_registration() )['body'];

		$this->assertStringNotContainsString( 'payment', $body );
	}
}
