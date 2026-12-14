<?php

use PHPUnit\Framework\TestCase;

/**
 * The viewpoint-relative kinship resolver (family-member-profiles, Section 5).
 * `relation_label_for_viewer()` is pure (no DB), so most of this is
 * straightforward table testing; `infer_primary_gender()` needs real
 * family_members rows.
 */
final class KinshipTest extends TestCase {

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
		parent::tearDown();
	}

	private function make_user() {
		$id = wp_insert_user(
			array(
				'user_login' => 'agarwal_kin_' . wp_generate_password( 8, false ),
				'user_email' => 'kin-' . wp_generate_password( 6, false ) . '@example.com',
				'user_pass'  => wp_generate_password(),
				'role'       => 'non_paid_member',
			)
		);
		$this->user_ids[] = $id;
		return $id;
	}

	// -- the site owner's mandatory acceptance test ----------------------

	public function test_acceptance_male_primary_wife_son_daughter_viewed_from_the_son() {
		$primary = $this->make_user();
		$unit_id = Agarwal_Family::create_unit( $primary );
		$this->unit_ids[] = $unit_id;
		$wife     = $this->make_user();
		$son      = $this->make_user();
		$daughter = $this->make_user();
		Agarwal_Family::add_member( $unit_id, $wife, Agarwal_Family::RELATION_WIFE );
		Agarwal_Family::add_member( $unit_id, $son, Agarwal_Family::RELATION_SON );
		Agarwal_Family::add_member( $unit_id, $daughter, Agarwal_Family::RELATION_DAUGHTER );

		$primary_gender = Agarwal_Family::infer_primary_gender( $unit_id );
		$this->assertSame( 'male', $primary_gender, 'a wife dependent implies a male primary' );

		// Viewing the SON's profile:
		$this->assertSame(
			'Father',
			Agarwal_Family::relation_label_for_viewer( Agarwal_Family::RELATION_SON, Agarwal_Family::RELATION_SELF, $primary_gender ),
			'primary -> Father (gender confidently inferred)'
		);
		$this->assertSame(
			'Mother',
			Agarwal_Family::relation_label_for_viewer( Agarwal_Family::RELATION_SON, Agarwal_Family::RELATION_WIFE, $primary_gender ),
			'the wife dependent -> Mother'
		);
		$this->assertSame(
			'Sister',
			Agarwal_Family::relation_label_for_viewer( Agarwal_Family::RELATION_SON, Agarwal_Family::RELATION_DAUGHTER, $primary_gender ),
			'the daughter dependent -> Sister'
		);
	}

	// -- infer_primary_gender() ------------------------------------------

	public function test_infer_primary_gender_male_from_a_wife_dependent() {
		$primary = $this->make_user();
		$unit_id = Agarwal_Family::create_unit( $primary );
		$this->unit_ids[] = $unit_id;
		Agarwal_Family::add_member( $unit_id, $this->make_user(), Agarwal_Family::RELATION_WIFE );

		$this->assertSame( 'male', Agarwal_Family::infer_primary_gender( $unit_id ) );
	}

	public function test_infer_primary_gender_female_from_a_husband_dependent() {
		$primary = $this->make_user();
		$unit_id = Agarwal_Family::create_unit( $primary );
		$this->unit_ids[] = $unit_id;
		Agarwal_Family::add_member( $unit_id, $this->make_user(), Agarwal_Family::RELATION_HUSBAND );

		$this->assertSame( 'female', Agarwal_Family::infer_primary_gender( $unit_id ) );
	}

	public function test_infer_primary_gender_unknown_with_no_spouse_dependent() {
		$primary = $this->make_user();
		$unit_id = Agarwal_Family::create_unit( $primary );
		$this->unit_ids[] = $unit_id;
		Agarwal_Family::add_member( $unit_id, $this->make_user(), Agarwal_Family::RELATION_SON );

		$this->assertSame( '', Agarwal_Family::infer_primary_gender( $unit_id ) );
	}

	// -- relation_label_for_viewer(): the rest of the generation table ---

	public function test_sibling_via_another_child_dependent() {
		$this->assertSame(
			'Brother',
			Agarwal_Family::relation_label_for_viewer( Agarwal_Family::RELATION_DAUGHTER, Agarwal_Family::RELATION_SON, '' )
		);
	}

	public function test_spouse_of_primarys_own_parents_married_to_each_other() {
		$this->assertSame(
			'Wife',
			Agarwal_Family::relation_label_for_viewer( Agarwal_Family::RELATION_FATHER, Agarwal_Family::RELATION_MOTHER, '' ),
			'the primary\'s father and mother dependents are married to each other'
		);
		$this->assertSame(
			'Husband',
			Agarwal_Family::relation_label_for_viewer( Agarwal_Family::RELATION_MOTHER, Agarwal_Family::RELATION_FATHER, '' )
		);
	}

	public function test_primary_spouse_pair_viewed_from_the_spouse() {
		// primary's gender unknown here (no opposite dependent modeled in this pure call) -> generic.
		$this->assertSame(
			'Spouse',
			Agarwal_Family::relation_label_for_viewer( Agarwal_Family::RELATION_WIFE, Agarwal_Family::RELATION_SELF, '' )
		);
		$this->assertSame(
			'Husband',
			Agarwal_Family::relation_label_for_viewer( Agarwal_Family::RELATION_WIFE, Agarwal_Family::RELATION_SELF, 'male' )
		);
	}

	public function test_primary_viewed_as_child_from_their_own_parent_dependent() {
		$this->assertSame(
			'Son',
			Agarwal_Family::relation_label_for_viewer( Agarwal_Family::RELATION_FATHER, Agarwal_Family::RELATION_SELF, 'male' ),
			'the primary is their father-dependent\'s own child'
		);
		$this->assertSame(
			'Parent',
			Agarwal_Family::relation_label_for_viewer( Agarwal_Family::RELATION_SON, Agarwal_Family::RELATION_SELF, '' ),
			'unknown primary gender -> generic label'
		);
	}

	public function test_grandparent_and_grandchild_two_generations_apart() {
		$this->assertSame(
			'Grandmother',
			Agarwal_Family::relation_label_for_viewer( Agarwal_Family::RELATION_SON, Agarwal_Family::RELATION_MOTHER, '' ),
			'a mother dependent (primary\'s own mother) viewed from a son -> grandmother'
		);
		$this->assertSame(
			'Grandson',
			Agarwal_Family::relation_label_for_viewer( Agarwal_Family::RELATION_FATHER, Agarwal_Family::RELATION_SON, '' ),
			'a son dependent (primary\'s own child) viewed from the primary\'s own father -> grandson'
		);
	}

	// -- documented fallback combinations (in-law shapes / data anomalies) --

	public function test_fallback_spouse_viewing_their_parent_in_law() {
		$this->assertSame(
			'Family member',
			Agarwal_Family::relation_label_for_viewer( Agarwal_Family::RELATION_WIFE, Agarwal_Family::RELATION_FATHER, '' ),
			'the wife viewing the primary\'s own father dependent is a parent-in-law shape, not modeled'
		);
	}

	public function test_fallback_parent_viewing_their_child_in_law() {
		$this->assertSame(
			'Family member',
			Agarwal_Family::relation_label_for_viewer( Agarwal_Family::RELATION_FATHER, Agarwal_Family::RELATION_WIFE, '' ),
			'the primary\'s own father dependent viewing the primary\'s spouse is a child-in-law shape, not modeled'
		);
	}

	public function test_fallback_two_same_generation_non_primary_spouse_tier_entries() {
		$this->assertSame(
			'Family member',
			Agarwal_Family::relation_label_for_viewer( Agarwal_Family::RELATION_WIFE, Agarwal_Family::RELATION_HUSBAND, '' ),
			'two spouse-tier dependents on one unit is a data anomaly, not a modeled shape'
		);
	}
}
