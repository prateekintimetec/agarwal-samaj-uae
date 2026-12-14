<?php
/**
 * PHPUnit bootstrap for the Onboarding/Payment module.
 *
 * Same approach as Foundation's and Request/Approval's bootstraps: loads
 * WordPress directly against the real Local dev DB (dummy data only), no
 * isolated WP-core test suite. Tests are self-cleaning.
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

// This module: onboarding.
require_once dirname( __DIR__ ) . '/class-agarwal-onboarding-state.php';
require_once dirname( __DIR__ ) . '/class-agarwal-family.php';
require_once dirname( __DIR__ ) . '/interface-agarwal-otp-client.php';
require_once dirname( __DIR__ ) . '/class-agarwal-otp-client-fake.php';
require_once dirname( __DIR__ ) . '/class-agarwal-otp-client-whatsapp.php';
require_once dirname( __DIR__ ) . '/class-agarwal-otp.php';
require_once dirname( __DIR__ ) . '/class-agarwal-family-registration.php';
require_once dirname( __DIR__ ) . '/class-agarwal-profile-fields.php';
require_once dirname( __DIR__ ) . '/class-agarwal-profile.php';
require_once dirname( __DIR__ ) . '/class-agarwal-profile-picture.php';
require_once dirname( __DIR__ ) . '/class-agarwal-whatsapp-switch.php';
require_once dirname( __DIR__ ) . '/class-agarwal-quick-registration.php';
require_once dirname( __DIR__ ) . '/class-agarwal-email-verification.php';
require_once dirname( __DIR__ ) . '/class-agarwal-family-logins.php';
require_once dirname( __DIR__ ) . '/class-agarwal-onboarding-shortcodes.php';

// This module: payments.
require_once dirname( __DIR__, 2 ) . '/payments/class-agarwal-plans.php';
require_once dirname( __DIR__, 2 ) . '/payments/interface-agarwal-stripe-client.php';
require_once dirname( __DIR__, 2 ) . '/payments/class-agarwal-stripe-client-fake.php';
require_once dirname( __DIR__, 2 ) . '/payments/class-agarwal-stripe-client.php';
require_once dirname( __DIR__, 2 ) . '/payments/class-agarwal-stripe-client-factory.php';
require_once dirname( __DIR__, 2 ) . '/payments/class-agarwal-membership.php';
require_once dirname( __DIR__, 2 ) . '/payments/class-agarwal-membership-sync.php';
require_once dirname( __DIR__, 2 ) . '/payments/class-agarwal-checkout.php';

// Membership CTA resolution (depends on onboarding state + family + membership read helper above).
require_once dirname( __DIR__ ) . '/class-agarwal-membership-cta.php';

// Post-login redirect for members (delegates to the CTA resolver above).
require_once dirname( __DIR__ ) . '/class-agarwal-member-login-redirect.php';

// Post-password-reset redirect for members (sibling of the above).
require_once dirname( __DIR__ ) . '/class-agarwal-password-reset-redirect.php';

// Failed-login redirect for our own embedded login forms (sibling of the above).
require_once dirname( __DIR__ ) . '/class-agarwal-login-failure-redirect.php';
