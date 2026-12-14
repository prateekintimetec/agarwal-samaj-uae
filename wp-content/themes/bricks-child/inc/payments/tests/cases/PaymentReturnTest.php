<?php

use PHPUnit\Framework\TestCase;

/**
 * Client demo feedback: a member whose session lapsed on the round trip to
 * Stripe's hosted Checkout page and back must never land on wp-login.php —
 * only `login_redirect_url()` is exercised here (the hook itself calls
 * wp_safe_redirect()+exit, same discipline as PasswordResetRedirectTest).
 */
final class PaymentReturnTest extends TestCase {

	public function test_login_redirect_url_points_at_membership_carrying_the_return_url_back() {
		$to = Agarwal_Payment_Return::login_redirect_url( '/complete-your-registration/?agarwal_payment=success&session_id=cs_test_123' );

		$this->assertStringStartsWith( home_url( '/membership/' ), $to );
		$this->assertStringContainsString(
			'redirect_to=' . rawurlencode( home_url( '/complete-your-registration/?agarwal_payment=success&session_id=cs_test_123' ) ),
			$to
		);
	}

	public function test_login_redirect_url_preserves_the_cancelled_return_too() {
		$to = Agarwal_Payment_Return::login_redirect_url( '/complete-your-registration/?agarwal_payment=cancelled' );

		$this->assertStringContainsString(
			'redirect_to=' . rawurlencode( home_url( '/complete-your-registration/?agarwal_payment=cancelled' ) ),
			$to
		);
	}
}
