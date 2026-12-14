<?php
/**
 * PHPUnit bootstrap for the Member Directory module (Module G).
 *
 * Same approach as Foundation / Modules B–F: loads WordPress directly against
 * the real Local dev DB (dummy data only), no isolated WP-core test suite.
 * Tests are self-cleaning.
 *
 * Module G is READ-ONLY over Modules B/C/D/E/F data — this bootstrap pulls in
 * their classes as dependencies (and Module D's assemble_family_view(), which
 * the directory reuses) but the directory code itself never writes.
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

// Module C — onboarding: family model, profile, onboarding state, CTA resolver.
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
require_once dirname( __DIR__, 2 ) . '/onboarding/class-agarwal-membership-cta.php';
require_once dirname( __DIR__, 2 ) . '/onboarding/class-agarwal-login-failure-redirect.php';

// Module C — payments: plan defs + membership read helper + sync writer.
require_once dirname( __DIR__, 2 ) . '/payments/class-agarwal-plans.php';
require_once dirname( __DIR__, 2 ) . '/payments/interface-agarwal-stripe-client.php';
require_once dirname( __DIR__, 2 ) . '/payments/class-agarwal-stripe-client-fake.php';
require_once dirname( __DIR__, 2 ) . '/payments/class-agarwal-stripe-client.php';
require_once dirname( __DIR__, 2 ) . '/payments/class-agarwal-stripe-client-factory.php';
require_once dirname( __DIR__, 2 ) . '/payments/class-agarwal-membership.php';
require_once dirname( __DIR__, 2 ) . '/payments/class-agarwal-membership-sync.php';

// Module D — dashboard: assemble_family_view() is reused read-only by the directory.
require_once dirname( __DIR__, 2 ) . '/dashboard/class-agarwal-dashboard.php';
require_once dirname( __DIR__, 2 ) . '/dashboard/class-agarwal-dashboard-data.php';

// This module.
require_once dirname( __DIR__ ) . '/class-agarwal-directory.php';
require_once dirname( __DIR__ ) . '/class-agarwal-directory-visibility.php';
require_once dirname( __DIR__ ) . '/class-agarwal-directory-data.php';
require_once dirname( __DIR__ ) . '/class-agarwal-directory-shortcodes.php';
require_once dirname( __DIR__ ) . '/class-agarwal-directory-nav.php';
