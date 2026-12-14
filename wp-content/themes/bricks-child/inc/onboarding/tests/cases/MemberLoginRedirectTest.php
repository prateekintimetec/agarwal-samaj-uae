<?php

use PHPUnit\Framework\TestCase;

/**
 * The `login_redirect` filter that keeps members off /wp-admin/ after they
 * log in. Destination resolution itself is covered by MembershipCtaTest —
 * these tests only check the filter's gating (who it acts on) and that it
 * delegates rather than sending anyone to the dashboard.
 */
final class MemberLoginRedirectTest extends TestCase {

	private array $user_ids       = array();
	private array $membership_ids = array();

	protected function tearDown(): void {
		global $wpdb;
		foreach ( $this->membership_ids as $id ) {
			$wpdb->delete( $wpdb->prefix . 'agarwal_memberships', array( 'id' => $id ) );
		}
		foreach ( $this->user_ids as $uid ) {
			wp_delete_user( $uid );
		}
		$this->user_ids       = array();
		$this->membership_ids = array();
		$wpdb->query( "DELETE FROM {$wpdb->prefix}agarwal_audit_log" );
		parent::tearDown();
	}

	private function make_user( $role = 'non_paid_member' ) {
		$id = wp_insert_user(
			array(
				'user_login' => 'agarwal_lr_test_' . wp_generate_password( 8, false ),
				'user_email' => 'lr-' . wp_generate_password( 6, false ) . '@example.com',
				'user_pass'  => wp_generate_password(),
				'role'       => $role,
			)
		);
		$this->user_ids[] = $id;
		return get_user_by( 'id', $id );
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

	/** Convenience: run the filter the way wp-login.php would for a fresh login. */
	private function redirect_for( $user, $requested = '' ) {
		$default = '' !== $requested ? $requested : admin_url();
		return Agarwal_Member_Login_Redirect::filter_redirect( $default, $requested, $user );
	}

	public function test_member_lands_on_their_cta_destination_not_wp_admin() {
		$user = $this->make_user( 'non_paid_member' );

		$to = $this->redirect_for( $user );

		$this->assertStringNotContainsString( 'wp-admin', $to );
		$this->assertSame( agarwal_membership_cta( $user->ID )['url'], $to );
		$this->assertSame( Agarwal_Membership_CTA::register_url(), $to, 'a brand-new member resumes at /complete-your-registration/' );
	}

	public function test_administrator_is_left_alone() {
		$admin = $this->make_user( 'administrator' );

		$this->assertSame( admin_url(), $this->redirect_for( $admin ) );
		$this->assertSame( 'https://example.test/x', Agarwal_Member_Login_Redirect::filter_redirect( 'https://example.test/x', 'https://example.test/x', $admin ) );
	}

	public function test_user_who_is_admin_and_member_is_left_alone() {
		$user = $this->make_user( 'administrator' );
		$user->add_role( 'paid_member' );

		$this->assertSame( admin_url(), $this->redirect_for( $user ) );
	}

	public function test_roleless_onboarding_user_goes_to_registration() {
		$user = $this->make_user( 'non_paid_member' );
		$user->set_role( '' ); // clear all roles
		$user = get_user_by( 'id', $user->ID );

		$to = $this->redirect_for( $user );

		$this->assertStringContainsString( '/complete-your-registration/', $to );
		$this->assertStringNotContainsString( 'wp-admin', $to );
	}

	public function test_failed_login_wp_error_is_passed_through_untouched() {
		$err = new WP_Error( 'invalid_username', 'nope' );
		$this->assertSame( admin_url(), Agarwal_Member_Login_Redirect::filter_redirect( admin_url(), '', $err ) );
	}

	public function test_member_deep_link_to_a_frontend_page_is_respected() {
		$user = $this->make_user( 'non_paid_member' );
		$deep = home_url( '/some-members-only-page/' );

		$this->assertSame( $deep, $this->redirect_for( $user, $deep ) );
	}

	public function test_member_requested_wp_admin_url_is_overridden_to_the_cta() {
		$user = $this->make_user( 'non_paid_member' );

		$to = Agarwal_Member_Login_Redirect::filter_redirect( admin_url( 'profile.php' ), admin_url( 'profile.php' ), $user );

		$this->assertStringNotContainsString( 'wp-admin', $to );
		$this->assertSame( agarwal_membership_cta( $user->ID )['url'], $to );
	}

	public function test_active_paid_member_goes_to_the_account_url() {
		$user = $this->make_user( 'paid_member' );
		Agarwal_Onboarding_State::set_step( $user->ID, Agarwal_Onboarding_State::STEP_COMPLETE );
		$this->give_active_membership( $user->ID );

		$to = $this->redirect_for( $user );

		$this->assertSame( agarwal_membership_cta( $user->ID )['url'], $to );
		$this->assertSame( apply_filters( 'agarwal_member_account_url', home_url( '/' ) ), $to );
	}
}
