<?php
/**
 * PHPUnit bootstrap for the Membership Reports module (Module F).
 *
 * Same approach as Foundation / Modules B / C / D / E: loads WordPress
 * directly against the real Local dev DB (dummy data only), no isolated
 * WP-core test suite. Tests are self-cleaning.
 *
 * Module F is read-only over Modules B/C/E data, so this bootstrap pulls in
 * their classes as dependencies but the reports code itself only reads (and
 * calls agarwal_log_activity()).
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
require_once dirname( __DIR__, 2 ) . '/foundation/agarwal-datasets.php';

// Module C — onboarding: family model, profile field registry, onboarding state.
require_once dirname( __DIR__, 2 ) . '/onboarding/class-agarwal-onboarding-state.php';
require_once dirname( __DIR__, 2 ) . '/onboarding/class-agarwal-family.php';
require_once dirname( __DIR__, 2 ) . '/onboarding/class-agarwal-profile-fields.php';
require_once dirname( __DIR__, 2 ) . '/onboarding/class-agarwal-profile.php';
require_once dirname( __DIR__, 2 ) . '/onboarding/class-agarwal-profile-picture.php';
require_once dirname( __DIR__, 2 ) . '/onboarding/class-agarwal-quick-registration.php';
require_once dirname( __DIR__, 2 ) . '/onboarding/class-agarwal-family-logins.php';
require_once dirname( __DIR__, 2 ) . '/onboarding/interface-agarwal-otp-client.php';
require_once dirname( __DIR__, 2 ) . '/onboarding/class-agarwal-otp-client-fake.php';
require_once dirname( __DIR__, 2 ) . '/onboarding/class-agarwal-otp-client-whatsapp.php';
require_once dirname( __DIR__, 2 ) . '/onboarding/class-agarwal-otp.php';

// Module C — payments: plan defs, membership read helper, sync writer (used by
// tests to build realistic membership/payment rows).
require_once dirname( __DIR__, 2 ) . '/payments/class-agarwal-plans.php';
require_once dirname( __DIR__, 2 ) . '/payments/interface-agarwal-stripe-client.php';
require_once dirname( __DIR__, 2 ) . '/payments/class-agarwal-stripe-client-fake.php';
require_once dirname( __DIR__, 2 ) . '/payments/class-agarwal-stripe-client.php';
require_once dirname( __DIR__, 2 ) . '/payments/class-agarwal-stripe-client-factory.php';
require_once dirname( __DIR__, 2 ) . '/payments/class-agarwal-membership.php';
require_once dirname( __DIR__, 2 ) . '/payments/class-agarwal-membership-sync.php';

// Module B — membership requests (approval date facet).
require_once dirname( __DIR__, 2 ) . '/membership-requests/class-agarwal-membership-requests.php';

// This module.
require_once dirname( __DIR__ ) . '/class-agarwal-reports-fields.php';
require_once dirname( __DIR__ ) . '/class-agarwal-reports-query.php';
require_once dirname( __DIR__ ) . '/class-agarwal-reports-export.php';

// Ensure the custom roles + tables exist in this DB before tests run.
if ( ! get_role( 'non_paid_member' ) || ! get_role( 'paid_member' ) ) {
	Agarwal_Foundation_Roles::register_roles();
}
Agarwal_Foundation_Tables::create_tables();
