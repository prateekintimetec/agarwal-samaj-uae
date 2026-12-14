<?php

use PHPUnit\Framework\TestCase;

/**
 * CSV output shape: BOM, a header row from the column labels, one line per
 * row, cells in column order, and the shared cell() formatter used by both
 * CSV and the print view so they never disagree.
 */
final class ReportsExportTest extends TestCase {

	private function sample_row(): array {
		return array(
			'user_id'               => 7,
			'name'                  => 'Asha Garg',
			'email'                 => 'asha@example.com',
			'relation'              => 'Wife',
			'relation_key'          => 'wife',
			'primary_name'          => 'Raj Garg',
			'family_size'           => 3,
			'membership_status'     => 'Active',
			'membership_status_key' => 'active',
			'plan'                  => 'Family — Annual',
			'start_date'            => '2026-01-10',
			'end_date'              => '2027-01-10',
			'auto_renew'            => 'Yes',
			'uae_emirate'           => 'Dubai',
			'native_city'           => 'Hisar',
			'native_state'          => 'Haryana',
			'gotra'                 => 'Garg',
			'current_status'        => 'Business Owner',
			'gender'                => 'Female',
			'age'                   => '34',
			'activation_status'     => 'Active',
			'member_since'          => '2025-12-01',
			'approved_at'           => '2025-12-15',
		);
	}

	public function test_csv_has_bom_and_header_row(): void {
		$columns = Agarwal_Reports_Fields::columns();
		$csv     = Agarwal_Reports_Export::rows_to_csv_string( array( $this->sample_row() ), $columns );

		$this->assertStringStartsWith( "\xEF\xBB\xBF", $csv );

		$lines  = explode( "\n", trim( substr( $csv, 3 ) ) );
		$header = str_getcsv( $lines[0], ',', '"', '' );
		$this->assertSame( array_values( $columns ), $header );
		$this->assertCount( 2, $lines, 'header + one data row' );
	}

	public function test_csv_data_row_is_in_column_order(): void {
		$columns = Agarwal_Reports_Fields::columns();
		$csv     = Agarwal_Reports_Export::rows_to_csv_string( array( $this->sample_row() ), $columns );

		$lines = explode( "\n", trim( substr( $csv, 3 ) ) );
		$data  = str_getcsv( $lines[1], ',', '"', '' );

		$this->assertCount( count( $columns ), $data );
		$by_key = array_combine( array_keys( $columns ), $data );
		$this->assertSame( 'Asha Garg', $by_key['name'] );
		$this->assertSame( 'asha@example.com', $by_key['email'] );
		$this->assertSame( 'Wife', $by_key['relation'] );
		$this->assertSame( 'Family — Annual', $by_key['plan'] );
		$this->assertSame( '34', $by_key['age'] );
	}

	public function test_empty_result_set_still_writes_a_header(): void {
		$columns = Agarwal_Reports_Fields::columns();
		$csv     = Agarwal_Reports_Export::rows_to_csv_string( array(), $columns );
		$lines   = explode( "\n", trim( substr( $csv, 3 ) ) );
		$this->assertCount( 1, $lines );
		$this->assertSame( array_values( $columns ), str_getcsv( $lines[0], ',', '"', '' ) );
	}

	public function test_cell_formatter_blanks_missing_and_null_values(): void {
		$row = array( 'name' => 'X', 'start_date' => null );
		$this->assertSame( 'X', Agarwal_Reports_Export::cell( $row, 'name' ) );
		$this->assertSame( '', Agarwal_Reports_Export::cell( $row, 'start_date' ) );
		$this->assertSame( '', Agarwal_Reports_Export::cell( $row, 'gotra' ) );
	}
}
