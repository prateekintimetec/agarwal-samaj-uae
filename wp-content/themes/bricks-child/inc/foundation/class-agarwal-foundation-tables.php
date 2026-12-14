<?php
/**
 * Foundation: custom table creation/migration.
 *
 * Owns all six wp_agarwal_* tables per the Phase 2 build plan (Section 2).
 * Uses dbDelta() for idempotent create/alter, gated behind a stored schema
 * version option so it's cheap to check on every request and only does
 * real work when the schema actually changes.
 */

defined( 'ABSPATH' ) || exit;

class Agarwal_Foundation_Tables {

	const DB_VERSION_OPTION = 'agarwal_foundation_db_version';
	const DB_VERSION        = '1.3.0';

	/**
	 * Hooked on after_setup_theme (every request) and after_switch_theme
	 * (explicit activation). Cheap no-op once the stored version matches.
	 */
	public static function maybe_upgrade() {
		$installed = get_option( self::DB_VERSION_OPTION );

		if ( $installed === self::DB_VERSION ) {
			return;
		}

		self::create_tables();
		self::run_migrations( $installed );
		update_option( self::DB_VERSION_OPTION, self::DB_VERSION );
	}

	/**
	 * Version-gated schema changes that dbDelta() can't express on its own
	 * (it only ever creates or widens — it never drops a column). Runs after
	 * create_tables() so the new columns already exist by the time we get here.
	 *
	 * @param string|false $from The previously-stored schema version (false on a fresh install).
	 */
	private static function run_migrations( $from ) {
		global $wpdb;

		// 1.1.0 — wp_agarwal_membership_requests: the single `name` field was
		// split into `first_name` / `last_name` and a `gotra` field was added
		// (all created by dbDelta above). Drop the now-unused `name` column.
		// Dev/QA data is dummy-only (ENVIRONMENT.md — no real PII yet), so no
		// value is migrated out of `name` before it goes.
		if ( version_compare( (string) $from, '1.1.0', '<' ) ) {
			$table = $wpdb->prefix . 'agarwal_membership_requests';

			$has_name = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
					 WHERE TABLE_SCHEMA = %s AND TABLE_NAME = %s AND COLUMN_NAME = 'name'",
					DB_NAME,
					$table
				)
			);

			if ( $has_name ) {
				$wpdb->query( "ALTER TABLE {$table} DROP COLUMN `name`" );
			}

			// dbDelta appends new columns at the end of the table; move them
			// into the same position a fresh install gets from get_schema() so
			// the migrated and fresh schemas are byte-identical.
			$wpdb->query(
				"ALTER TABLE {$table}
				 MODIFY COLUMN first_name VARCHAR(191) NOT NULL DEFAULT '' AFTER id,
				 MODIFY COLUMN last_name VARCHAR(191) NOT NULL DEFAULT '' AFTER first_name,
				 MODIFY COLUMN gotra VARCHAR(191) NOT NULL DEFAULT '' AFTER last_name"
			);
		}
	}

	/**
	 * Runs dbDelta() against every table's CREATE TABLE statement.
	 * dbDelta itself is safe to re-run (create-if-missing, alter-if-changed).
	 */
	public static function create_tables() {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset_collate = $wpdb->get_charset_collate();

		foreach ( self::get_schema( $charset_collate ) as $sql ) {
			dbDelta( $sql );
		}
	}

	/**
	 * @return string[] One CREATE TABLE statement per table, dbDelta-formatted.
	 */
	private static function get_schema( $charset_collate ) {
		global $wpdb;
		$prefix = $wpdb->prefix;

		$sql = array();

		$sql[] = "CREATE TABLE {$prefix}agarwal_family_units (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			primary_user_id BIGINT(20) UNSIGNED NOT NULL,
			created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			KEY primary_user_id (primary_user_id)
		) {$charset_collate};";

		$sql[] = "CREATE TABLE {$prefix}agarwal_family_members (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			family_unit_id BIGINT(20) UNSIGNED NOT NULL,
			user_id BIGINT(20) UNSIGNED NOT NULL,
			relation VARCHAR(20) NOT NULL,
			created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			KEY family_unit_id (family_unit_id),
			KEY user_id (user_id)
		) {$charset_collate};";

		// The initial request captures first/last name + gotra + email; the
		// full profile is still Module C's job post-approval. `name` was split
		// into first_name/last_name and `gotra` added at schema v1.1.0 (see
		// run_migrations()).
		$sql[] = "CREATE TABLE {$prefix}agarwal_membership_requests (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			first_name VARCHAR(191) NOT NULL DEFAULT '',
			last_name VARCHAR(191) NOT NULL DEFAULT '',
			gotra VARCHAR(191) NOT NULL DEFAULT '',
			email VARCHAR(191) NOT NULL,
			status VARCHAR(20) NOT NULL DEFAULT 'pending',
			remark TEXT NULL,
			decided_by BIGINT(20) UNSIGNED NULL,
			decided_at DATETIME NULL,
			created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			KEY status (status),
			KEY email (email)
		) {$charset_collate};";

		$sql[] = "CREATE TABLE {$prefix}agarwal_memberships (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			user_id BIGINT(20) UNSIGNED NOT NULL,
			plan VARCHAR(50) NOT NULL,
			status VARCHAR(20) NOT NULL DEFAULT 'active',
			stripe_subscription_id VARCHAR(191) NULL,
			start_date DATE NULL,
			end_date DATE NULL,
			auto_renew TINYINT(1) NOT NULL DEFAULT 1,
			created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			KEY user_id (user_id),
			KEY status (status),
			KEY stripe_subscription_id (stripe_subscription_id)
		) {$charset_collate};";

		$sql[] = "CREATE TABLE {$prefix}agarwal_payments (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			user_id BIGINT(20) UNSIGNED NOT NULL,
			membership_id BIGINT(20) UNSIGNED NULL,
			amount DECIMAL(10,2) NOT NULL,
			currency VARCHAR(10) NOT NULL DEFAULT 'AED',
			stripe_payment_intent_id VARCHAR(191) NULL,
			stripe_invoice_id VARCHAR(191) NULL,
			status VARCHAR(20) NOT NULL DEFAULT 'pending',
			payment_date DATETIME NULL,
			raw_response LONGTEXT NULL,
			PRIMARY KEY  (id),
			KEY user_id (user_id),
			KEY membership_id (membership_id),
			KEY status (status)
		) {$charset_collate};";

		$sql[] = "CREATE TABLE {$prefix}agarwal_audit_log (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			actor_user_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			module VARCHAR(50) NOT NULL,
			action VARCHAR(50) NOT NULL,
			object_type VARCHAR(50) NULL,
			object_id BIGINT(20) UNSIGNED NULL,
			description TEXT NULL,
			meta_json LONGTEXT NULL,
			created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			KEY actor_user_id (actor_user_id),
			KEY module (module),
			KEY object_type (object_type),
			KEY created_at (created_at)
		) {$charset_collate};";

		// v1.2.0/1.3.0 — event registrations (1.3.0 adds payment + community
		// details). One row per registration (one per
		// email per event); `attendees` holds the registrant plus any family
		// members / guests they bring. `user_id` is NULL for non-member
		// sign-ups on open events. dbDelta() creates these on upgrade.
		$sql[] = "CREATE TABLE {$prefix}agarwal_event_registrations (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			event_id BIGINT(20) UNSIGNED NOT NULL,
			user_id BIGINT(20) UNSIGNED NULL,
			name VARCHAR(191) NOT NULL,
			email VARCHAR(191) NOT NULL,
			phone VARCHAR(40) NOT NULL DEFAULT '',
			emirate VARCHAR(100) NOT NULL DEFAULT '',
			gotra VARCHAR(191) NOT NULL DEFAULT '',
			native_city VARCHAR(191) NOT NULL DEFAULT '',
			native_state VARCHAR(100) NOT NULL DEFAULT '',
			status VARCHAR(20) NOT NULL DEFAULT 'registered',
			token VARCHAR(40) NOT NULL DEFAULT '',
			amount DECIMAL(10,2) NOT NULL DEFAULT 0,
			currency VARCHAR(10) NOT NULL DEFAULT 'AED',
			payment_status VARCHAR(20) NOT NULL DEFAULT 'free',
			stripe_session_id VARCHAR(191) NULL,
			stripe_payment_intent_id VARCHAR(191) NULL,
			paid_at DATETIME NULL,
			created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			cancelled_at DATETIME NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY event_email (event_id, email),
			KEY user_id (user_id),
			KEY status (status),
			KEY token (token)
		) {$charset_collate};";

		$sql[] = "CREATE TABLE {$prefix}agarwal_event_attendees (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			registration_id BIGINT(20) UNSIGNED NOT NULL,
			type VARCHAR(10) NOT NULL DEFAULT 'guest',
			user_id BIGINT(20) UNSIGNED NULL,
			name VARCHAR(191) NOT NULL,
			relation VARCHAR(50) NOT NULL DEFAULT '',
			age_group VARCHAR(20) NOT NULL DEFAULT '',
			phone VARCHAR(40) NOT NULL DEFAULT '',
			email VARCHAR(191) NOT NULL DEFAULT '',
			PRIMARY KEY  (id),
			KEY registration_id (registration_id)
		) {$charset_collate};";

		return $sql;
	}

	/**
	 * @return string[] All table names (prefixed), for tests/tooling.
	 */
	public static function get_table_names() {
		global $wpdb;
		$prefix = $wpdb->prefix;

		return array(
			$prefix . 'agarwal_family_units',
			$prefix . 'agarwal_family_members',
			$prefix . 'agarwal_membership_requests',
			$prefix . 'agarwal_memberships',
			$prefix . 'agarwal_payments',
			$prefix . 'agarwal_audit_log',
			$prefix . 'agarwal_event_registrations',
			$prefix . 'agarwal_event_attendees',
		);
	}
}
