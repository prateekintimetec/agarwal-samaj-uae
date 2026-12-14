<?php

use PHPUnit\Framework\TestCase;

/**
 * CSV output shape: BOM, a header row from the column labels, one line per
 * row, cells in column order, and the shared cell() formatter (compact meta
 * JSON in the cell, blank for a missing/null object_id).
 */
final class AuditLogExportTest extends TestCase {

	private function sample_row(): array {
		return array(
			'id'                => 42,
			'created_at'        => '2026-03-15 09:30:00',
			'timestamp_display' => '2026-03-15 09:30:00',
			'actor_user_id'     => 7,
			'actor_name'        => 'Priya Bansal',
			'actor_link'        => 'https://example.test/wp-admin/user-edit.php?user_id=7',
			'module'            => 'membership-requests',
			'action'            => 'approved',
			'object_type'       => 'membership_request',
			'object_id'         => 18,
			'object_label'      => 'membership_request #18',
			'object_link'       => null,
			'description'       => 'Approved request from priya@example.com (user #7)',
			'meta_json'         => '{"remark":"","new_user_id":7}',
			'meta_pretty'       => "{\n    \"remark\": \"\"\n}",
		);
	}

	public function test_csv_has_bom_and_header_row(): void {
		$columns = Agarwal_Audit_Log_Export::columns();
		$csv     = Agarwal_Audit_Log_Export::rows_to_csv_string( array( $this->sample_row() ), $columns );

		$this->assertStringStartsWith( "\xEF\xBB\xBF", $csv );

		$lines  = explode( "\n", trim( substr( $csv, 3 ) ) );
		$header = str_getcsv( $lines[0], ',', '"', '' );
		$this->assertSame( array_values( $columns ), $header );
		$this->assertCount( 2, $lines, 'header + one data row' );
	}

	public function test_csv_data_row_is_in_column_order(): void {
		$columns = Agarwal_Audit_Log_Export::columns();
		$csv     = Agarwal_Audit_Log_Export::rows_to_csv_string( array( $this->sample_row() ), $columns );

		$lines = explode( "\n", trim( substr( $csv, 3 ) ) );
		$data  = str_getcsv( $lines[1], ',', '"', '' );

		$this->assertCount( count( $columns ), $data );
		$by_key = array_combine( array_keys( $columns ), $data );

		$this->assertSame( '2026-03-15 09:30:00', $by_key['timestamp'] );
		$this->assertSame( 'Priya Bansal', $by_key['actor'] );
		$this->assertSame( '7', $by_key['actor_user_id'] );
		$this->assertSame( 'membership-requests', $by_key['module'] );
		$this->assertSame( 'approved', $by_key['action'] );
		$this->assertSame( 'membership_request', $by_key['object_type'] );
		$this->assertSame( '18', $by_key['object_id'] );
		$this->assertSame( '{"remark":"","new_user_id":7}', $by_key['meta'], 'CSV carries the compact JSON, not the pretty form' );
	}

	public function test_empty_result_set_still_writes_a_header(): void {
		$columns = Agarwal_Audit_Log_Export::columns();
		$csv     = Agarwal_Audit_Log_Export::rows_to_csv_string( array(), $columns );
		$lines   = explode( "\n", trim( substr( $csv, 3 ) ) );
		$this->assertCount( 1, $lines );
		$this->assertSame( array_values( $columns ), str_getcsv( $lines[0], ',', '"', '' ) );
	}

	public function test_cell_blanks_missing_object_id_and_missing_meta(): void {
		$row = array( 'actor_name' => 'X', 'object_id' => null );
		$this->assertSame( 'X', Agarwal_Audit_Log_Export::cell( $row, 'actor' ) );
		$this->assertSame( '', Agarwal_Audit_Log_Export::cell( $row, 'object_id' ) );
		$this->assertSame( '', Agarwal_Audit_Log_Export::cell( $row, 'meta' ) );
		$this->assertSame( '0', Agarwal_Audit_Log_Export::cell( $row, 'actor_user_id' ) );
	}

	public function test_columns_are_the_expected_nine(): void {
		$this->assertSame(
			array( 'timestamp', 'actor', 'actor_user_id', 'module', 'action', 'object_type', 'object_id', 'description', 'meta' ),
			array_keys( Agarwal_Audit_Log_Export::columns() )
		);
	}
}
