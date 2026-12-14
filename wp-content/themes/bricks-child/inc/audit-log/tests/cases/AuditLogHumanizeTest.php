<?php

use PHPUnit\Framework\TestCase;

/**
 * Agarwal_Audit_Log_Humanize turns the stored machine slugs into plain
 * language for the viewer, with a title-case fallback for anything unmapped.
 * Pure, no DB — covers the mapped cases, the fallback, and the per-row meta
 * formatting (money as "AED 250.00", booleans as Yes/No, lists joined).
 */
final class AuditLogHumanizeTest extends TestCase {

	public function test_known_module_and_object_type_map_to_friendly_names() {
		$this->assertSame( 'Membership Requests', Agarwal_Audit_Log_Humanize::module( 'membership-requests' ) );
		$this->assertSame( 'Member Management', Agarwal_Audit_Log_Humanize::module( 'admin-members' ) );
		$this->assertSame( 'Membership request', Agarwal_Audit_Log_Humanize::object_type( 'membership_request' ) );
	}

	public function test_known_action_maps_and_acronyms_are_upper_cased() {
		$this->assertSame( 'OTP verified', Agarwal_Audit_Log_Humanize::action( 'otp_verified' ) );
		$this->assertSame( 'Membership activated', Agarwal_Audit_Log_Humanize::action( 'membership_activated' ) );
	}

	public function test_unmapped_slugs_fall_back_to_readable_case() {
		$this->assertSame( 'Some New Module', Agarwal_Audit_Log_Humanize::module( 'some-new-module' ) );
		$this->assertSame( 'Frobnicated the widget', Agarwal_Audit_Log_Humanize::action( 'frobnicated_the_widget' ) );
		$this->assertSame( 'Whatsit', Agarwal_Audit_Log_Humanize::object_type( 'whatsit' ) );
		$this->assertSame( '', Agarwal_Audit_Log_Humanize::object_type( '' ) );
	}

	public function test_meta_rows_formats_money_bools_and_lists() {
		$rows = Agarwal_Audit_Log_Humanize::meta_rows(
			array(
				'amount'             => 250,
				'currency'           => 'aed',
				'stripe_invoice_id'  => 'in_123',
				'is_cli'             => true,
				'roles'              => array( 'paid_member', 'subscriber' ),
			)
		);

		$this->assertSame( 'AED 250.00', $rows['Amount'] );
		$this->assertArrayNotHasKey( 'Currency', $rows, 'currency is folded into the amount row' );
		$this->assertSame( 'in_123', $rows['Stripe invoice ID'] );
		$this->assertSame( 'Yes', $rows['Run via WP-CLI'] );
		$this->assertSame( 'paid_member, subscriber', $rows['Roles'] );
	}

	public function test_meta_rows_surfaces_currency_when_there_is_no_numeric_amount() {
		$rows = Agarwal_Audit_Log_Humanize::meta_rows( array( 'currency' => 'AED' ) );
		$this->assertSame( 'AED', $rows['Currency'] );
	}
}
