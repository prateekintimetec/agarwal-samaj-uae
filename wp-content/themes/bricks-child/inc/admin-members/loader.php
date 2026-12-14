<?php
/**
 * Admin Membership Management module loader (Module E).
 *
 * Owns: /inc/admin-members/* and the per-user activation status
 * (`agarwal_member_status` user meta) + the `authenticate` login gate.
 * Reads (never writes) `wp_agarwal_memberships` for display only.
 * See Agarwal_Samaj_Phase2_Multi_Session_Orchestration.md, Section 2.
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/class-agarwal-member-status.php';
require_once __DIR__ . '/class-agarwal-role-lock.php';
require_once __DIR__ . '/class-agarwal-paid-upgrade.php';
require_once __DIR__ . '/class-agarwal-family-role-label.php';
require_once __DIR__ . '/class-agarwal-member-membership-context.php';
require_once __DIR__ . '/class-agarwal-members-list-table.php';
require_once __DIR__ . '/class-agarwal-members-admin.php';
require_once __DIR__ . '/class-agarwal-member-import.php';
require_once __DIR__ . '/class-agarwal-member-import-admin.php';
require_once __DIR__ . '/class-agarwal-welcome-emails.php';
require_once __DIR__ . '/class-agarwal-welcome-emails-admin.php';

Agarwal_Member_Status::init();
Agarwal_Role_Lock::init();
Agarwal_Family_Role_Label::init();
Agarwal_Members_Admin::init();
Agarwal_Member_Import_Admin::init();
Agarwal_Welcome_Emails::init();
Agarwal_Welcome_Emails_Admin::init();
