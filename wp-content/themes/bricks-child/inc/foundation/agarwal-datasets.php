<?php
/**
 * Foundation: static reference datasets.
 *
 * Static files, not APIs, per build plan Section 2 — no geodata API needed.
 */

defined( 'ABSPATH' ) || exit;

/**
 * The 18 canonical Agarwal gotras, in the spelling/order published on the
 * site homepage ("Our 18 Gotras"). Same set the live Google Form intake uses
 * — the form writes a few as slash-alternates (e.g. "Nangal/Nagal"); the
 * homepage already resolved each to one canonical spelling, used here.
 *
 * Shared source of truth: Module B's request form/state machine and Module C's
 * onboarding profile both consume this so neither has to depend on the other's
 * file. Originally lived in Agarwal_Profile_Fields::get_gotras() (Module C);
 * moved here 2026-09-09 when the request form started collecting Gotra too.
 *
 * @return string[]
 */
function agarwal_get_gotras() {
	return array(
		'Garg',
		'Goyal (Goel)',
		'Jindal',
		'Bansal',
		'Mittal',
		'Mangal',
		'Airan (Aeran)',
		'Madhukul',
		'Kuchhal (Kuchchal)',
		'Tingal',
		'Bindal',
		'Tayal',
		'Singhal',
		'Nagal',
		'Bhandal',
		'Dharan',
		'Kansal',
		'Goyan',
	);
}

/**
 * @return string[] The 7 UAE Emirates, hardcoded.
 */
function agarwal_get_uae_emirates() {
	return array(
		'Abu Dhabi',
		'Dubai',
		'Sharjah',
		'Ajman',
		'Umm Al Quwain',
		'Ras Al Khaimah',
		'Fujairah',
	);
}

/**
 * India states/UTs -> cities, loaded from the bundled JSON dataset.
 * Cached in a static var for the lifetime of the request.
 *
 * @return array<string, string[]> Keyed by state/UT name.
 */
function agarwal_get_india_states_cities() {
	static $data = null;

	if ( null !== $data ) {
		return $data;
	}

	$file = __DIR__ . '/data/india-cities-states.json';

	if ( ! file_exists( $file ) ) {
		$data = array();
		return $data;
	}

	$json    = file_get_contents( $file );
	$decoded = json_decode( $json, true );

	$data = ( JSON_ERROR_NONE === json_last_error() && is_array( $decoded ) ) ? $decoded : array();

	return $data;
}

/**
 * @return string[] Just the state/UT names, for a dropdown.
 */
function agarwal_get_india_states() {
	return array_keys( agarwal_get_india_states_cities() );
}
