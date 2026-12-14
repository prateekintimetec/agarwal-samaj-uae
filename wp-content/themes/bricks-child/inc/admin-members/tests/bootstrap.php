<?php
/**
 * PHPUnit bootstrap for the Admin Membership Management module (Module E).
 *
 * Same approach as Foundation / Module B: loads WordPress directly against
 * the real Local dev DB (dummy data only), no isolated WP-core test suite.
 * Every test is self-cleaning (deletes any user/meta/log row it creates).
 */

define( 'WP_USE_THEMES', false );

$wp_load = dirname( __DIR__, 6 ) . '/wp-load.php';

if ( ! file_exists( $wp_load ) ) {
	fwrite( STDERR, "wp-load.php not found at: $wp_load\n" );
	exit( 1 );
}

require_once $wp_load;

require_once ABSPATH . 'wp-admin/includes/user.php';
require_once ABSPATH . 'wp-admin/includes/class-wp-screen.php';
require_once ABSPATH . 'wp-admin/includes/screen.php';

// Foundation dependencies (roles, log_activity(), tables).
require_once dirname( __DIR__, 2 ) . '/foundation/class-agarwal-foundation-tables.php';
require_once dirname( __DIR__, 2 ) . '/foundation/class-agarwal-foundation-roles.php';
require_once dirname( __DIR__, 2 ) . '/foundation/agarwal-audit-log.php';

// This module.
require_once dirname( __DIR__ ) . '/class-agarwal-member-status.php';
require_once dirname( __DIR__ ) . '/class-agarwal-role-lock.php';
require_once dirname( __DIR__ ) . '/class-agarwal-member-membership-context.php';

// Make sure the custom roles actually exist in this DB before tests run.
if ( ! get_role( 'non_paid_member' ) || ! get_role( 'paid_member' ) ) {
	Agarwal_Foundation_Roles::register_roles();
}
