<?php

use PHPUnit\Framework\TestCase;

/**
 * Regression coverage for the "completely different user" identity bug: the
 * "Your Information" step used to ask the registrant to re-type their name
 * into a separate, disconnected `full_name_emirates_id` field. It must now
 * always render the name read-only, sourced from the real WP account
 * (Agarwal_Profile::account_full_name()) — never a separately-stored value.
 */
final class OnboardingInfoRenderTest extends TestCase {

	private array $user_ids = array();

	protected function tearDown(): void {
		foreach ( $this->user_ids as $uid ) {
			wp_delete_user( $uid );
		}
		$this->user_ids = array();
		wp_set_current_user( 0 );
		parent::tearDown();
	}

	private function make_user( $first_name, $last_name ) {
		$id = wp_insert_user(
			array(
				'user_login' => 'agarwal_info_render_' . wp_generate_password( 8, false ),
				'user_email' => 'info-render-' . wp_generate_password( 6, false ) . '@example.com',
				'user_pass'  => wp_generate_password(),
				'first_name' => $first_name,
				'last_name'  => $last_name,
				'role'       => 'non_paid_member',
			)
		);
		$this->user_ids[] = $id;
		return $id;
	}

	public function test_your_information_step_shows_the_account_name_read_only() {
		$user_id = $this->make_user( 'Ravi', 'Agarwal' );
		wp_set_current_user( $user_id );

		$html = Agarwal_Onboarding_Shortcodes::render();

		$this->assertSame( get_userdata( $user_id )->first_name . ' ' . get_userdata( $user_id )->last_name, Agarwal_Profile::account_full_name( $user_id ) );
		$this->assertStringContainsString( 'Ravi Agarwal', $html );
		$this->assertStringContainsString( 'Provided with your membership request.', $html );
		// Never an editable input for the account-sourced name.
		$this->assertStringNotContainsString( 'id="agarwal_info_full_name_emirates_id"', $html );
	}

	public function test_your_information_step_ignores_a_stale_separately_stored_name() {
		$user_id = $this->make_user( 'Correct', 'AccountName' );
		update_user_meta( $user_id, Agarwal_Profile::META_PREFIX . 'full_name_emirates_id', 'Completely Different Person' );
		wp_set_current_user( $user_id );

		$html = Agarwal_Onboarding_Shortcodes::render();

		$this->assertStringContainsString( 'Correct AccountName', $html );
		$this->assertStringNotContainsString( 'Completely Different Person', $html );
	}
}
