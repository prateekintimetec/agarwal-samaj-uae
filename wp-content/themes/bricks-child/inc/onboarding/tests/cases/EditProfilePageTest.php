<?php

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

if ( ! class_exists( 'Agarwal_Test_Redirect' ) ) {
	/** Thrown from the wp_redirect filter so a handler's wp_safe_redirect()+exit can be observed. */
	class Agarwal_Test_Redirect extends Exception {
		public string $location = '';
	}
	/** Thrown from the wp_die handler so a refused request can be observed. */
	class Agarwal_Test_Die extends Exception {}
}

/**
 * Edit Profile as separate focused screens.
 *
 * /membership/ has the entry buttons (own details, each family member, add a
 * family member); each opens ONE screen with ONE form, Save at the bottom next
 * to Cancel; a successful save returns to /membership/ with a confirmation.
 *
 * Renders the real shortcodes and drives the real admin-post handlers (their
 * redirects are captured, nothing exits). Cleanup is scoped to the users this
 * class creates; it never blanket-deletes the audit log.
 */
final class EditProfilePageTest extends TestCase {

	private array $user_ids       = array();
	private array $unit_ids       = array();
	private array $membership_ids = array();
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

		remove_all_filters( 'wp_redirect' );
		remove_all_filters( 'wp_die_handler' );
		remove_all_filters( 'agarwal_payments_enabled' );
		remove_filter( 'pre_wp_mail', '__return_true' );
		remove_filter( 'send_email_change_email', '__return_false' );

		$ids = array_map( 'intval', $this->user_ids );

		foreach ( $this->membership_ids as $id ) {
			$wpdb->delete( $wpdb->prefix . 'agarwal_memberships', array( 'id' => $id ) );
		}
		foreach ( $this->unit_ids as $id ) {
			$ids = array_merge( $ids, array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT user_id FROM ' . Agarwal_Family::table_members() . ' WHERE family_unit_id = %d', $id ) ) ) );
			$wpdb->delete( Agarwal_Family::table_members(), array( 'family_unit_id' => $id ) );
			$wpdb->delete( Agarwal_Family::table_units(), array( 'id' => $id ) );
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
			delete_transient( "agarwal_sticky_edit_info_{$uid}" );
			wp_delete_user( $uid );
		}

		$this->user_ids = $this->unit_ids = $this->membership_ids = array();
		$_GET = $_POST = $_REQUEST = $_FILES = array();
		unset( $_SERVER['HTTP_REFERER'] );
		wp_set_current_user( 0 );
		$GLOBALS['pagenow'] = $this->orig_pagenow;
		parent::tearDown();
	}

	// ======================================================================
	// Fixtures
	// ======================================================================

	private function make_user( string $first = 'Rajesh', string $last = 'Agarwal', string $role = 'paid_member' ): int {
		$id = wp_insert_user(
			array(
				'user_login' => 'agarwal_editpage_' . wp_generate_password( 8, false ),
				'user_email' => 'editpage-' . wp_generate_password( 8, false ) . '@example.com',
				'user_pass'  => wp_generate_password(),
				'first_name' => $first,
				'last_name'  => $last,
				'role'       => $role,
			)
		);
		$this->user_ids[] = $id;
		return $id;
	}

	private function activate_membership( int $user_id, string $plan_id ): void {
		Agarwal_Membership_Sync::handle_event(
			json_decode(
				wp_json_encode(
					array(
						'type' => 'checkout.session.completed',
						'data' => array(
							'object' => array(
								'id'           => 'cs_editpage_' . wp_generate_password( 6, false ),
								'subscription' => 'sub_editpage_' . wp_generate_password( 6, false ),
								'metadata'     => array( 'user_id' => (string) $user_id, 'plan_id' => $plan_id ),
							),
						),
					)
				)
			)
		);
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}agarwal_memberships WHERE user_id = %d ORDER BY id DESC LIMIT 1", $user_id ) );
		if ( $row ) {
			$this->membership_ids[] = (int) $row->id;
		}
	}

	private function son( string $first, string $last = 'Agarwal' ): array {
		return array(
			'first_name'     => $first,
			'last_name'      => $last,
			'email'          => '',
			'relation'       => 'son',
			'dob'            => '2012-04-05',
			'gender'         => 'male',
			'current_status' => 'student',
			'mobile_number'  => '',
		);
	}

	private function verified_phone(): string {
		$raw   = '05' . str_pad( (string) mt_rand( 10000000, 99999999 ), 8, '0', STR_PAD_LEFT );
		$phone = Agarwal_Family_Otp::send( $raw );
		Agarwal_Family_Otp::verify( $phone, Agarwal_OTP_Client_Fake::get_last_code( $phone ) );
		return $raw;
	}

	private function wife( string $first = 'Sunita' ): array {
		return array(
			'first_name'     => $first,
			'last_name'      => 'Agarwal',
			'email'          => 'wife-' . wp_generate_password( 8, false ) . '@example.com',
			'relation'       => 'wife',
			'dob'            => '1988-09-09',
			'gender'         => 'female',
			'current_status' => 'homemaker',
			'industry'       => array_key_first( Agarwal_Profile_Fields::get_options( 'industry' ) ),
			'mobile_number'  => $this->verified_phone(),
		);
	}

	/**
	 * A finished household.
	 *
	 * @param array[] $members Rows for Agarwal_Family_Registration::add_members().
	 * @param string  $plan    '' for no membership row, else a plan id.
	 * @param bool    $editing Whether the primary is already in edit mode.
	 * @return array{0:int,1:int[],2:int} primary id, member ids, unit id
	 */
	private function household( array $members = array(), string $plan = '', bool $editing = true ): array {
		$primary = $this->make_user();
		$unit_id = Agarwal_Family::create_unit( $primary );
		$this->unit_ids[] = $unit_id;
		Agarwal_Onboarding_State::set_step( $primary, Agarwal_Onboarding_State::STEP_COMPLETE );
		if ( '' !== $plan ) {
			$this->activate_membership( $primary, $plan );
		}

		$ids = array();
		if ( $members ) {
			$added = Agarwal_Family_Registration::add_members( $primary, $members );
			$this->assertIsArray( $added, is_wp_error( $added ) ? $added->get_error_code() : '' );
			$ids            = array_map( 'intval', $added );
			$this->user_ids = array_merge( $this->user_ids, $ids );
		}

		if ( $editing ) {
			Agarwal_Onboarding_State::start_editing( $primary );
		}
		return array( $primary, $ids, $unit_id );
	}

	private function die_instead_of_exit(): void {
		add_filter(
			'wp_die_handler',
			static function () {
				return static function () {
					throw new Agarwal_Test_Die( 'died' );
				};
			}
		);
	}

	// ======================================================================
	// Rendering helpers
	// ======================================================================

	/** The registration page (where the Edit Profile screens live) as $user_id, with $query as the URL's query string. */
	private function render( int $user_id, array $query = array() ): string {
		wp_set_current_user( $user_id );
		$_GET = $_REQUEST = $query;
		$html = do_shortcode( '[agarwal_onboarding]' );
		$_GET = $_REQUEST = array();
		return $html;
	}

	/** The Membership page as $user_id. */
	private function dashboard( int $user_id, array $query = array() ): string {
		wp_set_current_user( $user_id );
		$_GET = $_REQUEST = $query;
		$html = do_shortcode( '[agarwal_dashboard]' );
		$_GET = $_REQUEST = array();
		return $html;
	}

	private function text( string $html ): string {
		return html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES, 'UTF-8' );
	}

	private function notices( string $html ): int {
		return substr_count( $html, 'agarwal-form-notice agarwal-form-notice--' );
	}

	/** The "My Family" card on the Membership page. */
	private function family_card( string $html ): string {
		return preg_match( '~<h2>My Family</h2>.*?</section>~s', $html, $m ) ? $m[0] : '';
	}

	/**
	 * Every "start editing" button on a page, as the fields the browser would
	 * POST, plus its label.
	 *
	 * @return array<int,array{fields:array,label:string,aria:string}>
	 */
	private function start_buttons( string $html ): array {
		$out = array();
		preg_match_all( '~<form[^>]*>.*?</form>~s', $html, $forms );
		foreach ( $forms[0] as $form ) {
			if ( false === strpos( $form, 'value="agarwal_start_edit_profile"' ) ) {
				continue;
			}
			preg_match_all( '~<input type="hidden"[^>]*name="([^"]+)"[^>]*value="([^"]*)"~', $form, $in, PREG_SET_ORDER );
			$fields = array();
			foreach ( $in as $i ) {
				$fields[ $i[1] ] = html_entity_decode( $i[2] );
			}
			preg_match( '~<button[^>]*>(.*?)</button>~s', $form, $b );
			preg_match( '~aria-label="([^"]*)"~', $form, $a );
			$out[] = array( 'fields' => $fields, 'label' => trim( wp_strip_all_tags( $b[1] ?? '' ) ), 'aria' => html_entity_decode( $a[1] ?? '' ) );
		}
		return $out;
	}

	/** The start button for one family member on the Membership page. */
	private function member_button( string $html, int $member_id ): ?array {
		foreach ( $this->start_buttons( $html ) as $b ) {
			if ( ( $b['fields']['agarwal_edit_member'] ?? '' ) === (string) $member_id ) {
				return $b;
			}
		}
		return null;
	}

	private function add_button( string $html ): ?array {
		foreach ( $this->start_buttons( $html ) as $b ) {
			if ( 'add' === ( $b['fields']['agarwal_edit_view'] ?? '' ) ) {
				return $b;
			}
		}
		return null;
	}

	/** Count real <form> elements on the page (each Edit screen has the Cancel form plus one working form). */
	private function forms( string $html ): int {
		return substr_count( $html, '<form ' );
	}

	// ======================================================================
	// Driving the handlers
	// ======================================================================

	/**
	 * Run an admin-post handler as $user_id and return where it redirected.
	 *
	 * @return array{url:string,base:string,query:array,status:string,args:array,saved:string}
	 */
	private function submit( int $user_id, string $handler, string $nonce_action, array $post, string $referer = '' ): array {
		wp_set_current_user( $user_id );
		$_POST    = $post + array( '_wpnonce' => wp_create_nonce( $nonce_action ) );
		$_REQUEST = $_POST;
		$_FILES   = array();
		$_SERVER['HTTP_REFERER'] = '' !== $referer ? $referer : Agarwal_Membership_CTA::register_url();

		add_filter(
			'wp_redirect',
			static function ( $location ) {
				$e           = new Agarwal_Test_Redirect( 'redirect' );
				$e->location = (string) $location;
				throw $e;
			},
			1
		);

		$url = '';
		try {
			Agarwal_Onboarding_Shortcodes::$handler();
			$this->fail( "$handler did not redirect" );
		} catch ( Agarwal_Test_Redirect $e ) {
			$url = $e->location;
		} finally {
			remove_all_filters( 'wp_redirect' );
			$_POST = $_REQUEST = $_FILES = array();
			unset( $_SERVER['HTTP_REFERER'] );
		}

		$parts = wp_parse_url( $url );
		$query = array();
		parse_str( $parts['query'] ?? '', $query );
		$args = $query;
		unset( $args['agarwal_step'] );

		return array(
			'url'    => $url,
			'base'   => ( $parts['scheme'] ?? '' ) . '://' . ( $parts['host'] ?? '' ) . ( $parts['path'] ?? '' ),
			'query'  => $query,
			'status' => (string) ( $query['agarwal_step'] ?? '' ),
			'args'   => $args,
			'saved'  => (string) ( $query['agarwal_saved'] ?? '' ),
		);
	}

	/** POST the fields of a button found on the Membership page, as the browser would. */
	private function press( int $user_id, array $button ): array {
		return $this->submit( $user_id, 'handle_start_edit_profile', Agarwal_Onboarding_Shortcodes::NONCE_EDIT_START, array_diff_key( $button['fields'], array( '_wpnonce' => 1, '_wp_http_referer' => 1 ) ) );
	}

	private function start( int $user_id, array $post = array() ): array {
		return $this->submit( $user_id, 'handle_start_edit_profile', Agarwal_Onboarding_Shortcodes::NONCE_EDIT_START, $post );
	}

	private function register_base(): string {
		$p = wp_parse_url( Agarwal_Membership_CTA::register_url() );
		return $p['scheme'] . '://' . $p['host'] . ( $p['path'] ?? '' );
	}

	private function account_base(): string {
		$p = wp_parse_url( apply_filters( 'agarwal_member_account_url', home_url( '/membership/' ) ) );
		return $p['scheme'] . '://' . $p['host'] . ( $p['path'] ?? '' );
	}

	private function member_post( array $row, string $index = '0' ): array {
		return array( 'agarwal_family_member' => array( $index => $row ) );
	}

	private function valid_details( int $user_id ): array {
		update_user_meta( $user_id, Agarwal_Profile::META_PREFIX . 'gotra', 'Garg' );
		return array(
			'mobile_number'  => '0501234567',
			'gender'         => 'male',
			'date_of_birth'  => '1990-05-15',
			'uae_emirate'    => 'Dubai',
			'native_city'    => 'Jaipur',
			'native_state'   => 'Rajasthan',
			'current_status' => 'business_owner',
			'industry'       => array_key_first( Agarwal_Profile_Fields::get_options( 'industry' ) ),
			'company_name'   => 'Acme LLC',
		);
	}

	private function update_member( int $primary, int $member_id, array $row, string $referer = '' ): array {
		return $this->submit( $primary, 'handle_update_family_member', Agarwal_Onboarding_Shortcodes::NONCE_UPDATE_FAMILY, array( 'agarwal_member_user_id' => (string) $member_id ) + $this->member_post( $row ), $referer );
	}

	private function add_members( int $primary, array $rows ): array {
		return $this->submit( $primary, 'handle_add_family_member', Agarwal_Onboarding_Shortcodes::NONCE_ADD_FAMILY, array( 'agarwal_family_member' => $rows ) );
	}

	private function household_member_ids( int $primary ): array {
		$unit = Agarwal_Family::get_unit_for_user( $primary );
		$ids  = array();
		foreach ( Agarwal_Family::get_members( (int) $unit->id ) as $m ) {
			$ids[] = (int) $m->user_id;
		}
		$this->user_ids = array_merge( $this->user_ids, $ids );
		return $ids;
	}

	// ======================================================================
	// A. Entry: which screen the button opens
	// ======================================================================

	public function test_a_button_with_no_screen_opens_the_members_own_details(): void {
		list( $primary ) = $this->household( array( $this->son( 'Aarav' ) ), '', false );
		$r = $this->start( $primary );

		$this->assertSame( $this->register_base(), $r['base'] );
		$this->assertArrayNotHasKey( 'agarwal_edit', $r['args'] );
		$this->assertTrue( Agarwal_Onboarding_State::is_editing( $primary ) );
		$this->assertStringContainsString( 'Edit Your Details', $this->render( $primary, $r['query'] ) );
	}

	public function test_a_member_button_opens_that_family_members_screen(): void {
		list( $primary, $ids ) = $this->household( array( $this->son( 'Aarav' ), $this->son( 'Priya' ) ), '', false );
		$r = $this->start( $primary, array( 'agarwal_edit_view' => 'member', 'agarwal_edit_member' => (string) $ids[1] ) );

		$this->assertSame( 'member', $r['args']['agarwal_edit'] );
		$this->assertSame( (string) $ids[1], $r['args']['agarwal_edit_member'] );
		$this->assertStringContainsString( "Edit Priya's details", $this->text( $this->render( $primary, $r['query'] ) ) );
	}

	public static function bad_member_target_provider(): array {
		return array(
			'someone from another family' => array( 'stranger' ),
			'an id that does not exist'   => array( 'missing' ),
			'a self-registered member'    => array( 'self_registered' ),
			'the primary themself'        => array( 'primary' ),
			'no id at all'                => array( 'none' ),
		);
	}

	#[DataProvider( 'bad_member_target_provider' )]
	public function test_a_member_button_for_someone_who_cannot_be_edited_falls_back_to_own_details( string $kind ): void {
		list( $primary, $ids ) = $this->household( array( $this->son( 'Aarav' ) ), '', false );
		$target = array(
			'stranger'        => $this->make_user( 'Not', 'Family' ),
			'missing'         => 99999999,
			'self_registered' => $ids[0],
			'primary'         => $primary,
			'none'            => 0,
		)[ $kind ];
		if ( 'self_registered' === $kind ) {
			update_user_meta( $ids[0], Agarwal_Quick_Registration::META_SELF_REGISTERED, 1 );
		}

		$r = $this->start( $primary, array( 'agarwal_edit_view' => 'member', 'agarwal_edit_member' => (string) $target ) );

		$this->assertArrayNotHasKey( 'agarwal_edit', $r['args'], 'no member screen was opened' );
		$this->assertArrayNotHasKey( 'agarwal_edit_member', $r['args'] );
		$this->assertTrue( Agarwal_Onboarding_State::is_editing( $primary ), 'still lands in edit mode, on their own details' );
	}

	public function test_a_family_member_cannot_open_the_member_or_add_screens(): void {
		list( $primary, $ids ) = $this->household( array( $this->son( 'Aarav' ), $this->son( 'Priya' ) ), '', false );

		$r = $this->start( $ids[0], array( 'agarwal_edit_view' => 'member', 'agarwal_edit_member' => (string) $ids[1] ) );
		$this->assertArrayNotHasKey( 'agarwal_edit', $r['args'] );

		$r = $this->start( $ids[0], array( 'agarwal_edit_view' => 'add' ) );
		$this->assertArrayNotHasKey( 'agarwal_edit', $r['args'] );
	}

	public function test_the_add_button_opens_the_add_screen_for_the_primary(): void {
		list( $primary ) = $this->household( array(), '', false );
		$r = $this->start( $primary, array( 'agarwal_edit_view' => 'add' ) );

		$this->assertSame( 'add', $r['args']['agarwal_edit'] );
		$this->assertStringContainsString( 'Add a Family Member', $this->render( $primary, $r['query'] ) );
	}

	public function test_the_add_button_still_opens_a_screen_when_the_plan_blocks_adding(): void {
		list( $primary ) = $this->household( array(), 'individual_annual', false );
		$r    = $this->start( $primary, array( 'agarwal_edit_view' => 'add' ) );
		$html = $this->render( $primary, $r['query'] );

		$this->assertSame( 'add', $r['args']['agarwal_edit'] );
		$this->assertStringContainsString( 'temporarily unavailable', $this->text( $html ) );
		$this->assertStringNotContainsString( 'agarwal_add_family_member', $html );
	}

	public function test_the_add_button_falls_back_for_someone_with_no_household(): void {
		$solo = $this->make_user();
		Agarwal_Onboarding_State::set_step( $solo, Agarwal_Onboarding_State::STEP_COMPLETE );
		$r = $this->start( $solo, array( 'agarwal_edit_view' => 'add' ) );

		$this->assertArrayNotHasKey( 'agarwal_edit', $r['args'] );
	}

	public function test_an_unknown_screen_name_falls_back_to_own_details(): void {
		list( $primary ) = $this->household( array(), '', false );
		$r = $this->start( $primary, array( 'agarwal_edit_view' => '<script>alert(1)</script>' ) );

		$this->assertArrayNotHasKey( 'agarwal_edit', $r['args'] );
	}

	public function test_nobody_can_start_editing_before_their_registration_is_finished(): void {
		$user = $this->make_user( 'Mid', 'Flow', 'non_paid_member' );
		Agarwal_Onboarding_State::set_step( $user, Agarwal_Onboarding_State::STEP_INFO );
		$this->die_instead_of_exit();

		$died = false;
		try {
			$this->start( $user );
		} catch ( Agarwal_Test_Die $e ) {
			$died = true;
		}
		$this->assertTrue( $died );
		$this->assertFalse( Agarwal_Onboarding_State::is_editing( $user ) );
	}

	// ======================================================================
	// B. The screens
	// ======================================================================

	public function test_own_details_screen_is_one_form_with_save_at_the_bottom_beside_cancel(): void {
		list( $primary ) = $this->household( array( $this->son( 'Aarav' ) ) );
		$html = $this->render( $primary );

		$this->assertSame( 2, $this->forms( $html ), 'the Cancel form plus the details form, nothing else' );
		$this->assertSame( 1, substr_count( $html, 'Save my details' ) );

		$last_field = strrpos( $html, 'name="agarwal_info[' );
		$save       = strpos( $html, 'Save my details' );
		$this->assertGreaterThan( $last_field, $save, 'Save comes after the last field' );
		$this->assertLessThan( 600, strpos( $html, 'form="agarwal-cancel-edit" class="agarwal-btn agarwal-btn--ghost"' ) - $save, 'Cancel sits right beside Save' );
		$this->assertSame( 1, substr_count( $html, 'class="agarwal-btn agarwal-btn--ghost">Cancel</button>' ) );
	}

	public function test_own_details_screen_has_no_family_content(): void {
		list( $primary ) = $this->household( array( $this->son( 'Aarav' ), $this->son( 'Priya' ) ) );
		$text = $this->text( $this->render( $primary ) );

		$this->assertStringNotContainsString( 'Family Members', $text );
		$this->assertStringNotContainsString( 'Aarav', $text );
		$this->assertStringNotContainsString( 'Add a family member', $text );
		$this->assertStringNotContainsString( 'Add to my membership', $text );
		$this->assertStringNotContainsString( 'Save Changes', $text );
	}

	public function test_own_details_is_the_default_when_the_screen_is_missing_or_unknown(): void {
		list( $primary ) = $this->household( array( $this->son( 'Aarav' ) ) );

		foreach ( array( array(), array( 'agarwal_edit' => 'profile' ), array( 'agarwal_edit' => 'bogus' ), array( 'agarwal_edit' => '' ), array( 'agarwal_edit_member' => '5' ) ) as $query ) {
			$html = $this->render( $primary, $query );
			$this->assertStringContainsString( 'Save my details', $html, json_encode( $query ) );
			$this->assertStringNotContainsString( 'Add to my membership', $html );
		}
	}

	public function test_every_screen_has_the_back_link_first_one_cancel_form_and_the_unsaved_guard(): void {
		list( $primary, $ids ) = $this->household( array( $this->son( 'Aarav' ) ) );
		$screens = array(
			'own details' => array(),
			'member'      => array( 'agarwal_edit' => 'member', 'agarwal_edit_member' => (string) $ids[0] ),
			'add'         => array( 'agarwal_edit' => 'add' ),
		);

		foreach ( $screens as $name => $query ) {
			$html = $this->render( $primary, $query );
			$this->assertSame( 1, substr_count( $html, 'class="agarwal-edit-profile"' ), "$name: wrapper" );
			$this->assertSame( 1, substr_count( $html, 'id="agarwal-cancel-edit"' ), "$name: one cancel form" );
			$this->assertSame( 2, $this->forms( $html ), "$name: cancel form + one working form" );
			$this->assertStringContainsString( 'value="agarwal_stop_edit_profile"', $html );
			$this->assertLessThan( strpos( $html, '<h2' ), strpos( $html, 'Back to My Membership' ), "$name: back link above the heading" );
			$this->assertSame( 1, preg_match( '~data-unsaved-message="([^"]+)"~', $html, $m ), "$name: guard message" );
			$this->assertStringContainsString( 'unsaved changes', html_entity_decode( $m[1] ) );
			$this->assertStringNotContainsString( 'Done — Back to My Membership', $html, "$name: no second back button to confuse with Save" );
		}
	}

	public function test_member_screen_shows_only_that_member_and_is_prefilled(): void {
		list( $primary, $ids ) = $this->household( array( $this->son( 'Aarav' ), $this->son( 'Priya' ) ) );
		$html = $this->render( $primary, array( 'agarwal_edit' => 'member', 'agarwal_edit_member' => (string) $ids[0] ) );
		$text = $this->text( $html );

		$this->assertStringContainsString( "Edit Aarav's details", $text );
		$this->assertStringContainsString( "Save Aarav's details", $text );
		$this->assertStringContainsString( 'value="Aarav"', $html );
		$this->assertStringNotContainsString( 'value="Priya"', $html );
		$this->assertStringNotContainsString( 'agarwal_info[', $html, 'none of the primary\'s own fields' );
		$this->assertStringContainsString( 'name="agarwal_member_user_id" value="' . $ids[0] . '"', $html );
		$this->assertStringContainsString( 'Son', $text );
		$this->assertGreaterThan( strrpos( $html, 'agarwal_family_member[0][industry]' ), strpos( $html, "Save Aarav" ), 'Save is below the last field' );
	}

	public function test_the_relationship_cannot_be_changed_on_the_member_screen(): void {
		list( $primary, $ids ) = $this->household( array( $this->son( 'Aarav' ) ) );
		$html = $this->render( $primary, array( 'agarwal_edit' => 'member', 'agarwal_edit_member' => (string) $ids[0] ) );

		$this->assertStringContainsString( 'name="agarwal_family_member[0][relation]" value="son"', $html );
		$this->assertMatchesRegularExpression( '~<select class="agarwal-family-relation"[^>]* disabled~', $html );
	}

	public function test_the_member_screen_falls_back_to_the_display_name_and_escapes_it(): void {
		list( $primary, $ids ) = $this->household( array( $this->son( 'Aarav' ) ) );
		update_user_meta( $ids[0], 'first_name', '' );
		wp_update_user( array( 'ID' => $ids[0], 'display_name' => 'Aarav Agarwal' ) );
		$this->assertStringContainsString( "Save Aarav Agarwal's details", $this->text( $this->render( $primary, array( 'agarwal_edit' => 'member', 'agarwal_edit_member' => (string) $ids[0] ) ) ) );

		update_user_meta( $ids[0], 'first_name', '<b>Bold</b>' );
		$html = $this->render( $primary, array( 'agarwal_edit' => 'member', 'agarwal_edit_member' => (string) $ids[0] ) );
		$this->assertStringNotContainsString( '<b>Bold</b>', $html );
		$this->assertStringContainsString( '&lt;b&gt;Bold&lt;/b&gt;', $html );
	}

	#[DataProvider( 'bad_member_target_provider' )]
	public function test_the_member_screen_refuses_someone_who_cannot_be_edited( string $kind ): void {
		list( $primary, $ids ) = $this->household( array( $this->son( 'Aarav' ) ) );
		$target = array(
			'stranger'        => $this->make_user( 'Not', 'Family' ),
			'missing'         => 99999999,
			'self_registered' => $ids[0],
			'primary'         => $primary,
			'none'            => 0,
		)[ $kind ];
		if ( 'self_registered' === $kind ) {
			update_user_meta( $ids[0], Agarwal_Quick_Registration::META_SELF_REGISTERED, 1 );
		}

		$html = $this->render( $primary, array( 'agarwal_edit' => 'member', 'agarwal_edit_member' => (string) $target ) );

		$this->assertStringContainsString( 'That family member cannot be edited here.', $this->text( $html ) );
		$this->assertStringNotContainsString( 'agarwal_update_family_member', $html, 'no form to submit' );
		$this->assertStringContainsString( 'Back to My Membership', $html, 'there is still a way out' );
		$this->assertSame( 1, $this->notices( $html ) );
	}

	public function test_add_screen_is_one_form_with_one_blank_row_and_save_at_the_bottom(): void {
		list( $primary ) = $this->household( array( $this->son( 'Aarav' ) ) );
		$html = $this->render( $primary, array( 'agarwal_edit' => 'add' ) );
		$text = $this->text( $html );

		$this->assertStringContainsString( 'Add a Family Member', $text );
		$this->assertStringContainsString( 'Add to my membership', $text );
		$this->assertStringContainsString( 'Add another person', $text );
		$this->assertStringNotContainsString( 'agarwal_info[', $html );
		$this->assertStringNotContainsString( 'Aarav', $text, 'existing members are not listed here' );
		$this->assertSame( 1, preg_match_all( '~class="agarwal-family-member-row"~', $html ), 'one blank row to start' );
		$this->assertSame( 1, preg_match_all( '~agarwal-family-member-row--template~', $html ) );

		$this->assertLessThan( strpos( $html, 'Add to my membership' ), strpos( $html, 'agarwal-fairuse-notice' ), 'the warning is right above the button' );
		$this->assertGreaterThan( strrpos( $html, 'agarwal_family_member[__INDEX__]' ), strpos( $html, 'Add to my membership' ) );
		$this->assertStringContainsString( '>Cancel</button>', $html );
	}

	public function test_add_screen_for_a_blocked_plan_shows_the_message_once_and_no_form(): void {
		list( $primary ) = $this->household( array(), 'individual_annual' );
		foreach ( array( false, true ) as $payments_on ) {
			remove_all_filters( 'agarwal_payments_enabled' );
			if ( $payments_on ) {
				add_filter( 'agarwal_payments_enabled', '__return_true' );
			}
			$html = $this->render( $primary, array( 'agarwal_edit' => 'add', 'agarwal_step' => 'individual_plan_blocks_family' ) );

			$this->assertStringNotContainsString( 'agarwal_add_family_member', $html );
			$this->assertSame( 1, $this->notices( $html ), 'the status message does not double it up' );
			$this->assertStringContainsString( $payments_on ? 'requires the Family plan' : 'temporarily unavailable', $this->text( $html ) );
			$this->assertStringContainsString( 'Back to My Membership', $html );
		}
	}

	public function test_add_screen_for_someone_with_no_household_says_so(): void {
		$solo = $this->make_user();
		Agarwal_Onboarding_State::set_step( $solo, Agarwal_Onboarding_State::STEP_COMPLETE );
		Agarwal_Onboarding_State::start_editing( $solo );
		$html = $this->render( $solo, array( 'agarwal_edit' => 'add' ) );

		$this->assertStringContainsString( 'Only the primary member', $this->text( $html ) );
		$this->assertStringNotContainsString( 'agarwal_add_family_member', $html );
	}

	public function test_a_family_member_always_gets_their_own_details_screen(): void {
		list( $primary, $ids ) = $this->household( array( $this->son( 'Aarav' ), $this->son( 'Priya' ) ) );
		Agarwal_Onboarding_State::start_editing( $ids[0] );

		foreach ( array( array(), array( 'agarwal_edit' => 'add' ), array( 'agarwal_edit' => 'member', 'agarwal_edit_member' => (string) $ids[1] ) ) as $query ) {
			$html = $this->render( $ids[0], $query );
			$this->assertStringContainsString( 'Save my details', $html, json_encode( $query ) );
			$this->assertStringNotContainsString( 'agarwal_update_family_member', $html );
			$this->assertStringNotContainsString( 'agarwal_add_family_member', $html );
			$this->assertStringNotContainsString( 'value="Priya"', $html );
		}
	}

	public static function screen_provider(): array {
		return array(
			'own details' => array( 'profile', 'validation_failed' ),
			'member'      => array( 'member', 'invalid_member_dob' ),
			'add'         => array( 'add', 'duplicate_email' ),
		);
	}

	#[DataProvider( 'screen_provider' )]
	public function test_a_message_shows_once_at_the_top_of_the_screen_it_belongs_to( string $screen, string $status ): void {
		list( $primary, $ids ) = $this->household( array( $this->son( 'Aarav' ) ) );
		$query = array( 'agarwal_step' => $status );
		if ( 'member' === $screen ) {
			$query += array( 'agarwal_edit' => 'member', 'agarwal_edit_member' => (string) $ids[0] );
		} elseif ( 'add' === $screen ) {
			$query += array( 'agarwal_edit' => 'add' );
		}
		$html = $this->render( $primary, $query );

		$this->assertSame( 1, $this->notices( $html ) );
		$main_form = strpos( $html, 'name="action" value="agarwal_' . ( 'profile' === $screen ? 'save_info' : ( 'member' === $screen ? 'update_family_member' : 'add_family_member' ) ) );
		$this->assertLessThan( $main_form, strpos( $html, 'agarwal-form-notice' ), 'above the form' );
	}

	public function test_no_status_means_no_message_and_an_unknown_one_gets_the_generic_error(): void {
		list( $primary ) = $this->household();
		$this->assertSame( 0, $this->notices( $this->render( $primary ) ) );

		$html = $this->render( $primary, array( 'agarwal_step' => 'weird_unmapped_code' ) );
		$this->assertSame( 1, $this->notices( $html ) );
		$this->assertStringContainsString( 'Something went wrong (weird unmapped code)', $this->text( $html ) );
	}

	public function test_the_edit_wrapper_is_absent_from_normal_onboarding_and_the_all_set_page(): void {
		$user = $this->make_user( 'Mid', 'Flow', 'non_paid_member' );
		Agarwal_Onboarding_State::set_step( $user, Agarwal_Onboarding_State::STEP_INFO );
		$this->assertStringNotContainsString( 'agarwal-edit-profile', $this->render( $user ) );

		list( $primary ) = $this->household( array(), '', false );
		$html = $this->render( $primary );
		$this->assertStringContainsString( 'All Set', $html );
		$this->assertStringNotContainsString( 'agarwal-edit-profile', $html );
	}

	// ======================================================================
	// C. The Membership page: entry buttons and the saved banner
	// ======================================================================

	public function test_each_editable_family_member_gets_an_edit_button(): void {
		list( $primary, $ids ) = $this->household( array( $this->son( 'Aarav' ), $this->son( 'Priya' ), $this->wife( 'Sunita' ) ), '', false );
		$html = $this->dashboard( $primary );
		$card = $this->family_card( $html );

		$this->assertNotSame( '', $card );
		foreach ( $ids as $id ) {
			$b = $this->member_button( $card, $id );
			$this->assertNotNull( $b, "button for $id" );
			$this->assertSame( 'Edit', $b['label'] );
			$this->assertSame( 'member', $b['fields']['agarwal_edit_view'] );
			$this->assertSame( 'agarwal_start_edit_profile', $b['fields']['action'] );
		}
		$this->assertSame( 'Edit Aarav Agarwal', $this->member_button( $card, $ids[0] )['aria'], 'identical buttons are told apart for screen readers' );
	}

	public function test_the_primary_and_self_registered_members_get_no_edit_button(): void {
		list( $primary, $ids ) = $this->household( array( $this->son( 'Aarav' ), $this->son( 'Priya' ) ), '', false );
		update_user_meta( $ids[0], Agarwal_Quick_Registration::META_SELF_REGISTERED, 1 );
		$card = $this->family_card( $this->dashboard( $primary ) );

		$this->assertNull( $this->member_button( $card, $primary ), 'no button on the primary\'s own row' );
		$this->assertNull( $this->member_button( $card, $ids[0] ), 'they manage their own profile' );
		$this->assertNotNull( $this->member_button( $card, $ids[1] ) );
	}

	public function test_family_members_see_no_edit_or_add_buttons(): void {
		list( $primary, $ids ) = $this->household( array( $this->son( 'Aarav' ), $this->son( 'Priya' ) ), '', false );
		Agarwal_Onboarding_State::start_editing( $ids[0] );
		Agarwal_Onboarding_State::stop_editing( $ids[0] );
		$html = $this->dashboard( $ids[0] );

		$this->assertNull( $this->member_button( $html, $ids[1] ) );
		$this->assertNull( $this->add_button( $html ) );
		$this->assertStringNotContainsString( 'Add a family member', $this->family_card( $html ) );
	}

	public function test_the_primary_gets_an_add_button_with_or_without_a_family_plan(): void {
		foreach ( array( '', 'family_annual' ) as $plan ) {
			list( $primary ) = $this->household( array(), $plan, false );
			$b = $this->add_button( $this->family_card( $this->dashboard( $primary ) ) );
			$this->assertNotNull( $b, "plan '$plan'" );
			$this->assertSame( '+ Add a family member', $b['label'] );
			$this->assertArrayNotHasKey( 'agarwal_edit_member', $b['fields'] );
		}
	}

	public function test_on_the_individual_plan_the_add_button_becomes_a_message(): void {
		list( $primary, $ids ) = $this->household( array( $this->son( 'Aarav' ) ), '', false );
		$this->activate_membership( $primary, 'individual_annual' );

		foreach ( array( false, true ) as $payments_on ) {
			remove_all_filters( 'agarwal_payments_enabled' );
			if ( $payments_on ) {
				add_filter( 'agarwal_payments_enabled', '__return_true' );
			}
			$card = $this->family_card( $this->dashboard( $primary ) );
			$this->assertNull( $this->add_button( $card ) );
			$this->assertStringContainsString( $payments_on ? 'requires the Family plan' : 'temporarily unavailable', $this->text( $card ) );
			$this->assertNotNull( $this->member_button( $card, $ids[0] ), 'existing members can still be edited' );
		}
	}

	public function test_someone_with_no_household_gets_no_family_card_at_all(): void {
		$solo = $this->make_user();
		Agarwal_Onboarding_State::set_step( $solo, Agarwal_Onboarding_State::STEP_COMPLETE );
		$html = $this->dashboard( $solo );

		$this->assertSame( '', $this->family_card( $html ) );
		$this->assertNull( $this->add_button( $html ) );
	}

	public function test_the_buttons_carry_a_valid_security_token_and_post_to_admin_post(): void {
		list( $primary, $ids ) = $this->household( array( $this->son( 'Aarav' ) ), '', false );
		$html = $this->dashboard( $primary );

		$b = $this->member_button( $html, $ids[0] );
		$this->assertNotFalse( wp_verify_nonce( $b['fields']['_wpnonce'], Agarwal_Onboarding_Shortcodes::NONCE_EDIT_START ) );
		$this->assertStringContainsString( 'admin-post.php', $html );
	}

	public function test_payment_history_is_hidden_until_payments_are_switched_on(): void {
		list( $primary ) = $this->household( array( $this->son( 'Aarav' ) ), '', false );

		$off = $this->dashboard( $primary );
		$this->assertStringNotContainsString( 'Payment history', $off );
		$this->assertStringContainsString( 'Membership status', $off, 'the rest of the page is unaffected' );
		$this->assertStringContainsString( 'My Family', $off );

		add_filter( 'agarwal_payments_enabled', '__return_true' );
		$on = $this->dashboard( $primary );
		$this->assertStringContainsString( 'Payment history', $on );
	}

	public function test_the_saved_banner_shows_only_the_known_messages(): void {
		list( $primary ) = $this->household( array(), '', false );

		$known = array(
			'profile_updated'       => 'Your details were saved.',
			'family_member_updated' => 'The family member\'s details were saved.',
			'family_member_added'   => 'Family member added.',
		);
		foreach ( $known as $key => $text ) {
			$html = $this->dashboard( $primary, array( 'agarwal_saved' => $key ) );
			$this->assertSame( 1, substr_count( $html, 'agarwal-form-notice--success' ), $key );
			$this->assertStringContainsString( $text, $this->text( $html ), $key );
		}

		foreach ( array( '', 'nonsense', '<script>alert(1)</script>', 'profile_updated"onmouseover="x' ) as $bad ) {
			$html = $this->dashboard( $primary, array( 'agarwal_saved' => $bad ) );
			$this->assertSame( 0, substr_count( $html, 'agarwal-form-notice--success' ), "'$bad'" );
			$this->assertStringNotContainsString( '<script>alert', $html );
		}
	}

	// ======================================================================
	// D. Saving: where each handler sends the member
	// ======================================================================

	public function test_saving_own_details_returns_to_the_membership_page_with_a_confirmation(): void {
		list( $primary ) = $this->household();
		$r = $this->submit( $primary, 'handle_save_info', Agarwal_Onboarding_Shortcodes::NONCE_INFO, array( 'agarwal_info' => $this->valid_details( $primary ) ) );

		$this->assertSame( $this->account_base(), $r['base'] );
		$this->assertSame( 'profile_updated', $r['saved'] );
		$this->assertSame( '', $r['status'] );
		$this->assertFalse( Agarwal_Onboarding_State::is_editing( $primary ), 'edit mode ends' );
		$this->assertSame( 'Jaipur', Agarwal_Profile::get( $primary )['native_city'] );
		$this->assertStringContainsString( 'Your details were saved.', $this->text( $this->dashboard( $primary, $r['query'] ) ) );
	}

	public function test_a_failed_details_save_stays_on_the_screen_keeps_what_was_typed_and_stays_in_edit_mode(): void {
		list( $primary ) = $this->household();
		$referer = add_query_arg( 'agarwal_edit', 'profile', Agarwal_Membership_CTA::register_url() );
		$r = $this->submit( $primary, 'handle_save_info', Agarwal_Onboarding_Shortcodes::NONCE_INFO, array( 'agarwal_info' => array( 'native_city' => 'Kanpur' ) ), $referer );

		$this->assertSame( $this->register_base(), $r['base'] );
		$this->assertSame( 'validation_failed', $r['status'] );
		$this->assertSame( '', $r['saved'] );
		$this->assertTrue( Agarwal_Onboarding_State::is_editing( $primary ) );

		$html = $this->render( $primary, $r['query'] );
		$this->assertSame( 1, $this->notices( $html ) );
		$this->assertStringContainsString( 'value="Kanpur"', $html );
		$this->assertStringContainsString( 'Save my details', $html );

		$this->assertStringNotContainsString( 'value="Kanpur"', $this->render( $primary ), 'typed values are shown once' );
	}

	public function test_saving_details_outside_edit_mode_is_unchanged(): void {
		$user = $this->make_user( 'Mid', 'Flow', 'non_paid_member' );
		Agarwal_Onboarding_State::set_step( $user, Agarwal_Onboarding_State::STEP_INFO );
		$r = $this->submit( $user, 'handle_save_info', Agarwal_Onboarding_Shortcodes::NONCE_INFO, array( 'agarwal_info' => array() ) );

		$this->assertSame( 'validation_failed', $r['status'] );
		$this->assertSame( '', $r['saved'], 'the registration flow never gets the edit confirmation' );
	}

	public function test_saving_a_family_member_returns_to_the_membership_page(): void {
		list( $primary, $ids ) = $this->household( array( $this->son( 'Aarav' ) ) );
		$r = $this->update_member( $primary, $ids[0], $this->son( 'Aaravv' ) );

		$this->assertSame( $this->account_base(), $r['base'] );
		$this->assertSame( 'family_member_updated', $r['saved'] );
		$this->assertFalse( Agarwal_Onboarding_State::is_editing( $primary ) );
		$this->assertSame( 'Aaravv', get_userdata( $ids[0] )->first_name );
		$this->assertStringContainsString( "family member's details were saved", $this->text( $this->dashboard( $primary, $r['query'] ) ) );
	}

	public function test_a_failed_member_save_stays_on_that_members_screen_with_their_typed_values(): void {
		list( $primary, $ids ) = $this->household( array( $this->son( 'Aarav' ), $this->son( 'Priya' ) ) );
		$referer = add_query_arg( array( 'agarwal_edit' => 'member', 'agarwal_edit_member' => $ids[0] ), Agarwal_Membership_CTA::register_url() );
		$bad     = $this->son( 'Changed' );
		$bad['dob'] = 'not-a-date';
		$r = $this->update_member( $primary, $ids[0], $bad, $referer );

		$this->assertSame( $this->register_base(), $r['base'] );
		$this->assertSame( 'invalid_member_dob', $r['status'] );
		$this->assertSame( 'member', $r['args']['agarwal_edit'] );
		$this->assertSame( (string) $ids[0], $r['args']['agarwal_edit_member'] );
		$this->assertSame( 'Aarav', get_userdata( $ids[0] )->first_name, 'nothing saved' );
		$this->assertTrue( Agarwal_Onboarding_State::is_editing( $primary ) );

		$html = $this->render( $primary, $r['query'] );
		$this->assertSame( 1, $this->notices( $html ) );
		$this->assertStringContainsString( 'value="Changed"', $html, 'what was typed is back' );
		$this->assertStringNotContainsString( 'value="Priya"', $html );

		$this->assertStringContainsString( 'value="Aarav"', $this->render( $primary, array( 'agarwal_edit' => 'member', 'agarwal_edit_member' => (string) $ids[0] ) ), 'shown once; then the saved value' );
	}

	public function test_a_member_save_with_nothing_filled_in_is_rejected_and_shows_the_saved_values(): void {
		list( $primary, $ids ) = $this->household( array( $this->son( 'Aarav' ) ) );
		$r = $this->submit( $primary, 'handle_update_family_member', Agarwal_Onboarding_Shortcodes::NONCE_UPDATE_FAMILY, array( 'agarwal_member_user_id' => (string) $ids[0] ) );

		$this->assertSame( 'invalid_member', $r['status'] );
		$this->assertSame( 'Aarav', get_userdata( $ids[0] )->first_name );
		$html = $this->render( $primary, $r['query'] );
		$this->assertStringContainsString( 'value="Aarav"', $html, 'not a blank form' );
	}

	public function test_member_saves_the_primary_is_not_allowed_to_make_are_refused_and_change_nothing(): void {
		list( $primary, $ids ) = $this->household( array( $this->son( 'Aarav' ), $this->son( 'Priya' ) ) );
		list( $other )         = $this->household( array( $this->son( 'Zoya' ) ) );
		update_user_meta( $ids[1], Agarwal_Quick_Registration::META_SELF_REGISTERED, 1 );

		$cases = array(
			'self-registered member'  => array( $primary, $ids[1], 'member_not_editable', 'Priya' ),
			'another family\'s member' => array( $other, $ids[0], 'member_not_editable', 'Aarav' ),
			'the primary themself'    => array( $primary, $primary, 'member_not_editable', 'Rajesh' ),
			'a family member editing'  => array( $ids[0], $ids[0], 'not_primary', 'Aarav' ),
		);
		foreach ( $cases as $name => $case ) {
			list( $actor, $target, $code, $expected_name ) = $case;
			$r = $this->update_member( $actor, $target, $this->son( 'Hacked' ) );

			$this->assertSame( $code, $r['status'], $name );
			$this->assertSame( $expected_name, get_userdata( $target )->first_name, $name );
			$this->assertSame( $this->register_base(), $r['base'], "$name: back on the screen, not the membership page" );
			$this->assertSame( '', $r['saved'], $name );
		}
	}

	public function test_adding_a_family_member_returns_to_the_membership_page_where_they_now_appear(): void {
		list( $primary ) = $this->household( array( $this->son( 'Aarav' ) ) );
		$r = $this->add_members( $primary, array( '0' => $this->son( 'Newborn' ) ) );

		$this->assertSame( $this->account_base(), $r['base'] );
		$this->assertSame( 'family_member_added', $r['saved'] );
		$this->assertFalse( Agarwal_Onboarding_State::is_editing( $primary ) );
		$this->household_member_ids( $primary );

		$html = $this->dashboard( $primary, $r['query'] );
		$this->assertStringContainsString( 'Family member added.', $this->text( $html ) );
		$this->assertStringContainsString( 'Newborn', $this->text( $this->family_card( $html ) ) );
	}

	public function test_several_people_can_be_added_in_one_go_and_blank_rows_are_ignored(): void {
		list( $primary ) = $this->household();
		$blank = array( 'first_name' => '', 'last_name' => '', 'email' => '', 'relation' => '', 'mobile_number' => '', 'dob' => '', 'gender' => '', 'current_status' => '' );
		$r     = $this->add_members( $primary, array( '0' => $this->son( 'One' ), '1' => $blank, '2' => $this->wife( 'Three' ), '3' => $blank ) );

		$this->assertSame( 'family_member_added', $r['saved'] );
		$this->assertCount( 3, $this->household_member_ids( $primary ), 'primary + 2' );
	}

	public function test_submitting_the_add_screen_empty_stays_on_it_and_says_so(): void {
		list( $primary ) = $this->household( array( $this->son( 'Aarav' ) ) );
		$r = $this->add_members( $primary, array( '0' => array( 'first_name' => '', 'last_name' => '', 'email' => '', 'relation' => '', 'mobile_number' => '', 'dob' => '' ) ) );

		$this->assertSame( 'no_members', $r['status'] );
		$this->assertSame( 'add', $r['args']['agarwal_edit'] );
		$this->assertSame( $this->register_base(), $r['base'] );
		$this->assertTrue( Agarwal_Onboarding_State::is_editing( $primary ) );
		$this->assertStringContainsString( 'Please add at least one family member', $this->text( $this->render( $primary, $r['query'] ) ) );
	}

	public static function add_failure_provider(): array {
		return array(
			'missing first name'     => array( array( 'first_name' => '' ), 'invalid_member' ),
			'missing last name'      => array( array( 'last_name' => '' ), 'invalid_member' ),
			'future date of birth'   => array( array( 'dob' => '2999-01-01' ), 'invalid_member_dob' ),
			'no date of birth'       => array( array( 'dob' => '' ), 'invalid_member_dob' ),
			'no relationship'        => array( array( 'relation' => '', 'email' => 'norelation@example.com' ), 'invalid_relation' ),
			'gender mismatch'        => array( array( 'gender' => 'female' ), 'gender_relation_mismatch' ),
			'no gender'              => array( array( 'gender' => '' ), 'invalid_member_gender' ),
			'no status'              => array( array( 'current_status' => '' ), 'invalid_member_status' ),
			'salaried without role'  => array( array( 'current_status' => 'salaried', 'designation_role' => '' ), 'invalid_member_designation' ),
			'adult without industry' => array( array( 'current_status' => 'business_owner', 'industry' => '' ), 'invalid_member_industry' ),
			'malformed phone number' => array( array( 'mobile_number' => 'not-a-phone' ), 'invalid_member_phone' ),
		);
	}

	#[DataProvider( 'add_failure_provider' )]
	public function test_a_failed_add_stays_on_the_add_screen_with_everything_typed( array $change, string $code ): void {
		list( $primary ) = $this->household( array( $this->son( 'Aarav' ) ) );
		$row = array_merge( $this->son( 'Typed' ), $change );
		$r   = $this->add_members( $primary, array( '0' => $row ) );

		$this->assertSame( $code, $r['status'] );
		$this->assertSame( 'add', $r['args']['agarwal_edit'] );
		$this->assertSame( $this->register_base(), $r['base'] );
		$this->assertTrue( Agarwal_Onboarding_State::is_editing( $primary ) );
		$this->assertCount( 2, $this->household_member_ids( $primary ), 'nobody was added' );

		$html = $this->render( $primary, $r['query'] );
		$this->assertSame( 1, $this->notices( $html ) );
		if ( '' !== $row['first_name'] ) {
			$this->assertStringContainsString( 'value="Typed"', $html, 'typed values are back' );
		}
		$this->assertStringNotContainsString( 'value="Typed"', $this->render( $primary, array( 'agarwal_edit' => 'add' ) ), 'shown once' );
	}

	public function test_duplicate_emails_are_rejected_and_every_row_comes_back(): void {
		list( $primary ) = $this->household();
		$a = $this->wife( 'Anita' );
		$b = $this->wife( 'Bina' );
		$b['email'] = $a['email'];
		$r = $this->add_members( $primary, array( '0' => $a, '1' => $b ) );

		$this->assertSame( 'duplicate_email', $r['status'] );
		$html = $this->render( $primary, $r['query'] );
		$this->assertStringContainsString( 'value="Anita"', $html );
		$this->assertStringContainsString( 'value="Bina"', $html );
	}

	public function test_adding_someone_with_the_primarys_own_email_is_rejected(): void {
		list( $primary ) = $this->household();
		$row          = $this->wife( 'Self' );
		$row['email'] = get_userdata( $primary )->user_email;

		$this->assertSame( 'duplicate_email', $this->add_members( $primary, array( '0' => $row ) )['status'] );
	}

	/**
	 * Current behaviour, pinned so a change is noticed: the add form has no phone
	 * verification step, so a valid UAE number that was never OTP-verified is
	 * accepted. (FamilyRegistrationTest still expects a rejection and is out of
	 * date with the code.)
	 */
	public function test_a_valid_but_unverified_adult_phone_is_accepted_because_the_form_has_no_verification_step(): void {
		list( $primary ) = $this->household();
		$row                  = $this->wife( 'Unverified' );
		$row['mobile_number'] = '0509999999';
		$r                    = $this->add_members( $primary, array( '0' => $row ) );

		$this->assertSame( 'family_member_added', $r['saved'] );
		$this->assertCount( 2, $this->household_member_ids( $primary ) );
	}

	public function test_a_family_member_cannot_add_people(): void {
		list( $primary, $ids ) = $this->household( array( $this->son( 'Aarav' ) ) );
		$r = $this->add_members( $ids[0], array( '0' => $this->son( 'Sneaky' ) ) );

		$this->assertSame( 'not_primary', $r['status'] );
		$this->assertCount( 2, $this->household_member_ids( $primary ) );
	}

	public function test_the_individual_plan_blocks_adding_through_the_handler_too(): void {
		list( $primary ) = $this->household( array(), 'individual_annual' );
		$r = $this->add_members( $primary, array( '0' => $this->son( 'Blocked' ) ) );

		$this->assertSame( 'individual_plan_blocks_family', $r['status'] );
		$this->assertSame( 'add', $r['args']['agarwal_edit'] );
		$this->assertCount( 1, $this->household_member_ids( $primary ) );

		$html = $this->render( $primary, $r['query'] );
		$this->assertSame( 1, substr_count( $this->text( $html ), 'temporarily unavailable' ) );
	}

	public function test_a_failed_attempt_never_resurfaces_after_a_later_success(): void {
		list( $primary ) = $this->household();
		$bad        = $this->son( 'Retry' );
		$bad['dob'] = '';
		$this->add_members( $primary, array( '0' => $bad ) );
		$this->assertSame( 'family_member_added', $this->add_members( $primary, array( '0' => $this->son( 'Retry' ) ) )['saved'], 'succeeds without ever viewing the error screen' );
		$this->household_member_ids( $primary );

		$this->assertStringNotContainsString( 'value="Retry"', $this->render( $primary, array( 'agarwal_edit' => 'add' ) ), 'the earlier typed values are gone' );

		// Same for the details and member screens.
		list( $p2, $ids2 ) = $this->household( array( $this->son( 'Aarav' ) ) );
		$this->submit( $p2, 'handle_save_info', Agarwal_Onboarding_Shortcodes::NONCE_INFO, array( 'agarwal_info' => array( 'native_city' => 'Leftover' ) ) );
		$this->assertSame( 'profile_updated', $this->submit( $p2, 'handle_save_info', Agarwal_Onboarding_Shortcodes::NONCE_INFO, array( 'agarwal_info' => $this->valid_details( $p2 ) ) )['saved'] );
		Agarwal_Onboarding_State::start_editing( $p2 );
		$this->assertStringNotContainsString( 'value="Leftover"', $this->render( $p2 ) );

		$bad2        = $this->son( 'Mid' );
		$bad2['dob'] = '';
		$this->update_member( $p2, $ids2[0], $bad2 );
		$this->assertSame( 'family_member_updated', $this->update_member( $p2, $ids2[0], $this->son( 'Aarav' ) )['saved'] );
		Agarwal_Onboarding_State::start_editing( $p2 );
		$this->assertStringNotContainsString( 'value="Mid"', $this->render( $p2, array( 'agarwal_edit' => 'member', 'agarwal_edit_member' => (string) $ids2[0] ) ) );
	}

	public function test_cancel_leaves_edit_mode_without_saving_or_a_banner(): void {
		list( $primary, $ids ) = $this->household( array( $this->son( 'Aarav' ) ) );
		$r = $this->submit( $primary, 'handle_stop_edit_profile', Agarwal_Onboarding_Shortcodes::NONCE_EDIT_STOP, array() );

		$this->assertSame( $this->account_base(), $r['base'] );
		$this->assertSame( '', $r['saved'] );
		$this->assertFalse( Agarwal_Onboarding_State::is_editing( $primary ) );
		$this->assertSame( 'Aarav', get_userdata( $ids[0] )->first_name );
		$this->assertSame( 0, substr_count( $this->dashboard( $primary, $r['query'] ), 'agarwal-form-notice--success' ) );
	}

	public function test_every_handler_refuses_a_bad_nonce_and_a_logged_out_visitor(): void {
		list( $primary, $ids ) = $this->household( array( $this->son( 'Aarav' ) ) );
		$this->die_instead_of_exit();
		$handlers = array( 'handle_save_info', 'handle_update_family_member', 'handle_add_family_member', 'handle_start_edit_profile', 'handle_stop_edit_profile' );

		foreach ( $handlers as $handler ) {
			foreach ( array( array( $primary, array() ), array( $primary, array( '_wpnonce' => 'wrong' ) ), array( 0, array( '_wpnonce' => wp_create_nonce( 'x' ) ) ) ) as $case ) {
				wp_set_current_user( $case[0] );
				$_POST = $_REQUEST = $case[1];
				$died  = false;
				try {
					Agarwal_Onboarding_Shortcodes::$handler();
				} catch ( Agarwal_Test_Die $e ) {
					$died = true;
				}
				$this->assertTrue( $died, "$handler must refuse (user {$case[0]})" );
			}
		}
		$this->assertCount( 2, $this->household_member_ids( $primary ) );
		$this->assertSame( 'Aarav', get_userdata( $ids[0] )->first_name );
	}

	// ======================================================================
	// E. Whole journeys, driven by the markup the pages really produce
	// ======================================================================

	public function test_journey_edit_a_family_member_from_the_membership_page(): void {
		list( $primary, $ids ) = $this->household( array( $this->son( 'Aarav' ), $this->son( 'Priya' ) ), '', false );

		// 1. Membership page: press Edit on Priya.
		$button = $this->member_button( $this->family_card( $this->dashboard( $primary ) ), $ids[1] );
		$this->assertNotNull( $button );
		$r = $this->press( $primary, $button );

		// 2. Her screen: nothing of the primary's own form.
		$screen = $this->render( $primary, $r['query'] );
		$this->assertStringContainsString( "Edit Priya's details", $this->text( $screen ) );
		$this->assertStringNotContainsString( 'agarwal_info[', $screen );

		// 3. Save.
		$saved = $this->update_member( $primary, $ids[1], $this->son( 'Priyanka' ) );
		$this->assertSame( 'family_member_updated', $saved['saved'] );

		// 4. Back on the Membership page: banner, new name, no longer editing.
		$page = $this->dashboard( $primary, $saved['query'] );
		$this->assertStringContainsString( "family member's details were saved", $this->text( $page ) );
		$this->assertStringContainsString( 'Priyanka', $this->text( $this->family_card( $page ) ) );
		$this->assertFalse( Agarwal_Onboarding_State::is_editing( $primary ) );
	}

	public function test_journey_edit_own_details_from_the_complete_your_profile_notice(): void {
		list( $primary ) = $this->household( array( $this->son( 'Aarav' ) ), '', false );

		// The imported-trustee case: required fields missing, so the yellow notice shows.
		$page = $this->dashboard( $primary );
		$this->assertStringContainsString( 'Your profile is incomplete', $page );
		$notice = '';
		preg_match( '~<div class="agarwal-dashboard__incomplete".*?</div>~s', $page, $m );
		$notice = $m[0] ?? '';
		$buttons = $this->start_buttons( $notice );
		$this->assertCount( 1, $buttons, 'the notice has one button' );
		$this->assertSame( 'Complete your profile', $buttons[0]['label'] );

		$r = $this->press( $primary, $buttons[0] );
		$this->assertArrayNotHasKey( 'agarwal_edit', $r['args'] );
		$screen = $this->render( $primary, $r['query'] );
		$this->assertStringContainsString( 'Edit Your Details', $screen );
		$this->assertStringNotContainsString( 'All Set', $screen );

		$saved = $this->submit( $primary, 'handle_save_info', Agarwal_Onboarding_Shortcodes::NONCE_INFO, array( 'agarwal_info' => $this->valid_details( $primary ) ) );
		$page  = $this->dashboard( $primary, $saved['query'] );
		$this->assertStringContainsString( 'Your details were saved.', $this->text( $page ) );
		$this->assertStringNotContainsString( 'Your profile is incomplete', $page, 'the notice is gone once the details are complete' );
	}

	public function test_journey_add_a_family_member_from_the_membership_page(): void {
		list( $primary ) = $this->household( array( $this->son( 'Aarav' ) ), 'family_annual', false );

		$button = $this->add_button( $this->family_card( $this->dashboard( $primary ) ) );
		$this->assertNotNull( $button );
		$r      = $this->press( $primary, $button );
		$screen = $this->render( $primary, $r['query'] );
		$this->assertStringContainsString( 'Add a Family Member', $screen );

		$saved = $this->add_members( $primary, array( '0' => $this->son( 'Newborn' ) ) );
		$this->household_member_ids( $primary );
		$page = $this->dashboard( $primary, $saved['query'] );
		$this->assertStringContainsString( 'Newborn', $this->text( $this->family_card( $page ) ) );
		$this->assertStringContainsString( 'Family member added.', $this->text( $page ) );
	}

	public function test_journey_open_the_add_screen_by_mistake_and_back_out(): void {
		list( $primary, $ids ) = $this->household( array( $this->son( 'Aarav' ) ), '', false );

		$r      = $this->press( $primary, $this->add_button( $this->family_card( $this->dashboard( $primary ) ) ) );
		$screen = $this->render( $primary, $r['query'] );
		$this->assertStringContainsString( 'Back to My Membership', $screen, 'back link at the top' );
		$this->assertStringContainsString( '>Cancel</button>', $screen, 'Cancel beside the button' );
		$this->assertTrue( Agarwal_Onboarding_State::is_editing( $primary ) );

		$cancel = $this->submit( $primary, 'handle_stop_edit_profile', Agarwal_Onboarding_Shortcodes::NONCE_EDIT_STOP, array() );
		$page   = $this->dashboard( $primary, $cancel['query'] );
		$this->assertSame( 0, substr_count( $page, 'agarwal-form-notice--success' ), 'nothing was saved, nothing is claimed' );
		$this->assertCount( 2, $this->household_member_ids( $primary ), 'nobody added' );
		$this->assertFalse( Agarwal_Onboarding_State::is_editing( $primary ) );
		$this->assertStringContainsString( 'All Set', $this->render( $primary ), 'the registration page is back to normal' );
	}

	public function test_journey_a_family_member_edits_only_their_own_details(): void {
		list( $primary, $ids ) = $this->household( array( $this->son( 'Aarav' ), $this->son( 'Priya' ) ), '', false );
		$page = $this->dashboard( $ids[0] );
		$own  = array_values( array_filter( $this->start_buttons( $page ), static fn( $b ) => 'Edit Profile' === $b['label'] ) );
		$this->assertCount( 1, $own, 'they have the normal Edit Profile button' );

		$r = $this->press( $ids[0], $own[0] );
		$this->assertArrayNotHasKey( 'agarwal_edit', $r['args'] );
		$this->assertStringContainsString( 'Save my details', $this->render( $ids[0], $r['query'] ) );
	}

	// ======================================================================
	// F. Assets
	// ======================================================================

	public function test_the_script_and_styles_ship_the_edit_screen_pieces(): void {
		$dir = get_stylesheet_directory() . '/inc/onboarding/assets/';
		$js  = file_get_contents( $dir . 'onboarding.js' );
		$css = file_get_contents( $dir . 'onboarding.css' );

		$this->assertStringContainsString( '.agarwal-edit-profile', $js );
		$this->assertStringContainsString( 'beforeunload', $js );
		$this->assertStringContainsString( 'data-unsaved-message', $js );
		$this->assertStringContainsString( '.agarwal-edit-back', $css );
		$this->assertStringNotContainsString( '.agarwal-edit-toggle', $css, 'the collapsible toggles are gone' );
		$this->assertStringNotContainsString( '.agarwal-family-card', $css );
	}
}
