<?php

use PHPUnit\Framework\TestCase;

/**
 * Client demo feedback: a wrong email/password on one of our own embedded
 * login forms must never fall through to wp-login.php's default error
 * screen. Only `destination()` is exercised — the hook itself calls
 * wp_safe_redirect()+exit, which isn't unit-testable (same discipline as
 * PasswordResetRedirectTest).
 */
final class LoginFailureRedirectTest extends TestCase {

	protected function tearDown(): void {
		unset( $_POST['redirect_to'] );
		parent::tearDown();
	}

	public function test_a_front_end_page_redirect_to_is_honoured() {
		$_POST['redirect_to'] = home_url( '/membership/' );

		$this->assertSame( home_url( '/membership/' ), Agarwal_Login_Failure_Redirect::destination() );
	}

	public function test_a_directory_page_redirect_to_is_honoured() {
		$_POST['redirect_to'] = home_url( '/directory/' );

		$this->assertSame( home_url( '/directory/' ), Agarwal_Login_Failure_Redirect::destination() );
	}

	public function test_no_redirect_to_at_all_gets_no_override() {
		unset( $_POST['redirect_to'] );

		$this->assertNull( Agarwal_Login_Failure_Redirect::destination() );
	}

	public function test_a_wp_admin_redirect_to_gets_no_override() {
		$_POST['redirect_to'] = admin_url();

		$this->assertNull( Agarwal_Login_Failure_Redirect::destination(), 'a real administrator logging in must keep WordPress\'s normal error screen' );
	}

	public function test_a_wp_login_redirect_to_gets_no_override() {
		$_POST['redirect_to'] = home_url( '/wp-login.php?action=something' );

		$this->assertNull( Agarwal_Login_Failure_Redirect::destination() );
	}
}
