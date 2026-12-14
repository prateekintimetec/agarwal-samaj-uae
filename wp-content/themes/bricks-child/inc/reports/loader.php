<?php
/**
 * Membership Reports module loader (Module F).
 *
 * Owns: /inc/reports/* only. READ-ONLY over every wp_agarwal_* table and all
 * `_agarwal_profile_*` / user meta — this module never writes to Modules B's,
 * C's or E's data. It only calls agarwal_log_activity() (Foundation) to record
 * each PII export. See Agarwal_Samaj_Phase2_Multi_Session_Orchestration.md
 * Section 2.
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/class-agarwal-reports-fields.php';
require_once __DIR__ . '/class-agarwal-reports-query.php';
require_once __DIR__ . '/class-agarwal-reports-export.php';
require_once __DIR__ . '/class-agarwal-reports-admin.php';

Agarwal_Reports_Admin::init();
