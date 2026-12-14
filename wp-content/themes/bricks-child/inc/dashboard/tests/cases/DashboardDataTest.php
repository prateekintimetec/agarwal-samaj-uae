<?php

use PHPUnit\Framework\TestCase;

/**
 * Module D is a read-only layer, so its risk surface is the data assembly
 * and — most importantly — the server-side visibility gating the build plan
 * (Section 2) requires to live in the data layer, not the template:
 *
 *   - payment history is OWNER-ONLY (a non-primary family member can never
 *     retrieve invoice rows, even another household member's)
 *   - a logged-out request gets nothing
 *   - membership coverage for a non-primary resolves to the PRIMARY's row
 *
 * Membership / payment rows are created through Agarwal_Membership_Sync (the
 * real Stripe-event path) so the fixtures match production shapes.
 */
final class DashboardDataTest extends TestCase {

	private array $user_ids       = array();
	private array $unit_ids       = array();
	private array $membership_ids = array();
	private array $payment_ids    = array();

	protected function tearDown(): void {
		global $wpdb;
		foreach ( $this->payment_ids as $id ) {
			$wpdb->delete( $wpdb->prefix . 'agarwal_payments', array( 'id' => $id ) );
		}
		$wpdb->query( "DELETE FROM {$wpdb->prefix}agarwal_payments WHERE user_id IN (0)" );
		foreach ( $this->membership_ids as $id ) {
			$wpdb->delete( $wpdb->prefix . 'agarwal_memberships', array( 'id' => $id ) );
		}
		foreach ( $this->unit_ids as $id ) {
			$wpdb->delete( Agarwal_Family::table_members(), array( 'family_unit_id' => $id ) );
			$wpdb->delete( Agarwal_Family::table_units(), array( 'id' => $id ) );
		}
		foreach ( $this->user_ids as $uid ) {
			// clean any payments/memberships keyed to a test user we might have missed
			$wpdb->delete( $wpdb->prefix . 'agarwal_payments', array( 'user_id' => $uid ) );
			$wpdb->delete( $wpdb->prefix . 'agarwal_memberships', array( 'user_id' => $uid ) );
			wp_delete_user( $uid );
		}
		$wpdb->query( "DELETE FROM {$wpdb->prefix}agarwal_audit_log" );

		$this->user_ids = $this->unit_ids = $this->membership_ids = $this->payment_ids = array();
		wp_set_current_user( 0 );
		parent::tearDown();
	}

	// -- fixtures ----------------------------------------------------

	private function make_user( string $role = 'non_paid_member' ): int {
		$id = wp_insert_user(
			array(
				'user_login'   => 'agarwal_dash_' . wp_generate_password( 8, false ),
				'user_email'   => 'dash-' . wp_generate_password( 6, false ) . '@example.com',
				'user_pass'    => wp_generate_password(),
				'display_name' => 'Dash Test ' . wp_generate_password( 4, false ),
				'role'         => $role,
			)
		);
		$this->user_ids[] = $id;
		return $id;
	}

	private function event( string $type, array $object ) {
		return json_decode( wp_json_encode( array( 'type' => $type, 'data' => array( 'object' => $object ) ) ) );
	}

	/** @return array{0:int,1:int[],2:int} [primary_id, member_ids, unit_id] */
	private function make_family( array $relations ): array {
		$primary = $this->make_user();
		$unit_id = Agarwal_Family::create_unit( $primary );
		$this->assertIsInt( $unit_id );
		$this->unit_ids[] = $unit_id;

		$members = array();
		foreach ( $relations as $relation ) {
			$m         = $this->make_user();
			$members[] = $m;
			$this->assertIsInt( Agarwal_Family::add_member( $unit_id, $m, $relation ) );
		}
		return array( $primary, $members, $unit_id );
	}

	private function activate_membership( int $primary_id, string $sub_id, string $plan = 'family_annual' ): void {
		Agarwal_Membership_Sync::handle_event(
			$this->event(
				'checkout.session.completed',
				array( 'id' => 'cs_' . $sub_id, 'subscription' => $sub_id, 'customer' => 'cus_' . $sub_id, 'metadata' => array( 'user_id' => (string) $primary_id, 'plan_id' => $plan ) )
			)
		);
		global $wpdb;
		$this->membership_ids[] = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}agarwal_memberships WHERE stripe_subscription_id = %s", $sub_id ) );
	}

	private function record_invoice( string $sub_id, string $invoice_id, int $fils = 35000 ): void {
		Agarwal_Membership_Sync::handle_event(
			$this->event( 'invoice.paid', array( 'id' => $invoice_id, 'subscription' => $sub_id, 'amount_paid' => $fils, 'currency' => 'aed', 'payment_intent' => 'pi_' . $invoice_id ) )
		);
		global $wpdb;
		$this->payment_ids[] = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}agarwal_payments WHERE stripe_invoice_id = %s", $invoice_id ) );
	}

	// -- logged-out / unknown --------------------------------------

	public function test_for_user_rejects_a_logged_out_request(): void {
		$result = Agarwal_Dashboard_Data::for_user( 0 );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'not_logged_in', $result->get_error_code() );
	}

	public function test_payment_history_returns_nothing_for_a_logged_out_request(): void {
		$history = Agarwal_Dashboard_Data::payment_history( 0 );
		$this->assertFalse( $history['visible'] );
		$this->assertSame( array(), $history['rows'] );
		$this->assertSame( '', $history['billed_to'] );
	}

	public function test_for_user_errors_on_an_unknown_user_id(): void {
		$result = Agarwal_Dashboard_Data::for_user( 99999999 );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'unknown_user', $result->get_error_code() );
	}

	// -- payment history is owner-only -----------------------------

	public function test_primary_sees_their_invoice_rows(): void {
		list( $primary ) = $this->make_family( array( 'wife', 'son' ) );
		$this->activate_membership( $primary, 'sub_owner_1' );
		$this->record_invoice( 'sub_owner_1', 'in_owner_1', 35000 );
		$this->record_invoice( 'sub_owner_1', 'in_owner_2', 35000 );

		$history = Agarwal_Dashboard_Data::payment_history( $primary );

		$this->assertTrue( $history['visible'] );
		$this->assertCount( 2, $history['rows'] );
		$this->assertEqualsWithDelta( 350.00, $history['rows'][0]['amount'], 0.001 );
		$this->assertSame( 'AED', $history['rows'][0]['currency'] );
		$this->assertSame( 'Paid', $history['rows'][0]['status_label'] );
	}

	public function test_non_primary_family_member_never_receives_invoice_rows(): void {
		list( $primary, $members ) = $this->make_family( array( 'wife', 'son' ) );
		$this->activate_membership( $primary, 'sub_gate_1' );
		$this->record_invoice( 'sub_gate_1', 'in_gate_1', 35000 );

		$spouse = $members[0];
		$history = Agarwal_Dashboard_Data::payment_history( $spouse );

		$this->assertFalse( $history['visible'], 'a non-primary must not see invoice-level rows' );
		$this->assertSame( array(), $history['rows'] );
		$this->assertNotSame( '', $history['billed_to'], 'they are told who it is billed to instead' );
		$this->assertSame( get_userdata( $primary )->display_name, $history['billed_to'] );
	}

	public function test_full_view_model_hides_payments_from_a_non_primary(): void {
		list( $primary, $members ) = $this->make_family( array( 'daughter' ) );
		$this->activate_membership( $primary, 'sub_vm_1' );
		$this->record_invoice( 'sub_vm_1', 'in_vm_1', 35000 );

		$data = Agarwal_Dashboard_Data::for_user( $members[0] );

		$this->assertIsArray( $data );
		$this->assertFalse( $data['payments']['visible'] );
		$this->assertSame( array(), $data['payments']['rows'] );
		$this->assertFalse( $data['can_manage_billing'], 'only the payer can open the billing portal' );
	}

	public function test_solo_registrant_owns_their_own_payment_history(): void {
		$solo = $this->make_user();
		$this->activate_membership( $solo, 'sub_solo_1', 'individual_annual' );
		$this->record_invoice( 'sub_solo_1', 'in_solo_1', 15000 );

		$history = Agarwal_Dashboard_Data::payment_history( $solo );
		$this->assertTrue( $history['visible'] );
		$this->assertCount( 1, $history['rows'] );
	}

	public function test_payment_history_renders_with_zero_rows(): void {
		$solo = $this->make_user();
		$this->activate_membership( $solo, 'sub_empty_1', 'individual_annual' );
		// no invoice recorded — webhook may not have fired locally

		$history = Agarwal_Dashboard_Data::payment_history( $solo );
		$this->assertTrue( $history['visible'] );
		$this->assertSame( array(), $history['rows'] );
	}

	// -- membership coverage resolution ---------------------------

	public function test_non_primary_coverage_resolves_to_the_primarys_membership(): void {
		list( $primary, $members ) = $this->make_family( array( 'wife', 'son', 'father' ) );
		$this->activate_membership( $primary, 'sub_cov_1', 'family_annual' );

		$data = Agarwal_Dashboard_Data::for_user( $members[1] ); // the son

		$this->assertIsArray( $data );
		$this->assertFalse( $data['is_primary'] );
		$this->assertTrue( $data['membership']['has_row'] );
		$this->assertFalse( $data['membership']['is_own'] );
		$this->assertTrue( $data['membership']['is_active'] );
		$this->assertSame( 'active', $data['membership']['status'] );
		$this->assertSame( get_userdata( $primary )->display_name, $data['membership']['held_by'] );
		$this->assertSame( 'family_annual', $data['membership']['plan_id'] );
	}

	public function test_primary_sees_their_own_membership_row(): void {
		list( $primary ) = $this->make_family( array( 'wife' ) );
		$this->activate_membership( $primary, 'sub_own_1', 'family_annual' );

		$data = Agarwal_Dashboard_Data::for_user( $primary );

		$this->assertTrue( $data['is_primary'] );
		$this->assertTrue( $data['membership']['is_own'] );
		$this->assertSame( '', $data['membership']['held_by'] );
		$this->assertTrue( $data['can_manage_billing'] );
	}

	public function test_member_with_no_membership_row_gets_a_clean_empty_view(): void {
		$solo = $this->make_user();
		$data = Agarwal_Dashboard_Data::for_user( $solo );

		$this->assertFalse( $data['membership']['has_row'] );
		$this->assertFalse( $data['membership']['is_active'] );
		$this->assertFalse( $data['can_manage_billing'] );
	}

	public function test_cancelled_primary_membership_shows_as_inactive_coverage_for_the_family(): void {
		list( $primary, $members ) = $this->make_family( array( 'wife' ) );
		$this->activate_membership( $primary, 'sub_cancel_1', 'family_annual' );
		Agarwal_Membership_Sync::handle_event( $this->event( 'customer.subscription.deleted', array( 'id' => 'sub_cancel_1' ) ) );

		$data = Agarwal_Dashboard_Data::for_user( $members[0] );
		$this->assertTrue( $data['membership']['has_row'] );
		$this->assertFalse( $data['membership']['is_active'] );
		$this->assertSame( 'Cancelled', $data['membership']['status_label'] );
	}

	// -- profile view --------------------------------------------

	public function test_profile_view_flags_an_incomplete_profile_and_lists_missing_fields(): void {
		$user = $this->make_user();
		update_user_meta( $user, Agarwal_Profile::META_PREFIX . 'native_city', 'Jaipur' );

		$data = Agarwal_Dashboard_Data::for_user( $user );

		$this->assertFalse( $data['profile']['is_complete'] );
		$this->assertNotEmpty( $data['profile']['missing_labels'] );
		$this->assertContains( 'Mobile Number', $data['profile']['missing_labels'] );
		// the one field we set is surfaced read-only
		$labels = wp_list_pluck( $data['profile']['fields'], 'label' );
		$this->assertContains( 'Native City (or Town) in India', $labels );
	}

	public function test_profile_view_never_lists_the_account_sourced_name_as_a_field_or_missing_item(): void {
		$user = $this->make_user();

		$data = Agarwal_Dashboard_Data::for_user( $user );

		// Never legitimately missing (Module B's approve() always sets the
		// account's first/last name) and never a duplicate "profile field" —
		// the dashboard already shows the real account name via display_name.
		$this->assertNotContains( 'Full Name', $data['profile']['missing_labels'] );
		$labels = wp_list_pluck( $data['profile']['fields'], 'label' );
		$this->assertNotContains( 'Full Name', $labels );
	}

	public function test_profile_view_resolves_select_option_labels(): void {
		$user = $this->make_user();
		update_user_meta( $user, Agarwal_Profile::META_PREFIX . 'current_status', 'business_owner' );

		$data   = Agarwal_Dashboard_Data::for_user( $user );
		$values = array();
		foreach ( $data['profile']['fields'] as $f ) {
			$values[ $f['key'] ] = $f['value'];
		}
		$this->assertSame( 'Business Owner', $values['current_status'] );
	}

	public function test_non_primary_can_self_complete_profile(): void {
		list( , $members ) = $this->make_family( array( 'son' ) );
		$data = Agarwal_Dashboard_Data::for_user( $members[0] );

		$this->assertTrue( $data['profile']['can_self_complete'], 'every family member now has their own profile to complete' );
	}

	public function test_non_primarys_profile_completeness_is_independent_of_the_primarys(): void {
		list( $primary, $members ) = $this->make_family( array( 'son' ) );
		// Fully fill in the DEPENDENT's own profile fields, but not the primary's.
		foreach ( Agarwal_Profile_Fields::get_fields() as $key => $field ) {
			if ( empty( $field['required'] ) || ! empty( $field['account_sourced'] ) ) {
				continue;
			}
			$value = 'gotra' === $key ? 'Garg' : ( 'uae_emirate' === $key ? 'Dubai' : ( 'native_state' === $key ? 'Rajasthan' : 'x' ) );
			update_user_meta( $members[0], Agarwal_Profile::META_PREFIX . $key, $value );
		}

		$data = Agarwal_Dashboard_Data::for_user( $members[0] );

		$this->assertTrue( $data['profile']['is_complete'], "the son's own fields are filled in, independent of the primary's" );
	}

	// -- onboarding_complete / top notice: owner-attributed, not the viewer's own step (family-member-profiles) --

	public function test_onboarding_complete_for_a_non_primary_reflects_the_primarys_own_step_not_their_own(): void {
		list( $primary, $members, $unit_id ) = $this->make_family( array( 'daughter' ) );

		$data = Agarwal_Dashboard_Data::for_user( $members[0] );
		$this->assertFalse( $data['onboarding_complete'], 'the primary has not finished registration yet' );

		Agarwal_Onboarding_State::set_step( $primary, Agarwal_Onboarding_State::STEP_COMPLETE );

		$data = Agarwal_Dashboard_Data::for_user( $members[0] );
		$this->assertTrue( $data['onboarding_complete'], "the primary is done, even though the daughter's own step never left STEP_INFO" );
		$this->assertSame( Agarwal_Onboarding_State::STEP_INFO, Agarwal_Onboarding_State::get_step( $members[0] ) );
	}

	public function test_onboarding_complete_for_a_primary_is_unaffected_by_this_change(): void {
		$primary = $this->make_user();
		$data    = Agarwal_Dashboard_Data::for_user( $primary );
		$this->assertFalse( $data['onboarding_complete'] );

		Agarwal_Onboarding_State::set_step( $primary, Agarwal_Onboarding_State::STEP_COMPLETE );
		$data = Agarwal_Dashboard_Data::for_user( $primary );
		$this->assertTrue( $data['onboarding_complete'] );
	}

	// -- family relational view (reusable by Directory) ----------

	public function test_family_view_lists_every_member_primary_first_with_relation_labels(): void {
		list( $primary, $members, $unit_id ) = $this->make_family( array( 'wife', 'son' ) );

		$view = Agarwal_Dashboard_Data::assemble_family_view( $unit_id, $members[0] );

		$this->assertCount( 3, $view['members'] );
		$this->assertTrue( $view['members'][0]['is_self'] );
		$this->assertSame( (int) $primary, $view['members'][0]['user_id'] );
		$this->assertSame( 'Primary Member', $view['members'][0]['relation_label'] );

		$relations = wp_list_pluck( $view['members'], 'relation_label' );
		$this->assertContains( 'Wife', $relations );
		$this->assertContains( 'Son', $relations );

		// "you" marker follows the viewer id
		$you = array_values( array_filter( $view['members'], fn( $m ) => $m['is_you'] ) );
		$this->assertCount( 1, $you );
		$this->assertSame( (int) $members[0], $you[0]['user_id'] );
	}

	public function test_family_view_is_shown_to_every_member_of_the_unit(): void {
		list( $primary, $members, $unit_id ) = $this->make_family( array( 'wife', 'daughter' ) );

		foreach ( array_merge( array( $primary ), $members ) as $viewer ) {
			$data = Agarwal_Dashboard_Data::for_user( $viewer );
			$this->assertNotNull( $data['family'] );
			$this->assertCount( 3, $data['family']['members'] );
		}
	}

	public function test_solo_member_has_no_family_section(): void {
		$solo = $this->make_user();
		$data = Agarwal_Dashboard_Data::for_user( $solo );
		$this->assertNull( $data['family'] );
	}

	// -- viewpoint-relative family view (family-member-profiles, Section 5) --

	public function test_assemble_family_view_defaults_to_primary_relative_labels_unchanged(): void {
		list( $primary, $members, $unit_id ) = $this->make_family( array( 'wife', 'son' ) );

		$view = Agarwal_Dashboard_Data::assemble_family_view( $unit_id, $primary );

		$this->assertCount( 3, $view['members'], 'no relative_to_user_id -> self row still included, same as before' );
	}

	public function test_assemble_family_view_relative_to_the_son_matches_acceptance_example(): void {
		list( $primary, $members, $unit_id ) = $this->make_family( array( 'wife', 'son', 'daughter' ) );
		list( $wife, $son, $daughter )       = $members;

		$view = Agarwal_Dashboard_Data::assemble_family_view( $unit_id, $son, $son );

		$this->assertCount( 3, $view['members'], "the son's own row is omitted" );

		$by_user = array();
		foreach ( $view['members'] as $m ) {
			$by_user[ $m['user_id'] ] = $m;
		}
		$this->assertArrayNotHasKey( $son, $by_user, 'no self-relation row when viewing your own family' );
		$this->assertSame( 'Father', $by_user[ $primary ]['relation_label'] );
		$this->assertSame( 'Mother', $by_user[ $wife ]['relation_label'] );
		$this->assertSame( 'Sister', $by_user[ $daughter ]['relation_label'] );
	}

	public function test_assemble_family_view_relative_to_the_primary_is_unchanged(): void {
		list( $primary, $members, $unit_id ) = $this->make_family( array( 'wife', 'son' ) );

		$view = Agarwal_Dashboard_Data::assemble_family_view( $unit_id, $primary, $primary );

		$labels = wp_list_pluck( $view['members'], 'relation_label', 'user_id' );
		$this->assertSame( 'Wife', $labels[ $members[0] ] );
		$this->assertSame( 'Son', $labels[ $members[1] ] );
	}
}
