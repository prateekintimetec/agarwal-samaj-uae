<?php

use PHPUnit\Framework\TestCase;

final class CheckoutTest extends TestCase {

	private array $user_ids = array();

	protected function tearDown(): void {
		global $wpdb;
		foreach ( $this->user_ids as $uid ) {
			wp_delete_user( $uid );
		}
		$this->user_ids = array();
		$wpdb->query( "DELETE FROM {$wpdb->prefix}agarwal_audit_log" );
		// Agarwal_Checkout::start() -> fake client stashes a mock-checkout
		// session transient; sweep any this test created.
		$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '%_transient_%agarwal_mock_checkout_%'" );
		parent::tearDown();
	}

	private function make_user() {
		$id = wp_insert_user(
			array(
				'user_login' => 'agarwal_checkout_test_' . wp_generate_password( 8, false ),
				'user_email' => 'checkout-' . wp_generate_password( 6, false ) . '@example.com',
				'user_pass'  => wp_generate_password(),
				'role'       => 'non_paid_member',
			)
		);
		$this->user_ids[] = $id;
		return $id;
	}

	public function test_start_rejects_unknown_plan() {
		$user_id = $this->make_user();
		$result  = Agarwal_Checkout::start( $user_id, 'not_a_real_plan' );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'invalid_plan', $result->get_error_code() );
	}

	public function test_start_returns_the_active_clients_checkout_url() {
		// Force the fake client so this is deterministic whether or not real
		// AGARWAL_STRIPE_* keys happen to be set in this wp-config.
		add_filter( 'agarwal_stripe_client', array( $this, 'force_fake_client' ) );
		$user_id = $this->make_user();
		$url     = Agarwal_Checkout::start( $user_id, 'individual_annual' );
		remove_filter( 'agarwal_stripe_client', array( $this, 'force_fake_client' ) );

		$this->assertIsString( $url );
		$this->assertStringContainsString( 'agarwal_mock_checkout', $url, 'Agarwal_Checkout::start() should return the active client\'s session URL verbatim' );
	}

	public function force_fake_client() {
		return new Agarwal_Stripe_Client_Fake();
	}

	public function test_start_uses_the_real_client_when_stripe_keys_are_configured() {
		if ( ! Agarwal_Stripe_Client::is_available() ) {
			$this->markTestSkipped( 'AGARWAL_STRIPE_SECRET_KEY not set — real-client path not exercised in this environment.' );
		}

		$user_id = $this->make_user();
		$url     = Agarwal_Checkout::start( $user_id, 'individual_annual' );

		$this->assertIsString( $url );
		$this->assertStringContainsString( 'checkout.stripe.com', $url, 'With real keys, start() should return a genuine hosted Checkout URL' );
	}

	public function test_start_passes_user_and_plan_through_to_the_client() {
		$user_id = $this->make_user();
		$captured = null;

		$fake_wrapper = new class( $captured ) implements Agarwal_Stripe_Client_Interface {
			public $captured_args;
			public function __construct( &$captured ) {}
			public function create_checkout_session( array $args ) {
				$this->captured_args = $args;
				return (object) array( 'id' => 'cs_test', 'url' => 'https://example.com/mock' );
			}
			public function retrieve_subscription( $subscription_id ) { return null; }
			public function construct_webhook_event( $payload, $sig_header ) { return null; }
		};

		add_filter( 'agarwal_stripe_client', function () use ( $fake_wrapper ) { return $fake_wrapper; } );

		Agarwal_Checkout::start( $user_id, 'family_annual' );

		remove_all_filters( 'agarwal_stripe_client' );

		$this->assertSame( $user_id, $fake_wrapper->captured_args['user_id'] );
		$this->assertSame( 'family_annual', $fake_wrapper->captured_args['plan_id'] );
	}
}
