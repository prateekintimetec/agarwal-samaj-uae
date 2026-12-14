<?php
/**
 * Agarwal Samaj Phase 2 — Foundation module (tables, roles, audit log,
 * static datasets). See /inc/foundation/loader.php.
 */
require_once __DIR__ . '/inc/foundation/loader.php';

/**
 * Agarwal Samaj Phase 2 — Module B: Membership Request & Admin Approval.
 * See /inc/membership-requests/loader.php.
 */
require_once __DIR__ . '/inc/membership-requests/loader.php';

/**
 * Agarwal Samaj Phase 2 — Module E: Admin Membership Management.
 * See /inc/admin-members/loader.php.
 */
require_once __DIR__ . '/inc/admin-members/loader.php';

/**
 * Agarwal Samaj Phase 2 — Module C: Onboarding, Family Registration, Profile.
 * See /inc/onboarding/loader.php.
 */
require_once __DIR__ . '/inc/onboarding/loader.php';

/**
 * Agarwal Samaj Phase 2 — Module C: Payments (Stripe Checkout + Subscriptions).
 * See /inc/payments/loader.php.
 */
require_once __DIR__ . '/inc/payments/loader.php';

/**
 * Agarwal Samaj Phase 2 — wp-login.php screen branding (presentation only).
 * See /inc/login-branding/loader.php.
 */
require_once __DIR__ . '/inc/login-branding/loader.php';

/**
 * Agarwal Samaj Phase 2 — Module C: post-login redirect for members
 * (keeps non_paid_member / paid_member off /wp-admin/; delegates the
 * destination to Agarwal_Membership_CTA). Self-initialises.
 */
require_once __DIR__ . '/inc/onboarding/class-agarwal-member-login-redirect.php';

/**
 * Agarwal Samaj Phase 2 — manual-testing fixes batch 2: after a member sets
 * a new password on wp-login.php, land them on /membership/ (flagged for a
 * "password set" notice) instead of WP core's bare confirmation text.
 * Sibling of the login redirect above. Self-initialises.
 */
require_once __DIR__ . '/inc/onboarding/class-agarwal-password-reset-redirect.php';

/**
 * Agarwal Samaj Phase 2 — client demo feedback: a wrong email/password on
 * one of our own embedded login forms (dashboard/directory/onboarding) must
 * never fall through to WordPress's default wp-login.php error screen.
 * Sibling of the login redirect above. Self-initialises.
 */
require_once __DIR__ . '/inc/onboarding/class-agarwal-login-failure-redirect.php';

/**
 * Agarwal Samaj Phase 2 — Module D: Member Dashboard ([agarwal_dashboard]).
 * Read-only layer over Modules B/C data. See /inc/dashboard/loader.php.
 */
require_once __DIR__ . '/inc/dashboard/loader.php';

/**
 * Agarwal Samaj Phase 2 — Module F: Membership Reports (admin-only filterable
 * report + CSV/PDF export). Read-only over all wp_agarwal_* data.
 * See /inc/reports/loader.php.
 */
require_once __DIR__ . '/inc/reports/loader.php';

/**
 * Agarwal Samaj Phase 2 — Module G: Member Directory ([agarwal_directory]).
 * Role-based, server-side-projected read-only directory. Read-only over all
 * wp_agarwal_* data. See /inc/directory/loader.php.
 */
require_once __DIR__ . '/inc/directory/loader.php';

/**
 * Agarwal Samaj Phase 2 — Module 7: Admin Activity Log viewer (admin-only
 * wp-admin screen to view/search/filter/export wp_agarwal_audit_log).
 * Read-only over the audit-log + users tables. See /inc/audit-log/loader.php.
 */
require_once __DIR__ . '/inc/audit-log/loader.php';

/**
 * Events — layers PHP on top of the Bricks-built Events archive without
 * touching the Bricks template. See /inc/events/loader.php.
 */
require_once __DIR__ . '/inc/events/loader.php';

/**
 * Register/enqueue custom scripts and styles
 */
add_action( 'wp_enqueue_scripts', function() {
	// Enqueue your files on the canvas & frontend, not the builder panel. Otherwise custom CSS might affect builder)
	if ( ! bricks_is_builder_main() ) {
		wp_enqueue_style( 'bricks-child', get_stylesheet_uri(), ['bricks-frontend'], filemtime( get_stylesheet_directory() . '/style.css' ) );
	}
} );

/**
 * Register custom elements
 */
add_action( 'init', function() {
  $element_files = [
    __DIR__ . '/elements/title.php',
  ];

  foreach ( $element_files as $file ) {
    \Bricks\Elements::register_element( $file );
  }
}, 11 );

/**
 * Add text strings to builder
 */
add_filter( 'bricks/builder/i18n', function( $i18n ) {
  // For element category 'custom'
  $i18n['custom'] = esc_html__( 'Custom', 'bricks' );

  return $i18n;
} );

