<?php
/**
 * Membership Request & Admin Approval module loader.
 *
 * Owns: /inc/membership-requests/*, the wp_agarwal_membership_requests
 * table's reads/writes (table itself created by the Foundation module).
 * See Agarwal_Samaj_Phase2_Multi_Session_Orchestration.md, Section 2.
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/class-agarwal-membership-requests.php';
require_once __DIR__ . '/class-agarwal-request-emails.php';
require_once __DIR__ . '/class-agarwal-request-form.php';
require_once __DIR__ . '/class-agarwal-request-list-table.php';
require_once __DIR__ . '/class-agarwal-request-admin.php';

Agarwal_Request_Emails::init();
Agarwal_Request_Form::init();
Agarwal_Request_Admin::init();
