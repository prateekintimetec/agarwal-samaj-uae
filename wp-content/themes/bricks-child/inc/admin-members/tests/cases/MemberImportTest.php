<?php

use PHPUnit\Framework\TestCase;

/**
 * Bulk member import: CSV -> paid members + family units, safe to repeat.
 * Uses throw-away @import-test.example accounts and removes everything it makes.
 */
final class MemberImportTest extends TestCase {

	private int $actor = 0;
	private ?string $orig_pagenow = null;

	protected function setUp(): void {
		parent::setUp();
		$this->orig_pagenow        = $GLOBALS['pagenow'] ?? null;
		$GLOBALS['pagenow']        = 'admin-post.php'; // the sanctioned context imports run in
		$this->actor               = (int) wp_insert_user( array( 'user_login' => 'imp_actor_' . wp_generate_password( 6, false ), 'user_email' => 'actor@import-test.example', 'user_pass' => wp_generate_password(), 'role' => 'administrator' ) );
		$this->cleanup();
		$this->actor               = (int) wp_insert_user( array( 'user_login' => 'imp_actor_' . wp_generate_password( 6, false ), 'user_email' => 'actor@import-test.example', 'user_pass' => wp_generate_password(), 'role' => 'administrator' ) );
	}

	protected function tearDown(): void {
		$this->cleanup();
		$GLOBALS['pagenow'] = $this->orig_pagenow;
		parent::tearDown();
	}

	private function cleanup(): void {
		global $wpdb;
		$ids = get_users( array( 'search' => '*@import-test.example', 'search_columns' => array( 'user_email' ), 'fields' => 'ID' ) );
		$ids = array_merge( $ids, get_users( array( 'meta_key' => Agarwal_Member_Import::META_HOUSEHOLD, 'meta_compare' => 'EXISTS', 'fields' => 'ID', 'search' => 'none-never' ) ) );
		$ids = array_unique( array_map( 'intval', array_merge( $ids, $wpdb->get_col( "SELECT user_id FROM {$wpdb->usermeta} WHERE meta_key = '" . Agarwal_Member_Import::META_HOUSEHOLD . "' AND ( meta_value LIKE 'T-%' OR meta_value LIKE '%@import-test.example' )" ) ) ) );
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

	private function csv_one(): string {
		// Deliberately not our template headings.
		return implode( "\n", array(
			'Family ID,Relationship,Name,Email ID,Mobile No,Sex,DOB (DD/MM/YYYY),Emirate,Native City,Native State,Gotra,Status,Industry,Company Name',
			'T-1,Self,Rajesh Agarwal,Rajesh@Import-Test.example,050 123 4567,M,15/03/1978,dubai,Jaipur,Rajasthan,Goyal,Business,Trading & Import/Export,Agarwal Traders',
			'T-1,Spouse,Sunita Agarwal,sunita@import-test.example,0507654321,F,02/09/1981,,,,,Housewife,,',
			'T-1,Son,Aryan Agarwal,,,,21/06/2009,,,,,Student,,',
			'T-2,Self,Mohit Garg,mohit@import-test.example,0551112222,Male,1985-01-30,Sharjah,Delhi,Delhi,Garg,Salaried,Banking,ACME',
		) ) . "\n";
	}

	private function run_import( string $csv ): array {
		$token = Agarwal_Member_Import::create_job( $csv, $this->actor );
		$job   = Agarwal_Member_Import::run_batch( $token, 60 );
		Agarwal_Member_Import::delete_job( $token );
		return $job;
	}

	private function user( string $email ): WP_User {
		$u = get_user_by( 'email', $email );
		$this->assertInstanceOf( WP_User::class, $u, "user $email should exist" );
		return $u;
	}

	private function meta( WP_User $u, string $key ): string {
		return (string) get_user_meta( $u->ID, Agarwal_Profile::META_PREFIX . $key, true );
	}

	private function count_imported(): int {
		return count( get_users( array( 'search' => '*@import-test.example', 'search_columns' => array( 'user_email' ), 'fields' => 'ID' ) ) );
	}

	public function test_headers_with_other_names_are_mapped(): void {
		$parsed = Agarwal_Member_Import::parse( $this->csv_one() );
		$this->assertSame( '', $parsed['error'] );
		$this->assertCount( 4, $parsed['rows'] );
		$this->assertSame( 'Rajesh Agarwal', $parsed['rows'][0]['data']['full_name'] );
		$this->assertSame( 'T-1', $parsed['rows'][0]['data']['household_id'] );
	}

	public function test_missing_required_columns_are_reported(): void {
		$parsed = Agarwal_Member_Import::parse( "Name,Phone\nA B,0501234567\n" );
		$this->assertStringContainsString( 'Household ID', $parsed['error'] );
	}

	public function test_import_creates_paid_households_like_registration(): void {
		$job = $this->run_import( $this->csv_one() );
		$this->assertTrue( $job['done'] );
		$this->assertSame( 4, $job['totals']['created'] );
		$this->assertSame( 0, $job['totals']['failed'] );

		$raj = $this->user( 'rajesh@import-test.example' ); // email lower-cased
		$sun = $this->user( 'sunita@import-test.example' );
		$son = get_users( array( 'meta_key' => Agarwal_Member_Import::META_KEY, 'meta_value' => 'T-1|aryan|agarwal' ) )[0];

		foreach ( array( $raj, $sun, $son ) as $u ) {
			$this->assertSame( array( 'paid_member' ), array_values( ( new WP_User( $u->ID ) )->roles ) );
		}

		$this->assertSame( 'Rajesh', $raj->first_name );
		$this->assertSame( '+971501234567', $this->meta( $raj, 'mobile_number' ) );
		$this->assertSame( 'male', $this->meta( $raj, 'gender' ) );
		$this->assertSame( '1978-03-15', $this->meta( $raj, 'date_of_birth' ) );
		$this->assertSame( 'Dubai', $this->meta( $raj, 'uae_emirate' ) );
		$this->assertSame( 'Goyal (Goel)', $this->meta( $raj, 'gotra' ) );
		$this->assertSame( 'business_owner', $this->meta( $raj, 'current_status' ) );
		$this->assertSame( 'homemaker', $this->meta( $sun, 'current_status' ) );

		// Unit: Rajesh primary, Sunita a wife (gender-resolved), Aryan a son.
		$unit = Agarwal_Family::get_unit_for_user( $raj->ID );
		$this->assertSame( $raj->ID, (int) $unit->primary_user_id );
		$relations = wp_list_pluck( Agarwal_Family::get_members( (int) $unit->id ), 'relation', 'user_id' );
		$this->assertSame( 'self', $relations[ $raj->ID ] );
		$this->assertSame( 'wife', $relations[ $sun->ID ] );
		$this->assertSame( 'son', $relations[ $son->ID ] );

		// Dependents inherit household place + gotra; the child has no email.
		$this->assertSame( 'Goyal (Goel)', $this->meta( $sun, 'gotra' ) );
		$this->assertSame( 'Jaipur', $this->meta( $son, 'native_city' ) );
		$this->assertSame( 'Dubai', $this->meta( $son, 'uae_emirate' ) );
		$this->assertSame( '', $son->user_email );
		$this->assertSame( 'male', $this->meta( $son, 'gender' ) );

		// Primary: active (family) membership row, registration complete.
		$row = Agarwal_Membership::active_for_user( $raj->ID );
		$this->assertSame( 'family_annual', $row->plan );
		$this->assertSame( 'family_annual', Agarwal_Membership::active_for_user( $this->user( 'mohit@import-test.example' )->ID )->plan, 'a lone imported member can still add family later' );
		$this->assertTrue( Agarwal_Onboarding_State::is_complete( $raj->ID ) );
		$this->assertSame( 1, count( Agarwal_Members_Admin_Test_Shim::members_listed( array( $raj->ID ) ) ) );
	}

	public function test_importing_the_same_file_again_changes_nothing(): void {
		$this->run_import( $this->csv_one() );
		$before = $this->count_imported();

		$preview = Agarwal_Member_Import::preview( Agarwal_Member_Import::parse( $this->csv_one() ) );
		$this->assertSame( 2, $preview['counts']['unchanged'] );
		$this->assertSame( 0, $preview['counts']['new'] + $preview['counts']['updated'] + $preview['counts']['error'] );

		$job = $this->run_import( $this->csv_one() );
		$this->assertSame( 0, $job['totals']['created'] + $job['totals']['updated'] );
		$this->assertSame( $before, $this->count_imported() );
		$this->assertSame( 1, count( Agarwal_Family::get_members( (int) Agarwal_Family::get_unit_for_user( $this->user( 'rajesh@import-test.example' )->ID )->id ) ) - 2 );
	}

	public function test_corrections_update_in_place_and_new_family_members_are_added(): void {
		$this->run_import( $this->csv_one() );
		$raj_id = $this->user( 'rajesh@import-test.example' )->ID;
		$before = $this->count_imported();

		$fixed = str_replace(
			array( 'sunita@import-test.example', '15/03/1978', "T-2,Self" ),
			array( 'sunita.new@import-test.example', '16/03/1978', "T-1,Daughter,Diya Agarwal,diya@import-test.example,,F,01/01/2012,,,,,Student,,\nT-2,Self" ),
			$this->csv_one()
		);
		$job = $this->run_import( $fixed );

		$this->assertSame( 0, $job['totals']['failed'] );
		$this->assertSame( $before + 1, $this->count_imported(), 'only Diya is new; nobody duplicated' );
		$this->assertFalse( get_user_by( 'email', 'sunita@import-test.example' ) );
		$sun = $this->user( 'sunita.new@import-test.example' );
		$this->assertSame( 'Sunita', $sun->first_name, 'matched through the earlier import, email corrected in place' );
		$this->assertSame( '1978-03-16', $this->meta( get_userdata( $raj_id ), 'date_of_birth' ) );
		$this->assertCount( 4, Agarwal_Family::get_members( (int) Agarwal_Family::get_unit_for_user( $raj_id )->id ) );
		$this->assertSame( 'daughter', wp_list_pluck( Agarwal_Family::get_members( (int) Agarwal_Family::get_unit_for_user( $raj_id )->id ), 'relation', 'user_id' )[ $this->user( 'diya@import-test.example' )->ID ] );
	}

	public function test_blank_cells_never_erase_existing_data(): void {
		$this->run_import( $this->csv_one() );
		$raj_id = $this->user( 'rajesh@import-test.example' )->ID;

		$blank = "Household ID,Relation,First Name,Last Name,Email,Company\nT-1,Self,Rajesh,Agarwal,rajesh@import-test.example,\n";
		$this->run_import( $blank );

		$this->assertSame( 'Agarwal Traders', get_user_meta( $raj_id, Agarwal_Profile::META_PREFIX . 'company_name', true ) );
		$this->assertSame( '1978-03-15', get_user_meta( $raj_id, Agarwal_Profile::META_PREFIX . 'date_of_birth', true ) );
	}

	public function test_existing_non_paid_account_is_upgraded_not_duplicated(): void {
		$id = wp_insert_user( array( 'user_login' => 'imp_np_' . wp_generate_password( 6, false ), 'user_email' => 'mohit@import-test.example', 'user_pass' => wp_generate_password(), 'role' => 'non_paid_member', 'first_name' => 'Mohit', 'last_name' => 'G' ) );
		$this->run_import( $this->csv_one() );

		$this->assertSame( $id, $this->user( 'mohit@import-test.example' )->ID );
		$this->assertSame( array( 'paid_member' ), array_values( ( new WP_User( $id ) )->roles ) );
		$this->assertSame( 'Garg', ( new WP_User( $id ) )->last_name );
	}

	public function test_an_existing_administrator_keeps_their_role(): void {
		$id = wp_insert_user( array( 'user_login' => 'imp_ad_' . wp_generate_password( 6, false ), 'user_email' => 'mohit@import-test.example', 'user_pass' => wp_generate_password(), 'role' => 'administrator' ) );
		$this->run_import( $this->csv_one() );

		$this->assertSame( array( 'administrator' ), array_values( ( new WP_User( $id ) )->roles ) );
	}

	public function test_a_household_with_a_problem_is_skipped_whole_and_reported(): void {
		$csv = implode( "\n", array(
			'Household ID,Relation,First Name,Last Name,Email',
			'T-8,Wife,No,Primary,noprimary@import-test.example',
			'T-9,Self,Good,Person,good@import-test.example',
			'T-9,Cousin,Bad,Relation,bad@import-test.example',
			'T-10,Self,Dup,Email,good@import-test.example',
		) ) . "\n";

		$job = $this->run_import( $csv );

		$this->assertSame( 3, $job['totals']['failed'] );
		$this->assertFalse( get_user_by( 'email', 'noprimary@import-test.example' ) );
		$this->assertFalse( get_user_by( 'email', 'bad@import-test.example' ) );
		$this->assertFalse( get_user_by( 'email', 'good@import-test.example' ), 'T-9 is skipped whole because of the Cousin row' ) ;
	}

	private function form_csv(): string {
		// The club's Google Form layout: one response per household.
		$h = 'Timestamp,Email address,Full Name (as per Emirates ID) ,Date of Birth,Mobile Number (+9715xxxxxxxx),Email ID,Emirates of Residence,Native City (or Town) in India,Native State/UT in India,Gotra ,Current Status,Designation / Role,Company / Business Name,Spouse Name,Spouse DOB,Children 1 Name,Children 1 DOB,Children 1 Gender,Children 2 Name,Children 2 DOB,Children 2 Gender,Children 3 Name,Children 3 DOB,Children 3 Gender,Linkedin Profile Link,Amount (1),Payment Proof';
		return implode( "\n", array(
			$h,
			'1/1/2026,form1@import-test.example,Harish Devkumar Example,01/01/1950,00971 50 000 0001,DEV@Import-Test.example,Dubai,Jaipur,Chattisgarh,Aeron/Airan,Business Owner,Director,Sample Co,Lata,02/02/1952,Nikhil Example,03/03/1980,Male,Ritika,,,N.A.,,,,500,proof',
			'1/2/2026,vin@import-test.example,Mahesh Sample,03/02/1970,0500000002p,mahesh sample@import-test.example,Sharjah,Delhi,Delhi,Goyal/Goel,Salaried Professional,Manager,ACME,Asha,04/04/1975,Diya,,,,,,,,,,,',
			'1/3/2026,sh@import-test.example,Sunita Sample,06/06/1962,0500000003,sh@import-test.example,Dubai,Delhi,Delhi,Kuchhal,Retired,,,Rajesh Sample,05/05/1960,,,,,,,,,,,,',
			'1/4/2026,dup@import-test.example,Old Version,03/02/1970,0501111111,dup@import-test.example,Dubai,Delhi,Delhi,Garg,Retired,,,,,,,,,,,,,,,,',
			'1/5/2026,dup@import-test.example,New Version,03/02/1970,0501111111,dup@import-test.example,Dubai,Delhi,Delhi,Garg,Retired,,,,,,,,,,,,,,,,',
		) ) . "\n";
	}

	public function test_google_form_responses_become_households(): void {
		$parsed = Agarwal_Member_Import::parse( $this->form_csv() );
		$this->assertSame( '', $parsed['error'] );
		$this->assertStringContainsString( 'are the same person (New Version) answering more than once', implode( ' ', $parsed['notes'] ) );

		$job = $this->run_import( $this->form_csv() );
		$this->assertSame( 0, $job['totals']['failed'] );

		$dev = $this->user( 'form1@import-test.example' ); // the form's "Email address" column wins over the "Email ID" answer
		$this->assertSame( 'Harish Devkumar', $dev->first_name );
		$this->assertSame( 'Example', $dev->last_name );
		$this->assertSame( '+971500000001', $this->meta( $dev, 'mobile_number' ), '00971 prefix understood' );
		$this->assertSame( 'Airan (Aeran)', $this->meta( $dev, 'gotra' ) );
		$this->assertSame( 'Chhattisgarh', $this->meta( $dev, 'native_state' ), 'spelling variant mapped' );

		$unit      = Agarwal_Family::get_unit_for_user( $dev->ID );
		$relations = array();
		foreach ( Agarwal_Family::get_members( (int) $unit->id ) as $m ) {
			$relations[ strtolower( get_userdata( $m->user_id )->first_name ) ] = $m->relation;
		}
		$this->assertSame( array( 'harish devkumar' => 'self', 'lata' => 'wife', 'nikhil' => 'son', 'ritika' => 'daughter' ), $relations, 'N.A. is not a child' );

		$vin = $this->user( 'vin@import-test.example' );
		$this->assertSame( '+971500000002', $this->meta( $vin, 'mobile_number' ), 'stray letter dropped' );

		$sh   = $this->user( 'sh@import-test.example' );
		$sunit = Agarwal_Family::get_unit_for_user( $sh->ID );
		$this->assertContains( 'husband', wp_list_pluck( Agarwal_Family::get_members( (int) $sunit->id ), 'relation' ), 'a woman primary gets a husband' );

		$this->assertSame( 'New', $this->user( 'dup@import-test.example' )->first_name, 'later response replaces the earlier one' );
	}

	public function test_gender_guess_from_first_name(): void {
		foreach ( array( 'Devendra' => 'male', 'Jagdish Sandeep' => 'male', 'Pankaj' => 'male', 'Madhu' => 'female', 'Kusum' => 'female', 'Shalini' => 'female', 'Darshana' => 'female', 'Rajiv' => 'male', 'Priya' => 'female' ) as $name => $expected ) {
			$this->assertSame( $expected, Agarwal_Member_Import::guess_gender( $name ), $name );
		}
		$this->assertSame( '', Agarwal_Member_Import::guess_gender( '' ) );
	}

	public function test_dates_phones_and_choices_are_read_leniently(): void {
		$this->assertSame( '1978-03-15', Agarwal_Member_Import::parse_date( '15/03/1978' ) );
		$this->assertSame( '1978-03-05', Agarwal_Member_Import::parse_date( '5-3-1978' ) );
		$this->assertSame( '1978-03-15', Agarwal_Member_Import::parse_date( '15 Mar 1978' ) );
		$this->assertSame( '1978-03-15', Agarwal_Member_Import::parse_date( '28564' ) );
		$this->assertNull( Agarwal_Member_Import::parse_date( '31/02/1990' ) );
		$this->assertNull( Agarwal_Member_Import::parse_date( '15/03/2999' ) );
		$this->assertSame( 'Goyal (Goel)', Agarwal_Member_Import::match_option( 'goel', array_combine( agarwal_get_gotras(), agarwal_get_gotras() ) ) );
		$this->assertSame( 'Airan (Aeran)', Agarwal_Member_Import::match_option( 'Aeran', array_combine( agarwal_get_gotras(), agarwal_get_gotras() ) ) );
	}
}

/** Mirrors the Members list's own query so the test proves imported users show up in it. */
final class Agarwal_Members_Admin_Test_Shim {
	public static function members_listed( array $ids ): array {
		$q = Agarwal_Member_Status::query( array( 'number' => 1000 ) );
		return array_values( array_filter( (array) ( $q['users'] ?? $q ), static function ( $u ) use ( $ids ) {
			return in_array( (int) $u->ID, $ids, true );
		} ) );
	}
}
