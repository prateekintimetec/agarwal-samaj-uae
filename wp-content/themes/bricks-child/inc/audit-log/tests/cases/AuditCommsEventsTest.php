<?php

use PHPUnit\Framework\TestCase;

/**
 * Email & media event listener (audit-log-expansion). The `wp_mail` hook is
 * a FILTER — these tests confirm it always returns $args unchanged, that a
 * subject matching a known OTP marker is never logged, and that the
 * `agarwal_audit_skip_email` filter can suppress logging independently of
 * the subject text.
 */
final class AuditCommsEventsTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Agarwal_Audit_Comms_Events::init();
	}

	protected function tearDown(): void {
		global $wpdb;

		remove_filter( 'wp_mail', array( 'Agarwal_Audit_Comms_Events', 'on_wp_mail' ), 10 );
		remove_action( 'add_attachment', array( 'Agarwal_Audit_Comms_Events', 'on_add_attachment' ), 10 );
		remove_action( 'delete_attachment', array( 'Agarwal_Audit_Comms_Events', 'on_delete_attachment' ), 10 );
		remove_all_filters( 'agarwal_audit_skip_email' );

		$wpdb->query( "DELETE FROM {$wpdb->prefix}agarwal_audit_log WHERE module IN ('email','media')" );
		parent::tearDown();
	}

	private function email_row_count(): int {
		global $wpdb;
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}agarwal_audit_log WHERE module = 'email'" );
	}

	private function latest_email_row(): ?array {
		global $wpdb;
		return $wpdb->get_row( "SELECT * FROM {$wpdb->prefix}agarwal_audit_log WHERE module = 'email' ORDER BY id DESC LIMIT 1", ARRAY_A );
	}

	public function test_a_normal_email_is_logged_and_args_are_returned_unchanged() {
		$args = array(
			'to'          => 'member@example.test',
			'subject'     => 'We received your membership request',
			'message'     => 'Body text',
			'headers'     => '',
			'attachments' => array(),
			'embeds'      => array(),
		);

		$returned = apply_filters( 'wp_mail', $args );

		$this->assertSame( $args, $returned, 'wp_mail is a filter — the payload must pass through unchanged' );
		$this->assertSame( 1, $this->email_row_count() );

		$row  = $this->latest_email_row();
		$meta = json_decode( $row['meta_json'], true );
		$this->assertSame( array( 'member@example.test' ), $meta['recipients'] );
		$this->assertSame( 'We received your membership request', $meta['subject'] );
	}

	public function test_an_otp_style_subject_is_never_logged() {
		$args = array(
			'to'      => 'member@example.test',
			'subject' => 'Your verification code is 123456',
			'message' => '123456',
		);

		apply_filters( 'wp_mail', $args );

		$this->assertSame( 0, $this->email_row_count() );
	}

	public function test_the_skip_filter_suppresses_logging_regardless_of_subject() {
		add_filter( 'agarwal_audit_skip_email', '__return_true' );

		apply_filters(
			'wp_mail',
			array( 'to' => 'member@example.test', 'subject' => 'A perfectly ordinary subject', 'message' => 'x' )
		);

		$this->assertSame( 0, $this->email_row_count() );
	}

	public function test_multiple_recipients_are_recorded_as_a_list() {
		$args = array(
			'to'      => array( 'a@example.test', 'b@example.test' ),
			'subject' => 'Bulk notice',
			'message' => 'x',
		);

		apply_filters( 'wp_mail', $args );

		$row  = $this->latest_email_row();
		$meta = json_decode( $row['meta_json'], true );
		$this->assertSame( array( 'a@example.test', 'b@example.test' ), $meta['recipients'] );
	}

	public function test_system_or_cron_sender_is_attributed_when_no_user_is_logged_in() {
		wp_set_current_user( 0 );

		apply_filters(
			'wp_mail',
			array( 'to' => 'member@example.test', 'subject' => 'System notice', 'message' => 'x' )
		);

		$row = $this->latest_email_row();
		$this->assertSame( 0, (int) $row['actor_user_id'] );
	}
}
