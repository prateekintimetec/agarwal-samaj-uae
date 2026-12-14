<?php

use PHPUnit\Framework\TestCase;

/**
 * Stripe Billing (Customer) Portal — the member self-service cancel / manage
 * path. The portal-session API call itself needs real keys AND the portal
 * configured in the Stripe Dashboard, so that leg is only smoke-tested when
 * keys are present; the gating / customer-id resolution is tested directly.
 */
final class BillingPortalTest extends TestCase {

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

	private function make_user() {
		$id = wp_insert_user(
			array(
				'user_login' => 'agarwal_portal_test_' . wp_generate_password( 8, false ),
				'user_email' => 'portal-' . wp_generate_password( 6, false ) . '@example.com',
				'user_pass'  => wp_generate_password(),
				'role'       => 'paid_member',
			)
		);
		$this->user_ids[] = $id;
		return $id;
	}

	private function give_membership( $user_id, $sub_id = null ) {
		global $wpdb;
		$wpdb->insert(
			$wpdb->prefix . 'agarwal_memberships',
			array(
				'user_id'                => $user_id,
				'plan'                   => 'individual_annual',
				'status'                 => 'active',
				'stripe_subscription_id' => $sub_id,
				'start_date'             => current_time( 'Y-m-d' ),
				'auto_renew'             => 1,
				'created_at'             => current_time( 'mysql' ),
			)
		);
		$this->membership_ids[] = (int) $wpdb->insert_id;
	}

	public function test_manage_shortcode_is_empty_for_a_user_with_no_membership() {
		$user_id = $this->make_user();
		wp_set_current_user( $user_id );

		$this->assertSame( '', Agarwal_Billing_Portal::render() );

		wp_set_current_user( 0 );
	}

	public function test_manage_shortcode_renders_a_button_for_a_member() {
		$user_id = $this->make_user();
		$this->give_membership( $user_id );
		wp_set_current_user( $user_id );

		$html = Agarwal_Billing_Portal::render();
		wp_set_current_user( 0 );

		// Either the real "Manage" button, or (no real keys) the info line —
		// both are non-empty and mention managing the membership.
		$this->assertNotSame( '', $html );
		if ( Agarwal_Stripe_Client::is_available() ) {
			$this->assertStringContainsString( 'agarwal_open_billing_portal', $html );
			$this->assertStringContainsString( '<button', $html );
		} else {
			$this->assertStringContainsString( 'Stripe', $html );
		}
	}

	public function test_stripe_customer_id_prefers_stored_meta() {
		$user_id = $this->make_user();
		$this->give_membership( $user_id, 'sub_meta_1' );
		update_user_meta( $user_id, Agarwal_Membership_Sync::META_STRIPE_CUSTOMER, 'cus_STORED' );

		$this->assertSame( 'cus_STORED', Agarwal_Membership::stripe_customer_id( $user_id ) );
	}

	public function test_create_billing_portal_session_rejects_empty_customer() {
		if ( ! Agarwal_Stripe_Client::is_available() ) {
			$this->markTestSkipped( 'Real Stripe client not available in this environment.' );
		}
		$result = ( new Agarwal_Stripe_Client() )->create_billing_portal_session( '', home_url( '/' ) );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'no_customer', $result->get_error_code() );
	}
}
