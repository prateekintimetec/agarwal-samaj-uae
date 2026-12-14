<?php
/**
 * Admin Activity Log viewer module loader (Module 7 UI).
 *
 * Owns: /inc/audit-log/* only. Mostly READ-ONLY over wp_agarwal_audit_log and
 * the users table — the general WRITE path is Foundation's
 * agarwal_log_activity(), and every other module instruments its own call
 * sites. This module writes via its own CSV export row, the authentication-
 * event listener (Agarwal_Audit_Log_Auth_Events — wp_login / wp_logout /
 * wp_login_failed), and (audit-log-expansion session) five more listener
 * classes covering site-wide WordPress activity: content, users & accounts,
 * site administration, email & media, plus a retention cron. No schema
 * change: the wp_agarwal_audit_log table already exists (Foundation).
 * See Agarwal_Samaj_Phase2_Multi_Session_Orchestration.md Section 2 and
 * docs/audit-coverage.md for the full event catalogue.
 */

defined( 'ABSPATH' ) || exit;

// How long audit-log rows are kept before the retention cron purges them.
// <= 0 means keep forever. Override in wp-config.php if a different value
// is needed per environment.
if ( ! defined( 'AGARWAL_AUDIT_LOG_RETENTION_DAYS' ) ) {
	define( 'AGARWAL_AUDIT_LOG_RETENTION_DAYS', 365 );
}

require_once __DIR__ . '/class-agarwal-audit-log-humanize.php';
require_once __DIR__ . '/class-agarwal-audit-log-query.php';
require_once __DIR__ . '/class-agarwal-audit-log-export.php';
require_once __DIR__ . '/class-agarwal-audit-log-list-table.php';
require_once __DIR__ . '/class-agarwal-audit-log-admin.php';
require_once __DIR__ . '/class-agarwal-audit-log-auth-events.php';
require_once __DIR__ . '/class-agarwal-audit-content-events.php';
require_once __DIR__ . '/class-agarwal-audit-user-events.php';
require_once __DIR__ . '/class-agarwal-audit-admin-events.php';
require_once __DIR__ . '/class-agarwal-audit-comms-events.php';
require_once __DIR__ . '/class-agarwal-audit-log-retention.php';

Agarwal_Audit_Log_Admin::init();
Agarwal_Audit_Log_Auth_Events::init();
Agarwal_Audit_Content_Events::init();
Agarwal_Audit_User_Events::init();
Agarwal_Audit_Admin_Events::init();
Agarwal_Audit_Comms_Events::init();
Agarwal_Audit_Log_Retention::init();
