<?php

use PHPUnit\Framework\TestCase;

/**
 * The projection matrix itself (Agarwal_Directory_Visibility) — role
 * resolution precedence and the visible / searchable field sets.
 *
 * ⚠️ The MATRIX values are a DERIVED GUESS (no BRD in this repo) — these tests
 * pin the CHOSEN default so a later BRD-driven change is deliberate and
 * visible in the diff, not that the default is "correct".
 */
final class DirectoryVisibilityTest extends TestCase {

	private array $user_ids = array();

	protected function tearDown(): void {
		foreach ( $this->user_ids as $id ) {
			wp_delete_user( $id );
		}
		$this->user_ids = array();
		wp_set_current_user( 0 );
		parent::tearDown();
	}

	private function make_user( string $role ): int {
		$id = wp_insert_user(
			array(
				'user_login' => 'agarwal_vis_' . wp_generate_password( 8, false ),
				'user_email' => 'vis-' . wp_generate_password( 6, false ) . '@example.com',
				'user_pass'  => wp_generate_password(),
				'role'       => $role,
			)
		);
		$this->user_ids[] = $id;
		return $id;
	}

	public function test_logged_out_resolves_for_a_zero_id(): void {
		$this->assertSame( 'logged_out', Agarwal_Directory_Visibility::role_for_viewer( 0 ) );
	}

	public function test_administrator_is_detected_by_capability(): void {
		$admin = $this->make_user( 'administrator' );
		$this->assertSame( 'administrator', Agarwal_Directory_Visibility::role_for_viewer( $admin ) );
	}

	public function test_paid_member_role_resolves_to_paid(): void {
		$paid = $this->make_user( 'paid_member' );
		$this->assertSame( 'paid_member', Agarwal_Directory_Visibility::role_for_viewer( $paid ) );
	}

	public function test_any_other_logged_in_user_resolves_to_non_paid(): void {
		$np = $this->make_user( 'non_paid_member' );
		$this->assertSame( 'non_paid_member', Agarwal_Directory_Visibility::role_for_viewer( $np ) );

		$sub = $this->make_user( 'subscriber' );
		$this->assertSame( 'non_paid_member', Agarwal_Directory_Visibility::role_for_viewer( $sub ) );
	}

	public function test_visible_field_sets_widen_monotonically(): void {
		$out   = Agarwal_Directory_Visibility::visible_fields( 'logged_out' );
		$np    = Agarwal_Directory_Visibility::visible_fields( 'non_paid_member' );
		$paid  = Agarwal_Directory_Visibility::visible_fields( 'paid_member' );
		$admin = Agarwal_Directory_Visibility::visible_fields( 'administrator' );

		$this->assertSame( array(), array_diff( $out, $np ) );
		$this->assertSame( array(), array_diff( $np, $paid ) );
		$this->assertSame( array(), array_diff( $paid, $admin ) );

		$this->assertContains( 'private', $admin );
		$this->assertNotContains( 'private', $paid );
		$this->assertNotContains( 'contact', $np );
		$this->assertSame( array( 'name', 'gotra' ), $out );
	}

	public function test_searchable_is_always_a_subset_of_visible(): void {
		foreach ( array( 'logged_out', 'non_paid_member', 'paid_member', 'administrator' ) as $role ) {
			$visible    = Agarwal_Directory_Visibility::visible_fields( $role );
			$searchable = Agarwal_Directory_Visibility::searchable_fields( $role );
			$this->assertSame( array(), array_diff( $searchable, $visible ), "$role: searchable leaks past visible" );
		}
		// family / age / private are never free-text searchable
		$admin_search = Agarwal_Directory_Visibility::searchable_fields( 'administrator' );
		$this->assertNotContains( 'private', $admin_search );
		$this->assertNotContains( 'family', $admin_search );
		$this->assertNotContains( 'age', $admin_search );
	}
}
