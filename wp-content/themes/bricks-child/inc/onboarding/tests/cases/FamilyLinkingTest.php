<?php

use PHPUnit\Framework\TestCase;

final class FamilyLinkingTest extends TestCase {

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
		$wpdb->query( "DELETE FROM {$wpdb->prefix}agarwal_audit_log" );
		parent::tearDown();
	}

	private function make_user( $email ) {
		$id = wp_insert_user(
			array(
				'user_login' => 'agarwal_test_' . wp_generate_password( 8, false ),
				'user_email' => $email,
				'user_pass'  => wp_generate_password(),
				'role'       => 'non_paid_member',
			)
		);
		$this->user_ids[] = $id;
		return $id;
	}

	public function test_create_unit_links_primary_as_self() {
		$user_id = $this->make_user( 'primary@example.com' );

		$unit_id = Agarwal_Family::create_unit( $user_id );
		$this->unit_ids[] = $unit_id;

		$this->assertIsInt( $unit_id );
		$members = Agarwal_Family::get_members( $unit_id );
		$this->assertCount( 1, $members );
		$this->assertSame( 'self', $members[0]->relation );
		$this->assertSame( $user_id, (int) $members[0]->user_id );
		$this->assertTrue( Agarwal_Family::is_primary( $user_id ) );
	}

	public function test_cannot_create_second_unit_for_same_primary() {
		$user_id = $this->make_user( 'twice-primary@example.com' );
		$unit_id = Agarwal_Family::create_unit( $user_id );
		$this->unit_ids[] = $unit_id;

		$second = Agarwal_Family::create_unit( $user_id );
		$this->assertInstanceOf( WP_Error::class, $second );
		$this->assertSame( 'already_in_family', $second->get_error_code() );
	}

	public function test_add_member_allows_multiple_of_the_same_relation() {
		$primary = $this->make_user( 'multi-son-primary@example.com' );
		$unit_id = Agarwal_Family::create_unit( $primary );
		$this->unit_ids[] = $unit_id;

		$son1 = $this->make_user( 'son1@example.com' );
		$son2 = $this->make_user( 'son2@example.com' );

		$this->assertIsInt( Agarwal_Family::add_member( $unit_id, $son1, Agarwal_Family::RELATION_SON ) );
		$this->assertIsInt( Agarwal_Family::add_member( $unit_id, $son2, Agarwal_Family::RELATION_SON ), 'no per-relation cap any more' );
	}

	public function test_no_cap_on_number_of_linked_family_members() {
		$primary = $this->make_user( 'nocap-primary@example.com' );
		$unit_id = Agarwal_Family::create_unit( $primary );
		$this->unit_ids[] = $unit_id;

		$relations = array(
			Agarwal_Family::RELATION_WIFE,
			Agarwal_Family::RELATION_SON,
			Agarwal_Family::RELATION_SON,
			Agarwal_Family::RELATION_DAUGHTER,
			Agarwal_Family::RELATION_FATHER,
			Agarwal_Family::RELATION_MOTHER,
			Agarwal_Family::RELATION_DAUGHTER,
		);
		foreach ( $relations as $i => $relation ) {
			$member = $this->make_user( "nocap{$i}@example.com" );
			$this->assertIsInt(
				Agarwal_Family::add_member( $unit_id, $member, $relation ),
				"member #$i ($relation) should link with no cap"
			);
		}

		$this->assertCount( 8, Agarwal_Family::get_members( $unit_id ), 'self + 7 linked members' );
	}

	public function test_second_self_is_rejected() {
		$primary = $this->make_user( 'self-primary@example.com' );
		$unit_id = Agarwal_Family::create_unit( $primary );
		$this->unit_ids[] = $unit_id;

		$other  = $this->make_user( 'self-other@example.com' );
		$result = Agarwal_Family::add_member( $unit_id, $other, Agarwal_Family::RELATION_SELF );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'self_exists', $result->get_error_code() );
	}

	public function test_gender_is_derived_from_relation() {
		$this->assertSame( 'male', Agarwal_Family::gender_for_relation( Agarwal_Family::RELATION_HUSBAND ) );
		$this->assertSame( 'male', Agarwal_Family::gender_for_relation( Agarwal_Family::RELATION_SON ) );
		$this->assertSame( 'male', Agarwal_Family::gender_for_relation( Agarwal_Family::RELATION_FATHER ) );
		$this->assertSame( 'female', Agarwal_Family::gender_for_relation( Agarwal_Family::RELATION_WIFE ) );
		$this->assertSame( 'female', Agarwal_Family::gender_for_relation( Agarwal_Family::RELATION_DAUGHTER ) );
		$this->assertSame( 'female', Agarwal_Family::gender_for_relation( Agarwal_Family::RELATION_MOTHER ) );
		$this->assertSame( '', Agarwal_Family::gender_for_relation( Agarwal_Family::RELATION_SELF ) );
	}

	public function test_user_cannot_belong_to_two_family_units() {
		$primary1 = $this->make_user( 'unit1-primary@example.com' );
		$unit1    = Agarwal_Family::create_unit( $primary1 );
		$this->unit_ids[] = $unit1;

		$primary2 = $this->make_user( 'unit2-primary@example.com' );
		$unit2    = Agarwal_Family::create_unit( $primary2 );
		$this->unit_ids[] = $unit2;

		$result = Agarwal_Family::add_member( $unit2, $primary1, Agarwal_Family::RELATION_SON );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'already_in_family', $result->get_error_code() );
	}

	public function test_rejects_invalid_relation() {
		$primary = $this->make_user( 'invalid-relation-primary@example.com' );
		$unit_id = Agarwal_Family::create_unit( $primary );
		$this->unit_ids[] = $unit_id;

		$other  = $this->make_user( 'invalid-relation-other@example.com' );
		$result = Agarwal_Family::add_member( $unit_id, $other, 'cousin' );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'invalid_relation', $result->get_error_code() );
	}
}
