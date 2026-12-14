<?php
/**
 * Foundation module loader.
 *
 * Owns: all wp_agarwal_* table creation, non_paid_member/paid_member role
 * registration, the log_activity() helper, and static reference datasets.
 * See Agarwal_Samaj_Phase2_Multi_Session_Orchestration.md, Section 2.
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/class-agarwal-foundation-tables.php';
require_once __DIR__ . '/class-agarwal-foundation-roles.php';
require_once __DIR__ . '/agarwal-audit-log.php';
require_once __DIR__ . '/agarwal-datasets.php';
require_once __DIR__ . '/agarwal-admin-bar.php';
require_once __DIR__ . '/agarwal-hide-manual-password.php';

add_action( 'after_setup_theme', array( 'Agarwal_Foundation_Tables', 'maybe_upgrade' ) );
add_action( 'after_switch_theme', array( 'Agarwal_Foundation_Tables', 'maybe_upgrade' ) );

add_action( 'after_setup_theme', array( 'Agarwal_Foundation_Roles', 'maybe_register' ) );
add_action( 'after_switch_theme', array( 'Agarwal_Foundation_Roles', 'maybe_register' ) );
