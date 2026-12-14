<?php
/**
 * PHPUnit bootstrap for the Events module (registrations + galleries).
 */

define( 'WP_USE_THEMES', false );

$wp_load = dirname( __DIR__, 6 ) . '/wp-load.php';

if ( ! file_exists( $wp_load ) ) {
	fwrite( STDERR, "wp-load.php not found at: $wp_load\n" );
	exit( 1 );
}

require_once $wp_load;

require_once ABSPATH . 'wp-admin/includes/user.php';

// Foundation (tables, roles, log_activity()) and the data this module reads.
require_once dirname( __DIR__, 2 ) . '/foundation/class-agarwal-foundation-tables.php';
require_once dirname( __DIR__, 2 ) . '/foundation/class-agarwal-foundation-roles.php';
require_once dirname( __DIR__, 2 ) . '/foundation/agarwal-audit-log.php';
require_once dirname( __DIR__, 2 ) . '/onboarding/class-agarwal-family.php';

// The theme loader has already run via wp-load.php, so the module classes are
// available; this only guards a bare-bones setup.
if ( ! class_exists( 'Agarwal_Event_Registrations' ) ) {
	require_once dirname( __DIR__ ) . '/class-agarwal-event-registrations.php';
}
