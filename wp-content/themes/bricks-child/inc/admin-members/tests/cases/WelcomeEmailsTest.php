<?php

use PHPUnit\Framework\TestCase;

/**
 * Welcome / set-password emails for imported members: primaries only, queued
 * and sent in batches, never sent twice unless asked.
 */
final class WelcomeEmailsTest extends TestCase {

	/** @var array[] */
	private array $mails = array();
	private bool $mail_ok = true;
	private ?string $orig_pagenow = null;

	protected function setUp(): void {
		parent::setUp();
		$this->orig_pagenow = $GLOBALS['pagenow'] ?? null;
		$GLOBALS['pagenow'] = 'admin-post.php';
		$this->cleanup();

		add_filter( 'pre_wp_mail', array( $this, 'capture_mail' ), 10, 2 );

		// Two households: T-1 (primary + wife with email + son without), T-2 (solo).
		$csv = implode( "\n", array(
			'Household ID,Relation,First Name,Last Name,Email',
			'T-1,Self,Rajesh,Agarwal,rajesh@import-test.example',
			'T-1,Wife,Sunita,Agarwal,sunita@import-test.example',
			'T-1,Son,Aryan,Agarwal,',
			'T-2,Self,Mohit,Garg,mohit@import-test.example',
			'T-3,Self,Neha,Bansal,neha@import-test.example',
		) ) . "\n";
		$token = Agarwal_Member_Import::create_job( $csv, 1 );
		Agarwal_Member_Import::run_batch( $token, 60 );
		Agarwal_Member_Import::delete_job( $token );
	}

	protected function tearDown(): void {
		remove_filter( 'pre_wp_mail', array( $this, 'capture_mail' ), 10 );
		wp_clear_scheduled_hook( Agarwal_Welcome_Emails::CRON_HOOK );
		$this->cleanup();
		$GLOBALS['pagenow'] = $this->orig_pagenow;
		parent::tearDown();
	}

	public function capture_mail( $short_circuit, $atts ) {
		$this->mails[] = $atts;
		return $this->mail_ok;
	}

	private function cleanup(): void {
		global $wpdb;
		$ids = array_map( 'intval', $wpdb->get_col( "SELECT ID FROM {$wpdb->users} WHERE user_email LIKE '%@import-test.example'" ) );
		$ids = array_unique( array_merge( $ids, array_map( 'intval', $wpdb->get_col( "SELECT user_id FROM {$wpdb->usermeta} WHERE meta_key = '" . Agarwal_Member_Import::META_HOUSEHOLD . "' AND meta_value LIKE 'T-%'" ) ) ) );
		foreach ( $ids as $id ) {
			$unit = Agarwal_Family::get_unit_for_user( $id );
			if ( $unit ) {
				$wpdb->delete( Agarwal_Family::table_members(), array( 'family_unit_id' => (int) $unit->id ) );
				$wpdb->delete( Agarwal_Family::table_units(), array( 'id' => (int) $unit->id ) );
			}
			$wpdb->delete( Agarwal_Membership::table(), array( 'user_id' => $id ) );
			$wpdb->delete( $wpdb->prefix . 'agarwal_audit_log', array( 'object_type' => 'user', 'object_id' => $id ) );
			wp_delete_user( $id );
		}
	}

	private function id( string $email ): int {
		return (int) get_user_by( 'email', $email )->ID;
	}

	private function all_ids(): array {
		global $wpdb;
		return array_map( 'intval', $wpdb->get_col( "SELECT user_id FROM {$wpdb->usermeta} WHERE meta_key = '" . Agarwal_Member_Import::META_HOUSEHOLD . "' AND meta_value LIKE 'T-%'" ) );
	}

	public function test_only_primaries_are_queued_and_skips_are_counted(): void {
		$r = Agarwal_Welcome_Emails::enqueue( $this->all_ids() );

		$this->assertSame( 3, $r['queued'], 'Rajesh, Mohit, Neha' );
		$this->assertSame( 2, $r['dependent'], 'Sunita and Aryan' );
		$this->assertSame( 'queued', Agarwal_Welcome_Emails::status_of( $this->id( 'rajesh@import-test.example' ) ) );
		$this->assertSame( '', Agarwal_Welcome_Emails::status_of( $this->id( 'sunita@import-test.example' ) ) );
	}

	public function test_a_deactivated_member_and_a_non_member_are_skipped(): void {
		$deact = $this->id( 'neha@import-test.example' );
		update_user_meta( $deact, Agarwal_Member_Status::META_KEY, Agarwal_Member_Status::STATUS_DEACTIVATED );
		$admin = wp_insert_user( array( 'user_login' => 'wel_ad_' . wp_generate_password( 6, false ), 'user_email' => 'ad@import-test.example', 'user_pass' => wp_generate_password(), 'role' => 'administrator' ) );

		$r = Agarwal_Welcome_Emails::enqueue( array( $deact, $admin ) );

		$this->assertSame( 0, $r['queued'] );
		$this->assertSame( 1, $r['deactivated'] );
		$this->assertSame( 1, $r['not_member'] );
		$this->assertNotContains( $deact, Agarwal_Welcome_Emails::unsent_eligible_ids() );
	}

	public function test_sending_goes_in_batches_and_each_email_carries_a_working_link(): void {
		Agarwal_Welcome_Emails::enqueue( $this->all_ids() );

		$first = Agarwal_Welcome_Emails::send_batch( 2 );
		$this->assertSame( 2, $first['sent'] );
		$this->assertSame( 1, $first['remaining'], 'the third waits for the next batch' );
		$this->assertCount( 2, $this->mails );

		$second = Agarwal_Welcome_Emails::send_batch( 2 );
		$this->assertSame( 1, $second['sent'] );
		$this->assertSame( 0, $second['remaining'] );
		$this->assertFalse( wp_next_scheduled( Agarwal_Welcome_Emails::CRON_HOOK ), 'cron stops once the queue is empty' );

		$mail = null;
		foreach ( $this->mails as $m ) {
			if ( 'rajesh@import-test.example' === ( is_array( $m['to'] ) ? $m['to'][0] : $m['to'] ) ) {
				$mail = $m;
			}
		}
		$this->assertNotNull( $mail );
		$this->assertSame( 'Your Agarwal Samaj, UAE account has been created', $mail['subject'] );
		$this->assertStringContainsString( 'Dear Rajesh,', $mail['message'] );
		$this->assertStringContainsString( 'Your account has been created on', $mail['message'] );
		$this->assertStringContainsString( 'create a new password', $mail['message'] );

		preg_match( '~https?://\S+action=rp&key=([^&\s]+)&login=([^\s]+)~', $mail['message'], $m );
		$this->assertNotEmpty( $m, 'set-password link is in the email' );
		$user = check_password_reset_key( $m[1], urldecode( $m[2] ) );
		$this->assertInstanceOf( WP_User::class, $user );
		$this->assertSame( $this->id( 'rajesh@import-test.example' ), $user->ID );

		$recipients = array_map( static fn( $x ) => is_array( $x['to'] ) ? $x['to'][0] : $x['to'], $this->mails );
		$this->assertNotContains( 'sunita@import-test.example', $recipients, 'family members are never emailed' );
	}

	public function test_nobody_is_emailed_twice_unless_resend_is_chosen(): void {
		$ids = $this->all_ids();
		Agarwal_Welcome_Emails::enqueue( $ids );
		Agarwal_Welcome_Emails::send_batch( 50 );
		$this->assertCount( 3, $this->mails );

		$again = Agarwal_Welcome_Emails::enqueue( $ids );
		$this->assertSame( 0, $again['queued'] );
		$this->assertSame( 3, $again['already_sent'] );
		$this->assertSame( array(), Agarwal_Welcome_Emails::unsent_eligible_ids() );

		$resend = Agarwal_Welcome_Emails::enqueue( array( $this->id( 'mohit@import-test.example' ) ), true );
		$this->assertSame( 1, $resend['queued'] );
		Agarwal_Welcome_Emails::send_batch( 50 );
		$this->assertCount( 4, $this->mails );
	}

	public function test_a_failing_mail_is_retried_then_marked_failed(): void {
		$id = $this->id( 'mohit@import-test.example' );
		$this->mail_ok = false;
		Agarwal_Welcome_Emails::enqueue( array( $id ) );

		Agarwal_Welcome_Emails::send_batch( 5 );
		Agarwal_Welcome_Emails::send_batch( 5 );
		$this->assertSame( 'queued', Agarwal_Welcome_Emails::status_of( $id ), 'still retrying' );
		Agarwal_Welcome_Emails::send_batch( 5 );
		$this->assertSame( 'failed', Agarwal_Welcome_Emails::status_of( $id ) );
		$this->assertContains( $id, Agarwal_Welcome_Emails::unsent_eligible_ids(), 'a failed one can be queued again' );
	}

	public function test_cancel_empties_the_queue_but_keeps_sent_history(): void {
		$ids = $this->all_ids();
		Agarwal_Welcome_Emails::enqueue( array( $this->id( 'rajesh@import-test.example' ) ) );
		Agarwal_Welcome_Emails::send_batch( 5 );
		Agarwal_Welcome_Emails::enqueue( $ids );

		$this->assertSame( 2, Agarwal_Welcome_Emails::cancel_queued() );
		$this->assertSame( 'sent', Agarwal_Welcome_Emails::status_of( $this->id( 'rajesh@import-test.example' ) ) );
		$this->assertSame( 0, Agarwal_Welcome_Emails::count( 'queued' ) );
	}

	public function test_screen_pieces_render_without_errors(): void {
		require_once ABSPATH . 'wp-admin/includes/template.php';
		$_SERVER['HTTP_HOST'] = $_SERVER['HTTP_HOST'] ?? 'agarwal-samaj-uae.local';
		set_current_screen( 'toplevel_page_agarwal-members' );
		wp_set_current_user( 1 );
		Agarwal_Welcome_Emails::enqueue( $this->all_ids() );

		ob_start();
		Agarwal_Welcome_Emails_Admin::render_panel();
		$panel = ob_get_clean();
		$this->assertStringContainsString( 'Send next batch now', $panel );

		$this->assertStringContainsString( 'Queued', Agarwal_Welcome_Emails_Admin::column_text( $this->id( 'rajesh@import-test.example' ) ) );
		$this->assertSame( '&#8212;', Agarwal_Welcome_Emails_Admin::column_text( $this->id( 'sunita@import-test.example' ) ) );

		$table = new Agarwal_Members_List_Table();
		$table->prepare_items();
		ob_start();
		$table->display();
		$html = ob_get_clean();
		$this->assertStringContainsString( 'Send welcome email (set password)', $html );
		$this->assertStringContainsString( 'name="member[]"', $html );
	}
}
