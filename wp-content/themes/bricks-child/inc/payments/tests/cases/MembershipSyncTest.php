<?php

use PHPUnit\Framework\TestCase;

/**
 * Feeds Agarwal_Membership_Sync hand-built objects shaped like decoded
 * Stripe webhook JSON — this is the "mocked webhook payloads locally"
 * strategy from ENVIRONMENT.md, applied as PHPUnit coverage.
 */
final class MembershipSyncTest extends TestCase {

	private array $user_ids       = array();
	private array $membership_ids = array();
	private array $payment_ids    = array();
	private array $unit_ids       = array();

	protected function tearDown(): void {
		global $wpdb;
		foreach ( $this->payment_ids as $id ) {
			$wpdb->delete( $wpdb->prefix . 'agarwal_payments', array( 'id' => $id ) );
		}
		foreach ( $this->membership_ids as $id ) {
			$wpdb->delete( $wpdb->prefix . 'agarwal_memberships', array( 'id' => $id ) );
		}
		foreach ( $this->unit_ids as $id ) {
			$wpdb->delete( Agarwal_Family::table_members(), array( 'family_unit_id' => $id ) );
			$wpdb->delete( Agarwal_Family::table_units(), array( 'id' => $id ) );
		}
		foreach ( $this->user_ids as $uid ) {
			wp_delete_user( $uid );
		}
		$this->user_ids       = array();
		$this->membership_ids = array();
		$this->payment_ids    = array();
		$this->unit_ids       = array();
		$wpdb->query( "DELETE FROM {$wpdb->prefix}agarwal_audit_log" );
		parent::tearDown();
	}

	private function make_user() {
		$id = wp_insert_user(
			array(
				'user_login' => 'agarwal_sync_test_' . wp_generate_password( 8, false ),
				'user_email' => 'sync-' . wp_generate_password( 6, false ) . '@example.com',
				'user_pass'  => wp_generate_password(),
				'role'       => 'non_paid_member',
			)
		);
		$this->user_ids[] = $id;
		return $id;
	}

	/**
	 * Deep-converts nested arrays to objects (json_decode(json_encode())
	 * roundtrip) so this matches what real webhook JSON decodes to — a
	 * shallow (object) cast leaves nested assoc arrays as arrays, which
	 * isn't what Agarwal_Membership_Sync's ->metadata->user_id access expects.
	 */
	private function event( $type, $object ) {
		return json_decode( wp_json_encode( array( 'type' => $type, 'data' => array( 'object' => $object ) ) ) );
	}

	private function membership_row_for_user( $user_id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}agarwal_memberships WHERE user_id = %d", $user_id ) );
	}

	private function latest_audit_row( $action ) {
		global $wpdb;
		return $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$wpdb->prefix}agarwal_audit_log WHERE module = 'payments' AND action = %s ORDER BY id DESC LIMIT 1",
				$action
			)
		);
	}

	public function test_checkout_completed_creates_active_membership_and_promotes_role() {
		$user_id = $this->make_user();

		$handled = Agarwal_Membership_Sync::handle_event(
			$this->event(
				'checkout.session.completed',
				array(
					'id'           => 'cs_test_123',
					'subscription' => 'sub_test_123',
					'metadata'     => array( 'user_id' => (string) $user_id, 'plan_id' => 'individual_annual' ),
				)
			)
		);

		$this->assertTrue( $handled );

		$row = $this->membership_row_for_user( $user_id );
		$this->assertNotNull( $row );
		$this->membership_ids[] = $row->id;

		$this->assertSame( 'active', $row->status );
		$this->assertSame( 'individual_annual', $row->plan );
		$this->assertSame( 'sub_test_123', $row->stripe_subscription_id );

		$user = get_userdata( $user_id );
		$this->assertContains( 'paid_member', $user->roles );
		$this->assertSame( Agarwal_Onboarding_State::STEP_COMPLETE, Agarwal_Onboarding_State::get_step( $user_id ) );
	}

	public function test_activate_from_checkout_session_works_with_a_retrieved_session_object() {
		// Agarwal_Payment_Return hands this method a Session retrieved from the
		// API (not a webhook envelope) — same shape, no {type,data:{object}} wrapper.
		$user_id = $this->make_user();

		$session = json_decode(
			wp_json_encode(
				array(
					'id'             => 'cs_test_returned_1',
					'payment_status' => 'paid',
					'subscription'   => 'sub_returned_1',
					'metadata'       => array( 'user_id' => (string) $user_id, 'plan_id' => 'family_annual' ),
				)
			)
		);

		$membership_id = Agarwal_Membership_Sync::activate_from_checkout_session( $session );
		$this->assertIsInt( $membership_id );
		$this->assertGreaterThan( 0, $membership_id );
		$this->membership_ids[] = $membership_id;

		$row = $this->membership_row_for_user( $user_id );
		$this->assertSame( 'active', $row->status );
		$this->assertSame( 'family_annual', $row->plan );
		$this->assertContains( 'paid_member', get_userdata( $user_id )->roles );
		$this->assertSame( Agarwal_Onboarding_State::STEP_COMPLETE, Agarwal_Onboarding_State::get_step( $user_id ) );

		// Idempotent — calling again (webhook then arrives) must not duplicate.
		Agarwal_Membership_Sync::activate_from_checkout_session( $session );
		global $wpdb;
		$count = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}agarwal_memberships WHERE user_id = %d", $user_id ) );
		$this->assertSame( 1, $count );
	}

	public function test_activate_from_checkout_session_handles_an_expanded_subscription_object() {
		// Regression: if a caller passes a Session whose ->subscription is an
		// object (Stripe `expand`), the id string must still land in the row —
		// previously it was stored empty, breaking dedup and the billing portal.
		$user_id = $this->make_user();

		$session = json_decode(
			wp_json_encode(
				array(
					'id'             => 'cs_expanded_1',
					'payment_status' => 'paid',
					'customer'       => 'cus_exp_1',
					'subscription'   => array( 'id' => 'sub_expanded_1', 'status' => 'active' ),
					'metadata'       => array( 'user_id' => (string) $user_id, 'plan_id' => 'individual_annual' ),
				)
			)
		);

		$mid = Agarwal_Membership_Sync::activate_from_checkout_session( $session );
		$this->membership_ids[] = $mid;

		$row = $this->membership_row_for_user( $user_id );
		$this->assertSame( 'sub_expanded_1', $row->stripe_subscription_id );
	}

	public function test_activate_from_checkout_session_without_metadata_returns_zero() {
		$session = json_decode( wp_json_encode( array( 'id' => 'cs_no_meta', 'metadata' => array() ) ) );
		$this->assertSame( 0, Agarwal_Membership_Sync::activate_from_checkout_session( $session ) );
	}

	public function test_checkout_completed_captures_the_stripe_customer_id() {
		$user_id = $this->make_user();

		Agarwal_Membership_Sync::handle_event(
			$this->event(
				'checkout.session.completed',
				array(
					'id'           => 'cs_cust_1',
					'customer'     => 'cus_TEST123',
					'subscription' => 'sub_cust_1',
					'metadata'     => array( 'user_id' => (string) $user_id, 'plan_id' => 'individual_annual' ),
				)
			)
		);

		$row = $this->membership_row_for_user( $user_id );
		$this->membership_ids[] = $row->id;

		$this->assertSame( 'cus_TEST123', get_user_meta( $user_id, Agarwal_Membership_Sync::META_STRIPE_CUSTOMER, true ) );
		$this->assertSame( 'cus_TEST123', Agarwal_Membership::stripe_customer_id( $user_id ), 'read helper returns the stored id without an API call' );
	}

	public function test_checkout_completed_never_demotes_an_administrator() {
		// An admin running through onboarding/checkout during QA must keep
		// wp-admin access — WP_User::set_role() replaces all roles.
		$admin_id = wp_insert_user(
			array(
				'user_login' => 'agarwal_sync_admin_' . wp_generate_password( 8, false ),
				'user_email' => 'sync-admin-' . wp_generate_password( 6, false ) . '@example.com',
				'user_pass'  => wp_generate_password(),
				'role'       => 'administrator',
			)
		);
		$this->user_ids[] = $admin_id;

		Agarwal_Membership_Sync::handle_event(
			$this->event(
				'checkout.session.completed',
				array( 'id' => 'cs_admin_1', 'subscription' => 'sub_admin_1', 'metadata' => array( 'user_id' => (string) $admin_id, 'plan_id' => 'individual_annual' ) )
			)
		);

		$row = $this->membership_row_for_user( $admin_id );
		$this->assertNotNull( $row, 'membership row is still created for an admin' );
		$this->membership_ids[] = $row->id;
		$this->assertSame( 'active', $row->status );

		$roles = get_userdata( $admin_id )->roles;
		$this->assertContains( 'administrator', $roles, 'admin must NOT be demoted by membership activation' );
		$this->assertNotContains( 'paid_member', $roles );
	}

	public function test_checkout_completed_without_metadata_is_a_noop() {
		$handled = Agarwal_Membership_Sync::handle_event(
			$this->event( 'checkout.session.completed', array( 'id' => 'cs_test_no_meta', 'metadata' => array() ) )
		);
		$this->assertTrue( $handled, 'Event type is still recognized/handled even though it does nothing' );

		global $wpdb;
		$count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}agarwal_memberships WHERE stripe_subscription_id IS NULL" );
		$this->assertSame( 0, $count );
	}

	public function test_invoice_paid_records_payment_in_aed_and_links_membership() {
		$user_id = $this->make_user();

		Agarwal_Membership_Sync::handle_event(
			$this->event(
				'checkout.session.completed',
				array( 'id' => 'cs_1', 'subscription' => 'sub_paid_1', 'metadata' => array( 'user_id' => (string) $user_id, 'plan_id' => 'individual_annual' ) )
			)
		);
		$membership = $this->membership_row_for_user( $user_id );
		$this->membership_ids[] = $membership->id;

		Agarwal_Membership_Sync::handle_event(
			$this->event(
				'invoice.paid',
				array(
					'id'             => 'in_test_1',
					'subscription'   => 'sub_paid_1',
					'amount_paid'    => 15000, // 150.00 AED in fils
					'currency'       => 'aed',
					'payment_intent' => 'pi_test_1',
				)
			)
		);

		global $wpdb;
		$payment = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}agarwal_payments WHERE stripe_invoice_id = %s", 'in_test_1' ) );
		$this->assertNotNull( $payment );
		$this->payment_ids[] = $payment->id;

		$this->assertEqualsWithDelta( 150.00, (float) $payment->amount, 0.001 );
		$this->assertSame( 'AED', $payment->currency );
		$this->assertSame( 'succeeded', $payment->status );
		$this->assertSame( (int) $membership->id, (int) $payment->membership_id );

		// The audit row carries the payment row id + structured meta, not just
		// a free-text description (audit-coverage.md, entry-quality obs. 1).
		$audit = $this->latest_audit_row( 'payment_recorded' );
		$this->assertNotNull( $audit );
		$this->assertSame( 'payment', $audit->object_type );
		$this->assertGreaterThan( 0, (int) $audit->object_id );
		$this->assertSame( (int) $payment->id, (int) $audit->object_id );
		$meta = json_decode( $audit->meta_json, true );
		$this->assertIsArray( $meta );
		$this->assertArrayHasKey( 'amount', $meta );
		$this->assertArrayHasKey( 'currency', $meta );
		$this->assertArrayHasKey( 'stripe_invoice_id', $meta );
		$this->assertEqualsWithDelta( 150.00, (float) $meta['amount'], 0.001 );
		$this->assertSame( 'AED', $meta['currency'] );
		$this->assertSame( 'in_test_1', $meta['stripe_invoice_id'] );
	}

	public function test_invoice_payment_failed_records_failed_payment_without_changing_membership_status() {
		$user_id = $this->make_user();

		Agarwal_Membership_Sync::handle_event(
			$this->event( 'checkout.session.completed', array( 'id' => 'cs_2', 'subscription' => 'sub_fail_1', 'metadata' => array( 'user_id' => (string) $user_id, 'plan_id' => 'individual_annual' ) ) )
		);
		$membership = $this->membership_row_for_user( $user_id );
		$this->membership_ids[] = $membership->id;

		Agarwal_Membership_Sync::handle_event(
			$this->event( 'invoice.payment_failed', array( 'id' => 'in_fail_1', 'subscription' => 'sub_fail_1', 'amount_due' => 15000, 'currency' => 'aed' ) )
		);

		global $wpdb;
		$payment = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}agarwal_payments WHERE stripe_invoice_id = %s", 'in_fail_1' ) );
		$this->assertNotNull( $payment );
		$this->payment_ids[] = $payment->id;
		$this->assertSame( 'failed', $payment->status );

		$after = $this->membership_row_for_user( $user_id );
		$this->assertSame( 'active', $after->status, 'Stripe handles retry/dunning — status should be untouched by a failed invoice' );

		// Same enrichment as the paid path (audit-coverage.md, obs. 1).
		$audit = $this->latest_audit_row( 'payment_failed' );
		$this->assertNotNull( $audit );
		$this->assertSame( 'payment', $audit->object_type );
		$this->assertGreaterThan( 0, (int) $audit->object_id );
		$this->assertSame( (int) $payment->id, (int) $audit->object_id );
		$meta = json_decode( $audit->meta_json, true );
		$this->assertIsArray( $meta );
		$this->assertArrayHasKey( 'amount', $meta );
		$this->assertArrayHasKey( 'currency', $meta );
		$this->assertArrayHasKey( 'stripe_invoice_id', $meta );
		$this->assertEqualsWithDelta( 150.00, (float) $meta['amount'], 0.001 );
		$this->assertSame( 'AED', $meta['currency'] );
		$this->assertSame( 'in_fail_1', $meta['stripe_invoice_id'] );
	}

	public function test_subscription_updated_syncs_status_and_end_date() {
		$user_id = $this->make_user();
		Agarwal_Membership_Sync::handle_event(
			$this->event( 'checkout.session.completed', array( 'id' => 'cs_3', 'subscription' => 'sub_upd_1', 'metadata' => array( 'user_id' => (string) $user_id, 'plan_id' => 'individual_annual' ) ) )
		);
		$membership = $this->membership_row_for_user( $user_id );
		$this->membership_ids[] = $membership->id;

		$period_end = time() + 30 * DAY_IN_SECONDS;
		Agarwal_Membership_Sync::handle_event(
			$this->event( 'customer.subscription.updated', array( 'id' => 'sub_upd_1', 'status' => 'past_due', 'current_period_end' => $period_end, 'cancel_at_period_end' => false ) )
		);

		$after = $this->membership_row_for_user( $user_id );
		$this->assertSame( 'past_due', $after->status );
		$this->assertSame( gmdate( 'Y-m-d', $period_end ), $after->end_date );
	}

	public function test_subscription_deleted_cancels_membership_and_demotes_role() {
		$user_id = $this->make_user();
		Agarwal_Membership_Sync::handle_event(
			$this->event( 'checkout.session.completed', array( 'id' => 'cs_4', 'subscription' => 'sub_del_1', 'metadata' => array( 'user_id' => (string) $user_id, 'plan_id' => 'individual_annual' ) ) )
		);
		$membership = $this->membership_row_for_user( $user_id );
		$this->membership_ids[] = $membership->id;
		$this->assertContains( 'paid_member', get_userdata( $user_id )->roles );

		Agarwal_Membership_Sync::handle_event(
			$this->event( 'customer.subscription.deleted', array( 'id' => 'sub_del_1' ) )
		);

		$after = $this->membership_row_for_user( $user_id );
		$this->assertSame( 'cancelled', $after->status );
		$this->assertSame( 0, (int) $after->auto_renew );

		$user = get_userdata( $user_id );
		$this->assertNotContains( 'paid_member', $user->roles );
		$this->assertContains( 'non_paid_member', $user->roles );
	}

	public function test_reconcile_subscription_routes_cancelled_to_the_delete_path() {
		$user_id = $this->make_user();
		Agarwal_Membership_Sync::handle_event(
			$this->event( 'checkout.session.completed', array( 'id' => 'cs_rec_1', 'subscription' => 'sub_rec_1', 'metadata' => array( 'user_id' => (string) $user_id, 'plan_id' => 'individual_annual' ) ) )
		);
		$membership = $this->membership_row_for_user( $user_id );
		$this->membership_ids[] = $membership->id;
		$this->assertContains( 'paid_member', get_userdata( $user_id )->roles );

		// cancel-at-period-end: still a member, just auto_renew off
		Agarwal_Membership_Sync::reconcile_subscription(
			json_decode( wp_json_encode( array( 'id' => 'sub_rec_1', 'status' => 'active', 'cancel_at_period_end' => true ) ) )
		);
		$this->assertSame( 0, (int) $this->membership_row_for_user( $user_id )->auto_renew );
		$this->assertContains( 'paid_member', get_userdata( $user_id )->roles );

		// fully canceled: membership cancelled + role dropped
		Agarwal_Membership_Sync::reconcile_subscription(
			json_decode( wp_json_encode( array( 'id' => 'sub_rec_1', 'status' => 'canceled' ) ) )
		);
		$this->assertSame( 'cancelled', $this->membership_row_for_user( $user_id )->status );
		$this->assertNotContains( 'paid_member', get_userdata( $user_id )->roles );
	}

	// -- Shared family access: the whole linked unit rides on the primary's subscription --

	/**
	 * @return array{0:int,1:int[],2:int} [primary_id, [linked member ids...], family_unit_id]
	 */
	private function make_family( array $relations ) {
		$primary = $this->make_user();
		$unit_id = Agarwal_Family::create_unit( $primary );
		$this->assertIsInt( $unit_id, 'family unit created' );
		$this->unit_ids[] = $unit_id;

		$member_ids = array();
		foreach ( $relations as $relation ) {
			$member         = $this->make_user();
			$member_ids[]    = $member;
			$linked          = Agarwal_Family::add_member( $unit_id, $member, $relation );
			$this->assertIsInt( $linked, "linked $relation" );
		}

		return array( $primary, $member_ids, $unit_id );
	}

	public function test_checkout_completed_promotes_every_linked_family_member_together() {
		list( $primary, $members ) = $this->make_family( array( 'wife', 'son', 'father' ) );

		Agarwal_Membership_Sync::handle_event(
			$this->event(
				'checkout.session.completed',
				array( 'id' => 'cs_fam_1', 'subscription' => 'sub_fam_1', 'metadata' => array( 'user_id' => (string) $primary, 'plan_id' => 'family_annual' ) )
			)
		);

		$row = $this->membership_row_for_user( $primary );
		$this->assertNotNull( $row, 'one membership row — the primary\'s only' );
		$this->membership_ids[] = $row->id;

		$this->assertContains( 'paid_member', get_userdata( $primary )->roles, 'primary promoted' );
		foreach ( $members as $member_id ) {
			$this->assertContains( 'paid_member', get_userdata( $member_id )->roles, "linked member #$member_id promoted with the primary" );
			$this->assertNull( $this->membership_row_for_user( $member_id ), 'family members get access via role, not their own membership row' );
		}
	}

	public function test_subscription_deleted_demotes_every_linked_family_member_together() {
		list( $primary, $members ) = $this->make_family( array( 'wife', 'daughter' ) );

		Agarwal_Membership_Sync::handle_event(
			$this->event(
				'checkout.session.completed',
				array( 'id' => 'cs_fam_2', 'subscription' => 'sub_fam_2', 'metadata' => array( 'user_id' => (string) $primary, 'plan_id' => 'family_annual' ) )
			)
		);
		$this->membership_ids[] = $this->membership_row_for_user( $primary )->id;

		foreach ( array_merge( array( $primary ), $members ) as $id ) {
			$this->assertContains( 'paid_member', get_userdata( $id )->roles );
		}

		Agarwal_Membership_Sync::handle_event(
			$this->event( 'customer.subscription.deleted', array( 'id' => 'sub_fam_2' ) )
		);

		foreach ( array_merge( array( $primary ), $members ) as $id ) {
			$roles = get_userdata( $id )->roles;
			$this->assertNotContains( 'paid_member', $roles, "#$id demoted with the unit" );
			$this->assertContains( 'non_paid_member', $roles );
		}
	}

	public function test_invoice_paid_keeps_the_whole_family_unit_promoted() {
		list( $primary, $members ) = $this->make_family( array( 'son', 'son' ) );

		Agarwal_Membership_Sync::handle_event(
			$this->event( 'checkout.session.completed', array( 'id' => 'cs_fam_3', 'subscription' => 'sub_fam_3', 'metadata' => array( 'user_id' => (string) $primary, 'plan_id' => 'family_annual' ) ) )
		);
		$this->membership_ids[] = $this->membership_row_for_user( $primary )->id;

		// Simulate the family member being manually demoted, then a renewal invoice arriving.
		get_userdata( $members[0] )->set_role( 'non_paid_member' );

		Agarwal_Membership_Sync::handle_event(
			$this->event( 'invoice.paid', array( 'id' => 'in_fam_3', 'subscription' => 'sub_fam_3', 'amount_paid' => 15000, 'currency' => 'aed' ) )
		);
		global $wpdb;
		$payment = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}agarwal_payments WHERE stripe_invoice_id = %s", 'in_fam_3' ) );
		$this->payment_ids[] = $payment->id;

		$this->assertContains( 'paid_member', get_userdata( $members[0] )->roles, 'invoice.paid re-promotes the whole unit' );
		$this->assertContains( 'paid_member', get_userdata( $members[1] )->roles );
	}

	public function test_solo_user_without_a_family_unit_is_unchanged_by_the_fan_out() {
		$user_id = $this->make_user();

		Agarwal_Membership_Sync::handle_event(
			$this->event( 'checkout.session.completed', array( 'id' => 'cs_solo_1', 'subscription' => 'sub_solo_1', 'metadata' => array( 'user_id' => (string) $user_id, 'plan_id' => 'individual_annual' ) ) )
		);
		$this->membership_ids[] = $this->membership_row_for_user( $user_id )->id;
		$this->assertContains( 'paid_member', get_userdata( $user_id )->roles );

		Agarwal_Membership_Sync::handle_event(
			$this->event( 'customer.subscription.deleted', array( 'id' => 'sub_solo_1' ) )
		);
		$this->assertContains( 'non_paid_member', get_userdata( $user_id )->roles );
		$this->assertNotContains( 'paid_member', get_userdata( $user_id )->roles );
	}

	public function test_unrecognized_event_type_is_ignored() {
		$handled = Agarwal_Membership_Sync::handle_event( $this->event( 'customer.created', array( 'id' => 'cus_1' ) ) );
		$this->assertFalse( $handled );
	}

	public function test_fake_client_construct_webhook_event_decodes_mocked_payload() {
		$client = new Agarwal_Stripe_Client_Fake();
		$payload = wp_json_encode( array( 'type' => 'checkout.session.completed', 'data' => array( 'object' => array( 'id' => 'cs_mock' ) ) ) );

		$event = $client->construct_webhook_event( $payload, 'irrelevant-in-fake-mode' );
		$this->assertSame( 'checkout.session.completed', $event->type );
		$this->assertSame( 'cs_mock', $event->data->object->id );
	}

	public function test_fake_client_rejects_invalid_json_payload() {
		$client = new Agarwal_Stripe_Client_Fake();
		$result = $client->construct_webhook_event( '{not valid json', 'x' );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'invalid_payload', $result->get_error_code() );
	}
}
