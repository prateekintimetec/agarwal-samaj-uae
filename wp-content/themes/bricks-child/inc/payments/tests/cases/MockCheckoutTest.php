<?php

use PHPUnit\Framework\TestCase;

/**
 * The local stand-in for Stripe's hosted Checkout page. Guards against the
 * regression the user hit: clicking "Subscribe" redirected to
 * `/?agarwal_mock_checkout=...`, which nothing handled, so the browser just
 * showed the home page and onboarding never advanced past 'plan'.
 *
 * Agarwal_Mock_Checkout::complete_session() is the HTTP-agnostic core the
 * admin-post handler calls; exercising it here proves the "Simulate
 * successful payment" button drives the same activation a real
 * checkout.session.completed webhook would.
 */
final class MockCheckoutTest extends TestCase {

	private array $user_ids       = array();
	private array $membership_ids = array();
	private array $payment_ids    = array();
	private array $session_ids    = array();

	protected function tearDown(): void {
		global $wpdb;
		foreach ( $this->session_ids as $sid ) {
			Agarwal_Stripe_Client_Fake::forget_session( $sid );
		}
		$this->session_ids = array();
		foreach ( $this->payment_ids as $id ) {
			$wpdb->delete( $wpdb->prefix . 'agarwal_payments', array( 'id' => $id ) );
		}
		foreach ( $this->membership_ids as $id ) {
			$wpdb->delete( $wpdb->prefix . 'agarwal_memberships', array( 'id' => $id ) );
		}
		foreach ( $this->user_ids as $uid ) {
			wp_delete_user( $uid );
		}
		$this->user_ids       = array();
		$this->membership_ids = array();
		$this->payment_ids    = array();
		$wpdb->query( "DELETE FROM {$wpdb->prefix}agarwal_audit_log" );
		parent::tearDown();
	}

	private function make_user() {
		$id = wp_insert_user(
			array(
				'user_login' => 'agarwal_mockco_test_' . wp_generate_password( 8, false ),
				'user_email' => 'mockco-' . wp_generate_password( 6, false ) . '@example.com',
				'user_pass'  => wp_generate_password(),
				'role'       => 'non_paid_member',
			)
		);
		$this->user_ids[] = $id;
		return $id;
	}

	private function start_mock_session( $user_id, $plan_id = 'individual_annual' ) {
		$session = ( new Agarwal_Stripe_Client_Fake() )->create_checkout_session(
			array(
				'user_id'        => $user_id,
				'plan_id'        => $plan_id,
				'customer_email' => 'x@example.com',
				'success_url'    => home_url( '/?agarwal_payment=success' ),
				'cancel_url'     => home_url( '/?agarwal_payment=cancelled' ),
			)
		);
		$this->session_ids[] = $session->id;
		return $session->id;
	}

	public function test_fake_session_is_stashed_for_the_landing_page() {
		$user_id    = $this->make_user();
		$session_id = $this->start_mock_session( $user_id, 'family_annual' );

		$stored = Agarwal_Stripe_Client_Fake::get_session( $session_id );
		$this->assertIsArray( $stored );
		$this->assertSame( $user_id, $stored['user_id'] );
		$this->assertSame( 'family_annual', $stored['plan_id'] );
	}

	public function test_completing_a_mock_session_activates_membership_and_finishes_onboarding() {
		$user_id    = $this->make_user();
		Agarwal_Onboarding_State::set_step( $user_id, Agarwal_Onboarding_State::STEP_PLAN );
		$session_id = $this->start_mock_session( $user_id, 'individual_annual' );

		$result = Agarwal_Mock_Checkout::complete_session( $user_id, $session_id );
		$this->assertTrue( $result );

		global $wpdb;
		$membership = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}agarwal_memberships WHERE user_id = %d", $user_id ) );
		$this->assertNotNull( $membership );
		$this->membership_ids[] = (int) $membership->id;
		$this->assertSame( 'active', $membership->status );
		$this->assertSame( 'individual_annual', $membership->plan );

		$payment = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}agarwal_payments WHERE user_id = %d", $user_id ) );
		$this->assertNotNull( $payment );
		$this->payment_ids[] = (int) $payment->id;
		$this->assertEqualsWithDelta( 150.00, (float) $payment->amount, 0.001 );
		$this->assertSame( 'AED', $payment->currency );
		$this->assertSame( 'succeeded', $payment->status );

		$this->assertContains( 'paid_member', get_userdata( $user_id )->roles );
		$this->assertSame( Agarwal_Onboarding_State::STEP_COMPLETE, Agarwal_Onboarding_State::get_step( $user_id ) );

		// Session context is single-use.
		$this->assertNull( Agarwal_Stripe_Client_Fake::get_session( $session_id ) );
	}

	public function test_complete_session_rejects_unknown_session() {
		$user_id = $this->make_user();
		$result  = Agarwal_Mock_Checkout::complete_session( $user_id, 'cs_test_fake_does_not_exist' );
		$this->assertInstanceOf( WP_Error::class, $result );

		global $wpdb;
		$count = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}agarwal_memberships WHERE user_id = %d", $user_id ) );
		$this->assertSame( 0, $count );
	}

	public function test_complete_session_rejects_a_session_belonging_to_another_user() {
		$owner_id     = $this->make_user();
		$attacker_id  = $this->make_user();
		$session_id   = $this->start_mock_session( $owner_id );

		$result = Agarwal_Mock_Checkout::complete_session( $attacker_id, $session_id );
		$this->assertInstanceOf( WP_Error::class, $result );

		global $wpdb;
		$count = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}agarwal_memberships WHERE user_id = %d", $attacker_id ) );
		$this->assertSame( 0, $count );
		// Owner's session is still intact for their own real completion.
		$this->assertIsArray( Agarwal_Stripe_Client_Fake::get_session( $session_id ) );
	}

	// -- client demo feedback: a logged-out visitor must never land on wp-login.php --

	public function test_login_redirect_url_points_at_membership_carrying_the_mock_checkout_url_back() {
		$to = Agarwal_Mock_Checkout::login_redirect_url( '/?agarwal_mock_checkout=cs_test_fake_123' );

		$this->assertStringStartsWith( home_url( '/membership/' ), $to );
		$this->assertStringContainsString(
			'redirect_to=' . rawurlencode( home_url( '/?agarwal_mock_checkout=cs_test_fake_123' ) ),
			$to
		);
	}
}
