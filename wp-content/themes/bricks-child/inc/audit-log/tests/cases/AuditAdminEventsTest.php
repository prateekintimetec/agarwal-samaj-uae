<?php

use PHPUnit\Framework\TestCase;

/**
 * Site administration event listener (audit-log-expansion): the
 * `updated_option` whitelist is the one piece of real decision logic here —
 * everything else is a direct hook-fired-means-row-written mapping.
 */
final class AuditAdminEventsTest extends TestCase {

	private const NON_WHITELISTED_OPTION = 'agarwal_test_non_whitelisted_option';

	private ?string $original_blogdescription = null;

	protected function setUp(): void {
		parent::setUp();
		Agarwal_Audit_Admin_Events::init();
		$this->original_blogdescription = get_option( 'blogdescription' );
	}

	protected function tearDown(): void {
		global $wpdb;

		remove_action( 'activated_plugin', array( 'Agarwal_Audit_Admin_Events', 'on_plugin_activated' ), 10 );
		remove_action( 'deactivated_plugin', array( 'Agarwal_Audit_Admin_Events', 'on_plugin_deactivated' ), 10 );
		remove_action( 'deleted_plugin', array( 'Agarwal_Audit_Admin_Events', 'on_plugin_deleted' ), 10 );
		remove_action( 'deleted_theme', array( 'Agarwal_Audit_Admin_Events', 'on_theme_deleted' ), 10 );
		remove_action( 'switch_theme', array( 'Agarwal_Audit_Admin_Events', 'on_switch_theme' ), 10 );
		remove_action( 'upgrader_process_complete', array( 'Agarwal_Audit_Admin_Events', 'on_upgrader_process_complete' ), 10 );
		remove_action( '_core_updated_successfully', array( 'Agarwal_Audit_Admin_Events', 'on_core_updated' ), 10 );
		remove_action( 'updated_option', array( 'Agarwal_Audit_Admin_Events', 'on_updated_option' ), 10 );

		if ( null !== $this->original_blogdescription ) {
			update_option( 'blogdescription', $this->original_blogdescription );
		}
		delete_option( self::NON_WHITELISTED_OPTION );

		$wpdb->query( "DELETE FROM {$wpdb->prefix}agarwal_audit_log WHERE module = 'site-admin'" );
		parent::tearDown();
	}

	private function rows_for_option( string $option ): array {
		global $wpdb;
		return $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$wpdb->prefix}agarwal_audit_log WHERE module = 'site-admin' AND action = 'setting_changed' AND meta_json LIKE %s",
				'%"option":"' . $wpdb->esc_like( $option ) . '"%'
			),
			ARRAY_A
		);
	}

	public function test_whitelisted_option_change_is_logged_with_old_and_new_value() {
		update_option( 'blogdescription', 'Some other tagline' );

		$rows = $this->rows_for_option( 'blogdescription' );
		$this->assertCount( 1, $rows );

		$meta = json_decode( $rows[0]['meta_json'], true );
		$this->assertSame( $this->original_blogdescription, $meta['old_value'] );
		$this->assertSame( 'Some other tagline', $meta['new_value'] );
	}

	public function test_non_whitelisted_option_change_writes_nothing() {
		add_option( self::NON_WHITELISTED_OPTION, 'baseline' );
		update_option( self::NON_WHITELISTED_OPTION, 'changed' );

		$this->assertSame( array(), $this->rows_for_option( self::NON_WHITELISTED_OPTION ) );
	}

	public function test_setting_the_same_value_again_does_not_fire_updated_option_at_all() {
		update_option( 'blogdescription', 'Same tagline' );

		global $wpdb;
		$before = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}agarwal_audit_log WHERE module = 'site-admin'" );

		update_option( 'blogdescription', 'Same tagline' ); // No actual change.

		$after = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}agarwal_audit_log WHERE module = 'site-admin'" );
		$this->assertSame( $before, $after );
	}
}
