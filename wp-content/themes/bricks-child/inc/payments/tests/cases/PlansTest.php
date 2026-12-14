<?php

use PHPUnit\Framework\TestCase;

final class PlansTest extends TestCase {

	public function test_all_returns_aed_plans() {
		$plans = Agarwal_Plans::all();
		$this->assertNotEmpty( $plans );
		foreach ( $plans as $plan ) {
			$this->assertSame( 'AED', $plan['currency'] );
			$this->assertArrayHasKey( 'id', $plan );
			$this->assertArrayHasKey( 'amount', $plan );
		}
	}

	public function test_get_returns_null_for_unknown_plan() {
		$this->assertNull( Agarwal_Plans::get( 'does_not_exist' ) );
	}

	public function test_get_returns_matching_plan() {
		$plan = Agarwal_Plans::get( 'individual_annual' );
		$this->assertNotNull( $plan );
		$this->assertSame( 'individual_annual', $plan['id'] );
	}

	public function test_plans_carry_an_explicit_scope() {
		$this->assertSame( 'individual', Agarwal_Plans::get( 'individual_annual' )['scope'] );
		$this->assertSame( 'family', Agarwal_Plans::get( 'family_annual' )['scope'] );
	}

	public function test_available_for_returns_both_plans_when_no_dependents() {
		$plans = Agarwal_Plans::available_for( false );
		$ids   = wp_list_pluck( $plans, 'id' );

		$this->assertContains( 'individual_annual', $ids );
		$this->assertContains( 'family_annual', $ids );
	}

	public function test_available_for_hides_individual_when_dependents_exist() {
		$plans = Agarwal_Plans::available_for( true );
		$ids   = wp_list_pluck( $plans, 'id' );

		$this->assertNotContains( 'individual_annual', $ids, 'under-paying for a family already added must not be offered' );
		$this->assertContains( 'family_annual', $ids );
	}
}
