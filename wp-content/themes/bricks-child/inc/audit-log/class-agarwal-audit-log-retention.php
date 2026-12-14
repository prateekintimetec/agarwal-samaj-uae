<?php
/**
 * Admin Activity Log expansion — retention purge.
 *
 * A daily WP-Cron job that deletes wp_agarwal_audit_log rows older than
 * AGARWAL_AUDIT_LOG_RETENTION_DAYS (default 365; <= 0 means keep forever).
 * Deletes are batched (oldest-first, capped per run) so a large first purge
 * never holds a long lock on the table.
 *
 * Scheduling follows the same pattern Foundation uses for its own recurring
 * setup work (this theme has no plugin-style activation hook to lean on):
 * `after_setup_theme` on every request (cheap no-op once scheduled) and
 * `after_switch_theme` for the explicit "just activated" case, both guarded
 * by `wp_next_scheduled()` so exactly one instance is ever queued.
 *
 * Index note: pruning filters on `created_at`, which already carries its own
 * KEY in Foundation's table definition (class-agarwal-foundation-tables.php,
 * `KEY created_at (created_at)`) — confirmed present, so no Foundation-owned
 * schema change is needed before this job is safe to ship.
 */

defined( 'ABSPATH' ) || exit;

class Agarwal_Audit_Log_Retention {

	const CRON_HOOK    = 'agarwal_audit_log_retention_purge';
	const BATCH_SIZE   = 1000;
	/** Safety cap on batches per single cron run, so one invocation can't run unbounded. */
	const MAX_BATCHES_PER_RUN = 500;

	public static function init() {
		add_action( 'after_setup_theme', array( __CLASS__, 'maybe_schedule' ) );
		add_action( 'after_switch_theme', array( __CLASS__, 'maybe_schedule' ) );
		add_action( self::CRON_HOOK, array( __CLASS__, 'purge' ) );
	}

	public static function maybe_schedule() {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time(), 'daily', self::CRON_HOOK );
		}
	}

	public static function retention_days() {
		return defined( 'AGARWAL_AUDIT_LOG_RETENTION_DAYS' ) ? (int) AGARWAL_AUDIT_LOG_RETENTION_DAYS : 365;
	}

	/**
	 * Delete rows older than the retention cutoff, oldest first, in batches.
	 *
	 * @param int|null $days        Override AGARWAL_AUDIT_LOG_RETENTION_DAYS (tests only; the
	 *                               real cron call always uses the constant via the default).
	 * @param int|null $batch_size  Override self::BATCH_SIZE (tests only).
	 * @param int|null $max_batches Override self::MAX_BATCHES_PER_RUN (tests only).
	 * @return int Total rows deleted.
	 */
	public static function purge( $days = null, $batch_size = null, $max_batches = null ) {
		$days = null !== $days ? (int) $days : self::retention_days();
		if ( $days <= 0 ) {
			return 0; // Keep forever.
		}

		$batch_size  = $batch_size ? (int) $batch_size : self::BATCH_SIZE;
		$max_batches = $max_batches ? (int) $max_batches : self::MAX_BATCHES_PER_RUN;

		global $wpdb;
		$table = $wpdb->prefix . 'agarwal_audit_log';

		// created_at is written via current_time('mysql') — SITE-LOCAL time,
		// not GMT (agarwal-audit-log.php). current_time('timestamp') (the
		// default, $gmt = false) returns that same offset-adjusted "local"
		// unix timestamp, so gmdate() on it produces a directly comparable
		// local-time cutoff string.
		$cutoff = gmdate( 'Y-m-d H:i:s', current_time( 'timestamp' ) - ( $days * DAY_IN_SECONDS ) );

		$total = 0;
		for ( $i = 0; $i < $max_batches; $i++ ) {
			$deleted = $wpdb->query(
				$wpdb->prepare(
					"DELETE FROM {$table} WHERE created_at < %s ORDER BY id ASC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL
					$cutoff,
					$batch_size
				)
			);

			if ( ! $deleted ) {
				break;
			}
			$total += (int) $deleted;

			if ( (int) $deleted < $batch_size ) {
				break; // Last (partial) batch.
			}
		}

		return $total;
	}
}
