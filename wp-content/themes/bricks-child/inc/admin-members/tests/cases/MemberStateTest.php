<?php

use PHPUnit\Framework\TestCase;

/**
 * The manual-test-fixes pass collapsed the members list's separate "Status"
 * (admin flag) and "Membership" (Stripe status) columns into one plain
 * "Member state". The resolution lives in
 * Agarwal_Member_Membership_Context::resolve_effective_state() — a pure
 * function (deactivated flag, roles, latest membership row) => one label.
 */
final class MemberStateTest extends TestCase {

	private function row( string $status ): object {
		return (object) array( 'status' => $status );
	}

	private function slug( $is_deactivated, array $roles, $row ): string {
		return Agarwal_Member_Membership_Context::resolve_effective_state( $is_deactivated, $roles, $row )['slug'];
	}

	public function test_deactivated_always_wins() {
		$this->assertSame(
			Agarwal_Member_Membership_Context::STATE_DEACTIVATED,
			$this->slug( true, array( 'paid_member' ), $this->row( 'active' ) )
		);
	}

	public function test_active_membership_row_is_active_member() {
		$this->assertSame( Agarwal_Member_Membership_Context::STATE_ACTIVE, $this->slug( false, array( 'paid_member' ), $this->row( 'active' ) ) );
		$this->assertSame( Agarwal_Member_Membership_Context::STATE_ACTIVE, $this->slug( false, array( 'paid_member' ), $this->row( 'trialing' ) ) );
	}

	public function test_past_due_or_unpaid_is_payment_overdue() {
		$this->assertSame( Agarwal_Member_Membership_Context::STATE_OVERDUE, $this->slug( false, array( 'paid_member' ), $this->row( 'past_due' ) ) );
		$this->assertSame( Agarwal_Member_Membership_Context::STATE_OVERDUE, $this->slug( false, array( 'paid_member' ), $this->row( 'unpaid' ) ) );
	}

	public function test_cancelled_or_expired_is_ended() {
		$this->assertSame( Agarwal_Member_Membership_Context::STATE_ENDED, $this->slug( false, array( 'non_paid_member' ), $this->row( 'cancelled' ) ) );
		$this->assertSame( Agarwal_Member_Membership_Context::STATE_ENDED, $this->slug( false, array( 'non_paid_member' ), $this->row( 'expired' ) ) );
	}

	public function test_no_row_and_non_paid_role_is_payment_pending() {
		$this->assertSame(
			Agarwal_Member_Membership_Context::STATE_PENDING,
			$this->slug( false, array( 'non_paid_member' ), null )
		);
	}

	public function test_no_row_but_paid_member_role_is_active_family_dependent() {
		// A family dependent has paid_member fanned out from the primary and no
		// membership row of their own.
		$this->assertSame(
			Agarwal_Member_Membership_Context::STATE_ACTIVE,
			$this->slug( false, array( 'paid_member' ), null )
		);
	}

	public function test_row_with_incomplete_status_is_payment_pending() {
		$this->assertSame(
			Agarwal_Member_Membership_Context::STATE_PENDING,
			$this->slug( false, array( 'non_paid_member' ), $this->row( 'incomplete' ) )
		);
	}

	public function test_labels_are_plain_language() {
		$labels = array();
		foreach ( array( 'active', 'past_due', 'cancelled', 'incomplete' ) as $s ) {
			$labels[] = Agarwal_Member_Membership_Context::resolve_effective_state( false, array(), $this->row( $s ) )['label'];
		}
		$labels[] = Agarwal_Member_Membership_Context::resolve_effective_state( true, array(), null )['label'];

		$this->assertSame(
			array( 'Active member', 'Payment overdue', 'Expired / Cancelled', 'Payment pending', 'Deactivated' ),
			$labels
		);
	}
}
