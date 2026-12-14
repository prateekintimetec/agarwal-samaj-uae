<?php
/**
 * PHPUnit bootstrap for the Membership Request/Approval module.
 *
 * Same approach as Foundation's bootstrap: loads WordPress directly
 * against the real Local dev DB (dummy data only), no isolated WP-core
 * test suite. Tests are self-cleaning.
 */

define( 'WP_USE_THEMES', false );

$wp_load = dirname( __DIR__, 6 ) . '/wp-load.php';

if ( ! file_exists( $wp_load ) ) {
	fwrite( STDERR, "wp-load.php not found at: $wp_load\n" );
	exit( 1 );
}

require_once $wp_load;

require_once ABSPATH . 'wp-admin/includes/user.php';

// Foundation dependencies (tables, roles, log_activity(), datasets).
require_once dirname( __DIR__, 2 ) . '/foundation/class-agarwal-foundation-tables.php';
require_once dirname( __DIR__, 2 ) . '/foundation/class-agarwal-foundation-roles.php';
require_once dirname( __DIR__, 2 ) . '/foundation/agarwal-audit-log.php';
require_once dirname( __DIR__, 2 ) . '/foundation/agarwal-datasets.php'; // agarwal_get_gotras() — request form/state machine now validate Gotra

// This module.
require_once dirname( __DIR__ ) . '/class-agarwal-membership-requests.php';
require_once dirname( __DIR__ ) . '/class-agarwal-request-emails.php';
