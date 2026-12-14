<?php
/**
 * Dashboard module loader (Module D).
 *
 * Owns: /inc/dashboard/* only. READ-ONLY over every wp_agarwal_* table and
 * all `_agarwal_profile_*` meta — this module never writes to Modules B's or
 * C's data. See Agarwal_Samaj_Phase2_Multi_Session_Orchestration.md, Section 2.
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/class-agarwal-dashboard.php';
require_once __DIR__ . '/class-agarwal-dashboard-data.php';
require_once __DIR__ . '/class-agarwal-dashboard-shortcodes.php';

Agarwal_Dashboard_Shortcodes::init();

// Module C left these seams for Module D (a `// TODO(Module D)` marker + two
// filters) so the dashboard URL wires in without editing onboarding/payments
// files:
//  - agarwal_member_account_url        — the "My Account" CTA + the post-login
//    redirect target for an active member (Agarwal_Membership_CTA).
//  - agarwal_billing_portal_return_url — where Stripe returns a member after
//    they manage/cancel billing (defaults to the onboarding page otherwise).
add_filter( 'agarwal_member_account_url', array( 'Agarwal_Dashboard', 'filter_url' ) );
add_filter( 'agarwal_billing_portal_return_url', array( 'Agarwal_Dashboard', 'filter_url' ) );
