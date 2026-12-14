<?php

use PHPUnit\Framework\TestCase;

/**
 * The club's Google Form export: couples who both answered, repeat answers, paid vs
 * non-paid households, gender rules, and placeholder cleanup. Throw-away data only
 * (@import-test.example), removed after each test.
 */
final class MemberImportFormTest extends TestCase {

	private ?string $orig_pagenow = null;

	private const HEADER = array(
		'Timestamp', 'Email address', 'Full Name (as per Emirates ID) ', 'Date of Birth', 'Mobile Number (+9715xxxxxxxx)', 'Email ID',
		'Emirates of Residence', 'Native City (or Town) in India', 'Native State/UT in India', 'Gotra ', 'Current Status', 'Designation / Role',
		'Company / Business Name', 'Spouse Name', 'Spouse DOB', 'Children 1 Name', 'Children 1 DOB', 'Children 1 Gender',
		'Children 2 Name', 'Children 2 DOB', 'Children 2 Gender', 'Children 3 Name', 'Children 3 DOB', 'Children 3 Gender',
		'Linkedin Profile Link', 'Amount (1)', 'Membership', 'Gender', 'Spouse Gender',
	);

	protected function setUp(): void {
		parent::setUp();
		$this->orig_pagenow = $GLOBALS['pagenow'] ?? null;
		$GLOBALS['pagenow'] = 'admin-post.php';
		$this->cleanup();
	}

	protected function tearDown(): void {
		$this->cleanup();
		$GLOBALS['pagenow'] = $this->orig_pagenow;
		parent::tearDown();
	}

	private function cleanup(): void {
		global $wpdb;
		$ids = array_map( 'intval', $wpdb->get_col( "SELECT ID FROM {$wpdb->users} WHERE user_email LIKE '%@import-test.example'" ) );
		$ids = array_unique( array_merge( $ids, array_map( 'intval', $wpdb->get_col( "SELECT user_id FROM {$wpdb->usermeta} WHERE meta_key = '" . Agarwal_Member_Import::META_HOUSEHOLD . "' AND meta_value LIKE '%@import-test.example'" ) ) ) );
		foreach ( $ids as $id ) {
			$unit = Agarwal_Family::get_unit_for_user( $id );
			if ( $unit ) {
				$wpdb->delete( Agarwal_Family::table_members(), array( 'family_unit_id' => (int) $unit->id ) );
				$wpdb->delete( Agarwal_Family::table_units(), array( 'id' => (int) $unit->id ) );
			}
			$wpdb->delete( Agarwal_Membership::table(), array( 'user_id' => $id ) );
			$wpdb->delete( $wpdb->prefix . 'agarwal_audit_log', array( 'object_type' => 'user', 'object_id' => $id ) );
			wp_delete_user( $id );
		}
	}

	/** @param array<string,string>[] $responses column => value */
	private function csv( array $responses ): string {
		$stream = fopen( 'php://temp', 'r+' );
		fputcsv( $stream, self::HEADER, ',', '"', '' );
		foreach ( $responses as $resp ) {
			$row = array();
			foreach ( self::HEADER as $col ) {
				$row[] = $resp[ $col ] ?? '';
			}
			fputcsv( $stream, $row, ',', '"', '' );
		}
		rewind( $stream );
		$out = stream_get_contents( $stream );
		fclose( $stream );
		return $out;
	}

	private function run_import( string $csv ): array {
		$token = Agarwal_Member_Import::create_job( $csv, 1 );
		$job   = Agarwal_Member_Import::run_batch( $token, 90 );
		Agarwal_Member_Import::delete_job( $token );
		return $job;
	}

	private function user( string $email ): WP_User {
		$u = get_user_by( 'email', $email );
		$this->assertInstanceOf( WP_User::class, $u, "user $email should exist" );
		return $u;
	}

	private function relations( WP_User $primary ): array {
		$out = array();
		foreach ( Agarwal_Family::get_members( (int) Agarwal_Family::get_unit_for_user( $primary->ID )->id ) as $m ) {
			$out[ strtolower( get_userdata( $m->user_id )->first_name ) ] = $m->relation;
		}
		ksort( $out );
		return $out;
	}

	private function couple_rows( string $husband_membership = '', string $wife_membership = '' ): array {
		return array(
			array( 'Email address' => 'neha@import-test.example', 'Full Name (as per Emirates ID) ' => 'Neha Verma', 'Date of Birth' => '10/05/1985', 'Mobile Number (+9715xxxxxxxx)' => '0501110001', 'Gotra ' => 'Garg',
				'Spouse Name' => 'Rohit Verma', 'Spouse DOB' => '02/02/1983', 'Children 1 Name' => 'Aarav Verma', 'Children 1 DOB' => '01/01/2012', 'Children 1 Gender' => 'Male', 'Membership' => $wife_membership ),
			array( 'Email address' => 'rohit@import-test.example', 'Full Name (as per Emirates ID) ' => 'Rohit Verma', 'Date of Birth' => '02/02/1983', 'Mobile Number (+9715xxxxxxxx)' => '0502220002', 'Gotra ' => 'Garg',
				'Spouse Name' => 'Neha', 'Children 1 Name' => 'Aarav', 'Children 2 Name' => 'Diya Verma', 'Children 2 DOB' => '03/03/2015', 'Children 2 Gender' => 'Female', 'Membership' => $husband_membership ),
		);
	}

	public function test_a_couple_who_both_filled_the_form_become_one_household(): void {
		$job = $this->run_import( $this->csv( $this->couple_rows() ) );

		$this->assertSame( 1, $job['totals']['households'] );
		$this->assertSame( 0, $job['totals']['failed'] );

		$neha  = $this->user( 'neha@import-test.example' ); // earlier response = primary
		$rohit = $this->user( 'rohit@import-test.example' ); // keeps his own email
		$this->assertSame( array( 'aarav' => 'son', 'diya' => 'daughter', 'neha' => 'self', 'rohit' => 'husband' ), $this->relations( $neha ) );
		$this->assertSame( '+971502220002', get_user_meta( $rohit->ID, Agarwal_Profile::META_PREFIX . 'mobile_number', true ), 'the spouse keeps their own details' );
		$this->assertCount( 4, get_users( array( 'meta_key' => Agarwal_Member_Import::META_HOUSEHOLD, 'fields' => 'ID' ) ), 'Neha, Rohit and the two children, nobody twice' );
	}

	public function test_importing_the_couple_again_or_in_the_other_order_adds_nobody(): void {
		$rows = $this->couple_rows();
		$this->run_import( $this->csv( $rows ) );
		$before = count( get_users( array( 'meta_key' => Agarwal_Member_Import::META_HOUSEHOLD, 'fields' => 'ID' ) ) );

		$this->run_import( $this->csv( array_reverse( $rows ) ) );

		$this->assertSame( $before, count( get_users( array( 'meta_key' => Agarwal_Member_Import::META_HOUSEHOLD, 'fields' => 'ID' ) ) ) );
		$this->assertSame( array( 'aarav' => 'son', 'diya' => 'daughter', 'neha' => 'self', 'rohit' => 'husband' ), $this->relations( $this->user( 'neha@import-test.example' ) ), 'the household that already exists keeps its primary' );
	}

	public function test_the_same_person_answering_twice_is_one_household_and_keeps_the_family(): void {
		$first  = array( 'Email address' => 'old@import-test.example', 'Full Name (as per Emirates ID) ' => 'Karan Mehta', 'Date of Birth' => '15/08/1980', 'Spouse Name' => 'Pooja Mehta', 'Children 1 Name' => 'Ishaan Mehta', 'Children 1 Gender' => 'Male' );
		$second = array( 'Email address' => 'new@import-test.example', 'Full Name (as per Emirates ID) ' => 'Karan Mehta', 'Date of Birth' => '15/08/1980', 'Mobile Number (+9715xxxxxxxx)' => '0503330003' );

		$job = $this->run_import( $this->csv( array( $first, $second ) ) );

		$this->assertSame( 1, $job['totals']['households'] );
		$karan = $this->user( 'new@import-test.example' ); // the later answer is used
		$this->assertFalse( get_user_by( 'email', 'old@import-test.example' ) );
		$this->assertSame( array( 'ishaan' => 'son', 'karan' => 'self', 'pooja' => 'wife' ), $this->relations( $karan ), 'details only the earlier answer had are kept' );
	}

	public function test_non_paid_households_join_as_non_paid_members_without_a_membership_record(): void {
		$rows = $this->couple_rows( 'Non-paid', 'Non-paid' );
		$this->run_import( $this->csv( $rows ) );

		foreach ( array( 'neha@import-test.example', 'rohit@import-test.example' ) as $email ) {
			$this->assertSame( array( 'non_paid_member' ), array_values( $this->user( $email )->roles ), $email );
		}
		$neha = $this->user( 'neha@import-test.example' );
		$this->assertNull( Agarwal_Membership::active_for_user( $neha->ID ) );
		$this->assertTrue( Agarwal_Onboarding_State::is_complete( $neha->ID ), 'registration is complete either way' );

		// Marked paid later (a payment arrives): the whole family follows.
		$preview = Agarwal_Member_Import::preview( Agarwal_Member_Import::parse( $this->csv( $this->couple_rows( 'Paid', 'Paid' ) ) ) );
		$this->assertSame( 1, $preview['counts']['updated'] );
		$this->run_import( $this->csv( $this->couple_rows( 'Paid', 'Paid' ) ) );
		$this->assertSame( array( 'paid_member' ), array_values( $this->user( 'rohit@import-test.example' )->roles ) );
		$this->assertNotNull( Agarwal_Membership::active_for_user( $neha->ID ) );
	}

	public function test_when_either_spouse_is_paid_the_merged_household_is_paid(): void {
		$this->run_import( $this->csv( $this->couple_rows( 'Paid', 'Non-paid' ) ) );
		$this->assertSame( array( 'paid_member' ), array_values( $this->user( 'neha@import-test.example' )->roles ) );
	}

	public function test_an_existing_paid_member_is_not_downgraded_by_a_non_paid_row(): void {
		$this->run_import( $this->csv( $this->couple_rows( 'Paid', 'Paid' ) ) );
		$job = $this->run_import( $this->csv( $this->couple_rows( 'Non-paid', 'Non-paid' ) ) );
		$this->assertSame( array( 'paid_member' ), array_values( $this->user( 'neha@import-test.example' )->roles ) );
		$this->assertSame( 0, $job['totals']['failed'] );
	}

	public function test_gender_rules(): void {
		$base = array( 'Email address' => 'g1@import-test.example', 'Full Name (as per Emirates ID) ' => 'Rajesh Kumar' );

		// a name the lists know settles the couple
		$ok = $this->csv( array( $base + array( 'Spouse Name' => 'Sunita' ) ) );
		$this->assertSame( 0, Agarwal_Member_Import::preview( Agarwal_Member_Import::parse( $ok ) )['counts']['error'] );

		// Mrs. is a stated gender; the primary is unknown, so the spouse is read as female -> Wife
		$mrs = array( 'Email address' => 'g2@import-test.example', 'Full Name (as per Emirates ID) ' => 'Quen Example', 'Spouse Name' => 'Mrs. Xylo Sample' );
		$this->assertSame( 0, Agarwal_Member_Import::preview( Agarwal_Member_Import::parse( $this->csv( array( $mrs ) ) ) )['counts']['error'] );

		// two names nobody can read: flagged, not guessed
		$unknown = array( 'Email address' => 'g3@import-test.example', 'Full Name (as per Emirates ID) ' => 'Quen Example', 'Spouse Name' => 'Xylo Sample' );
		$plan    = Agarwal_Member_Import::preview( Agarwal_Member_Import::parse( $this->csv( array( $unknown ) ) ) );
		$this->assertSame( 1, $plan['counts']['error'] );
		$this->assertStringContainsString( 'Cannot tell Husband from Wife', implode( ' ', $plan['plans'][0]['errors'] ) );

		// ...until the sheet says which
		$unknown['Spouse Gender'] = 'Female';
		$this->assertSame( 0, Agarwal_Member_Import::preview( Agarwal_Member_Import::parse( $this->csv( array( $unknown ) ) ) )['counts']['error'] );

		// unisex names are never assumed
		$this->assertSame( '', Agarwal_Member_Import::guess_gender( 'Gunjan' ) );
		$this->assertSame( 'female', Agarwal_Member_Import::guess_gender( 'Nupur' ) );
		$this->assertSame( 'male', Agarwal_Member_Import::guess_gender( 'Mahesh' ) );
	}

	public function test_placeholders_and_late_family_members_are_not_imported(): void {
		$resp = array( 'Email address' => 'p1@import-test.example', 'Full Name (as per Emirates ID) ' => 'Arjun Sharma', 'Spouse Name' => 'Late Shri Mohan Sharma',
			'Children 1 Name' => 'No', 'Children 2 Name' => 'Not yet', 'Children 3 Name' => 'N.A.' );
		$parsed = Agarwal_Member_Import::parse( $this->csv( array( $resp ) ) );

		$this->assertCount( 1, $parsed['rows'], 'only the primary remains' );
		$this->assertStringContainsString( 'listed as late', implode( ' ', $parsed['notes'] ) );
	}

	public function test_an_adult_born_this_decade_is_a_mistyped_year_and_is_not_stored(): void {
		$resp = array( 'Email address' => 'd1@import-test.example', 'Full Name (as per Emirates ID) ' => 'Mohit Jain', 'Date of Birth' => '03/02/2026' );
		$this->run_import( $this->csv( array( $resp ) ) );

		$this->assertSame( '', (string) get_user_meta( $this->user( 'd1@import-test.example' )->ID, Agarwal_Profile::META_PREFIX . 'date_of_birth', true ) );
	}

	public function test_two_people_who_share_a_common_name_are_not_merged_as_a_couple(): void {
		$a = array( 'Email address' => 'a@import-test.example', 'Full Name (as per Emirates ID) ' => 'Amit Gupta', 'Date of Birth' => '01/01/1980', 'Spouse Name' => 'Neha Gupta', 'Spouse DOB' => '05/05/1985' );
		$b = array( 'Email address' => 'b@import-test.example', 'Full Name (as per Emirates ID) ' => 'Neha Gupta', 'Date of Birth' => '09/09/1990', 'Spouse Name' => 'Vikas Gupta', 'Spouse DOB' => '07/07/1988' );

		$job = $this->run_import( $this->csv( array( $a, $b ) ) );

		$this->assertSame( 2, $job['totals']['households'], 'different dates of birth and a different spouse listed: two families' );
	}
}
