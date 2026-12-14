<?php
/**
 * Member Directory module loader (Module G).
 *
 * Owns: /inc/directory/* only. READ-ONLY over every wp_agarwal_* table and all
 * `_agarwal_profile_*` / user meta — this module never writes anywhere and
 * exposes no AJAX/REST endpoint. Field-visibility gating is enforced
 * server-side in Agarwal_Directory_Data (build plan Section 2). See
 * Agarwal_Samaj_Phase2_Multi_Session_Orchestration.md Section 2.
 *
 * The audit-log COVERAGE VERIFICATION sub-task (Phase G, Part 2) is a
 * read-only review deliverable — see docs/audit-coverage.md and
 * session-logs/directory.md. It adds no code here.
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/class-agarwal-directory.php';
require_once __DIR__ . '/class-agarwal-directory-visibility.php';
require_once __DIR__ . '/class-agarwal-directory-data.php';
require_once __DIR__ . '/class-agarwal-directory-shortcodes.php';
require_once __DIR__ . '/class-agarwal-directory-nav.php';

Agarwal_Directory_Shortcodes::init();
Agarwal_Directory_Nav::init();
