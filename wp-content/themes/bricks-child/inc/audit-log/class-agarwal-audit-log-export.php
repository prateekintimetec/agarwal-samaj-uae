<?php
/**
 * Admin Activity Log (Module 7) — CSV writer for the filtered log view.
 *
 * Native PHP fputcsv, UTF-8 with a BOM so Excel opens it correctly — the exact
 * same approach as Membership Reports (Module F). No library.
 *
 * The entry point is called only AFTER Agarwal_Audit_Log_Query has enforced
 * `manage_options` and after agarwal_log_activity('audit-log','export', …) has
 * recorded the extraction.
 */

defined( 'ABSPATH' ) || exit;

class Agarwal_Audit_Log_Export {

	/**
	 * Column key => header label. Keys map onto shaped-row values via cell().
	 *
	 * @return array<string,string>
	 */
	public static function columns() {
		return array(
			'timestamp'     => __( 'Timestamp', 'bricks-child' ),
			'actor'         => __( 'Actor', 'bricks-child' ),
			'actor_user_id' => __( 'Actor User ID', 'bricks-child' ),
			'module'        => __( 'Module', 'bricks-child' ),
			'action'        => __( 'Action', 'bricks-child' ),
			'object_type'   => __( 'Object Type', 'bricks-child' ),
			'object_id'     => __( 'Object ID', 'bricks-child' ),
			'description'   => __( 'Description', 'bricks-child' ),
			'meta'          => __( 'Meta (JSON)', 'bricks-child' ),
		);
	}

	/**
	 * One display cell for a shaped row + column key.
	 */
	public static function cell( array $row, $key ) {
		switch ( $key ) {
			case 'timestamp':
				return (string) ( $row['timestamp_display'] ?? '' );
			case 'actor':
				return (string) ( $row['actor_name'] ?? '' );
			case 'actor_user_id':
				return (string) ( (int) ( $row['actor_user_id'] ?? 0 ) );
			case 'object_id':
				return null !== ( $row['object_id'] ?? null ) ? (string) (int) $row['object_id'] : '';
			case 'meta':
				// The compact original JSON is the most useful thing in a CSV
				// cell; the pretty form is for the on-screen expander.
				return (string) ( $row['meta_json'] ?? '' );
			default:
				return isset( $row[ $key ] ) ? (string) $row[ $key ] : '';
		}
	}

	/**
	 * @param array[]  $rows    Shaped rows from Agarwal_Audit_Log_Query.
	 * @param string[] $columns key => label.
	 * @return string CSV text (with BOM).
	 */
	public static function rows_to_csv_string( array $rows, array $columns ) {
		$fh = fopen( 'php://temp', 'r+' );

		// Explicit empty $escape — matches PHP 8.4+'s future default (no magic
		// backslash escaping) and produces standards-compliant CSV.
		fputcsv( $fh, array_values( $columns ), ',', '"', '' );

		foreach ( $rows as $row ) {
			$line = array();
			foreach ( array_keys( $columns ) as $key ) {
				$line[] = self::cell( $row, $key );
			}
			fputcsv( $fh, $line, ',', '"', '' );
		}

		rewind( $fh );
		$csv = stream_get_contents( $fh );
		fclose( $fh );

		return "\xEF\xBB\xBF" . $csv;
	}

	/**
	 * Stream a CSV download and exit. Caller has already gated + logged.
	 */
	public static function send_csv( array $rows, array $columns, $filename ) {
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . self::safe_filename( $filename, 'csv' ) . '"' );

		echo self::rows_to_csv_string( $rows, $columns ); // phpcs:ignore WordPress.Security.EscapeOutput
		exit;
	}

	private static function safe_filename( $name, $ext ) {
		$name = sanitize_file_name( (string) $name );
		$name = $name ?: 'activity-log';
		return $name . '-' . gmdate( 'Ymd-His' ) . '.' . $ext;
	}
}
