<?php

use PHPUnit\Framework\TestCase;

/**
 * The rewritten organisation-voice emails (manual-testing fixes batch 2,
 * items #1/#2): the rejection email's sign-off is a real newline (no
 * literal `\n`), and WP core's "set your password" email is rewritten in
 * place via the `wp_new_user_notification_email` filter while preserving
 * WP's own reset-key link exactly.
 */
final class RequestEmailsTest extends TestCase {

	private ?array $captured = null;
	private array $user_ids = array();
	private array $unit_ids = array();

	protected function setUp(): void {
		parent::setUp();
		$this->captured = null;
		add_filter( 'pre_wp_mail', array( $this, 'capture_mail' ), 10, 2 );
	}

	protected function tearDown(): void {
		remove_filter( 'pre_wp_mail', array( $this, 'capture_mail' ) );
		global $wpdb;
		foreach ( $this->unit_ids as $id ) {
			$wpdb->delete( Agarwal_Family::table_members(), array( 'family_unit_id' => $id ) );
			$wpdb->delete( Agarwal_Family::table_units(), array( 'id' => $id ) );
		}
		foreach ( $this->user_ids as $uid ) {
			wp_delete_user( $uid );
		}
		$this->user_ids = array();
		$this->unit_ids = array();
		parent::tearDown();
	}

	private function make_user( string $first_name, string $last_name ): int {
		$id = wp_insert_user(
			array(
				'user_login'   => 'agarwal_remail_' . wp_generate_password( 8, false ),
				'user_email'   => strtolower( $first_name ) . '-' . wp_generate_password( 6, false ) . '@example.com',
				'user_pass'    => wp_generate_password(),
				'first_name'   => $first_name,
				'last_name'    => $last_name,
				'display_name' => $first_name . ' ' . $last_name,
				'role'         => 'non_paid_member',
			)
		);
		$this->user_ids[] = $id;
		return $id;
	}

	public function capture_mail( $return, $atts ) {
		$this->captured = $atts;
		return true;
	}

	// -- confirmation ---------------------------------------------------

	public function test_confirmation_email_reads_as_an_organisation_message() {
		Agarwal_Request_Emails::send_confirmation( 1, 'Rohit', 'Bansal', 'rohit@example.com' );

		$this->assertNotNull( $this->captured );
		$this->assertSame( 'rohit@example.com', $this->captured['to'] );
		$this->assertSame( "We've received your membership request", $this->captured['subject'] );
		$this->assertStringContainsString( 'Dear Rohit,', $this->captured['message'] );
		$this->assertStringContainsString( 'uaeagarwalsamaj@gmail.com', $this->captured['message'] );
		$this->assertStringContainsString( "Warm regards,\nAgarwal Samaj, UAE", $this->captured['message'] );
	}

	// -- rejection --------------------------------------------------------

	public function test_rejection_email_has_a_real_newline_not_a_literal_backslash_n() {
		$request = (object) array(
			'first_name' => 'Priya',
			'email'      => 'priya@example.com',
		);

		Agarwal_Request_Emails::send_rejection( 1, $request, '' );

		$this->assertNotNull( $this->captured );
		$message = $this->captured['message'];

		$this->assertStringNotContainsString( '\\n', $message, 'the sign-off must be a real newline, not a literal backslash-n' );
		$this->assertStringContainsString( "Warm regards,\nAgarwal Samaj, UAE", $message );
		$this->assertStringContainsString( 'Dear Priya,', $message );
	}

	public function test_rejection_email_includes_admin_remark_when_given() {
		$request = (object) array(
			'first_name' => 'Priya',
			'email'      => 'priya@example.com',
		);

		Agarwal_Request_Emails::send_rejection( 1, $request, 'Please reapply once your details are complete.' );

		$this->assertStringContainsString( 'Please reapply once your details are complete.', $this->captured['message'] );
	}

	public function test_rejection_email_omits_remark_paragraph_when_none_given() {
		$request = (object) array(
			'first_name' => 'Priya',
			'email'      => 'priya@example.com',
		);

		Agarwal_Request_Emails::send_rejection( 1, $request, '' );

		$this->assertStringContainsString(
			"unable to approve it at this time.\n\nIf you have questions",
			$this->captured['message']
		);
	}

	// -- approval / set-password filter ------------------------------------

	public function test_approval_email_filter_preserves_the_real_reset_link() {
		$user = (object) array(
			'first_name'   => 'Meera',
			'display_name' => 'Meera Shah',
		);

		$original = array(
			'to'      => 'meera@example.com',
			'subject' => '[%s] Login Details',
			'message' => "To set your password, visit the following address:\n\nhttps://agarwal-samaj-uae.local/wp-login.php?login=meera&key=abc123&action=rp\n",
			'headers' => '',
		);

		$rewritten = Agarwal_Request_Emails::filter_approval_email( $original, $user, 'Agarwal Samaj UAE' );

		$this->assertStringContainsString(
			'https://agarwal-samaj-uae.local/wp-login.php?login=meera&key=abc123&action=rp',
			$rewritten['message']
		);
		$this->assertStringContainsString( 'Dear Meera,', $rewritten['message'] );
		$this->assertStringContainsString( 'uaeagarwalsamaj@gmail.com', $rewritten['message'] );
		$this->assertSame( 'Welcome to Agarwal Samaj, UAE — set your password', $rewritten['subject'] );
	}

	public function test_approval_email_falls_back_to_display_name_when_no_first_name() {
		$user = (object) array(
			'first_name'   => '',
			'display_name' => 'M. Shah',
		);

		$original = array(
			'to'      => 'meera@example.com',
			'subject' => '[%s] Login Details',
			'message' => "https://agarwal-samaj-uae.local/wp-login.php?action=rp&key=xyz\n",
			'headers' => '',
		);

		$rewritten = Agarwal_Request_Emails::filter_approval_email( $original, $user, 'Agarwal Samaj UAE' );

		$this->assertStringContainsString( 'Dear M. Shah,', $rewritten['message'] );
	}

	public function test_approval_email_uses_family_member_copy_for_a_non_primary_member() {
		$primary = $this->make_user( 'Rohit', 'Bansal' );
		$unit_id = Agarwal_Family::create_unit( $primary );
		$this->unit_ids[] = $unit_id;

		$member_id = $this->make_user( 'Anita', 'Bansal' );
		Agarwal_Family::add_member( $unit_id, $member_id, 'wife' );

		$member = get_user_by( 'id', $member_id );

		$original = array(
			'to'      => $member->user_email,
			'subject' => '[%s] Login Details',
			'message' => "https://agarwal-samaj-uae.local/wp-login.php?action=rp&key=xyz&login=anita\n",
			'headers' => '',
		);

		$rewritten = Agarwal_Request_Emails::filter_approval_email( $original, $member, 'Agarwal Samaj UAE' );

		$this->assertStringContainsString( 'family membership', $rewritten['subject'] );
		$this->assertStringContainsString( 'Dear Anita,', $rewritten['message'] );
		$this->assertStringContainsString( 'Rohit has added you as a family member', $rewritten['message'] );
		$this->assertStringContainsString(
			'https://agarwal-samaj-uae.local/wp-login.php?action=rp&key=xyz&login=anita',
			$rewritten['message']
		);
		$this->assertStringNotContainsString( 'complete your registration', $rewritten['message'] );
	}

	public function test_approval_email_uses_primary_copy_for_the_family_primary_themselves() {
		$primary = $this->make_user( 'Rohit', 'Bansal' );
		$unit_id = Agarwal_Family::create_unit( $primary );
		$this->unit_ids[] = $unit_id;

		$user = get_user_by( 'id', $primary );

		$original = array(
			'to'      => $user->user_email,
			'subject' => '[%s] Login Details',
			'message' => "https://agarwal-samaj-uae.local/wp-login.php?action=rp&key=xyz&login=rohit\n",
			'headers' => '',
		);

		$rewritten = Agarwal_Request_Emails::filter_approval_email( $original, $user, 'Agarwal Samaj UAE' );

		$this->assertSame( 'Welcome to Agarwal Samaj, UAE — set your password', $rewritten['subject'] );
		$this->assertStringContainsString( 'Your membership account has been approved', $rewritten['message'] );
	}

	public function test_approval_email_left_untouched_if_no_link_found() {
		$user = (object) array(
			'first_name'   => 'Meera',
			'display_name' => 'Meera Shah',
		);

		$original = array(
			'to'      => 'meera@example.com',
			'subject' => 'original subject',
			'message' => 'no link in here',
			'headers' => '',
		);

		$rewritten = Agarwal_Request_Emails::filter_approval_email( $original, $user, 'Agarwal Samaj UAE' );

		$this->assertSame( $original, $rewritten );
	}
}
