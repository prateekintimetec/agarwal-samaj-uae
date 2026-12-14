<?php

use PHPUnit\Framework\TestCase;

/**
 * Module G directory risk surface (build plan Section 2):
 *
 *   - PRIMARIES ONLY are listed ("Only the primary member is surfaced in
 *     directory listings, per spec") and only while their membership resolves
 *     to active — a dependent, a lapsed primary, or a plain user never appears.
 *   - Field-visibility projection is SERVER-SIDE: a field group a viewer's
 *     role may not see is absent from the listing array, the single-profile
 *     array, AND the search-match set — never merely hidden.
 *   - Search / filter are gated: probing a hidden field returns the same
 *     "no result" as any miss, so a match can't confirm the value.
 *
 * Membership rows are inserted directly (status control) but always as the
 * one-row-per-primary shape Module C produces.
 */
final class DirectoryDataTest extends TestCase {

	private array $user_ids       = array();
	private array $unit_ids       = array();
	private array $membership_ids = array();

	protected function tearDown(): void {
		global $wpdb;
		foreach ( $this->membership_ids as $id ) {
			$wpdb->delete( $wpdb->prefix . 'agarwal_memberships', array( 'id' => $id ) );
		}
		foreach ( $this->unit_ids as $id ) {
			$wpdb->delete( Agarwal_Family::table_members(), array( 'family_unit_id' => $id ) );
			$wpdb->delete( Agarwal_Family::table_units(), array( 'id' => $id ) );
		}
		foreach ( $this->user_ids as $uid ) {
			$wpdb->delete( $wpdb->prefix . 'agarwal_memberships', array( 'user_id' => $uid ) );
			wp_delete_user( $uid );
		}
		$wpdb->query( "DELETE FROM {$wpdb->prefix}agarwal_audit_log" );
		$this->user_ids = $this->unit_ids = $this->membership_ids = array();
		wp_set_current_user( 0 );
		parent::tearDown();
	}

	// -- fixtures ----------------------------------------------------

	private function make_user( string $role = 'non_paid_member', string $name = '' ): int {
		$id = wp_insert_user(
			array(
				'user_login'   => 'agarwal_dir_' . wp_generate_password( 8, false ),
				'user_email'   => 'dir-' . wp_generate_password( 6, false ) . '@example.com',
				'user_pass'    => wp_generate_password(),
				'display_name' => $name ?: ( 'Dir Test ' . wp_generate_password( 4, false ) ),
				'role'         => $role,
			)
		);
		$this->user_ids[] = $id;
		return $id;
	}

	private function set_profile( int $user_id, array $meta ): void {
		foreach ( $meta as $key => $value ) {
			update_user_meta( $user_id, '_agarwal_profile_' . $key, $value );
		}
	}

	private function give_membership( int $user_id, string $status = 'active', string $plan = 'individual_annual' ): void {
		global $wpdb;
		$wpdb->insert(
			$wpdb->prefix . 'agarwal_memberships',
			array(
				'user_id'                => $user_id,
				'plan'                   => $plan,
				'status'                 => $status,
				'stripe_subscription_id' => 'sub_dir_' . wp_generate_password( 10, false ),
				'start_date'             => '2026-01-01',
				'end_date'               => '2027-01-01',
				'auto_renew'             => 1,
				'created_at'             => current_time( 'mysql' ),
			),
			array( '%d', '%s', '%s', '%s', '%s', '%s', '%d', '%s' )
		);
		$this->membership_ids[] = (int) $wpdb->insert_id;
	}

	/** @return array{0:int,1:int[],2:int} [primary_id, member_ids, unit_id] */
	private function make_family( array $relations, string $primary_name = '' ): array {
		$primary = $this->make_user( 'paid_member', $primary_name );
		$unit_id = Agarwal_Family::create_unit( $primary );
		$this->assertIsInt( $unit_id );
		$this->unit_ids[] = $unit_id;

		$members = array();
		foreach ( $relations as $relation ) {
			$m         = $this->make_user( 'paid_member' );
			$members[] = $m;
			$this->assertIsInt( Agarwal_Family::add_member( $unit_id, $m, $relation ) );
		}
		return array( $primary, $members, $unit_id );
	}

	/** A fully-populated active primary, ready to be projected. */
	private function make_full_primary( string $name = 'Full Primary' ): int {
		list( $primary ) = $this->make_family( array( 'wife', 'son' ), $name );
		$this->give_membership( $primary, 'active', 'family_annual' );
		$this->set_profile(
			$primary,
			array(
				'gotra'                 => 'Bansal',
				'uae_emirate'           => 'Dubai',
				'native_city'           => 'Hisar',
				'native_state'          => 'Haryana',
				'current_status'        => 'business_owner',
				'designation_role'      => 'Managing Director',
				'company_name'          => 'Acme Trading LLC',
				'linkedin_url'          => 'https://linkedin.com/in/fullprimary',
				'mobile_number'         => '+971500000001',
				'whatsapp_number'       => '+971500000002',
				'date_of_birth'         => '1980-06-15',
				'blood_group'           => 'O+',
			)
		);
		return $primary;
	}

	private function names( array $listing ): array {
		return array_map( static fn( $e ) => $e['name'], $listing['entries'] );
	}

	// -- name is a single source of truth --------------------------

	/**
	 * Regression test for the "completely different user" bug: the directory
	 * used to read `_agarwal_profile_full_name_emirates_id`, a re-typed value
	 * with no link back to the account. If that meta is stale or diverged
	 * from the account (e.g. from data recorded before this fix), it must
	 * never resurface — the directory now always reads the WP account.
	 */
	public function test_directory_name_comes_from_the_account_not_a_stale_profile_meta_value(): void {
		$primary = $this->make_full_primary( 'Correct Account Name' );
		update_user_meta( $primary, '_agarwal_profile_full_name_emirates_id', 'Completely Different Person' );

		$listing = Agarwal_Directory_Data::listing( array( 'per_page' => 100 ), 0 );
		$names   = $this->names( $listing );

		$this->assertContains( 'Correct Account Name', $names );
		$this->assertNotContains( 'Completely Different Person', $names );
	}

	// -- who appears ----------------------------------------------

	public function test_only_active_primaries_are_listed(): void {
		$active   = $this->make_full_primary( 'Active Primary' );
		$lapsed   = $this->make_user( 'non_paid_member', 'Lapsed Primary' );
		$this->give_membership( $lapsed, 'cancelled', 'individual_annual' );
		$this->make_user( 'non_paid_member', 'Never Paid' ); // no membership row at all

		$listing = Agarwal_Directory_Data::listing( array( 'per_page' => 100 ), 0 );
		$names   = $this->names( $listing );

		$this->assertContains( 'Active Primary', $names );
		$this->assertNotContains( 'Lapsed Primary', $names );
		$this->assertNotContains( 'Never Paid', $names );
		$this->assertContains( $active, wp_list_pluck( $listing['entries'], 'user_id' ) );
		$this->assertNotContains( $lapsed, wp_list_pluck( $listing['entries'], 'user_id' ) );
		// every listed row is an active/trialing primary (no lapsed/dependent rows)
		foreach ( $listing['entries'] as $e ) {
			$this->assertIsArray( Agarwal_Directory_Data::profile( $e['user_id'], 0 ), 'listed id ' . $e['user_id'] . ' must resolve as a directory profile' );
		}
	}

	public function test_dependent_family_members_never_leak_into_the_listing(): void {
		list( $primary, $members ) = $this->make_family( array( 'wife', 'son' ), 'The Primary' );
		$this->give_membership( $primary, 'active', 'family_annual' );

		$listing = Agarwal_Directory_Data::listing( array( 'per_page' => 100 ), 0 );
		$ids     = wp_list_pluck( $listing['entries'], 'user_id' );

		$this->assertContains( $primary, $ids );
		foreach ( $members as $m ) {
			$this->assertNotContains( $m, $ids, 'a non-self family member must never be a listing entry' );
		}
	}

	// -- projection per role ------------------------------------

	public function test_logged_out_projection_is_name_and_gotra_only(): void {
		$this->make_full_primary();

		$listing = Agarwal_Directory_Data::listing( array(), 0 );
		$entry   = $listing['entries'][0];

		$this->assertSame( Agarwal_Directory_Visibility::ROLE_LOGGED_OUT, $listing['role'] );
		$this->assertArrayHasKey( 'name', $entry );
		$this->assertArrayHasKey( 'gotra', $entry );
		foreach ( array( 'emirate', 'native_place', 'current_status', 'designation', 'company', 'linkedin', 'email', 'age', 'family', 'private' ) as $hidden ) {
			$this->assertArrayNotHasKey( $hidden, $entry, "$hidden must be absent for a logged-out viewer" );
		}
	}

	public function test_non_paid_projection_adds_location_but_not_contact_or_family(): void {
		$this->make_full_primary();
		$viewer = $this->make_user( 'non_paid_member' );

		$listing = Agarwal_Directory_Data::listing( array(), $viewer );
		$entry   = $listing['entries'][0];

		$this->assertSame( Agarwal_Directory_Visibility::ROLE_NON_PAID, $listing['role'] );
		foreach ( array( 'name', 'gotra', 'emirate', 'native_place', 'current_status' ) as $shown ) {
			$this->assertArrayHasKey( $shown, $entry );
		}
		foreach ( array( 'designation', 'company', 'linkedin', 'email', 'age', 'family', 'private' ) as $hidden ) {
			$this->assertArrayNotHasKey( $hidden, $entry, "$hidden must be hidden from a non-paying member" );
		}
	}

	public function test_paid_projection_adds_profession_contact_and_family(): void {
		$this->make_full_primary();
		$viewer = $this->make_user( 'paid_member' );

		$listing = Agarwal_Directory_Data::listing( array(), $viewer );
		$entry   = $listing['entries'][0];

		$this->assertSame( Agarwal_Directory_Visibility::ROLE_PAID, $listing['role'] );
		foreach ( array( 'designation', 'company', 'linkedin', 'email', 'age', 'family' ) as $shown ) {
			$this->assertArrayHasKey( $shown, $entry );
		}
		$this->assertArrayNotHasKey( 'private', $entry, 'private bundle is administrator-only' );
		$this->assertTrue( $entry['family']['in_family'] );
		$this->assertSame( 3, $entry['family']['size'] );
	}

	public function test_admin_projection_includes_the_private_bundle(): void {
		$this->make_full_primary();
		$admin = $this->make_user( 'administrator' );

		$listing = Agarwal_Directory_Data::listing( array(), $admin );
		$entry   = $listing['entries'][0];

		$this->assertSame( Agarwal_Directory_Visibility::ROLE_ADMIN, $listing['role'] );
		$this->assertArrayHasKey( 'private', $entry );
		$private_labels = wp_list_pluck( $entry['private'], 'label' );
		$this->assertContains( 'Blood group', $private_labels );
		$this->assertContains( 'Date of birth', $private_labels );
	}

	// -- single-profile path -----------------------------------

	public function test_profile_projects_the_same_field_set_as_the_listing(): void {
		$primary = $this->make_full_primary();
		$viewer  = $this->make_user( 'non_paid_member' );

		$profile = Agarwal_Directory_Data::profile( $primary, $viewer );

		$this->assertIsArray( $profile );
		$this->assertArrayHasKey( 'emirate', $profile );
		$this->assertArrayNotHasKey( 'email', $profile );
		$this->assertArrayNotHasKey( 'private', $profile );
	}

	public function test_profile_shows_the_full_relational_family_to_a_paid_viewer(): void {
		$primary = $this->make_full_primary( 'Head Of Household' );
		$viewer  = $this->make_user( 'paid_member' );

		$profile = Agarwal_Directory_Data::profile( $primary, $viewer );

		$this->assertArrayHasKey( 'family', $profile );
		$this->assertCount( 3, $profile['family']['members'] );
		$relations = wp_list_pluck( $profile['family']['members'], 'relation_label' );
		$this->assertContains( 'Primary Member', $relations );
		$this->assertContains( 'Wife', $relations );
		$this->assertContains( 'Son', $relations );
	}

	public function test_profile_returns_the_same_error_for_a_dependent_of_an_inactive_household_lapsed_missing_and_plain_users(): void {
		list( $primary, $members ) = $this->make_family( array( 'wife' ), 'A Primary' );
		// primary has NO active membership here — the household isn't eligible yet.

		$lapsed = $this->make_user( 'non_paid_member' );
		$this->give_membership( $lapsed, 'expired' );

		$plain = $this->make_user( 'non_paid_member' );

		foreach ( array( $members[0], $lapsed, $plain, 99999999 ) as $target ) {
			$result = Agarwal_Directory_Data::profile( $target, 0 );
			$this->assertInstanceOf( WP_Error::class, $result, "id $target must not resolve to a profile" );
			$this->assertSame( 'not_in_directory', $result->get_error_code() );
		}
	}

	// -- non-primary family members get their own reachable profile (family-member-profiles, Section 3) --

	public function test_profile_resolves_for_a_dependent_of_an_active_household(): void {
		list( $primary, $members ) = $this->make_family( array( 'wife' ), 'A Primary' );
		$this->give_membership( $primary, 'active', 'family_annual' );

		$profile = Agarwal_Directory_Data::profile( $members[0], 0 );

		$this->assertIsArray( $profile );
		$this->assertSame( $members[0], $profile['user_id'] );
	}

	public function test_dependent_profile_still_errors_while_the_household_is_not_yet_active(): void {
		list( $primary, $members ) = $this->make_family( array( 'son' ), 'Waiting Primary' );
		// no membership row at all yet

		$result = Agarwal_Directory_Data::profile( $members[0], 0 );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'not_in_directory', $result->get_error_code() );
	}

	public function test_dependent_profile_reads_their_own_account_and_meta_not_the_primarys(): void {
		list( $primary, $members ) = $this->make_family( array( 'daughter' ), 'The Primary' );
		$this->give_membership( $primary, 'active', 'family_annual' );
		$this->set_profile( $members[0], array( 'uae_emirate' => 'Abu Dhabi' ) );
		$this->set_profile( $primary, array( 'uae_emirate' => 'Dubai' ) );

		$viewer  = $this->make_user( 'non_paid_member' );
		$profile = Agarwal_Directory_Data::profile( $members[0], $viewer );

		$this->assertSame( 'Abu Dhabi', $profile['emirate'], "the dependent's own profile meta, not the primary's" );
	}

	public function test_dependent_profile_flags_incomplete_when_they_have_not_filled_it_in(): void {
		list( $primary, $members ) = $this->make_family( array( 'son' ), 'Flag Primary' );
		$this->give_membership( $primary, 'active', 'family_annual' );

		$profile = Agarwal_Directory_Data::profile( $members[0], 0 );

		$this->assertTrue( $profile['profile_incomplete'], "the son hasn't filled in his own required profile fields yet" );
	}

	public function test_dependent_profile_not_flagged_incomplete_once_they_fill_required_fields(): void {
		list( $primary, $members ) = $this->make_family( array( 'son' ), 'Complete Primary' );
		$this->give_membership( $primary, 'active', 'family_annual' );
		$this->set_profile(
			$members[0],
			array(
				'mobile_number'    => '+971500000010',
				'date_of_birth'    => '2001-01-01',
				'uae_emirate'      => 'Dubai',
				'native_city'      => 'Hisar',
				'native_state'     => 'Haryana',
				'gotra'            => 'Bansal',
				'current_status'   => 'student',
				'designation_role' => 'Student',
				'company_name'     => 'N/A',
			)
		);

		$profile = Agarwal_Directory_Data::profile( $members[0], 0 );

		$this->assertFalse( $profile['profile_incomplete'] );
	}

	public function test_a_primarys_own_profile_is_never_flagged_incomplete_once_they_are_eligible(): void {
		$primary = $this->make_full_primary();
		$profile = Agarwal_Directory_Data::profile( $primary, 0 );
		$this->assertFalse( $profile['profile_incomplete'] );
	}

	public function test_dependent_never_becomes_a_listing_entry_even_once_eligible(): void {
		list( $primary, $members ) = $this->make_family( array( 'wife' ), 'Still Listing Primary' );
		$this->give_membership( $primary, 'active', 'family_annual' );

		$this->assertIsArray( Agarwal_Directory_Data::profile( $members[0], 0 ), 'reachable via ?member=<id>' );

		$listing = Agarwal_Directory_Data::listing( array( 'per_page' => 100 ), 0 );
		$this->assertNotContains( $members[0], wp_list_pluck( $listing['entries'], 'user_id' ), 'the listing itself stays primaries-only' );
	}

	// -- family member entries carry a user_id (linkable) + are kinship-relative (Section 5) --

	public function test_family_members_in_the_full_view_carry_their_own_user_id(): void {
		$primary = $this->make_full_primary( 'Linkable Primary' );
		$viewer  = $this->make_user( 'paid_member' );

		$profile = Agarwal_Directory_Data::profile( $primary, $viewer );

		foreach ( $profile['family']['members'] as $m ) {
			$this->assertArrayHasKey( 'user_id', $m );
			$this->assertGreaterThan( 0, $m['user_id'] );
		}
	}

	public function test_dependents_own_profile_shows_family_relative_to_them_not_the_primary(): void {
		list( $primary, $members ) = $this->make_family( array( 'wife', 'son', 'daughter' ), 'Kinship Primary' );
		$this->give_membership( $primary, 'active', 'family_annual' );
		list( $wife, $son, $daughter ) = $members;

		$viewer  = $this->make_user( 'paid_member' );
		$profile = Agarwal_Directory_Data::profile( $son, $viewer );

		$by_user = array();
		foreach ( $profile['family']['members'] as $m ) {
			$by_user[ $m['user_id'] ] = $m['relation_label'];
		}
		$this->assertArrayNotHasKey( $son, $by_user, "the son's own row is omitted from his own family section" );
		$this->assertSame( 'Father', $by_user[ $primary ] );
		$this->assertSame( 'Mother', $by_user[ $wife ] );
		$this->assertSame( 'Sister', $by_user[ $daughter ] );
	}

	// -- search is gated to visible fields ---------------------

	public function test_search_by_name_works_for_every_role(): void {
		$primary = $this->make_full_primary( 'Zephyr Uniquename' );

		foreach ( array( 0, $this->make_user( 'non_paid_member' ), $this->make_user( 'paid_member' ), $this->make_user( 'administrator' ) ) as $viewer ) {
			$listing = Agarwal_Directory_Data::listing( array( 'search' => 'Zephyr Uniquename' ), $viewer );
			$this->assertSame( array( $primary ), wp_list_pluck( $listing['entries'], 'user_id' ), "viewer $viewer should find by name" );
		}
	}

	public function test_non_paid_cannot_find_a_member_by_a_hidden_company_name(): void {
		$this->make_full_primary( 'Hidden Co Person' ); // company_name = 'Acme Trading LLC'

		$non_paid = $this->make_user( 'non_paid_member' );
		$paid     = $this->make_user( 'paid_member' );

		$hidden = Agarwal_Directory_Data::listing( array( 'search' => 'Acme Trading' ), $non_paid );
		$this->assertEmptyListing( $hidden );

		$found = Agarwal_Directory_Data::listing( array( 'search' => 'Acme Trading' ), $paid );
		$this->assertCount( 1, $found['entries'], 'a paid member CAN search company' );
	}

	public function test_logged_out_cannot_probe_a_hidden_city_via_search(): void {
		$this->make_full_primary( 'City Probe Person' ); // native_city = 'Hisar'

		$probe = Agarwal_Directory_Data::listing( array( 'search' => 'Hisar' ), 0 );
		$this->assertCount( 0, $probe['entries'], 'city is not searchable for a logged-out viewer' );

		$non_paid = $this->make_user( 'non_paid_member' );
		$ok       = Agarwal_Directory_Data::listing( array( 'search' => 'Hisar' ), $non_paid );
		$this->assertCount( 1, $ok['entries'], 'a member CAN search native place' );
	}

	public function test_logged_out_can_still_search_the_visible_gotra(): void {
		$this->make_full_primary( 'Gotra Search Person' ); // gotra = 'Bansal'
		$listing = Agarwal_Directory_Data::listing( array( 'search' => 'Bansal' ), 0 );
		$this->assertCount( 1, $listing['entries'] );
	}

	// -- filters are gated ------------------------------------

	public function test_emirate_filter_is_dropped_for_a_viewer_who_cannot_see_emirate(): void {
		$dubai = $this->make_full_primary( 'Dubai Person' );          // Dubai
		$shj   = $this->make_full_primary( 'Sharjah Person' );
		$this->set_profile( $shj, array( 'uae_emirate' => 'Sharjah' ) );

		// logged-out cannot see emirate → the filter param is ignored, both appear
		$filtered = Agarwal_Directory_Data::listing( array( 'emirate' => 'Dubai', 'per_page' => 100 ), 0 );
		$this->assertSame( '', $filtered['emirate'], 'the gated filter is cleared' );
		$this->assertGreaterThanOrEqual( 2, count( $filtered['entries'] ) );

		// a non-paying member CAN see + use it
		$non_paid = $this->make_user( 'non_paid_member' );
		$scoped   = Agarwal_Directory_Data::listing( array( 'emirate' => 'Dubai', 'per_page' => 100 ), $non_paid );
		$scoped_names = $this->names( $scoped );
		$this->assertContains( 'Dubai Person', $scoped_names );
		$this->assertNotContains( 'Sharjah Person', $scoped_names );
	}

	public function test_gotra_filter_narrows_results_for_a_member(): void {
		$b = $this->make_full_primary( 'Bansal One' ); // Bansal
		$g = $this->make_full_primary( 'Garg One' );
		$this->set_profile( $g, array( 'gotra' => 'Garg' ) );

		$non_paid = $this->make_user( 'non_paid_member' );
		$listing  = Agarwal_Directory_Data::listing( array( 'gotra' => 'Garg', 'per_page' => 100 ), $non_paid );
		$names    = $this->names( $listing );

		$this->assertContains( 'Garg One', $names );
		$this->assertNotContains( 'Bansal One', $names );
	}

	// -- pagination -------------------------------------------

	public function test_pagination_splits_the_result_set(): void {
		for ( $i = 0; $i < 5; $i++ ) {
			$this->make_full_primary( sprintf( 'Page Person %02d', $i ) );
		}

		$p1 = Agarwal_Directory_Data::listing( array( 'per_page' => 2, 'page' => 1 ), $this->make_user( 'administrator' ) );
		$this->assertCount( 2, $p1['entries'] );
		$this->assertGreaterThanOrEqual( 3, $p1['pages'] );
		$this->assertGreaterThanOrEqual( 5, $p1['total'] );

		$p3 = Agarwal_Directory_Data::listing( array( 'per_page' => 2, 'page' => 3 ), $this->make_user( 'administrator' ) );
		$this->assertNotEmpty( $p3['entries'] );
		$this->assertNotSame(
			wp_list_pluck( $p1['entries'], 'user_id' ),
			wp_list_pluck( $p3['entries'], 'user_id' )
		);
	}

	// -- tiny helper -----------------------------------------

	private function assertEmptyListing( array $listing ): void {
		$this->assertCount( 0, $listing['entries'] );
		$this->assertSame( 0, (int) $listing['total'] );
	}
}
