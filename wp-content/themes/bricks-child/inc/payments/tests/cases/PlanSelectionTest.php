<?php

use PHPUnit\Framework\TestCase;

/**
 * [agarwal_plan_selection] must offer only plans that make sense given
 * whether the registrant already added family members on the Family step
 * (Agarwal_Plans::available_for() — item C of manual-testing fixes batch 3).
 */
final class PlanSelectionTest extends TestCase {

	private array $user_ids = array();
	private array $unit_ids = array();

	protected function tearDown(): void {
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
		wp_set_current_user( 0 );
		parent::tearDown();
	}

	private function make_user(): int {
		$id = wp_insert_user(
			array(
				'user_login' => 'agarwal_plansel_' . wp_generate_password( 8, false ),
				'user_email' => 'plansel-' . wp_generate_password( 6, false ) . '@example.com',
				'user_pass'  => wp_generate_password(),
				'role'       => 'non_paid_member',
			)
		);
		$this->user_ids[] = $id;
		return $id;
	}

	public function test_solo_registrant_sees_both_plans() {
		$user_id = $this->make_user();
		$unit_id = Agarwal_Family::create_unit( $user_id );
		$this->unit_ids[] = $unit_id;

		wp_set_current_user( $user_id );
		$html = Agarwal_Payment_Shortcodes::render();

		$this->assertStringContainsString( 'Individual', $html );
		$this->assertStringContainsString( 'Family', $html );
	}

	public function test_registrant_with_a_family_member_sees_only_the_family_plan() {
		$user_id = $this->make_user();
		$unit_id = Agarwal_Family::create_unit( $user_id );
		$this->unit_ids[] = $unit_id;

		$spouse = $this->make_user();
		Agarwal_Family::add_member( $unit_id, $spouse, 'wife' );

		wp_set_current_user( $user_id );
		$html = Agarwal_Payment_Shortcodes::render();

		$this->assertStringNotContainsString( 'Individual', $html, 'must not offer to under-pay for a family already added' );
		$this->assertStringContainsString( 'Family', $html );
	}
}
