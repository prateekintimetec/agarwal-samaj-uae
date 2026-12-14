<?php

use PHPUnit\Framework\TestCase;

/**
 * Covers every row of the Agarwal_Membership_CTA state matrix (also written
 * out in session-logs/onboarding-payment.md). The header "Join Community"
 * button and, later, Module D / the Module H polish pass rely on this
 * resolution being correct.
 */
final class MembershipCtaTest extends TestCase {

	private array $user_ids       = array();
	private array $membership_ids = array();
	private array $unit_ids       = array();

	protected function tearDown(): void {
		global $wpdb;
		foreach ( $this->membership_ids as $id ) {
			$wpdb->delete( $wpdb->prefix . 'agarwal_memberships', array( 'id' => $id ) );
		}
		foreach ( $this->unit_ids as $id ) {
			$wpdb->delete( $wpdb->prefix . 'agarwal_family_members', array( 'family_unit_id' => $id ) );
			$wpdb->delete( $wpdb->prefix . 'agarwal_family_units', array( 'id' => $id ) );
		}
		foreach ( $this->user_ids as $uid ) {
			wp_delete_user( $uid );
		}
		$this->user_ids       = array();
		$this->membership_ids = array();
		$this->unit_ids       = array();
		$wpdb->query( "DELETE FROM {$wpdb->prefix}agarwal_audit_log" );
		parent::tearDown();
	}

	private function make_user( $role = 'non_paid_member' ) {
		$id = wp_insert_user(
			array(
				'user_login' => 'agarwal_cta_test_' . wp_generate_password( 8, false ),
				'user_email' => 'cta-' . wp_generate_password( 6, false ) . '@example.com',
				'user_pass'  => wp_generate_password(),
				'role'       => $role,
			)
		);
		$this->user_ids[] = $id;
		return $id;
	}

	private function give_active_membership( $user_id ) {
		global $wpdb;
		$wpdb->insert(
			$wpdb->prefix . 'agarwal_memberships',
			array(
				'user_id'                => $user_id,
				'plan'                   => 'individual_annual',
				'status'                 => 'active',
				'stripe_subscription_id' => 'sub_' . wp_generate_password( 10, false ),
				'start_date'             => current_time( 'Y-m-d' ),
				'auto_renew'             => 1,
				'created_at'             => current_time( 'mysql' ),
			)
		);
		$this->membership_ids[] = (int) $wpdb->insert_id;
	}

	public function test_logged_out_visitor_gets_request_membership() {
		$cta = Agarwal_Membership_CTA::resolve( 0 );
		$this->assertSame( 'Become a Member', $cta['label'] );
		$this->assertSame( Agarwal_Membership_CTA::request_url(), $cta['url'] );
		$this->assertStringContainsString( '/request-membership/', $cta['url'] );
	}

	public function test_mid_onboarding_member_gets_complete_your_registration() {
		$user_id = $this->make_user();
		Agarwal_Onboarding_State::set_step( $user_id, Agarwal_Onboarding_State::STEP_FAMILY );

		$cta = Agarwal_Membership_CTA::resolve( $user_id );
		$this->assertSame( 'Continue Registration', $cta['label'] );
		$this->assertSame( Agarwal_Membership_CTA::register_url(), $cta['url'] );
	}

	public function test_onboarding_complete_but_no_membership_gets_select_a_plan() {
		$user_id = $this->make_user();
		Agarwal_Onboarding_State::set_step( $user_id, Agarwal_Onboarding_State::STEP_COMPLETE );

		$cta = Agarwal_Membership_CTA::resolve( $user_id );
		$this->assertSame( 'Select a Plan', $cta['label'] );
		$this->assertStringContainsString( '/complete-your-registration/', $cta['url'] );
	}

	public function test_active_member_gets_account_placeholder() {
		$user_id = $this->make_user( 'paid_member' );
		Agarwal_Onboarding_State::set_step( $user_id, Agarwal_Onboarding_State::STEP_COMPLETE );
		$this->give_active_membership( $user_id );

		$cta = Agarwal_Membership_CTA::resolve( $user_id );
		$this->assertSame( 'Membership', $cta['label'] );
		// Module D is wired now: it hooks the `agarwal_member_account_url`
		// filter (the seam left here) and points it at the dashboard page
		// (/membership/ — renamed from /my-account/ in the manual-test-fixes pass).
		$this->assertSame( home_url( '/membership/' ), $cta['url'] );
	}

	public function test_non_primary_family_member_gets_view_family_status() {
		$primary_id = $this->make_user();
		$spouse_id  = $this->make_user();

		$unit_id = Agarwal_Family::create_unit( $primary_id );
		$this->assertIsInt( $unit_id );
		$this->unit_ids[] = $unit_id;
		Agarwal_Family::add_member( $unit_id, $spouse_id, Agarwal_Family::RELATION_WIFE );

		// Even though the spouse's own step meta still says 'info', they must
		// NOT be told to "Continue Registration".
		$cta = Agarwal_Membership_CTA::resolve( $spouse_id );
		$this->assertSame( 'View Family Status', $cta['label'] );
		$this->assertStringContainsString( '/complete-your-registration/', $cta['url'] );

		// The primary of the same unit still gets the normal onboarding CTA.
		$primary_cta = Agarwal_Membership_CTA::resolve( $primary_id );
		$this->assertSame( 'Continue Registration', $primary_cta['label'] );
	}
}
