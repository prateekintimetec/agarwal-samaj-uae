<?php
/**
 * Onboarding module loader.
 *
 * Owns: /inc/onboarding/*, wp_agarwal_family_units / wp_agarwal_family_members
 * reads/writes (tables created by the Foundation module).
 * See Agarwal_Samaj_Phase2_Multi_Session_Orchestration.md, Section 2.
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/class-agarwal-onboarding-state.php';
require_once __DIR__ . '/class-agarwal-family.php';
require_once __DIR__ . '/interface-agarwal-otp-client.php';
require_once __DIR__ . '/class-agarwal-otp-client-fake.php';
require_once __DIR__ . '/class-agarwal-otp-client-whatsapp.php';
require_once __DIR__ . '/class-agarwal-otp-client-testcode.php';
require_once __DIR__ . '/class-agarwal-whatsapp-switch.php';
require_once __DIR__ . '/class-agarwal-otp.php';
require_once __DIR__ . '/class-agarwal-family-otp.php';
require_once __DIR__ . '/class-agarwal-family-registration.php';
require_once __DIR__ . '/class-agarwal-profile-fields.php';
require_once __DIR__ . '/class-agarwal-profile.php';
require_once __DIR__ . '/class-agarwal-profile-picture.php';
require_once __DIR__ . '/class-agarwal-quick-registration.php';
require_once __DIR__ . '/class-agarwal-email-verification.php';
require_once __DIR__ . '/class-agarwal-family-logins.php';
require_once __DIR__ . '/class-agarwal-membership-cta.php';
require_once __DIR__ . '/class-agarwal-header-cta.php';
require_once __DIR__ . '/class-agarwal-header-secondary-cta.php';
require_once __DIR__ . '/class-agarwal-onboarding-shortcodes.php';

Agarwal_Onboarding_Shortcodes::init();
Agarwal_Profile_Picture::init();
Agarwal_Quick_Registration::init();
Agarwal_Email_Verification::init();
Agarwal_Family_Logins::init();
Agarwal_Header_CTA::init();
Agarwal_Header_Secondary_CTA::init();
