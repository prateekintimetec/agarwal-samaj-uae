<?php

use PHPUnit\Framework\TestCase;

/**
 * The Directory eligibility gate (manual-testing fixes batch 2, item #8):
 * the directory is a paid-membership benefit, not something any logged-in
 * user can browse. Logged out gets a login prompt; a non-paid logged-in
 * member gets a plain "paid members only" message (never the listing, and
 * never an error); a paid member — primary or a linked family member, both
 * of whom carry the `paid_member` role via Agarwal_Membership_Sync's
 * fan-out, whether or not they have a membership row of their own — gets
 * the real listing.
 */
final class DirectoryShortcodesTest extends TestCase {

	private array $user_ids = array();
	private array $unit_ids = array();
	private bool $set_http_host = false;

	protected function setUp(): void {
		parent::setUp();
		// The logged-out branch renders wp_login_form(), which reads
		// $_SERVER['HTTP_HOST'] — unset in this CLI bootstrap (no real HTTP
		// request), unlike every other test in this suite that never
		// exercises that code path.
		if ( ! isset( $_SERVER['HTTP_HOST'] ) ) {
			$_SERVER['HTTP_HOST'] = (string) wp_parse_url( home_url(), PHP_URL_HOST );
			$this->set_http_host  = true;
		}
	}

	protected function tearDown(): void {
		if ( $this->set_http_host ) {
			unset( $_SERVER['HTTP_HOST'] );
			$this->set_http_host = false;
		}

		global $wpdb;
		foreach ( $this->unit_ids as $id ) {
			$wpdb->delete( Agarwal_Family::table_members(), array( 'family_unit_id' => $id ) );
			$wpdb->delete( Agarwal_Family::table_units(), array( 'id' => $id ) );
		}
		$this->unit_ids = array();
		foreach ( $this->user_ids as $uid ) {
			$wpdb->delete( $wpdb->prefix . 'agarwal_memberships', array( 'user_id' => $uid ) );
			wp_delete_user( $uid );
		}
		$this->user_ids = array();
		$wpdb->query( "DELETE FROM {$wpdb->prefix}agarwal_audit_log" );
		unset( $_GET[ Agarwal_Directory::QV_MEMBER ] );
		wp_set_current_user( 0 );
		parent::tearDown();
	}

	private function make_user( string $role = 'non_paid_member' ): int {
		$id = wp_insert_user(
			array(
				'user_login' => 'agarwal_dirsc_' . wp_generate_password( 8, false ),
				'user_email' => 'dirsc-' . wp_generate_password( 6, false ) . '@example.com',
				'user_pass'  => wp_generate_password(),
				'role'       => $role,
			)
		);
		$this->user_ids[] = $id;
		return $id;
	}

	public function test_logged_out_visitor_gets_a_login_prompt_not_the_listing() {
		wp_set_current_user( 0 );

		$out = Agarwal_Directory_Shortcodes::render();

		$this->assertStringContainsString( 'agarwal-embedded-login', $out );
		$this->assertStringNotContainsString( 'agarwal-directory__grid', $out );
		$this->assertStringNotContainsString( 'Member Directory', $out );
	}

	public function test_non_paid_member_gets_a_plain_message_not_the_listing() {
		$user_id = $this->make_user( 'non_paid_member' );
		wp_set_current_user( $user_id );

		$out = Agarwal_Directory_Shortcodes::render();

		$this->assertStringContainsString( 'available to paid members', $out );
		$this->assertStringNotContainsString( 'agarwal-directory__filters', $out );
		$this->assertStringNotContainsString( 'agarwal-embedded-login', $out, 'already logged in — no login form' );
	}

	public function test_non_paid_member_notice_links_to_the_membership_page() {
		$user_id = $this->make_user( 'non_paid_member' );
		wp_set_current_user( $user_id );

		$out = Agarwal_Directory_Shortcodes::render();

		$this->assertStringContainsString( home_url( '/membership/' ), $out );
	}

	public function test_paid_primary_gets_the_real_listing() {
		$user_id = $this->make_user( 'paid_member' );
		wp_set_current_user( $user_id );

		$out = Agarwal_Directory_Shortcodes::render();

		$this->assertStringContainsString( 'Member Directory', $out );
		$this->assertStringContainsString( 'agarwal-directory__filters', $out );
		$this->assertStringNotContainsString( 'available to paid members', $out );
	}

	public function test_paid_role_with_no_membership_row_of_its_own_gets_the_listing_like_a_fanned_out_family_member() {
		// A non-primary family member never has a wp_agarwal_memberships row
		// (family access is role-only) — this user has the paid_member role
		// but, deliberately, no membership row, to prove the gate is
		// role-based and doesn't require an owned row.
		$user_id = $this->make_user( 'paid_member' );
		wp_set_current_user( $user_id );

		$out = Agarwal_Directory_Shortcodes::render();

		$this->assertStringContainsString( 'Member Directory', $out );
	}

	public function test_administrator_is_not_blocked_by_the_gate() {
		$user_id = $this->make_user( 'administrator' );
		wp_set_current_user( $user_id );

		$out = Agarwal_Directory_Shortcodes::render();

		$this->assertStringContainsString( 'Member Directory', $out );
	}

	// -- single-profile view: dependent reachability + incomplete placeholder (family-member-profiles) --

	private function make_family_via_admin_post( string $relation ): array {
		$primary = $this->make_user( 'paid_member' );
		$unit_id = Agarwal_Family::create_unit( $primary );
		$this->unit_ids[] = $unit_id;
		$dependent = $this->make_user( 'paid_member' );
		Agarwal_Family::add_member( $unit_id, $dependent, $relation );

		global $wpdb;
		$wpdb->insert(
			$wpdb->prefix . 'agarwal_memberships',
			array(
				'user_id'                => $primary,
				'plan'                   => 'family_annual',
				'status'                 => 'active',
				'stripe_subscription_id' => 'sub_dirsc_' . wp_generate_password( 8, false ),
				'start_date'             => '2026-01-01',
				'end_date'               => '2027-01-01',
				'auto_renew'             => 1,
				'created_at'             => current_time( 'mysql' ),
			),
			array( '%d', '%s', '%s', '%s', '%s', '%s', '%d', '%s' )
		);
		return array( $primary, $dependent );
	}

	public function test_a_dependents_own_profile_is_reachable_by_a_paid_viewer() {
		list( $primary, $dependent ) = $this->make_family_via_admin_post( 'son' );
		$viewer = $this->make_user( 'paid_member' );
		wp_set_current_user( $viewer );
		$_GET[ Agarwal_Directory::QV_MEMBER ] = $dependent;

		$out = Agarwal_Directory_Shortcodes::render();

		$this->assertStringNotContainsString( 'not listed in the directory', $out );
	}

	public function test_a_dependents_incomplete_profile_shows_a_placeholder_not_a_blank_page() {
		list( $primary, $dependent ) = $this->make_family_via_admin_post( 'daughter' );
		$viewer = $this->make_user( 'paid_member' );
		wp_set_current_user( $viewer );
		$_GET[ Agarwal_Directory::QV_MEMBER ] = $dependent;

		$out = Agarwal_Directory_Shortcodes::render();

		$this->assertStringContainsString( "hasn&#039;t added their profile information yet", $out );
	}

	public function test_family_section_names_link_to_the_dependents_own_profile() {
		list( $primary, $dependent ) = $this->make_family_via_admin_post( 'wife' );
		wp_set_current_user( $primary );
		$_GET[ Agarwal_Directory::QV_MEMBER ] = $primary;

		$out = Agarwal_Directory_Shortcodes::render();

		$this->assertStringContainsString( Agarwal_Directory::QV_MEMBER . '=' . $dependent, $out, 'the dependent\'s name in the Family section links to their own ?member=<id> profile' );
	}
}
