<?php
/**
 * PHPUnit bootstrap for the Admin Activity Log viewer (Module 7 UI).
 *
 * Same approach as Foundation / Modules B–G: loads WordPress directly against
 * the real Local dev DB (dummy data only), no isolated WP-core test suite.
 * Tests are self-cleaning.
 *
 * This module is READ-ONLY over wp_agarwal_audit_log + the users table. Its
 * only dependency is Foundation (the table, the roles, and agarwal_log_activity()
 * which the tests use to seed rows).
 */

define( 'WP_USE_THEMES', false );

$wp_load = dirname( __DIR__, 6 ) . '/wp-load.php';

if ( ! file_exists( $wp_load ) ) {
	fwrite( STDERR, "wp-load.php not found at: $wp_load\n" );
	exit( 1 );
}

require_once $wp_load;
require_once ABSPATH . 'wp-admin/includes/user.php';

// Foundation dependencies (tables, roles, log_activity()).
require_once dirname( __DIR__, 2 ) . '/foundation/class-agarwal-foundation-tables.php';
require_once dirname( __DIR__, 2 ) . '/foundation/class-agarwal-foundation-roles.php';
require_once dirname( __DIR__, 2 ) . '/foundation/agarwal-audit-log.php';

// Modules whose classes are referenced defensively (class_exists()) by the
// new listeners' dedup logic — not required for those listeners to work, but
// loaded so the "is this the locked-role-grant case Module E already logs"
// check exercises the real class in tests, same as production.
require_once dirname( __DIR__, 2 ) . '/admin-members/class-agarwal-role-lock.php';
require_once dirname( __DIR__, 2 ) . '/admin-members/class-agarwal-member-status.php';
require_once dirname( __DIR__, 2 ) . '/membership-requests/class-agarwal-membership-requests.php';

// This module.
require_once dirname( __DIR__ ) . '/class-agarwal-audit-log-humanize.php';
require_once dirname( __DIR__ ) . '/class-agarwal-audit-log-query.php';
require_once dirname( __DIR__ ) . '/class-agarwal-audit-log-export.php';
require_once dirname( __DIR__ ) . '/class-agarwal-audit-log-auth-events.php';
require_once dirname( __DIR__ ) . '/class-agarwal-audit-content-events.php';
require_once dirname( __DIR__ ) . '/class-agarwal-audit-user-events.php';
require_once dirname( __DIR__ ) . '/class-agarwal-audit-admin-events.php';
require_once dirname( __DIR__ ) . '/class-agarwal-audit-comms-events.php';
require_once dirname( __DIR__ ) . '/class-agarwal-audit-log-retention.php';

if ( ! defined( 'AGARWAL_AUDIT_LOG_RETENTION_DAYS' ) ) {
	define( 'AGARWAL_AUDIT_LOG_RETENTION_DAYS', 365 );
}

// Ensure the custom roles + tables exist in this DB before tests run.
if ( ! get_role( 'non_paid_member' ) || ! get_role( 'paid_member' ) ) {
	Agarwal_Foundation_Roles::register_roles();
}
Agarwal_Foundation_Tables::create_tables();
