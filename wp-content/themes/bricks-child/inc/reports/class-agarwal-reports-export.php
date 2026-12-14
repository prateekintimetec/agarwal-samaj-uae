<?php
/**
 * Reports: CSV writer + print-optimised HTML view for Membership Reports (F).
 *
 * -------------------------------------------------------------------------
 * PDF approach + tradeoff (documented in session-logs/reports.md)
 * -------------------------------------------------------------------------
 * No PDF library is vendored (Composer has only stripe/stripe-php). Rather
 * than pull dompdf / mpdf in via tools/composer.phar — ~10 MB of code, a new
 * security-update surface, and an unproven fit on this very new PHP 8.5 —
 * "PDF export" is a PRINT-OPTIMISED HTML VIEW the admin saves to PDF with the
 * browser's built-in "Save as PDF" (Ctrl/Cmd-P). Zero dependencies, always
 * correct, respects the admin's page size, and the report is a plain data
 * table that prints cleanly. If a server-rendered PDF is later required, this
 * class is where a library call would slot in behind the same entry point.
 *
 * CSV is native PHP (fputcsv), UTF-8 with a BOM so Excel opens it correctly.
 *
 * Both export entry points are called only AFTER Agarwal_Reports_Query has
 * enforced `manage_options` and after agarwal_log_activity('reports','export')
 * has recorded the extraction (an admin pulling member PII is auditable).
 */

defined( 'ABSPATH' ) || exit;

class Agarwal_Reports_Export {

	/**
	 * @param array[] $rows    Shaped rows from Agarwal_Reports_Query.
	 * @param string[] $columns key => label (Agarwal_Reports_Fields::columns()).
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

	/**
	 * Render the standalone print-to-PDF page and exit. Caller has already
	 * gated + logged.
	 *
	 * @param array  $meta { title, generated_at, filter_summary[], total }
	 */
	public static function render_print_page( array $rows, array $columns, array $meta ) {
		nocache_headers();
		header( 'Content-Type: text/html; charset=utf-8' );

		$title   = isset( $meta['title'] ) ? $meta['title'] : __( 'Membership Report', 'bricks-child' );
		$total   = isset( $meta['total'] ) ? (int) $meta['total'] : count( $rows );
		$summary = isset( $meta['filter_summary'] ) ? (array) $meta['filter_summary'] : array();
		$gen     = isset( $meta['generated_at'] ) ? $meta['generated_at'] : current_time( 'mysql' );

		?><!doctype html>
<html <?php language_attributes(); ?>>
<head>
	<meta charset="<?php bloginfo( 'charset' ); ?>">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<title><?php echo esc_html( $title ); ?></title>
	<style>
		* { box-sizing: border-box; }
		body { font-family: -apple-system, "Segoe UI", Roboto, Helvetica, Arial, sans-serif; color: #1d1d1d; margin: 24px; font-size: 12px; }
		h1 { font-size: 18px; margin: 0 0 4px; color: #590814; }
		.agarwal-print-meta { color: #555; margin-bottom: 14px; }
		.agarwal-print-meta ul { margin: 6px 0 0; padding-left: 18px; }
		table { border-collapse: collapse; width: 100%; }
		th, td { border: 1px solid #bbb; padding: 4px 6px; text-align: left; vertical-align: top; }
		th { background: #f2e7e5; }
		tr:nth-child(even) td { background: #faf7f6; }
		.agarwal-print-toolbar { background: #650816; color: #fff; padding: 10px 14px; border-radius: 6px; margin-bottom: 16px; }
		.agarwal-print-toolbar button { font: inherit; background: #fff; color: #650816; border: 0; padding: 6px 12px; border-radius: 4px; cursor: pointer; }
		@media print {
			body { margin: 0; font-size: 10px; }
			.agarwal-print-toolbar { display: none; }
			thead { display: table-header-group; }
			tr { page-break-inside: avoid; }
		}
	</style>
</head>
<body>
	<div class="agarwal-print-toolbar">
		<?php esc_html_e( 'Use your browser’s Print dialog and choose “Save as PDF” as the destination.', 'bricks-child' ); ?>
		<button type="button" onclick="window.print()"><?php esc_html_e( 'Print / Save as PDF', 'bricks-child' ); ?></button>
	</div>

	<h1><?php echo esc_html( $title ); ?></h1>
	<div class="agarwal-print-meta">
		<div><?php printf( esc_html__( 'Generated %1$s — %2$d row(s)', 'bricks-child' ), esc_html( $gen ), (int) $total ); ?></div>
		<?php if ( $summary ) : ?>
			<div><strong><?php esc_html_e( 'Filters applied:', 'bricks-child' ); ?></strong>
				<ul><?php foreach ( $summary as $line ) : ?><li><?php echo esc_html( $line ); ?></li><?php endforeach; ?></ul>
			</div>
		<?php else : ?>
			<div><em><?php esc_html_e( 'No filters applied — all members.', 'bricks-child' ); ?></em></div>
		<?php endif; ?>
	</div>

	<table>
		<thead><tr><?php foreach ( $columns as $label ) : ?><th><?php echo esc_html( $label ); ?></th><?php endforeach; ?></tr></thead>
		<tbody>
		<?php foreach ( $rows as $row ) : ?>
			<tr><?php foreach ( array_keys( $columns ) as $key ) : ?><td><?php echo esc_html( self::cell( $row, $key ) ); ?></td><?php endforeach; ?></tr>
		<?php endforeach; ?>
		</tbody>
	</table>

	<script>window.addEventListener('load', function () { window.print(); });</script>
</body>
</html>
		<?php
		exit;
	}

	/**
	 * One display cell value for a shaped row + column key. Shared by CSV and
	 * the print view so the two never disagree.
	 */
	public static function cell( array $row, $key ) {
		switch ( $key ) {
			case 'start_date':
			case 'end_date':
			case 'member_since':
			case 'approved_at':
				return isset( $row[ $key ] ) && null !== $row[ $key ] ? (string) $row[ $key ] : '';
			default:
				return isset( $row[ $key ] ) ? (string) $row[ $key ] : '';
		}
	}

	private static function safe_filename( $name, $ext ) {
		$name = sanitize_file_name( (string) $name );
		$name = $name ?: 'membership-report';
		return $name . '-' . gmdate( 'Ymd-His' ) . '.' . $ext;
	}
}
