<?php

use PHPUnit\Framework\TestCase;

/**
 * Module F's risk surface is the server-side filter/JOIN builder: that filters
 * translate into correct SQL, that the person-vs-household row model resolves
 * family coverage from the primary's single membership row, and that the
 * demographic facets (Emirate, Gotra, gender, age, relation, approval date)
 * actually narrow the result set.
 *
 * Fixtures use the real Stripe-event path (Agarwal_Membership_Sync) so
 * membership rows match production shapes.
 */
final class ReportsQueryTest extends TestCase {

	private array $user_ids = array();
	private array $unit_ids = array();
	private array $membership_ids = array();
	private array $request_ids = array();
	private int $admin_id = 0;

	protected function setUp(): void {
		parent::setUp();
		$this->admin_id = $this->make_user( 'administrator' );
		wp_set_current_user( $this->admin_id );
	}

	protected function tearDown(): void {
		global $wpdb;
		foreach ( $this->request_ids as $id ) {
			$wpdb->delete( $wpdb->prefix . 'agarwal_membership_requests', array( 'id' => $id ) );
		}
		foreach ( $this->membership_ids as $id ) {
			$wpdb->delete( $wpdb->prefix . 'agarwal_payments', array( 'membership_id' => $id ) );
			$wpdb->delete( $wpdb->prefix . 'agarwal_memberships', array( 'id' => $id ) );
		}
		foreach ( $this->unit_ids as $id ) {
			$wpdb->delete( Agarwal_Family::table_members(), array( 'family_unit_id' => $id ) );
			$wpdb->delete( Agarwal_Family::table_units(), array( 'id' => $id ) );
		}
		foreach ( $this->user_ids as $uid ) {
			$wpdb->delete( $wpdb->prefix . 'agarwal_payments', array( 'user_id' => $uid ) );
			$wpdb->delete( $wpdb->prefix . 'agarwal_memberships', array( 'user_id' => $uid ) );
			wp_delete_user( $uid );
		}
		$wpdb->query( "DELETE FROM {$wpdb->prefix}agarwal_audit_log" );

		$this->user_ids = $this->unit_ids = $this->membership_ids = $this->request_ids = array();
		wp_set_current_user( 0 );
		parent::tearDown();
	}

	// -- fixtures -----------------------------------------------------

	private function make_user( string $role = 'non_paid_member', array $meta = array() ): int {
		$id = wp_insert_user(
			array(
				'user_login'   => 'agarwal_rep_' . wp_generate_password( 8, false ),
				'user_email'   => 'rep-' . wp_generate_password( 6, false ) . '@example.com',
				'user_pass'    => wp_generate_password(),
				'display_name' => 'Rep ' . wp_generate_password( 4, false ),
				'role'         => $role,
			)
		);
		$this->user_ids[] = $id;
		foreach ( $meta as $k => $v ) {
			update_user_meta( $id, $k, $v );
		}
		return $id;
	}

	private function event( string $type, array $object ) {
		return json_decode( wp_json_encode( array( 'type' => $type, 'data' => array( 'object' => $object ) ) ) );
	}

	/** @return array{0:int,1:int[],2:int} [primary, members, unit_id] */
	private function make_family( array $relations, array $primary_meta = array() ): array {
		$primary = $this->make_user( 'non_paid_member', $primary_meta );
		$unit_id = Agarwal_Family::create_unit( $primary );
		$this->unit_ids[] = $unit_id;

		$members = array();
		foreach ( $relations as $relation => $meta ) {
			// allow both ['wife','son'] and ['wife' => [...meta]]
			if ( is_int( $relation ) ) {
				$relation = $meta;
				$meta     = array();
			}
			$m = $this->make_user( 'non_paid_member', $meta );
			Agarwal_Family::add_member( $unit_id, $m, $relation );
			$members[] = $m;
		}
		return array( $primary, $members, $unit_id );
	}

	private function activate( int $primary, string $sub, string $plan = 'family_annual' ): int {
		Agarwal_Membership_Sync::handle_event(
			$this->event(
				'checkout.session.completed',
				array( 'id' => 'cs_' . $sub, 'subscription' => $sub, 'customer' => 'cus_' . $sub, 'metadata' => array( 'user_id' => (string) $primary, 'plan_id' => $plan ) )
			)
		);
		global $wpdb;
		$id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}agarwal_memberships WHERE stripe_subscription_id = %s", $sub ) );
		$this->membership_ids[] = $id;
		return $id;
	}

	private function set_membership( int $membership_id, array $fields ): void {
		global $wpdb;
		$wpdb->update( $wpdb->prefix . 'agarwal_memberships', $fields, array( 'id' => $membership_id ) );
	}

	private function approved_request( string $email, string $decided_at ): void {
		global $wpdb;
		$wpdb->insert(
			$wpdb->prefix . 'agarwal_membership_requests',
			array(
				'first_name' => 'Req', 'last_name' => 'Test', 'gotra' => 'Garg', 'email' => $email,
				'status' => 'approved', 'decided_at' => $decided_at, 'created_at' => $decided_at,
			)
		);
		$this->request_ids[] = (int) $wpdb->insert_id;
	}

	private function names( array $result ): array {
		return array_map( static fn( $r ) => $r['user_id'], $result['rows'] );
	}

	// -- row model --------------------------------------------------

	public function test_people_scope_returns_one_row_per_covered_member(): void {
		list( $primary, $members ) = $this->make_family( array( 'wife', 'son' ) );
		$this->activate( $primary, 'sub_rm_1' );

		$res = Agarwal_Reports_Query::run( array( 'scope' => 'people', 'search' => 'Rep' ), array( 'per_page' => 200 ) );
		$ids = $this->names( $res );

		$this->assertContains( $primary, $ids );
		$this->assertContains( $members[0], $ids );
		$this->assertContains( $members[1], $ids );
	}

	public function test_household_scope_returns_only_the_primary(): void {
		list( $primary, $members ) = $this->make_family( array( 'wife', 'son' ) );
		$this->activate( $primary, 'sub_rm_2' );

		$res = Agarwal_Reports_Query::run( array( 'scope' => 'households', 'search' => 'Rep' ), array( 'per_page' => 200 ) );
		$ids = $this->names( $res );

		$this->assertContains( $primary, $ids );
		$this->assertNotContains( $members[0], $ids );
		$this->assertNotContains( $members[1], $ids );
	}

	public function test_non_primary_membership_attributes_resolve_to_the_primarys_row(): void {
		list( $primary, $members ) = $this->make_family( array( 'daughter' ) );
		$this->activate( $primary, 'sub_rm_3', 'family_annual' );

		$res  = Agarwal_Reports_Query::run( array( 'search' => 'Rep' ), array( 'per_page' => 200 ) );
		$rows = array();
		foreach ( $res['rows'] as $r ) {
			$rows[ $r['user_id'] ] = $r;
		}

		$this->assertSame( 'active', $rows[ $members[0] ]['membership_status_key'] );
		$this->assertSame( $rows[ $primary ]['plan'], $rows[ $members[0] ]['plan'] );
		$this->assertSame( get_userdata( $primary )->display_name, $rows[ $members[0] ]['primary_name'] );
		$this->assertSame( 2, $rows[ $members[0] ]['family_size'] ); // self + daughter
	}

	public function test_solo_member_with_no_family_unit_is_their_own_household(): void {
		$solo = $this->make_user();
		$this->activate( $solo, 'sub_rm_4', 'individual_annual' );

		$res = Agarwal_Reports_Query::run( array( 'search' => 'Rep', 'scope' => 'households' ), array( 'per_page' => 200 ) );
		$ids = $this->names( $res );
		$this->assertContains( $solo, $ids );

		$row = null;
		foreach ( $res['rows'] as $r ) {
			if ( $r['user_id'] === $solo ) {
				$row = $r;
			}
		}
		$this->assertSame( 1, $row['family_size'] );
		$this->assertSame( 'active', $row['membership_status_key'] );
	}

	// -- filters ---------------------------------------------------

	public function test_membership_status_filter_including_none(): void {
		list( $paid ) = $this->make_family( array( 'wife' ) );
		$this->activate( $paid, 'sub_st_1' );
		list( $unpaid ) = $this->make_family( array( 'son' ) ); // never activated

		$active = $this->names( Agarwal_Reports_Query::run( array( 'search' => 'Rep', 'membership_status' => array( 'active' ), 'scope' => 'households' ), array( 'per_page' => 200 ) ) );
		$this->assertContains( $paid, $active );
		$this->assertNotContains( $unpaid, $active );

		$none = $this->names( Agarwal_Reports_Query::run( array( 'search' => 'Rep', 'membership_status' => array( 'none' ), 'scope' => 'households' ), array( 'per_page' => 200 ) ) );
		$this->assertContains( $unpaid, $none );
		$this->assertNotContains( $paid, $none );
	}

	public function test_plan_filter(): void {
		list( $fam ) = $this->make_family( array( 'wife' ) );
		$this->activate( $fam, 'sub_pl_1', 'family_annual' );
		$solo = $this->make_user();
		$this->activate( $solo, 'sub_pl_2', 'individual_annual' );

		$ids = $this->names( Agarwal_Reports_Query::run( array( 'search' => 'Rep', 'plan' => array( 'individual_annual' ), 'scope' => 'households' ), array( 'per_page' => 200 ) ) );
		$this->assertContains( $solo, $ids );
		$this->assertNotContains( $fam, $ids );
	}

	public function test_emirate_and_gotra_facets_narrow_the_set(): void {
		$dubai = $this->make_user( 'non_paid_member', array( Agarwal_Reports_Fields::META_EMIRATE => 'Dubai', Agarwal_Reports_Fields::META_GOTRA => 'Garg' ) );
		$sharjah = $this->make_user( 'non_paid_member', array( Agarwal_Reports_Fields::META_EMIRATE => 'Sharjah', Agarwal_Reports_Fields::META_GOTRA => 'Bansal' ) );

		$ids = $this->names( Agarwal_Reports_Query::run( array( 'search' => 'Rep', 'uae_emirate' => array( 'Dubai' ) ), array( 'per_page' => 200 ) ) );
		$this->assertContains( $dubai, $ids );
		$this->assertNotContains( $sharjah, $ids );

		$ids = $this->names( Agarwal_Reports_Query::run( array( 'search' => 'Rep', 'gotra' => array( 'Bansal' ) ), array( 'per_page' => 200 ) ) );
		$this->assertContains( $sharjah, $ids );
		$this->assertNotContains( $dubai, $ids );
	}

	public function test_gender_and_relation_filters(): void {
		list( $primary, $members ) = $this->make_family( array( 'wife', 'son' ) );

		$ids = $this->names( Agarwal_Reports_Query::run( array( 'search' => 'Rep', 'relation' => array( 'wife' ) ), array( 'per_page' => 200 ) ) );
		$this->assertContains( $members[0], $ids );
		$this->assertNotContains( $members[1], $ids );
		$this->assertNotContains( $primary, $ids );

		// gender is derived + stored by Agarwal_Family::add_member path? no —
		// it's stored by family-registration; set it directly for this test.
		update_user_meta( $members[1], Agarwal_Reports_Fields::META_GENDER, 'male' );
		$ids = $this->names( Agarwal_Reports_Query::run( array( 'search' => 'Rep', 'gender' => array( 'male' ) ), array( 'per_page' => 200 ) ) );
		$this->assertContains( $members[1], $ids );
	}

	public function test_age_range_filter_from_dob(): void {
		$young = $this->make_user( 'non_paid_member', array( Agarwal_Reports_Fields::META_DOB => gmdate( 'Y-m-d', strtotime( '-25 years -2 months' ) ) ) );
		$old   = $this->make_user( 'non_paid_member', array( Agarwal_Reports_Fields::META_DOB => gmdate( 'Y-m-d', strtotime( '-70 years -2 months' ) ) ) );

		$ids = $this->names( Agarwal_Reports_Query::run( array( 'search' => 'Rep', 'age_min' => 60 ), array( 'per_page' => 200 ) ) );
		$this->assertContains( $old, $ids );
		$this->assertNotContains( $young, $ids );

		$ids = $this->names( Agarwal_Reports_Query::run( array( 'search' => 'Rep', 'age_min' => 20, 'age_max' => 30 ), array( 'per_page' => 200 ) ) );
		$this->assertContains( $young, $ids );
		$this->assertNotContains( $old, $ids );
	}

	public function test_family_size_filter(): void {
		list( $big ) = $this->make_family( array( 'wife', 'son', 'daughter', 'father' ) ); // size 5
		list( $small ) = $this->make_family( array( 'wife' ) ); // size 2

		$ids = $this->names( Agarwal_Reports_Query::run( array( 'search' => 'Rep', 'family_size_min' => 4, 'scope' => 'households' ), array( 'per_page' => 200 ) ) );
		$this->assertContains( $big, $ids );
		$this->assertNotContains( $small, $ids );
	}

	public function test_request_approval_date_range_filter(): void {
		$u = $this->make_user();
		$this->approved_request( get_userdata( $u )->user_email, '2026-03-15 10:00:00' );

		$ids = $this->names( Agarwal_Reports_Query::run( array( 'search' => 'Rep', 'approved_from' => '2026-03-01', 'approved_to' => '2026-03-31' ), array( 'per_page' => 200 ) ) );
		$this->assertContains( $u, $ids );

		$ids = $this->names( Agarwal_Reports_Query::run( array( 'search' => 'Rep', 'approved_from' => '2026-04-01' ), array( 'per_page' => 200 ) ) );
		$this->assertNotContains( $u, $ids );
	}

	public function test_auto_renew_filter(): void {
		list( $on ) = $this->make_family( array( 'wife' ) );
		$mid = $this->activate( $on, 'sub_ar_1' );
		list( $off ) = $this->make_family( array( 'son' ) );
		$mid2 = $this->activate( $off, 'sub_ar_2' );
		$this->set_membership( $mid2, array( 'auto_renew' => 0 ) );

		$ids = $this->names( Agarwal_Reports_Query::run( array( 'search' => 'Rep', 'auto_renew' => 'no', 'scope' => 'households' ), array( 'per_page' => 200 ) ) );
		$this->assertContains( $off, $ids );
		$this->assertNotContains( $on, $ids );
	}

	public function test_deactivated_account_filter(): void {
		$active = $this->make_user();
		$gone   = $this->make_user( 'non_paid_member', array( Agarwal_Reports_Fields::META_ACTIVATION => 'deactivated' ) );

		$ids = $this->names( Agarwal_Reports_Query::run( array( 'search' => 'Rep', 'activation_status' => 'deactivated' ), array( 'per_page' => 200 ) ) );
		$this->assertContains( $gone, $ids );
		$this->assertNotContains( $active, $ids );
	}

	// -- WHERE-clause shape (direct) -------------------------------

	public function test_build_where_uses_placeholders_for_every_supplied_value(): void {
		list( $where, $params ) = Agarwal_Reports_Query::build_where(
			Agarwal_Reports_Fields::sanitize_filters(
				array( 'gotra' => array( 'Garg', 'Bansal' ), 'native_city' => 'Delhi', 'age_min' => '30' )
			)
		);

		$this->assertStringContainsString( 'um_gotra.meta_value IN (%s,%s)', $where );
		$this->assertStringContainsString( 'um_city.meta_value LIKE %s', $where );
		$this->assertSame( substr_count( $where, '%s' ) + substr_count( $where, '%d' ), count( $params ) );
		$this->assertContains( 'Garg', $params );
		$this->assertContains( '%Delhi%', $params );
	}

	public function test_household_scope_adds_the_self_clause(): void {
		list( $where ) = Agarwal_Reports_Query::build_where( array( 'scope' => 'households' ) );
		$this->assertStringContainsString( "fm.relation = 'self'", $where );
	}

	public function test_pagination_reports_totals(): void {
		for ( $i = 0; $i < 3; $i++ ) {
			$this->make_user();
		}
		$res = Agarwal_Reports_Query::run( array( 'search' => 'Rep' ), array( 'per_page' => 2, 'page' => 1 ) );
		$this->assertGreaterThanOrEqual( 3, $res['total'] );
		$this->assertLessThanOrEqual( 2, count( $res['rows'] ) );
		$this->assertSame( (int) ceil( $res['total'] / 2 ), $res['pages'] );
	}
}
