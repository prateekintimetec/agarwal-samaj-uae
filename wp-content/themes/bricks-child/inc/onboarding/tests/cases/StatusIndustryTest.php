<?php

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Current Status vs Industry:
 *  - no Industry for a Student, a Homemaker or a child "Not yet in school"
 *    (own profile, family members, editing, the Membership page);
 *  - "Not yet in school" is only ever offered for a Son or Daughter.
 *
 * Cleanup is scoped to the users this class creates.
 */
final class StatusIndustryTest extends TestCase {

	private array $user_ids = array();
	private array $unit_ids = array();
	private ?string $orig_pagenow = null;

	protected function setUp(): void {
		parent::setUp();
		add_filter( 'pre_wp_mail', '__return_true' );
		add_filter( 'send_email_change_email', '__return_false' );
		$this->orig_pagenow = $GLOBALS['pagenow'] ?? null;
		$GLOBALS['pagenow'] = 'admin-post.php';
	}

	protected function tearDown(): void {
		global $wpdb;

		remove_filter( 'pre_wp_mail', '__return_true' );
		remove_filter( 'send_email_change_email', '__return_false' );

		$ids = array_map( 'intval', $this->user_ids );
		foreach ( $this->unit_ids as $unit ) {
			$ids = array_merge( $ids, array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT user_id FROM ' . Agarwal_Family::table_members() . ' WHERE family_unit_id = %d', $unit ) ) ) );
			$wpdb->delete( Agarwal_Family::table_members(), array( 'family_unit_id' => $unit ) );
			$wpdb->delete( Agarwal_Family::table_units(), array( 'id' => $unit ) );
		}
		$ids = array_values( array_unique( $ids ) );
		if ( $ids ) {
			$in    = implode( ',', $ids );
			$table = $wpdb->prefix . 'agarwal_audit_log';
			$wpdb->query( "DELETE FROM {$table} WHERE actor_user_id IN ({$in}) OR ( object_type = 'user' AND object_id IN ({$in}) )" ); // phpcs:ignore WordPress.DB.PreparedSQL
			foreach ( $this->unit_ids as $unit ) {
				$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE object_type = 'family_unit' AND object_id = %d", $unit ) );
			}
		}
		foreach ( $ids as $uid ) {
			delete_transient( "agarwal_sticky_edit_family_{$uid}" );
			wp_delete_user( $uid );
		}

		$this->user_ids = $this->unit_ids = array();
		$_GET = $_REQUEST = array();
		wp_set_current_user( 0 );
		$GLOBALS['pagenow'] = $this->orig_pagenow;
		parent::tearDown();
	}

	// -- fixtures ---------------------------------------------------------

	private function make_user(): int {
		$id = wp_insert_user(
			array(
				'user_login' => 'agarwal_status_' . wp_generate_password( 8, false ),
				'user_email' => 'status-' . wp_generate_password( 8, false ) . '@example.com',
				'user_pass'  => wp_generate_password(),
				'first_name' => 'Rajesh',
				'last_name'  => 'Agarwal',
				'role'       => 'paid_member',
			)
		);
		$this->user_ids[] = $id;
		update_user_meta( $id, Agarwal_Profile::META_PREFIX . 'gotra', 'Garg' );
		return $id;
	}

	/** A primary with a household, finished registration, in edit mode. */
	private function primary(): int {
		$primary = $this->make_user();
		$this->unit_ids[] = Agarwal_Family::create_unit( $primary );
		Agarwal_Onboarding_State::set_step( $primary, Agarwal_Onboarding_State::STEP_COMPLETE );
		Agarwal_Onboarding_State::start_editing( $primary );
		return $primary;
	}

	private function details( array $change = array() ): array {
		return array_merge(
			array(
				'mobile_number'  => '0501234567',
				'gender'         => 'male',
				'date_of_birth'  => '1990-05-15',
				'uae_emirate'    => 'Dubai',
				'native_city'    => 'Jaipur',
				'native_state'   => 'Rajasthan',
				'current_status' => 'business_owner',
				'industry'       => array_key_first( Agarwal_Profile_Fields::get_options( 'industry' ) ),
				'company_name'   => 'Acme LLC',
			),
			$change
		);
	}

	private function row( string $relation, string $status, array $change = array() ): array {
		$is_child = in_array( $relation, array( 'son', 'daughter' ), true );
		$raw      = '05' . str_pad( (string) mt_rand( 10000000, 99999999 ), 8, '0', STR_PAD_LEFT );
		$phone    = Agarwal_Family_Otp::send( $raw );
		Agarwal_Family_Otp::verify( $phone, Agarwal_OTP_Client_Fake::get_last_code( $phone ) );

		return array_merge(
			array(
				'first_name'     => ucfirst( $relation ),
				'last_name'      => 'Agarwal',
				'email'          => $is_child ? '' : $relation . '-' . wp_generate_password( 8, false ) . '@example.com',
				'relation'       => $relation,
				'dob'            => $is_child ? '2020-03-04' : '1988-09-09',
				'gender'         => in_array( $relation, array( 'son', 'husband', 'father' ), true ) ? 'male' : 'female',
				'current_status' => $status,
				'industry'       => '',
				'mobile_number'  => $is_child ? '' : $raw,
			),
			$change
		);
	}

	private function add( int $primary, array $rows ) {
		$result = Agarwal_Family_Registration::add_members( $primary, $rows );
		if ( is_array( $result ) ) {
			$this->user_ids = array_merge( $this->user_ids, $result );
		}
		return $result;
	}

	private function render( int $user_id, array $query = array() ): string {
		wp_set_current_user( $user_id );
		$_GET = $_REQUEST = $query;
		$html = do_shortcode( '[agarwal_onboarding]' );
		$_GET = $_REQUEST = array();
		return $html;
	}

	private function meta( int $user_id, string $key ): string {
		return (string) get_user_meta( $user_id, Agarwal_Profile::META_PREFIX . $key, true );
	}

	// ======================================================================
	// Own profile
	// ======================================================================

	public static function no_industry_provider(): array {
		return array(
			'student'   => array( 'student' ),
			'homemaker' => array( 'homemaker' ),
		);
	}

	#[DataProvider( 'no_industry_provider' )]
	public function test_a_student_or_homemaker_needs_no_industry_for_their_own_profile( string $status ): void {
		$user   = $this->make_user();
		$result = Agarwal_Profile::save( $user, $this->details( array( 'current_status' => $status, 'industry' => '' ) ) );

		$this->assertTrue( $result, is_wp_error( $result ) ? wp_json_encode( $result->get_error_data() ) : '' );
		$this->assertSame( '', $this->meta( $user, 'industry' ) );
	}

	public function test_everyone_else_still_has_to_give_an_industry(): void {
		foreach ( array( 'business_owner', 'salaried', 'consultant', 'retired', 'other' ) as $status ) {
			$user   = $this->make_user();
			$result = Agarwal_Profile::save( $user, $this->details( array( 'current_status' => $status, 'industry' => '', 'designation_role' => 'Engineer' ) ) );

			$this->assertInstanceOf( WP_Error::class, $result, $status );
			$this->assertArrayHasKey( 'industry', $result->get_error_data(), $status );
		}
	}

	public function test_switching_to_homemaker_clears_an_industry_that_was_saved_before(): void {
		$user = $this->make_user();
		$this->assertTrue( Agarwal_Profile::save( $user, $this->details() ) );
		$this->assertNotSame( '', $this->meta( $user, 'industry' ) );

		$this->assertTrue( Agarwal_Profile::save( $user, $this->details( array( 'current_status' => 'homemaker', 'industry' => 'Other' ) ) ) );
		$this->assertSame( '', $this->meta( $user, 'industry' ), 'even if one was posted, it is dropped' );
	}

	public function test_industry_is_not_required_or_visible_for_the_no_industry_statuses(): void {
		foreach ( Agarwal_Profile_Fields::NO_INDUSTRY_STATUSES as $status ) {
			$values = array( 'current_status' => $status );
			$this->assertFalse( Agarwal_Profile_Fields::is_visible( 'industry', $values ), $status );
			$this->assertFalse( Agarwal_Profile_Fields::is_required( 'industry', $values ), $status );
		}
		foreach ( array( 'business_owner', 'salaried', 'consultant', 'retired', 'other', '' ) as $status ) {
			$this->assertTrue( Agarwal_Profile_Fields::is_visible( 'industry', array( 'current_status' => $status ) ), "'$status'" );
		}
		$this->assertTrue( Agarwal_Profile_Fields::is_required( 'industry', array( 'current_status' => 'salaried' ) ) );
	}

	public function test_the_new_status_exists_and_is_only_for_children(): void {
		$this->assertSame( 'Not yet in school', Agarwal_Profile_Fields::get_options( 'current_status' )['not_in_school'] );
		$this->assertArrayNotHasKey( 'not_in_school', Agarwal_Profile_Fields::own_status_options( '' ) );
		$this->assertArrayNotHasKey( 'not_in_school', Agarwal_Profile_Fields::own_status_options( 'salaried' ) );
		$this->assertArrayHasKey( 'not_in_school', Agarwal_Profile_Fields::own_status_options( 'not_in_school' ), 'a child who has it keeps it' );
		$this->assertArrayHasKey( 'homemaker', Agarwal_Profile_Fields::own_status_options( '' ), 'everything else is unchanged' );
	}

	public function test_an_adult_cannot_choose_not_yet_in_school_for_themselves_but_a_child_who_has_it_can_resave(): void {
		$user   = $this->make_user();
		$result = Agarwal_Profile::save( $user, $this->details( array( 'current_status' => 'not_in_school', 'industry' => '' ) ) );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertArrayHasKey( 'current_status', $result->get_error_data() );

		$child = $this->make_user();
		update_user_meta( $child, Agarwal_Profile::META_PREFIX . 'current_status', 'not_in_school' );
		$result = Agarwal_Profile::save( $child, $this->details( array( 'current_status' => 'not_in_school', 'industry' => '' ) ) );
		$this->assertTrue( $result, 'saving their own details keeps it' );
		$this->assertSame( 'not_in_school', $this->meta( $child, 'current_status' ) );
	}

	public function test_the_own_details_screen_hides_industry_for_homemakers_and_does_not_offer_the_child_status(): void {
		$primary = $this->primary();
		$this->assertTrue( Agarwal_Profile::save( $primary, $this->details( array( 'current_status' => 'homemaker', 'industry' => '' ) ) ) );
		$html = $this->render( $primary );

		$this->assertStringNotContainsString( 'Not yet in school', $html, 'an adult is never offered it' );
		$this->assertMatchesRegularExpression( '~data-hide-if=[\'"][^\'"]*homemaker[^\'"]*[\'"]~', $html, 'the script hides Industry for a homemaker' );
		$this->assertMatchesRegularExpression( '~data-hide-if=[\'"][^\'"]*not_in_school~', $html );
		$this->assertMatchesRegularExpression( '~<div class="agarwal-field"[^>]*data-hide-if[^>]*style="display:\s*none~', $html, 'and it starts hidden for a saved homemaker' );
	}

	public function test_the_own_details_screen_keeps_the_child_status_for_a_child_who_has_it(): void {
		$primary = $this->primary();
		update_user_meta( $primary, Agarwal_Profile::META_PREFIX . 'current_status', 'not_in_school' );
		$html = $this->render( $primary );

		$this->assertMatchesRegularExpression( '~<option value="not_in_school"\s+selected~', $html );
	}

	// ======================================================================
	// Family members
	// ======================================================================

	public function test_a_homemaker_family_member_needs_no_industry(): void {
		$primary = $this->primary();
		$ids     = $this->add( $primary, array( $this->row( 'wife', 'homemaker' ) ) );

		$this->assertIsArray( $ids, is_wp_error( $ids ) ? $ids->get_error_code() : '' );
		$this->assertSame( 'homemaker', $this->meta( $ids[0], 'current_status' ) );
		$this->assertSame( '', $this->meta( $ids[0], 'industry' ) );
	}

	public function test_an_industry_typed_for_a_homemaker_or_student_or_young_child_is_dropped(): void {
		$primary = $this->primary();
		$industry = array_key_first( Agarwal_Profile_Fields::get_options( 'industry' ) );
		$ids = $this->add(
			$primary,
			array(
				'0' => $this->row( 'wife', 'homemaker', array( 'industry' => $industry ) ),
				'1' => $this->row( 'son', 'student', array( 'industry' => $industry ) ),
				'2' => $this->row( 'daughter', 'not_in_school', array( 'industry' => $industry ) ),
			)
		);

		$this->assertIsArray( $ids, is_wp_error( $ids ) ? $ids->get_error_code() : '' );
		foreach ( $ids as $id ) {
			$this->assertSame( '', $this->meta( $id, 'industry' ), "member $id" );
		}
	}

	public function test_an_adult_family_member_still_needs_an_industry_unless_a_homemaker(): void {
		$primary = $this->primary();
		$result  = $this->add( $primary, array( $this->row( 'husband', 'business_owner' ) ) );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'invalid_member_industry', $result->get_error_code() );
	}

	public function test_a_son_or_daughter_can_be_not_yet_in_school(): void {
		$primary = $this->primary();
		$ids     = $this->add( $primary, array( '0' => $this->row( 'son', 'not_in_school' ), '1' => $this->row( 'daughter', 'not_in_school' ) ) );

		$this->assertIsArray( $ids, is_wp_error( $ids ) ? $ids->get_error_code() : '' );
		$this->assertSame( 'not_in_school', $this->meta( $ids[0], 'current_status' ) );
		$this->assertSame( 'not_in_school', $this->meta( $ids[1], 'current_status' ) );
		$this->assertSame( '', $this->meta( $ids[0], 'designation_role' ) );
	}

	public static function adult_relation_provider(): array {
		return array( 'wife' => array( 'wife' ), 'husband' => array( 'husband' ), 'father' => array( 'father' ), 'mother' => array( 'mother' ) );
	}

	#[DataProvider( 'adult_relation_provider' )]
	public function test_not_yet_in_school_is_refused_for_an_adult_relation( string $relation ): void {
		$primary = $this->primary();
		$result  = $this->add( $primary, array( $this->row( $relation, 'not_in_school' ) ) );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'invalid_member_status', $result->get_error_code() );
		$unit = Agarwal_Family::get_unit_for_user( $primary );
		$this->assertCount( 1, Agarwal_Family::get_members( (int) $unit->id ), 'nobody was added' );
	}

	public function test_editing_a_member_to_homemaker_removes_their_industry(): void {
		$primary  = $this->primary();
		$industry = array_key_first( Agarwal_Profile_Fields::get_options( 'industry' ) );
		$ids      = $this->add( $primary, array( $this->row( 'mother', 'retired', array( 'industry' => $industry ) ) ) );
		$this->assertIsArray( $ids );
		$this->assertSame( $industry, $this->meta( $ids[0], 'industry' ) );

		$member = $this->row( 'mother', 'homemaker', array( 'email' => get_userdata( $ids[0] )->user_email ) );
		$this->assertTrue( Agarwal_Family_Registration::update_member( $primary, $ids[0], $member ) );
		$this->assertSame( '', $this->meta( $ids[0], 'industry' ) );
		$this->assertSame( 'homemaker', $this->meta( $ids[0], 'current_status' ) );
	}

	public function test_editing_a_wife_to_not_yet_in_school_is_refused(): void {
		$primary = $this->primary();
		$ids     = $this->add( $primary, array( $this->row( 'wife', 'homemaker' ) ) );
		$result  = Agarwal_Family_Registration::update_member( $primary, $ids[0], $this->row( 'wife', 'not_in_school', array( 'email' => get_userdata( $ids[0] )->user_email ) ) );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'homemaker', $this->meta( $ids[0], 'current_status' ), 'unchanged' );
	}

	// ======================================================================
	// The family-member form as rendered
	// ======================================================================

	private function status_select( string $html ): string {
		return preg_match( '~<select name="agarwal_family_member\[[^\]]+\]\[current_status\]".*?</select>~s', $html, $m ) ? $m[0] : '';
	}

	private function industry_field( string $html ): string {
		return preg_match( '~<div class="agarwal-field agarwal-family-industry"[^>]*>~', $html, $m ) ? $m[0] : '';
	}

	public function test_the_add_form_ships_the_child_status_hidden_until_a_son_or_daughter_is_picked(): void {
		$primary = $this->primary();
		$html    = $this->render( $primary, array( 'agarwal_edit' => 'add' ) );
		$select  = $this->status_select( $html );

		$this->assertMatchesRegularExpression( '~<option value="not_in_school"[^>]*data-child-only="1"[^>]*hidden disabled>Not yet in school</option>~', $select );
		$this->assertMatchesRegularExpression( '~<option value="homemaker"[^>]*>Homemaker</option>~', $select );
		$this->assertStringNotContainsString( 'value="homemaker" hidden', $select );
	}

	public function test_a_childs_edit_form_offers_the_child_status_and_an_adults_does_not(): void {
		$primary = $this->primary();
		$ids     = $this->add( $primary, array( '0' => $this->row( 'son', 'student' ), '1' => $this->row( 'wife', 'homemaker' ) ) );

		$son = $this->status_select( $this->render( $primary, array( 'agarwal_edit' => 'member', 'agarwal_edit_member' => (string) $ids[0] ) ) );
		$this->assertMatchesRegularExpression( '~<option value="not_in_school"[^>]*data-child-only="1"\s*>Not yet in school</option>~', $son, 'enabled for a son' );

		$wife = $this->status_select( $this->render( $primary, array( 'agarwal_edit' => 'member', 'agarwal_edit_member' => (string) $ids[1] ) ) );
		$this->assertMatchesRegularExpression( '~<option value="not_in_school"[^>]*hidden disabled>~', $wife, 'not offered for a wife' );
	}

	public static function form_status_provider(): array {
		return array(
			'student'       => array( 'son', 'student', true ),
			'homemaker'     => array( 'wife', 'homemaker', true ),
			'not in school' => array( 'daughter', 'not_in_school', true ),
			'salaried'      => array( 'husband', 'salaried', false ),
			'retired'       => array( 'father', 'retired', false ),
			'business'      => array( 'husband', 'business_owner', false ),
		);
	}

	#[DataProvider( 'form_status_provider' )]
	public function test_the_industry_box_starts_hidden_only_for_the_no_industry_statuses( string $relation, string $status, bool $hidden ): void {
		$primary  = $this->primary();
		$industry = array_key_first( Agarwal_Profile_Fields::get_options( 'industry' ) );
		$ids      = $this->add( $primary, array( $this->row( $relation, $status, array( 'industry' => $industry, 'designation_role' => 'Engineer' ) ) ) );
		$this->assertIsArray( $ids, is_wp_error( $ids ) ? $ids->get_error_code() : '' );

		$field = $this->industry_field( $this->render( $primary, array( 'agarwal_edit' => 'member', 'agarwal_edit_member' => (string) $ids[0] ) ) );
		$this->assertNotSame( '', $field );
		if ( $hidden ) {
			$this->assertStringContainsString( 'display:none', $field );
		} else {
			$this->assertStringNotContainsString( 'display:none', $field );
		}
	}

	public function test_the_script_knows_the_same_statuses_as_the_server(): void {
		$js = file_get_contents( get_stylesheet_directory() . '/inc/onboarding/assets/onboarding.js' );

		$this->assertSame( 1, preg_match( "~var NO_INDUSTRY = \[([^\]]+)\]~", $js, $m ) );
		preg_match_all( "~'([a-z_]+)'~", $m[1], $slugs );
		$this->assertEqualsCanonicalizing( Agarwal_Profile_Fields::NO_INDUSTRY_STATUSES, $slugs[1], 'keep onboarding.js in step with Agarwal_Profile_Fields::NO_INDUSTRY_STATUSES' );
		$this->assertStringContainsString( 'option[data-child-only]', $js );
	}

	// ======================================================================
	// The Membership page
	// ======================================================================

	private function dashboard( int $user_id ): string {
		wp_set_current_user( $user_id );
		$html = do_shortcode( '[agarwal_dashboard]' );
		return $html;
	}

	public function test_the_membership_page_does_not_list_or_ask_for_industry_for_a_homemaker(): void {
		$primary = $this->primary();
		Agarwal_Profile::save( $primary, $this->details() );
		// An older value left behind after their status changed to homemaker.
		update_user_meta( $primary, Agarwal_Profile::META_PREFIX . 'current_status', 'homemaker' );
		$this->assertNotSame( '', $this->meta( $primary, 'industry' ) );

		$html = $this->dashboard( $primary );
		$this->assertStringNotContainsString( 'Industry', $html, 'neither listed nor reported as missing' );
		$this->assertStringContainsString( 'Homemaker', $html );
	}

	public function test_the_membership_page_still_flags_a_missing_industry_for_others(): void {
		$primary = $this->primary();
		update_user_meta( $primary, Agarwal_Profile::META_PREFIX . 'current_status', 'business_owner' );
		$html = $this->dashboard( $primary );

		$this->assertStringContainsString( 'Still needed:', $html );
		$this->assertStringContainsString( 'Industry', $html );
	}
}
