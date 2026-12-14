<?php
/**
 * PHPUnit bootstrap for the Payments module (part of Module C — see
 * /inc/onboarding/tests/bootstrap.php for the onboarding half).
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

// Onboarding dependencies (membership activation advances onboarding state;
// the mock checkout redirects back via Agarwal_Membership_CTA).
require_once dirname( __DIR__, 2 ) . '/onboarding/class-agarwal-onboarding-state.php';
require_once dirname( __DIR__, 2 ) . '/onboarding/class-agarwal-family.php';
require_once dirname( __DIR__, 2 ) . '/onboarding/class-agarwal-membership-cta.php';

// This module.
require_once dirname( __DIR__ ) . '/class-agarwal-plans.php';
require_once dirname( __DIR__ ) . '/interface-agarwal-stripe-client.php';
require_once dirname( __DIR__ ) . '/class-agarwal-stripe-client-fake.php';
require_once dirname( __DIR__ ) . '/class-agarwal-stripe-client.php';
require_once dirname( __DIR__ ) . '/class-agarwal-stripe-client-factory.php';
require_once dirname( __DIR__ ) . '/class-agarwal-membership.php';
require_once dirname( __DIR__ ) . '/class-agarwal-membership-sync.php';
require_once dirname( __DIR__ ) . '/class-agarwal-checkout.php';
require_once dirname( __DIR__ ) . '/class-agarwal-mock-checkout.php';
require_once dirname( __DIR__ ) . '/class-agarwal-payment-return.php';
require_once dirname( __DIR__ ) . '/class-agarwal-billing-portal.php';
require_once dirname( __DIR__ ) . '/class-agarwal-payment-shortcodes.php';
