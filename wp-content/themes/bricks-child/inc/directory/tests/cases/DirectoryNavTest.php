<?php

use PHPUnit\Framework\TestCase;

/**
 * The "Directory" nav item's eligibility gate (follow-up to item #8 of
 * manual-testing fixes batch 2): the item must match who can actually use
 * the page — a non-paid logged-in member has real (gated) access to
 * /directory/, but it only ever shows them a "paid members only" message
 * there, so the nav item stays hidden for them too, not just logged-out
 * visitors.
 */
final class DirectoryNavTest extends TestCase {

	private array $user_ids = array();

	protected function tearDown(): void {
		global $wpdb;
		foreach ( $this->user_ids as $uid ) {
			$wpdb->delete( $wpdb->prefix . 'agarwal_memberships', array( 'user_id' => $uid ) );
			wp_delete_user( $uid );
		}
		$this->user_ids = array();
		$wpdb->query( "DELETE FROM {$wpdb->prefix}agarwal_audit_log" );
		wp_set_current_user( 0 );
		parent::tearDown();
	}

	private function make_user( string $role = 'non_paid_member' ): int {
		$id = wp_insert_user(
			array(
				'user_login' => 'agarwal_dirnav_' . wp_generate_password( 8, false ),
				'user_email' => 'dirnav-' . wp_generate_password( 6, false ) . '@example.com',
				'user_pass'  => wp_generate_password(),
				'role'       => $role,
			)
		);
		$this->user_ids[] = $id;
		return $id;
	}

	private function header_menu() {
		return (object) array( 'name' => Agarwal_Directory_Nav::MENU_NAME );
	}

	public function test_logged_out_visitor_gets_no_directory_item() {
		wp_set_current_user( 0 );

		$items = Agarwal_Directory_Nav::append_directory_item( array(), $this->header_menu(), array() );

		$this->assertCount( 0, $items );
	}

	public function test_non_paid_member_gets_no_directory_item() {
		wp_set_current_user( $this->make_user( 'non_paid_member' ) );

		$items = Agarwal_Directory_Nav::append_directory_item( array(), $this->header_menu(), array() );

		$this->assertCount( 0, $items );
	}

	public function test_paid_member_gets_the_directory_item() {
		wp_set_current_user( $this->make_user( 'paid_member' ) );

		$items = Agarwal_Directory_Nav::append_directory_item( array(), $this->header_menu(), array() );

		$this->assertCount( 1, $items );
		$this->assertSame( 'Directory', $items[0]->title );
	}

	public function test_administrator_gets_the_directory_item() {
		wp_set_current_user( $this->make_user( 'administrator' ) );

		$items = Agarwal_Directory_Nav::append_directory_item( array(), $this->header_menu(), array() );

		$this->assertCount( 1, $items );
	}

	public function test_wrong_menu_is_left_untouched_even_for_a_paid_member() {
		wp_set_current_user( $this->make_user( 'paid_member' ) );

		$items = Agarwal_Directory_Nav::append_directory_item( array(), (object) array( 'name' => 'Footer Menu' ), array() );

		$this->assertCount( 0, $items );
	}
}
