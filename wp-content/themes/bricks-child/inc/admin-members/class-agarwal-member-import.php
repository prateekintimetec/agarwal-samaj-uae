<?php
/**
 * Admin Membership Management: bulk import of existing paid members.
 *
 * The payment gateway is off, so the ~400 households who already paid offline
 * are loaded from a spreadsheet (exported as CSV) instead of re-registering.
 *
 * File shape: ONE ROW PER PERSON. A "Household ID" column ties people of the
 * same family together; exactly one row per household has Relation = Self (the
 * primary). Everything else is optional and read leniently (header names are
 * matched by alias, dates/phones/choices are normalised, unknown columns are
 * ignored and reported).
 *
 * Each household ends up exactly as if it had registered on the site and been
 * marked paid: a WP user per person (paid_member), a family unit with the
 * primary as "self", the profile stored as `_agarwal_profile_*` user meta
 * (dependents inherit gotra / emirate / native place like the Family step does),
 * the primary's registration marked complete and an active manual membership
 * row (Agarwal_Paid_Upgrade::ensure_membership_row()).
 *
 * Safe to run again with a corrected file: people are matched to existing
 * accounts (email, then the household/name remembered from an earlier import,
 * then mobile + first name), so nothing is duplicated; a cell that differs from
 * the site updates the site, a blank cell never erases anything, and a person
 * already in sync is reported "unchanged" and not written. A household with any
 * problem row is skipped whole (and listed) so it can be fixed and re-imported.
 * Nothing is ever deleted. No emails are sent.
 *
 * HTTP-agnostic: parse() -> plan_household() (dry run) -> apply_household().
 */

defined( 'ABSPATH' ) || exit;

class Agarwal_Member_Import {

	const META_HOUSEHOLD = '_agarwal_import_household';
	const META_KEY       = '_agarwal_import_key';
	const JOB_PREFIX     = 'agarwal_import_job_';
	const JOB_TTL        = DAY_IN_SECONDS;

	/** Sheet columns we understand: target => [ label, aliases (normalised) ]. */
	public static function columns() {
		return array(
			'household_id'             => array( 'Household ID', array( 'householdid', 'household', 'familyid', 'family', 'familyno', 'familycode', 'membershipid', 'membershipno', 'memberid', 'memberno' ) ),
			'relation'                 => array( 'Relation', array( 'relation', 'relationship', 'relationtoprimary', 'relationwithprimary', 'relationwithmember' ) ),
			'first_name'               => array( 'First Name', array( 'firstname', 'first', 'givenname' ) ),
			'last_name'                => array( 'Last Name', array( 'lastname', 'last', 'surname', 'familyname' ) ),
			'full_name'                => array( '', array( 'fullname', 'name', 'membername' ) ),
			'email'                    => array( 'Email', array( 'email', 'emailid', 'emailaddress', 'mail' ) ),
			'mobile_number'            => array( 'Mobile Number', array( 'mobile', 'mobilenumber', 'mobileno', 'phone', 'phonenumber', 'whatsapp', 'whatsappnumber', 'contactnumber', 'contactno' ) ),
			'gender'                   => array( 'Gender', array( 'gender', 'sex' ) ),
			'date_of_birth'            => array( 'Date of Birth', array( 'dateofbirth', 'dob', 'birthdate', 'birthday' ) ),
			'uae_emirate'              => array( 'Emirate', array( 'emirate', 'emirateofresidence', 'uaeemirate', 'residenceemirate' ) ),
			'native_city'              => array( 'Native City', array( 'nativecity', 'nativecityortown', 'nativecityortowninindia', 'nativetown', 'nativeplace' ) ),
			'native_state'             => array( 'Native State', array( 'nativestate', 'nativestateut', 'nativestateutinindia', 'state' ) ),
			'gotra'                    => array( 'Gotra', array( 'gotra', 'gotram' ) ),
			'current_status'           => array( 'Current Status', array( 'currentstatus', 'status', 'occupation', 'occupationstatus', 'occupationtype', 'profession' ) ),
			'industry'                 => array( 'Industry', array( 'industry', 'sector' ) ),
			'designation_role'         => array( 'Designation', array( 'designation', 'designationrole', 'jobtitle', 'position' ) ),
			'company_name'             => array( 'Company', array( 'company', 'companyname', 'companybusinessname', 'businessname', 'employer', 'organisation', 'organization' ) ),
			'linkedin_url'             => array( 'LinkedIn', array( 'linkedin', 'linkedinurl', 'linkedinprofile', 'linkedinprofilelink' ) ),
			'blood_group'              => array( 'Blood Group', array( 'bloodgroup', 'bloodtype' ) ),
			'marital_status'           => array( 'Marital Status', array( 'maritalstatus' ) ),
			'uae_address'              => array( 'UAE Address', array( 'address', 'uaeaddress', 'residentialaddress', 'uaeresidentialaddress' ) ),
			'uae_visa_status'          => array( 'UAE Visa Status', array( 'visastatus', 'uaevisastatus', 'visa' ) ),
			'alternate_contact'        => array( 'Alternate Contact', array( 'alternatecontact', 'alternatecontactnumber', 'alternatephone' ) ),
			'emergency_contact_name'   => array( 'Emergency Contact Name', array( 'emergencycontactname' ) ),
			'emergency_contact_number' => array( 'Emergency Contact Number', array( 'emergencycontactnumber' ) ),
			'membership'               => array( 'Membership', array( 'membership', 'membershipstatus', 'paymentstatus', 'paid' ) ),
			'hobbies'                  => array( 'Hobbies', array( 'hobbies', 'hobbiesinterests', 'interests' ) ),
		);
	}

	/* --------------------------------------------------------------------- *
	 * CSV parsing
	 * --------------------------------------------------------------------- */

	/**
	 * @return array{rows: array[], unmapped: string[], error: string}
	 *   rows: [ ['line' => sheet row number, 'data' => target => value], ... ]
	 */
	public static function parse( $text ) {
		$out  = array( 'rows' => array(), 'unmapped' => array(), 'error' => '', 'notes' => array() );
		$text = preg_replace( '/^\xEF\xBB\xBF/', '', (string) $text );
		if ( '' === trim( $text ) ) {
			$out['error'] = __( 'The file is empty.', 'bricks-child' );
			return $out;
		}
		if ( ! mb_check_encoding( $text, 'UTF-8' ) ) {
			$text = mb_convert_encoding( $text, 'UTF-8', 'Windows-1252' );
		}

		$first_line = strtok( $text, "\n" );
		$delimiter  = ',';
		foreach ( array( ';', "\t" ) as $candidate ) {
			if ( substr_count( $first_line, $candidate ) > substr_count( $first_line, $delimiter ) ) {
				$delimiter = $candidate;
			}
		}

		$stream = fopen( 'php://temp', 'r+' );
		fwrite( $stream, $text );
		rewind( $stream );

		$header = fgetcsv( $stream, 0, $delimiter, '"', '' );
		if ( ! $header ) {
			$out['error'] = __( 'Could not read the header row.', 'bricks-child' );
			return $out;
		}

		if ( self::is_google_form( $header ) ) {
			$body = array();
			while ( false !== ( $cells = fgetcsv( $stream, 0, $delimiter, '"', '' ) ) ) {
				$body[] = $cells;
			}
			fclose( $stream );
			return self::parse_google_form( $header, $body );
		}

		$alias_to_target = array();
		foreach ( self::columns() as $target => $def ) {
			foreach ( $def[1] as $alias ) {
				$alias_to_target[ $alias ] = $target;
			}
		}

		$map = array(); // column index => target
		foreach ( $header as $i => $title ) {
			$title = trim( (string) $title );
			if ( '' === $title ) {
				continue;
			}
			$key = self::norm( preg_replace( '/\(.*?\)/u', '', $title ) );
			if ( isset( $alias_to_target[ $key ] ) && ! in_array( $alias_to_target[ $key ], $map, true ) ) {
				$map[ $i ] = $alias_to_target[ $key ];
			} else {
				$out['unmapped'][] = $title;
			}
		}

		$targets = array_values( $map );
		$missing = array();
		foreach ( array( 'household_id' => 'Household ID', 'relation' => 'Relation', 'email' => 'Email' ) as $need => $label ) {
			if ( ! in_array( $need, $targets, true ) ) {
				$missing[] = $label;
			}
		}
		if ( ! in_array( 'full_name', $targets, true ) && ! ( in_array( 'first_name', $targets, true ) && in_array( 'last_name', $targets, true ) ) ) {
			$missing[] = 'First Name + Last Name';
		}
		if ( $missing ) {
			/* translators: %s: column names */
			$out['error'] = sprintf( __( 'Required column(s) not found: %s. Download the template to see the expected headings.', 'bricks-child' ), implode( ', ', $missing ) );
			return $out;
		}

		$line = 1;
		while ( false !== ( $cells = fgetcsv( $stream, 0, $delimiter, '"', '' ) ) ) {
			++$line;
			$data = array();
			foreach ( $map as $i => $target ) {
				$data[ $target ] = self::clean_cell( $cells[ $i ] ?? '' );
			}
			if ( '' === implode( '', $data ) ) {
				continue; // blank row
			}
			$out['rows'][] = array( 'line' => $line, 'data' => $data );
		}
		fclose( $stream );

		if ( ! $out['rows'] ) {
			$out['error'] = __( 'The file has a header but no member rows.', 'bricks-child' );
		}

		return $out;
	}

	/** @return array<string, array[]> household id => rows, in file order. */
	public static function group_by_household( array $rows ) {
		$groups = array();
		foreach ( $rows as $row ) {
			$hid = (string) ( $row['data']['household_id'] ?? '' );
			$groups[ $hid ][] = $row;
		}
		return $groups;
	}

	private static function clean_cell( $value ) {
		$value = trim( preg_replace( '/\s+/u', ' ', (string) $value ) );
		// "N.A.", "n/a", "Nil", "-" and similar placeholders mean "nothing".
		return in_array( self::norm( $value ), array( 'na', 'nil', 'null', 'none', 'notapplicable' ), true ) || preg_match( '/^[-.\s]+$/', $value ) ? '' : $value;
	}

	private static function norm( $value ) {
		return preg_replace( '/[^\p{L}\p{N}]+/u', '', mb_strtolower( (string) $value ) );
	}

	/* --------------------------------------------------------------------- *
	 * The club's membership Google Form (one response per household)
	 * --------------------------------------------------------------------- */

	private static function header_key( $title ) {
		return self::norm( preg_replace( '/\(.*?\)/u', '', (string) $title ) );
	}

	/** The form has the primary's details plus Spouse Name and Children 1-3 columns on one row. */
	private static function is_google_form( array $header ) {
		$keys = array_map( array( __CLASS__, 'header_key' ), $header );
		return in_array( 'spousename', $keys, true ) && in_array( 'children1name', $keys, true ) && in_array( 'fullname', $keys, true );
	}

	/**
	 * Expand each form response (one household per row) into one row per person.
	 *
	 * Real data is messier than one tidy row per family, so before expanding:
	 *  - the same person answering twice (same email, or same name + date of birth /
	 *    mobile) becomes one record: the later answer wins and keeps anything only the
	 *    earlier one had;
	 *  - a couple who BOTH filled in the form (one lists the other as spouse and the
	 *    other confirms it) become one household: the earlier response is the primary
	 *    and the other spouse keeps their own email, mobile and details.
	 * The household id is the primary's email ("Email address" column).
	 */
	private static function parse_google_form( array $header, array $body ) {
		$out = array( 'rows' => array(), 'unmapped' => array(), 'error' => '', 'notes' => array( __( 'Google Form layout recognised: each response is one household (primary + spouse + up to 3 children).', 'bricks-child' ) ), 'sources' => array() );

		$idx = array();
		foreach ( $header as $i => $title ) {
			$key = self::header_key( $title );
			if ( '' !== $key && ! isset( $idx[ $key ] ) ) {
				$idx[ $key ] = $i;
			}
		}
		$get = static function ( array $cells, $key ) use ( $idx ) {
			return isset( $idx[ $key ] ) ? self::clean_cell( $cells[ $idx[ $key ] ] ?? '' ) : '';
		};

		// 1. One record per response.
		$records = array();
		foreach ( $body as $n => $cells ) {
			// A "Sheet row" column (written when a file is filtered down) keeps messages pointing at the original sheet.
			$sheet_row = $get( $cells, 'sheetrow' );
			$line      = ctype_digit( $sheet_row ) ? (int) $sheet_row : $n + 2;
			$who       = self::parse_person_name( $get( $cells, 'fullname' ) );
			$name = $who['name'];
			if ( '' === $name ) {
				if ( '' !== implode( '', $cells ) ) {
					$out['notes'][] = sprintf( __( 'Row %d has no name; skipped.', 'bricks-child' ), $line );
				}
				continue;
			}

			list( $email, $other_email ) = self::pick_email( $get( $cells, 'emailaddress' ), $get( $cells, 'emailid' ) );
			list( $first, $last )        = self::split_name( $name );
			$own_gender                  = self::gender_value( $get( $cells, 'gender' ) );

			$kids = array();
			for ( $c = 1; $c <= 3; $c++ ) {
				$child = self::parse_person_name( $get( $cells, "children{$c}name" ) );
				if ( '' === $child['name'] ) {
					continue;
				}
				if ( $child['deceased'] ) {
					$out['notes'][] = sprintf( __( 'Row %1$d: child "%2$s" is listed as late; not imported.', 'bricks-child' ), $line, $child['name'] );
					continue;
				}
				list( $c_first, $c_last ) = self::split_name( $child['name'], $last );
				$col                      = self::gender_value( $get( $cells, "children{$c}gender" ) );
				$kids[]                   = array( 'line' => $line, 'first' => $c_first, 'last' => $c_last, 'dob' => $get( $cells, "children{$c}dob" ), 'hint' => $col ? array( $col, 3 ) : self::gender_score( $c_first, $child['hint'] ), 'explicit' => (bool) $col );
			}

			$spouse = null;
			$sp     = self::parse_person_name( $get( $cells, 'spousename' ) );
			if ( '' !== $sp['name'] && $sp['deceased'] ) {
				$out['notes'][] = sprintf( __( 'Row %1$d: spouse "%2$s" is listed as late; not imported.', 'bricks-child' ), $line, $sp['name'] );
			} elseif ( '' !== $sp['name'] ) {
				$spouse = array( 'name' => $sp['name'], 'dob' => $get( $cells, 'spousedob' ), 'title_hint' => $sp['hint'], 'gender' => self::gender_value( $get( $cells, 'spousegender' ) ) );
			}

			$records[] = array(
				'line'        => $line,
				'lines'       => array( $line ),
				'email'       => $email,
				'other_email' => $other_email,
				'name'        => $name,
				'first'       => $first,
				'last'        => $last,
				'gender'      => $own_gender,
				'hint'        => $own_gender ? array( $own_gender, 3 ) : self::gender_score( $first, $who['hint'] ),
				'fields'      => array(
					'mobile_number' => $get( $cells, 'mobilenumber' ), 'date_of_birth' => $get( $cells, 'dateofbirth' ),
					'uae_emirate' => $get( $cells, 'emiratesofresidence' ), 'native_city' => $get( $cells, 'nativecityinindia' ), 'native_state' => $get( $cells, 'nativestateutinindia' ),
					'gotra' => $get( $cells, 'gotra' ), 'current_status' => $get( $cells, 'currentstatus' ), 'designation_role' => $get( $cells, 'designationrole' ),
					'company_name' => $get( $cells, 'companybusinessname' ), 'linkedin_url' => $get( $cells, 'linkedinprofilelink' ),
				),
				'spouse'      => $spouse,
				'spouse_rec'  => null,
				'kids'        => $kids,
				'membership'  => self::membership_token( $get( $cells, 'membership' ) ),
			);
		}

		// 2. Merge repeat answers and couples.
		$records = self::merge_responses( $records, $out['notes'] );

		// 3. Expand into one row per person.
		foreach ( $records as $rec ) {
			$line = $rec['line'];
			$hid  = '' !== $rec['email'] ? $rec['email'] : 'row-' . $line;

			$out['sources'][ $hid ] = array_values( array_unique( array_merge( $rec['lines'], $rec['spouse_rec']['lines'] ?? array() ) ) );

			$out['rows'][] = array(
				'line'  => $line,
				'data'  => array( 'household_id' => $hid, 'relation' => 'Self', 'first_name' => $rec['first'], 'last_name' => $rec['last'], 'email' => $rec['email'], 'gender' => $rec['gender'], 'membership' => $rec['membership'] ) + $rec['fields'],
				'notes' => $rec['other_email'] ? array( sprintf( __( 'The form also gives %s in its separate "Email ID" answer.', 'bricks-child' ), $rec['other_email'] ) ) : array(),
			);

			if ( $rec['spouse_rec'] ) {
				$s                = $rec['spouse_rec'];
				list( $g, $how )  = self::pair_gender( $rec['hint'], $s['hint'] );
				$out['rows'][]    = array(
					'line'  => $s['line'],
					'data'  => array( 'household_id' => $hid, 'relation' => self::spouse_relation( $g ), 'first_name' => $s['first'], 'last_name' => $s['last'], 'email' => $s['email'], 'gender' => $s['gender'] ) + $s['fields'],
					'notes' => self::spouse_notes( $how, $g ),
				);
			} elseif ( $rec['spouse'] ) {
				list( $s_first, $s_last ) = self::split_name( $rec['spouse']['name'], $rec['last'] );
				$s_hint                   = $rec['spouse']['gender'] ? array( $rec['spouse']['gender'], 3 ) : self::gender_score( $s_first, $rec['spouse']['title_hint'] );
				list( $g, $how )          = self::pair_gender( $rec['hint'], $s_hint );
				$out['rows'][]            = array(
					'line'  => $line,
					'data'  => array( 'household_id' => $hid, 'relation' => self::spouse_relation( $g ), 'first_name' => $s_first, 'last_name' => $s_last, 'date_of_birth' => $rec['spouse']['dob'] ),
					'notes' => self::spouse_notes( $how, $g ),
				);
			}

			foreach ( $rec['kids'] as $kid ) {
				$k_gender      = $kid['hint'][0];
				$out['rows'][] = array(
					'line'  => $kid['line'],
					'data'  => array( 'household_id' => $hid, 'relation' => 'male' === $k_gender ? 'Son' : ( 'female' === $k_gender ? 'Daughter' : 'Child (gender unknown)' ), 'first_name' => $kid['first'], 'last_name' => $kid['last'], 'date_of_birth' => $kid['dob'] ),
					'notes' => $kid['explicit'] || ! $k_gender ? array() : array( __( 'Son/Daughter chosen from the first name (gender not given); please check.', 'bricks-child' ) ),
				);
			}
		}

		if ( ! $out['rows'] ) {
			$out['error'] = __( 'The file has a header but no responses.', 'bricks-child' );
		}

		return $out;
	}

	/**
	 * Husband or Wife for a couple from two [gender, confidence] hints (3 = stated, 2 = known name,
	 * 1 = name ending, 0 = no idea). Couples are opposite genders, so a confident hint settles the
	 * other person; if both look the same and neither is more certain, it is left for a human.
	 *
	 * @return array{0: string, 1: string} gender and how it was decided: own | opposite | conflict | unknown.
	 */
	private static function pair_gender( array $primary, array $spouse ) {
		list( $pg, $ps ) = $primary;
		list( $sg, $ss ) = $spouse;

		if ( $ss > 0 && $ps > 0 ) {
			if ( $sg !== $pg ) {
				return array( $sg, $ss >= 3 ? 'stated' : ( $ss >= 2 ? 'own' : 'weak' ) );
			}
			if ( $ps > $ss ) {
				return array( 'male' === $pg ? 'female' : 'male', $ps >= 2 ? 'opposite' : 'weak' );
			}
			if ( $ss > $ps ) {
				return array( $sg, $ss >= 2 ? 'own' : 'weak' );
			}
			return array( '', 'conflict' );
		}
		if ( $ss > 0 ) {
			return array( $sg, $ss >= 3 ? 'stated' : ( $ss >= 2 ? 'own' : 'weak' ) );
		}
		if ( $ps > 0 ) {
			return array( 'male' === $pg ? 'female' : 'male', $ps >= 2 ? 'opposite' : 'weak' );
		}
		return array( '', 'unknown' );
	}

	private static function spouse_notes( $how, $gender = '' ) {
		$as = 'male' === $gender ? 'Husband' : ( 'female' === $gender ? 'Wife' : '' );
		switch ( $how ) {
			case 'stated':
				return array();
			case 'opposite':
				return array( __( 'Husband/Wife chosen as the opposite of the primary member (this first name is not recognised); please check.', 'bricks-child' ) );
			case 'own':
				return array( __( 'Husband/Wife chosen from the first name (the form has no gender); please check.', 'bricks-child' ) );
			case 'weak':
				return array( sprintf( __( 'Chosen as %s only from how the first name ends (a weak guess); please check.', 'bricks-child' ), $as ) );
			default:
				return array();
		}
	}

	/** @return string male | female | '' for a Gender cell (Male, female, M, F...). */
	private static function gender_value( $value ) {
		$n = self::norm( $value );
		if ( in_array( $n, array( 'male', 'm', 'man', 'boy' ), true ) ) {
			return 'male';
		}
		if ( in_array( $n, array( 'female', 'f', 'woman', 'girl' ), true ) ) {
			return 'female';
		}
		return '';
	}

	/**
	 * Clean a name cell: placeholders ("No", "None", "unmarried"...) mean nobody; leading titles are
	 * dropped but a Mrs./Mr. is remembered as a gender hint; "Late ..." marks someone who has passed away.
	 *
	 * @return array{name: string, hint: string, deceased: bool}
	 */
	private static function parse_person_name( $raw ) {
		$out = array( 'name' => '', 'hint' => '', 'deceased' => false );
		$raw = trim( (string) $raw );
		if ( '' === $raw || in_array( self::norm( $raw ), array( 'no', 'none', 'nil', 'na', 'nope', 'unmarried', 'single', 'notmarried', 'notapplicable', 'deceased', 'late', 'notyet', 'tbd', 'later', 'yetto', 'notborn', 'expecting' ), true ) || preg_match( '/^[-.\s]+$/', $raw ) ) {
			return $out;
		}
		if ( preg_match( '/\b(deceased|\(late\)|passed away)\b/i', $raw ) ) {
			$out['deceased'] = true;
		}

		$female = array( 'mrs', 'ms', 'miss', 'smt', 'shrimati', 'shri' => false );
		$parts  = preg_split( '/\s+/u', $raw, -1, PREG_SPLIT_NO_EMPTY );
		while ( $parts && in_array( self::norm( $parts[0] ), array( 'dr', 'mr', 'mrs', 'ms', 'miss', 'ca', 'cs', 'er', 'adv', 'prof', 'shri', 'shree', 'sri', 'smt', 'shrimati', 'late', 'mohd' ), true ) ) {
			$t = self::norm( array_shift( $parts ) );
			if ( 'late' === $t ) {
				$out['deceased'] = true;
			} elseif ( in_array( $t, array( 'mrs', 'ms', 'miss', 'smt', 'shrimati' ), true ) ) {
				$out['hint'] = 'female';
			} elseif ( in_array( $t, array( 'mr', 'shri', 'shree', 'sri' ), true ) ) {
				$out['hint'] = 'male';
			}
		}
		$out['name'] = implode( ' ', $parts );

		return $out;
	}

	private static function spouse_relation( $gender ) {
		return 'male' === $gender ? 'Husband' : ( 'female' === $gender ? 'Wife' : 'Spouse (gender unknown)' );
	}

	/** @return string paid | nonpaid | '' (blank = not stated, treated as paid). */
	private static function membership_token( $value ) {
		$n = self::norm( $value );
		if ( in_array( $n, array( 'paid', 'yes', 'y', 'true', '1' ), true ) ) {
			return 'paid';
		}
		if ( in_array( $n, array( 'nonpaid', 'notpaid', 'unpaid', 'no', 'n', 'false', '0', 'pending' ), true ) ) {
			return 'nonpaid';
		}
		return '';
	}

	/** Spouse as listed by $rec, with the primary's surname when only a first name was given. */
	private static function spouse_full_name( array $rec ) {
		if ( empty( $rec['spouse'] ) ) {
			return '';
		}
		$name = trim( $rec['spouse']['name'] );
		return count( preg_split( '/\s+/u', $name ) ) > 1 ? $name : $name . ' ' . $rec['last'];
	}

	/** First + last word of a name, so "Ravi Sharma" and "Ravi Kumar Sharma" are the same person. */
	private static function name_key( $name ) {
		$parts = preg_split( '/\s+/u', trim( (string) $name ), -1, PREG_SPLIT_NO_EMPTY );
		return $parts ? self::norm( $parts[0] ) . '|' . self::norm( end( $parts ) ) : '';
	}

	private static function record_dob( array $rec ) {
		return self::parse_date( $rec['fields']['date_of_birth'] );
	}

	private static function record_mobile( array $rec ) {
		$phone = Agarwal_OTP::normalize_uae_phone( preg_replace( '/^\s*(\+\s*)?00(?=\s*971)/', '', (string) $rec['fields']['mobile_number'] ) );
		return is_wp_error( $phone ) ? '' : $phone;
	}

	/** Same person, answered twice: later answer wins, details only the earlier one had are kept. */
	private static function merge_same_person( array $later, array $earlier ) {
		foreach ( $later['fields'] as $key => $value ) {
			if ( '' === $value && '' !== $earlier['fields'][ $key ] ) {
				$later['fields'][ $key ] = $earlier['fields'][ $key ];
			}
		}
		if ( '' === $later['email'] ) {
			$later['email'] = $earlier['email'];
		}
		if ( ! $later['other_email'] && $earlier['email'] && $earlier['email'] !== $later['email'] ) {
			$later['other_email'] = $earlier['email'];
		}
		if ( ! $later['spouse'] && $earlier['spouse'] ) {
			$later['spouse'] = $earlier['spouse'];
		}
		$later['kids']       = self::union_kids( $later['kids'], $earlier['kids'] );
		$later['membership'] = self::stronger_membership( $later['membership'], $earlier['membership'] );
		$later['lines']      = array_values( array_unique( array_merge( $earlier['lines'], $later['lines'] ) ) );

		return $later;
	}

	private static function union_kids( array $a, array $b ) {
		$have = array();
		foreach ( $a as $kid ) {
			$have[ self::norm( $kid['first'] ) ] = true;
		}
		foreach ( $b as $kid ) {
			if ( ! isset( $have[ self::norm( $kid['first'] ) ] ) && count( $a ) < 6 ) {
				$a[] = $kid;
			}
		}
		return $a;
	}

	/** A recorded payment beats "not stated", and "paid" beats "non-paid", when two answers are merged. */
	private static function stronger_membership( $a, $b ) {
		if ( 'paid' === $a || 'paid' === $b ) {
			return 'paid';
		}
		return $a ? $a : $b;
	}

	private static function merge_responses( array $records, array &$notes ) {
		// a. the same person answering more than once
		$kept   = array();
		$by_key = array();
		foreach ( $records as $rec ) {
			$keys = array();
			if ( '' !== $rec['email'] ) {
				$keys[] = 'e:' . $rec['email'];
			}
			$dob = self::record_dob( $rec );
			if ( $dob ) {
				$keys[] = 'd:' . self::norm( $rec['name'] ) . '|' . $dob;
			}
			$mobile = self::record_mobile( $rec );
			if ( $mobile ) {
				$keys[] = 'm:' . self::norm( $rec['name'] ) . '|' . $mobile;
			}

			$hit = null;
			foreach ( $keys as $key ) {
				if ( isset( $by_key[ $key ] ) && isset( $kept[ $by_key[ $key ] ] ) ) {
					$hit = $by_key[ $key ];
					break;
				}
			}
			if ( null !== $hit ) {
				$earlier = $kept[ $hit ];
				unset( $kept[ $hit ] );
				$rec     = self::merge_same_person( $rec, $earlier );
				$notes[] = sprintf( __( 'Rows %1$s are the same person (%2$s) answering more than once; the later answer is used and details only the earlier one had are kept.', 'bricks-child' ), implode( ' and ', $rec['lines'] ), $rec['name'] );
			}
			$kept[ $rec['line'] ] = $rec;
			foreach ( $keys as $key ) {
				$by_key[ $key ] = $rec['line'];
			}
		}

		$list = array_values( $kept );
		usort( $list, static function ( $a, $b ) {
			return min( $a['lines'] ) <=> min( $b['lines'] );
		} );

		// b. couples who both filled in the form
		$by_name = array();
		foreach ( $list as $i => $rec ) {
			$by_name[ self::name_key( $rec['name'] ) ][] = $i;
		}
		$gone = array();
		foreach ( $list as $i => $a ) {
			if ( isset( $gone[ $i ] ) || empty( $a['spouse'] ) ) {
				continue;
			}
			foreach ( $by_name[ self::name_key( self::spouse_full_name( $a ) ) ] ?? array() as $j ) {
				if ( $j === $i || isset( $gone[ $j ] ) || ! self::is_same_couple( $a, $list[ $j ] ) ) {
					continue;
				}
				// Primary: whoever already heads a family on the site, then whoever is paid, then the earlier response.
				$a_rank = self::couple_rank( $a );
				$b_rank = self::couple_rank( $list[ $j ] );
				$a_first = $a_rank > $b_rank || ( $a_rank === $b_rank && min( $a['lines'] ) <= min( $list[ $j ]['lines'] ) );
				list( $p, $s, $pi, $si ) = $a_first ? array( $a, $list[ $j ], $i, $j ) : array( $list[ $j ], $a, $j, $i );
				$p['spouse_rec']  = $s;
				$p['kids']        = self::union_kids( $p['kids'], $s['kids'] );
				$p['membership']  = self::stronger_membership( $p['membership'], $s['membership'] );
				$list[ $pi ]      = $p;
				$gone[ $si ]      = true;
				$notes[]          = sprintf( __( 'Rows %1$d and %2$d are one couple (each filled in the form): imported as one household, %3$s as primary and %4$s as spouse, each keeping their own email and details.', 'bricks-child' ), min( $p['lines'] ), min( $s['lines'] ), $p['name'], $s['name'] );
				break;
			}
		}

		$merged = array();
		foreach ( $list as $i => $rec ) {
			if ( ! isset( $gone[ $i ] ) ) {
				$merged[] = $rec;
			}
		}

		return $merged;
	}

	/** 2 = already the primary of a family on the site; +1 = recorded as paid. Keeps repeat and partial imports stable. */
	private static function couple_rank( array $rec ) {
		$rank = 'paid' === $rec['membership'] ? 1 : 0;
		if ( '' !== $rec['email'] ) {
			$user = get_user_by( 'email', $rec['email'] );
			if ( $user && Agarwal_Family::is_primary( $user->ID ) ) {
				$rank += 2;
			}
		}
		return $rank;
	}

	/**
	 * A lists B as spouse, and either B lists A back (a mistyped date of birth then does not
	 * matter), or A's spouse date of birth is B's own. A name alone is not enough: there are
	 * many Ruchi Agarwals.
	 */
	private static function is_same_couple( array $a, array $b ) {
		if ( self::name_key( self::spouse_full_name( $a ) ) !== self::name_key( $b['name'] ) ) {
			return false;
		}

		$back = ! empty( $b['spouse'] ) && self::name_key( self::spouse_full_name( $b ) ) === self::name_key( $a['name'] );
		if ( $back ) {
			return true;
		}

		$a_sdob = self::parse_date( $a['spouse']['dob'] );
		$b_dob  = self::record_dob( $b );

		return $a_sdob && $a_sdob === $b_dob;
	}

	/**
	 * The form's own "Email address" column is the member's identity (it is always filled in);
	 * the separate "Email ID" question is only a fallback.
	 *
	 * @return array{0: string, 1: string} The usable email and the other one if it differs.
	 */
	private static function pick_email( $account, $typed ) {
		$valid = static function ( $value ) {
			$value = strtolower( sanitize_email( $value ) );
			return is_email( $value ) ? $value : '';
		};
		$a = $valid( $account );
		$b = $valid( $typed );
		if ( '' === $a ) {
			$a = $valid( str_replace( ' ', '', $account ) );
		}
		if ( '' === $b ) {
			$b = $valid( str_replace( ' ', '', $typed ) );
		}

		$chosen = '' !== $a ? $a : $b;
		$other  = ( '' !== $a && '' !== $b && $a !== $b ) ? $b : '';

		return array( $chosen, $other );
	}

	/** "Ravi Kumar Sharma" -> [ "Ravi Kumar", "Sharma" ]; a single name takes $fallback_last. */
	private static function split_name( $full, $fallback_last = '' ) {
		$parts = preg_split( '/\s+/u', trim( (string) $full ), -1, PREG_SPLIT_NO_EMPTY );
		if ( count( $parts ) > 1 ) {
			$last = array_pop( $parts );
			return array( implode( ' ', $parts ), $last );
		}
		return array( $parts ? $parts[0] : '', $fallback_last );
	}

	/**
	 * Gender suggested by a first name: [ 'male'|'female'|'', confidence ] with 3 = stated by a title
	 * (Mrs./Mr.), 2 = a name we know, 1 = a reliable name ending, 0 = no idea. Unknown names are left
	 * unknown rather than guessed: a wrong Husband/Wife is worse than a flagged one.
	 */
	public static function gender_score( $first_name, $title_hint = '' ) {
		if ( $title_hint ) {
			return array( $title_hint, 3 );
		}

		$parts = preg_split( '/\s+/u', trim( (string) $first_name ), -1, PREG_SPLIT_NO_EMPTY );
		while ( $parts && in_array( self::norm( $parts[0] ), array( 'dr', 'mr', 'mrs', 'ms', 'ca', 'cs', 'er', 'shri', 'smt', 'late' ), true ) ) {
			array_shift( $parts );
		}
		$n = $parts ? self::norm( $parts[0] ) : '';
		if ( strlen( $n ) < 2 ) {
			return array( '', 0 );
		}

		static $female = null, $male = null;
		if ( null === $female ) {
			$female = array_flip( explode( ' ', 'madhu meenu kusum ritu mridu manju anju sunita anita neha pooja priya rekha shalini deepti sonali pallavi mamta darshana seema geeta gita sangeeta savita sarita kavita sushma usha asha nisha rashmi shweta swati ruchi richa shikha shilpa preeti priti poonam payal ritika divya jyoti kirti keerti laxmi lakshmi radha rani renu reena rita sapna simran sneha sunaina tanvi vandana vidya varsha vinita yamini komal khushi aarti arti archana alka anjali ankita aditi abha alpa bharti chhavi garima harsha indu isha juhi kajal lata mala megha mona monika nidhi nikita nitu pushpa rachna sakshi sheetal shobha smita sonal sunanda surbhi tina uma vaishali vidushi palak parul nupur anchal aanchal kanan nutan meenal suman manisha sweety pinkey fancy jolly shalu khushbu khushboo sheilly shelly shalie dolly srishty srishti nithu dimple charu neelam kanchan kamna kamini jaya jayaa rupa roopa sudha sadhana babita neena amita kanta sabita anamika bhawana toshi shaifali nandini shefali tulika asmita pragya pragati urvashi muskan muskaan karishma sargam ridhima prerana prerna vrinda trisha tripti hazel ' ) );
			$male   = array_flip( explode( ' ', 'ravi hari rishi devendra jagdish krishna vishnu shiva rama ashoka ashok ashwani ashwini ajay vijay sanjay sanjeev rajiv rajeev agam sandeep sandip deepak anil sunil vinod pankaj nitin nittin padam satish mukesh rakesh mahesh suresh ramesh umesh naresh dinesh rajesh yogesh rohit amit ankit ankur arpit aarav tushar pulkit kunal varun tarun arun karan aryan ayush dev veer vir rahul manish sumeet arihant kashish anshul kamal mohit vikas vikash vivek vishal vipul vineet vinit yash pranay prabhash prasoon aditya abhinav abhishek atul kaushal siddharth sidharth siddhartha siddhanta harsh jatin lalit manoj neeraj niraj pawan pradeep pramod prem puneet punit sachin saurabh shubham sumit sushil tapan tapas vikram virat hemant jitender jitendra vinay abhay anay amay advay advey shrey arunay shantanu tanmay aniruddha surya kapil mahender mahendra ramakant pravin gopal hari bharat nikunj udit ritesh sumeet chirag ekansh achin rishabh rishav mayank gaurav naman dhruv jainit adityakumar sachinkumar arjun sahil om ' ) );
		}

		if ( isset( $female[ $n ] ) ) {
			return array( 'female', 2 );
		}
		if ( isset( $male[ $n ] ) ) {
			return array( 'male', 2 );
		}
		if ( preg_match( '/(endra|endar|ender|inder|indra|anshu|ansh|deep|jeet|jit|raj|kumar|nath|pal|veer|vir|chand|kant|nand|esh|ish|ash|sh|dev|ant|it|ul|nd|v|bh|th|j|ok|ip|oop)$/', $n ) ) {
			return array( 'male', 1 );
		}
		if ( preg_match( '/(chandra|krishna|narayan|nanda|deva|raja|siddhartha|aniruddha|ashoka|rama|surya|aditya)$/', $n ) ) {
			return array( 'male', 1 );
		}
		if ( preg_match( '/(a|i|ee|ya)$/', $n ) ) {
			return array( 'female', 1 );
		}

		return array( '', 0 );
	}

	/** Gender suggested by a first name, or '' if it cannot be told. */
	public static function guess_gender( $first_name ) {
		$score = self::gender_score( $first_name );
		return $score[0];
	}

	/* --------------------------------------------------------------------- *
	 * Value normalisers
	 * --------------------------------------------------------------------- */

	/** @return string|null Y-m-d, or null if unreadable/implausible. Day comes before month (DD/MM/YYYY). */
	public static function parse_date( $value ) {
		$value = trim( (string) $value );
		if ( '' === $value ) {
			return null;
		}

		if ( preg_match( '/^\d{5}$/', $value ) && (int) $value > 10000 && (int) $value < 80000 ) { // spreadsheet serial
			$date = new DateTime( '1899-12-30', new DateTimeZone( 'UTC' ) );
			$date->modify( '+' . (int) $value . ' days' );
			return self::plausible_date( $date );
		}

		foreach ( array( 'Y-m-d', 'd/m/Y', 'd-m-Y', 'd.m.Y', 'j/n/Y', 'j-n-Y', 'j.n.Y', 'd M Y', 'j M Y', 'd-M-Y', 'j-M-Y', 'd F Y', 'j F Y', 'M j, Y', 'F j, Y', 'd/m/y', 'j/n/y' ) as $format ) {
			$date   = DateTime::createFromFormat( '!' . $format, $value, new DateTimeZone( 'UTC' ) );
			$errors = DateTime::getLastErrors();
			if ( $date && ( ! $errors || ( 0 === $errors['warning_count'] && 0 === $errors['error_count'] ) ) ) {
				return self::plausible_date( $date );
			}
		}

		return null;
	}

	private static function plausible_date( DateTime $date ) {
		$year = (int) $date->format( 'Y' );
		return ( $year >= 1900 && $date->getTimestamp() <= time() ) ? $date->format( 'Y-m-d' ) : null;
	}

	/** Match a typed value against select options (key => label): exact, then alternate spelling, then a unique prefix. */
	public static function match_option( $value, array $options, array $aliases = array() ) {
		$found = self::match_one( $value, $options, $aliases );
		if ( null === $found && false !== strpos( (string) $value, '/' ) ) { // "Aeron/Airan": either spelling will do
			foreach ( explode( '/', (string) $value ) as $part ) {
				$found = self::match_one( $part, $options, $aliases );
				if ( null !== $found ) {
					break;
				}
			}
		}
		return $found;
	}

	private static function match_one( $value, array $options, array $aliases ) {
		$n = self::norm( $value );
		if ( '' === $n ) {
			return null;
		}
		if ( isset( $aliases[ $n ] ) ) {
			return $aliases[ $n ];
		}

		foreach ( $options as $key => $label ) {
			$parts = array_merge( array( $key, $label ), preg_split( '/[()\/]/u', (string) $label ) );
			foreach ( $parts as $part ) {
				if ( self::norm( $part ) === $n ) {
					return $key;
				}
			}
		}

		$hits = array();
		foreach ( $options as $key => $label ) {
			foreach ( array( $key, $label ) as $part ) {
				if ( 0 === strpos( self::norm( $part ), $n ) && strlen( $n ) >= 3 ) {
					$hits[ $key ] = true;
				}
			}
		}

		return 1 === count( $hits ) ? (string) key( $hits ) : null;
	}

	private static function choice_aliases( $field ) {
		switch ( $field ) {
			case 'gender':
				return array( 'm' => 'male', 'man' => 'male', 'boy' => 'male', 'f' => 'female', 'woman' => 'female', 'girl' => 'female' );
			case 'current_status':
				return array(
					'housewife' => 'homemaker', 'service' => 'salaried', 'employee' => 'salaried', 'job' => 'salaried', 'employed' => 'salaried',
					'business' => 'business_owner', 'businessman' => 'business_owner', 'businessowner' => 'business_owner', 'selfemployed' => 'business_owner',
					'freelancer' => 'consultant', 'others' => 'other',
					'child' => 'not_in_school', 'kid' => 'not_in_school', 'infant' => 'not_in_school', 'toddler' => 'not_in_school', 'baby' => 'not_in_school', 'preschool' => 'not_in_school', 'notinschool' => 'not_in_school', 'notyetinschool' => 'not_in_school',
				);
			case 'native_state':
				return array( 'chattisgarh' => 'Chhattisgarh' );
			case 'uae_emirate':
				return array( 'rak' => 'Ras Al Khaimah', 'uaq' => 'Umm Al Quwain', 'auh' => 'Abu Dhabi', 'abudhabi' => 'Abu Dhabi' );
			default:
				return array();
		}
	}

	/* --------------------------------------------------------------------- *
	 * Planning (no writes)
	 * --------------------------------------------------------------------- */

	/**
	 * Work out what importing one household would do, without touching the DB.
	 *
	 * @param string  $hid
	 * @param array[] $rows Rows of the household from parse().
	 * @return array{household: string, status: string, errors: string[], warnings: string[], people: array[]}
	 *   status: new | updated | unchanged | error
	 */
	public static function plan_household( $hid, array $rows ) {
		$plan = array( 'household' => $hid, 'status' => 'unchanged', 'paid' => true, 'errors' => array(), 'warnings' => array(), 'people' => array() );

		if ( '' === $hid ) {
			$plan['errors'][] = __( 'Household ID is blank.', 'bricks-child' );
			$plan['status']   = 'error';
			$plan['people']   = array_map( static function ( $row ) {
				return array( 'line' => $row['line'], 'name' => trim( ( $row['data']['first_name'] ?? '' ) . ' ' . ( $row['data']['last_name'] ?? '' ) . ( $row['data']['full_name'] ?? '' ) ), 'relation' => '', 'action' => 'error', 'changes' => array(), 'warnings' => array() );
			}, $rows );
			return $plan;
		}

		$people = array();
		foreach ( $rows as $row ) {
			$people[] = self::prepare_person( $row, $hid );
		}

		// Exactly one primary.
		$selfs = array_keys( array_filter( $people, static function ( $p ) {
			return 'self' === $p['relation_raw'];
		} ) );
		if ( 1 !== count( $selfs ) ) {
			$plan['errors'][] = $selfs
				? __( 'More than one row in this household is marked Self (primary). Exactly one is allowed.', 'bricks-child' )
				: __( 'No row in this household has Relation = Self (the primary member).', 'bricks-child' );
		}

		$primary_gender = $selfs ? ( $people[ $selfs[0] ]['gender'] ?? '' ) : '';
		foreach ( $people as &$p ) {
			self::resolve_relation( $p, $primary_gender );
		}
		unset( $p );

		// The primary goes first.
		usort( $people, static function ( $a, $b ) {
			return ( 'self' === $b['relation'] ) <=> ( 'self' === $a['relation'] );
		} );

		// Paid unless the primary's row says Non-paid; everyone in the household follows.
		$plan['paid'] = ! $people || 'nonpaid' !== $people[0]['membership'];
		foreach ( $people as &$p ) {
			$p['paid'] = $plan['paid'];
		}
		unset( $p );

		// Repeated rows for the same person within the household are ignored.
		$seen = array();
		foreach ( $people as &$p ) {
			$sig = '' !== $p['email'] ? 'e:' . $p['email'] : 'n:' . self::norm( $p['first'] . $p['last'] );
			if ( isset( $seen[ $sig ] ) ) {
				$p['skip']       = true;
				$p['warnings'][] = __( 'Repeated row for the same person; ignored.', 'bricks-child' );
			}
			$seen[ $sig ] = true;
		}
		unset( $p );

		if ( $people && 'self' === $people[0]['relation'] && '' === $people[0]['email'] ) {
			$people[0]['errors'][] = __( 'The primary member needs a valid email address (it is their login).', 'bricks-child' );
		}

		foreach ( $people as $p ) {
			foreach ( $p['errors'] as $message ) {
				$plan['errors'][] = sprintf( 'Row %d (%s): %s', $p['line'], $p['name'], $message );
			}
		}

		if ( ! $plan['errors'] ) {
			self::match_and_diff( $people, $plan );
		}

		foreach ( $people as &$p ) {
			$p['action'] = $p['errors'] ? 'error' : ( ! empty( $p['skip'] ) ? 'skipped' : $p['action'] );
		}
		unset( $p );

		$plan['people'] = $people;
		if ( $plan['errors'] ) {
			$plan['status'] = 'error';
		} else {
			$active = array_filter( $people, static function ( $p ) {
				return empty( $p['skip'] );
			} );
			$primary = reset( $active );
			if ( $primary && 'create' === $primary['action'] ) {
				$plan['status'] = 'new';
			} elseif ( array_filter( $active, static function ( $p ) {
				return 'unchanged' !== $p['action'];
			} ) ) {
				$plan['status'] = 'updated';
			}
		}

		foreach ( $people as $p ) {
			$plan['warnings'] = array_merge( $plan['warnings'], array_map( static function ( $w ) use ( $p ) {
				return sprintf( 'Row %d (%s): %s', $p['line'], $p['name'], $w );
			}, $p['warnings'] ) );
		}

		return $plan;
	}

	/** Turn a sheet row into a cleaned person; collects row-level errors and warnings. */
	private static function prepare_person( array $row, $hid ) {
		$d = $row['data'];
		$p = array(
			'line' => $row['line'], 'hid' => $hid, 'user_id' => 0, 'match' => '', 'action' => 'unchanged', 'changes' => array(),
			'errors' => array(), 'warnings' => array(), 'meta' => array(), 'skip' => false, 'relation' => '', 'relation_raw' => '',
			'first' => '', 'last' => '', 'email' => '', 'name' => '', 'gender' => '',
		);

		$p['membership'] = self::membership_token( $d['membership'] ?? '' );
		$p['paid']       = true;
		$p['warnings']   = array_values( array_filter( array_map( 'strval', $row['notes'] ?? array() ) ) );

		$first = $d['first_name'] ?? '';
		$last  = $d['last_name'] ?? '';
		if ( ( '' === $first || '' === $last ) && ! empty( $d['full_name'] ) ) {
			$parts = explode( ' ', $d['full_name'] );
			$last  = count( $parts ) > 1 ? array_pop( $parts ) : '';
			$first = implode( ' ', $parts );
		}
		$p['first'] = sanitize_text_field( $first );
		$p['last']  = sanitize_text_field( $last );
		$p['name']  = trim( $p['first'] . ' ' . $p['last'] );
		if ( '' === $p['first'] || '' === $p['last'] ) {
			$p['errors'][] = __( 'First and last name are both needed.', 'bricks-child' );
		}

		$email = strtolower( sanitize_email( $d['email'] ?? '' ) );
		if ( '' !== ( $d['email'] ?? '' ) && ! is_email( $email ) ) {
			$p['errors'][] = sprintf( __( '"%s" is not a valid email address.', 'bricks-child' ), $d['email'] );
			$email         = '';
		}
		$p['email'] = $email;

		$p['relation_raw'] = self::relation_token( $d['relation'] ?? '' );
		if ( '' === $p['relation_raw'] && false !== stripos( (string) ( $d['relation'] ?? '' ), 'gender unknown' ) ) {
			$p['errors'][] = false !== stripos( (string) $d['relation'], 'spouse' )
				? __( 'Cannot tell Husband from Wife: the form has no gender and the first names do not settle it. Add Male/Female in a "Spouse Gender" column for this response.', 'bricks-child' )
				: __( 'Cannot tell Son from Daughter: no gender was given and the first name does not settle it. Fill the Gender column for this child.', 'bricks-child' );
		} elseif ( '' === $p['relation_raw'] ) {
			$p['errors'][] = sprintf(
				/* translators: %s: the cell */
				__( 'Relation "%s" is not one of: Self, Husband, Wife, Spouse, Son, Daughter, Father, Mother.', 'bricks-child' ),
				$d['relation'] ?? ''
			);
		}

		$gender = '';
		if ( '' !== ( $d['gender'] ?? '' ) ) {
			$gender = self::match_option( $d['gender'], Agarwal_Profile_Fields::get_options( 'gender' ), self::choice_aliases( 'gender' ) );
			if ( null === $gender ) {
				$gender = '';
				$p['warnings'][] = sprintf( __( 'Gender "%s" not recognised; ignored.', 'bricks-child' ), $d['gender'] );
			}
		}
		$p['gender'] = $gender;

		foreach ( array_keys( Agarwal_Profile_Fields::get_fields() ) as $key ) {
			if ( 'gender' === $key || 'full_name_emirates_id' === $key || ! isset( $d[ $key ] ) || '' === $d[ $key ] ) {
				continue;
			}
			$value = self::convert_profile_value( $key, $d[ $key ], $p );
			if ( null !== $value ) {
				$p['meta'][ $key ] = $value;
			}
		}

		return $p;
	}

	private static function convert_profile_value( $key, $raw, array &$p ) {
		$field = Agarwal_Profile_Fields::get_fields()[ $key ];

		switch ( $field['type'] ) {
			case Agarwal_Profile_Fields::TYPE_DATE:
				$date = self::parse_date( $raw );
				if ( null === $date ) {
					$p['warnings'][] = sprintf( __( 'Date "%1$s" in %2$s is not readable (use DD/MM/YYYY); ignored.', 'bricks-child' ), $raw, $field['label'] );
				}
				return $date;

			case Agarwal_Profile_Fields::TYPE_UAE_PHONE:
				$phone = Agarwal_OTP::normalize_uae_phone( preg_replace( '/^\s*(\+\s*)?00(?=\s*971)/', '', $raw ) );
				if ( is_wp_error( $phone ) ) {
					$p['warnings'][] = sprintf( __( '%1$s "%2$s" is not a UAE mobile number; kept as alternate contact.', 'bricks-child' ), $field['label'], $raw );
					if ( empty( $p['meta']['alternate_contact'] ) ) {
						$p['meta']['alternate_contact'] = sanitize_text_field( $raw );
					}
					return null;
				}
				return $phone;

			case Agarwal_Profile_Fields::TYPE_SELECT:
				$matched = self::match_option( $raw, Agarwal_Profile_Fields::get_options( $key ), self::choice_aliases( $key ) );
				if ( null === $matched ) {
					$p['warnings'][] = sprintf( __( '%1$s "%2$s" is not a recognised choice; ignored.', 'bricks-child' ), $field['label'], $raw );
				}
				return $matched;

			case Agarwal_Profile_Fields::TYPE_TEXTAREA:
				return sanitize_textarea_field( $raw );

			default:
				return sanitize_text_field( $raw );
		}
	}

	/** @return string self|husband|wife|spouse|son|daughter|father|mother, or '' if unrecognised. */
	private static function relation_token( $value ) {
		$n   = self::norm( $value );
		$map = array(
			'self' => 'self', 'primary' => 'self', 'primarymember' => 'self', 'head' => 'self', 'headoffamily' => 'self', 'main' => 'self', 'me' => 'self',
			'husband' => 'husband', 'wife' => 'wife', 'spouse' => 'spouse', 'partner' => 'spouse',
			'son' => 'son', 'daughter' => 'daughter', 'father' => 'father', 'mother' => 'mother',
		);
		return $map[ $n ] ?? '';
	}

	private static function resolve_relation( array &$p, $primary_gender ) {
		$token = $p['relation_raw'];
		if ( 'spouse' === $token ) {
			if ( 'male' === $p['gender'] ) {
				$token = 'husband';
			} elseif ( 'female' === $p['gender'] ) {
				$token = 'wife';
			} elseif ( 'male' === $primary_gender ) {
				$token = 'wife';
			} elseif ( 'female' === $primary_gender ) {
				$token = 'husband';
			} else {
				$p['errors'][] = __( 'Relation "Spouse" needs a Gender (or the primary\'s gender) to choose Husband or Wife.', 'bricks-child' );
				$token         = '';
			}
		}
		$p['relation'] = $token;

		$implied = Agarwal_Family::gender_for_relation( $token );
		if ( $implied ) {
			if ( '' !== $p['gender'] && 'other' !== $p['gender'] && $p['gender'] !== $implied ) {
				$p['errors'][] = sprintf( __( 'Gender "%1$s" does not match relation "%2$s".', 'bricks-child' ), $p['gender'], $token );
			}
			if ( '' === $p['gender'] ) {
				$p['gender'] = $implied;
			}
		}
		if ( '' !== $p['gender'] ) {
			$p['meta']['gender'] = $p['gender'];
		}

		// An adult relative born in the last 16 years is a mistyped year (e.g. 2026 for 1986): do not store it.
		if ( in_array( $token, array( 'self', 'husband', 'wife', 'father', 'mother' ), true ) && ! empty( $p['meta']['date_of_birth'] ) ) {
			$born = strtotime( $p['meta']['date_of_birth'] . ' 00:00:00 UTC' );
			if ( $born && $born > strtotime( '-16 years' ) ) {
				$p['warnings'][] = sprintf( __( 'Date of birth %s makes this adult under 16, which looks like a mistyped year; ignored.', 'bricks-child' ), $p['meta']['date_of_birth'] );
				unset( $p['meta']['date_of_birth'] );
			}
		}
	}

	/** Find existing accounts, validate family links, and compute the per-person changes. */
	private static function match_and_diff( array &$people, array &$plan ) {
		$claimed      = array();
		$unit         = null;
		$primary_user = null;

		foreach ( $people as $i => &$p ) {
			if ( ! empty( $p['skip'] ) ) {
				continue;
			}

			list( $user, $by ) = self::find_user( $p, $unit );
			if ( $user && isset( $claimed[ $user->ID ] ) ) {
				$p['errors'][]   = __( 'Matches the same existing account as another row in this household.', 'bricks-child' );
				$plan['errors'][] = sprintf( 'Row %d (%s): %s', $p['line'], $p['name'], end( $p['errors'] ) );
				continue;
			}
			if ( $user ) {
				$claimed[ $user->ID ] = true;
			}

			$p['user_id'] = $user ? $user->ID : 0;
			$p['match']   = $by;

			if ( 0 === $i ) {
				$primary_user = $user;
				$unit         = $user ? Agarwal_Family::get_unit_for_user( $user->ID ) : null;
				if ( $unit && (int) $unit->primary_user_id !== (int) $user->ID ) {
					$plan['errors'][] = sprintf( 'Row %d (%s): already a dependent in another family on the site.', $p['line'], $p['name'] );
					continue;
				}
			} elseif ( $user ) {
				$other = Agarwal_Family::get_unit_for_user( $user->ID );
				if ( $other && ( ! $unit || (int) $other->id !== (int) $unit->id ) ) {
					$plan['errors'][] = sprintf( 'Row %d (%s): already belongs to a different family on the site.', $p['line'], $p['name'] );
					continue;
				}
			}
		}
		unset( $p );
		if ( $plan['errors'] ) {
			return;
		}

		// Dependents inherit the household's place and gotra when their own cells are blank.
		$primary_effective = $people[0]['meta'];
		if ( $primary_user ) {
			foreach ( array( 'gotra', 'uae_emirate', 'native_city', 'native_state' ) as $key ) {
				if ( empty( $primary_effective[ $key ] ) ) {
					$current = (string) get_user_meta( $primary_user->ID, Agarwal_Profile::META_PREFIX . $key, true );
					if ( '' !== $current ) {
						$primary_effective[ $key ] = $current;
					}
				}
			}
		}

		foreach ( $people as $i => &$p ) {
			if ( ! empty( $p['skip'] ) ) {
				continue;
			}
			$user = $p['user_id'] ? get_userdata( $p['user_id'] ) : null;

			if ( $i > 0 ) {
				foreach ( array( 'gotra', 'uae_emirate', 'native_city', 'native_state' ) as $key ) {
					if ( empty( $p['meta'][ $key ] ) && ! empty( $primary_effective[ $key ] )
						&& ( ! $user || '' === (string) get_user_meta( $user->ID, Agarwal_Profile::META_PREFIX . $key, true ) ) ) {
						$p['meta'][ $key ] = $primary_effective[ $key ];
					}
				}
			}

			// Mirrors the registration form's rules for hidden fields.
			$status = $p['meta']['current_status'] ?? ( $user ? (string) get_user_meta( $user->ID, Agarwal_Profile::META_PREFIX . 'current_status', true ) : '' );
			if ( in_array( $status, Agarwal_Profile_Fields::NO_INDUSTRY_STATUSES, true ) && isset( $p['meta']['industry'] ) ) {
				unset( $p['meta']['industry'] );
			}
			if ( '' !== $status && 'salaried' !== $status && isset( $p['meta']['designation_role'] ) ) {
				unset( $p['meta']['designation_role'] );
			}

			if ( ! $user ) {
				$p['action']  = 'create';
				$p['changes'] = array( __( 'new member account', 'bricks-child' ) );
				if ( 0 === $i && ! $unit ) {
					$p['changes'][] = __( 'new family unit', 'bricks-child' );
				}
				continue;
			}

			$changes = array();
			if ( $p['first'] !== (string) $user->first_name || $p['last'] !== (string) $user->last_name ) {
				$changes[] = sprintf( 'name: %s → %s', trim( $user->first_name . ' ' . $user->last_name ), $p['name'] );
			}
			if ( '' !== $p['email'] && strtolower( $user->user_email ) !== $p['email'] ) {
				$changes[] = sprintf( 'email: %s → %s', $user->user_email ?: '(none)', $p['email'] );
			}
			foreach ( $p['meta'] as $key => $value ) {
				$current = (string) get_user_meta( $user->ID, Agarwal_Profile::META_PREFIX . $key, true );
				if ( $current !== (string) $value ) {
					$label     = Agarwal_Profile_Fields::get_fields()[ $key ]['label'];
					$changes[] = sprintf( '%s: %s → %s', $label, '' === $current ? '(blank)' : $current, $value );
				}
			}
			if ( self::needs_role_change( $user, $p['paid'] ) ) {
				$changes[] = $p['paid'] ? __( 'marked paid', 'bricks-child' ) : __( 'member role', 'bricks-child' );
			}
			if ( ! $p['paid'] && in_array( 'paid_member', $user->roles, true ) ) {
				$p['warnings'][] = __( 'Already a paid member on the site; left as paid.', 'bricks-child' );
			}
			if ( Agarwal_Member_Status::is_deactivated( $user->ID ) ) {
				$p['warnings'][] = __( 'This member is deactivated on the site; left deactivated.', 'bricks-child' );
			}
			if ( ! self::is_member_or_roleless( $user ) ) {
				$p['warnings'][] = sprintf( __( 'Has the role "%s" which is kept; not made a paid member.', 'bricks-child' ), implode( ', ', $user->roles ) );
			}

			if ( 0 === $i ) {
				if ( ! $unit ) {
					$changes[] = __( 'new family unit', 'bricks-child' );
				}
				if ( $p['paid'] && ! Agarwal_Membership::has_active( $user->ID ) ) {
					$changes[] = __( 'membership record', 'bricks-child' );
				}
				if ( ! Agarwal_Onboarding_State::is_complete( $user->ID ) ) {
					$changes[] = __( 'registration marked complete', 'bricks-child' );
				}
			} else {
				$link = null;
				if ( $unit ) {
					foreach ( Agarwal_Family::get_members( (int) $unit->id ) as $m ) {
						if ( (int) $m->user_id === (int) $user->ID ) {
							$link = $m;
						}
					}
				}
				if ( ! $link ) {
					$changes[] = sprintf( 'linked to family as %s', $p['relation'] );
				} elseif ( $link->relation !== $p['relation'] ) {
					$changes[] = sprintf( 'relation: %s → %s', $link->relation, $p['relation'] );
				}
			}

			$p['changes'] = $changes;
			$p['action']  = $changes ? 'update' : 'unchanged';
		}
		unset( $p );
	}

	/** @return array{0: WP_User|null, 1: string} */
	private static function find_user( array $p, $unit ) {
		if ( '' !== $p['email'] ) {
			$user = get_user_by( 'email', $p['email'] );
			if ( $user ) {
				return array( $user, 'email' );
			}
		}

		if ( 'self' === $p['relation'] ) {
			$found = get_users( array( 'meta_key' => self::META_HOUSEHOLD, 'meta_value' => $p['hid'], 'number' => 5 ) );
			foreach ( $found as $user ) {
				if ( Agarwal_Family::is_primary( $user->ID ) ) {
					return array( $user, 'household' );
				}
			}
		}

		$key   = self::person_key( $p );
		$found = get_users( array( 'meta_key' => self::META_KEY, 'meta_value' => $key, 'number' => 1 ) );
		if ( $found ) {
			return array( $found[0], 'earlier import' );
		}

		if ( $unit ) { // already registered on the site by the primary, matched by name
			foreach ( Agarwal_Family::get_members( (int) $unit->id ) as $m ) {
				$user = get_userdata( $m->user_id );
				if ( $user && self::norm( $user->first_name . $user->last_name ) === self::norm( $p['first'] . $p['last'] ) ) {
					return array( $user, 'name in family' );
				}
			}
		}

		if ( ! empty( $p['meta']['mobile_number'] ) ) {
			$found = get_users( array( 'meta_key' => Agarwal_Profile::META_PREFIX . 'mobile_number', 'meta_value' => $p['meta']['mobile_number'], 'number' => 5 ) );
			foreach ( $found as $user ) {
				if ( self::norm( $user->first_name ) === self::norm( $p['first'] ) ) {
					return array( $user, 'mobile' );
				}
			}
		}

		return array( null, '' );
	}

	private static function person_key( array $p ) {
		return $p['hid'] . '|' . self::norm( $p['first'] ) . '|' . self::norm( $p['last'] );
	}

	private static function is_member_or_roleless( WP_User $user ) {
		return ! $user->roles || (bool) array_intersect( $user->roles, array( 'non_paid_member', 'paid_member' ) );
	}

	private static function needs_role_change( WP_User $user, $paid = true ) {
		if ( ! self::is_member_or_roleless( $user ) ) {
			return false;
		}
		if ( $paid ) {
			return ! in_array( 'paid_member', $user->roles, true );
		}
		return ! $user->roles; // a non-paid household only fills in a missing role
	}

	/* --------------------------------------------------------------------- *
	 * Applying
	 * --------------------------------------------------------------------- */

	/**
	 * Write a planned household. Call only with a plan whose status is not "error".
	 *
	 * @return array{created: int, updated: int, errors: string[]}
	 */
	public static function apply_household( array $plan, $actor_id = 0 ) {
		$result = array( 'created' => 0, 'updated' => 0, 'errors' => array() );
		if ( 'error' === $plan['status'] ) {
			return $result;
		}

		add_filter( 'send_email_change_email', '__return_false' );
		add_filter( 'send_password_change_email', '__return_false' );

		$unit_id    = 0;
		$primary_id = 0;
		$user_ids   = array();

		foreach ( $plan['people'] as $i => $p ) {
			if ( ! empty( $p['skip'] ) ) {
				continue;
			}

			$user_id = (int) $p['user_id'];
			if ( ! $user_id ) {
				$user_id = wp_insert_user(
					array(
						'user_login'   => self::generate_username( '' !== $p['email'] ? $p['email'] : $p['first'] . '.' . $p['last'] ),
						'user_email'   => $p['email'],
						'first_name'   => $p['first'],
						'last_name'    => $p['last'],
						'display_name' => $p['name'],
						'user_pass'    => wp_generate_password( 24 ),
						'role'         => $p['paid'] ? 'paid_member' : 'non_paid_member',
					)
				);
				if ( is_wp_error( $user_id ) ) {
					$result['errors'][] = sprintf( 'Row %d (%s): %s', $p['line'], $p['name'], $user_id->get_error_message() );
					break; // do not link a household around a missing person
				}
				++$result['created'];
			} elseif ( 'update' === $p['action'] ) {
				$args = array( 'ID' => $user_id, 'first_name' => $p['first'], 'last_name' => $p['last'], 'display_name' => $p['name'] );
				if ( '' !== $p['email'] ) {
					$args['user_email'] = $p['email'];
				}
				$updated = wp_update_user( $args );
				if ( is_wp_error( $updated ) ) {
					$result['errors'][] = sprintf( 'Row %d (%s): %s', $p['line'], $p['name'], $updated->get_error_message() );
					break;
				}
				++$result['updated'];
			}

			foreach ( $p['meta'] as $key => $value ) {
				update_user_meta( $user_id, Agarwal_Profile::META_PREFIX . $key, $value );
			}
			update_user_meta( $user_id, self::META_HOUSEHOLD, $p['hid'] );
			update_user_meta( $user_id, self::META_KEY, self::person_key( $p ) );

			$user = get_userdata( $user_id );
			if ( self::needs_role_change( $user, $p['paid'] ) ) {
				$user->set_role( $p['paid'] ? 'paid_member' : 'non_paid_member' );
			}

			if ( 0 === $i ) {
				$primary_id = $user_id;
				$unit       = Agarwal_Family::get_unit_for_user( $user_id );
				$unit_id    = $unit ? (int) $unit->id : 0;
				if ( ! $unit_id ) {
					$unit_id = Agarwal_Family::create_unit( $user_id );
					if ( is_wp_error( $unit_id ) ) {
						$result['errors'][] = $unit_id->get_error_message();
						break;
					}
				}
			} else {
				self::link_dependent( $unit_id, $user_id, $p['relation'], $result );
			}

			$user_ids[ $user_id ] = true;

			if ( 'create' === $p['action'] || 'update' === $p['action'] ) {
				agarwal_log_activity(
					'admin-members',
					'create' === $p['action'] ? 'member_imported' : 'member_import_updated',
					array(
						'actor_user_id' => (int) $actor_id,
						'object_type'   => 'user',
						'object_id'     => $user_id,
						'description'   => sprintf( 'Import: %s (household %s) %s.', $p['name'], $p['hid'], 'create' === $p['action'] ? 'created' : 'updated: ' . implode( '; ', $p['changes'] ) ),
					)
				);
			}
		}

		if ( $primary_id && ! $result['errors'] ) {
			// Family plan even for a lone member: 'individual_annual' blocks adding
			// family members later, and imported members should be able to.
			if ( $plan['paid'] ) {
				Agarwal_Paid_Upgrade::ensure_membership_row( $primary_id, 'family_annual' );
			}
			Agarwal_Onboarding_State::advance_to( $primary_id, Agarwal_Onboarding_State::STEP_COMPLETE );
		}

		remove_filter( 'send_email_change_email', '__return_false' );
		remove_filter( 'send_password_change_email', '__return_false' );

		return $result;
	}

	private static function link_dependent( $unit_id, $user_id, $relation, array &$result ) {
		global $wpdb;

		$current = null;
		foreach ( Agarwal_Family::get_members( (int) $unit_id ) as $m ) {
			if ( (int) $m->user_id === (int) $user_id ) {
				$current = $m;
			}
		}

		if ( ! $current ) {
			$linked = Agarwal_Family::add_member( $unit_id, $user_id, $relation );
			if ( is_wp_error( $linked ) ) {
				$result['errors'][] = $linked->get_error_message();
			}
		} elseif ( $current->relation !== $relation && Agarwal_Family::RELATION_SELF !== $current->relation ) {
			$wpdb->update( Agarwal_Family::table_members(), array( 'relation' => $relation ), array( 'id' => (int) $current->id ), array( '%s' ), array( '%d' ) );
		}
	}

	private static function generate_username( $seed ) {
		$base     = sanitize_user( strtolower( str_replace( ' ', '', current( explode( '@', $seed ) ) ) ), true );
		$base     = '' !== $base ? $base : 'member';
		$username = $base;
		$suffix   = 1;

		while ( username_exists( $username ) ) {
			$username = $base . $suffix;
			++$suffix;
		}

		return $username;
	}

	/* --------------------------------------------------------------------- *
	 * Preview + batched run
	 * --------------------------------------------------------------------- */

	/** Dry run over the whole file. @return array{plans: array[], counts: array} */
	public static function preview( array $parsed ) {
		$plans  = array();
		$counts = array( 'households' => 0, 'new' => 0, 'updated' => 0, 'unchanged' => 0, 'error' => 0, 'people' => 0, 'paid' => 0, 'nonpaid' => 0 );

		$groups     = self::group_by_household( $parsed['rows'] );
		$collisions = self::email_collisions( $groups );
		foreach ( $groups as $hid => $rows ) {
			$plan = self::with_collisions( self::plan_household( (string) $hid, $rows ), $collisions );

			++$counts['households'];
			++$counts[ $plan['paid'] ? 'paid' : 'nonpaid' ];
			++$counts[ $plan['status'] ];
			$counts['people'] += count( $plan['people'] );
			$plans[] = $plan;
		}

		return array( 'plans' => $plans, 'counts' => $counts );
	}

	public static function create_job( $csv_text, $actor_id ) {
		$token = wp_generate_password( 20, false, false );
		set_transient( self::JOB_PREFIX . $token, array( 'csv' => $csv_text, 'actor' => (int) $actor_id, 'cursor' => 0, 'done' => false, 'results' => array(), 'totals' => array( 'created' => 0, 'updated' => 0, 'households' => 0, 'skipped' => 0, 'failed' => 0 ) ), self::JOB_TTL );
		return $token;
	}

	public static function get_job( $token ) {
		$job = get_transient( self::JOB_PREFIX . $token );
		return is_array( $job ) ? $job : null;
	}

	public static function delete_job( $token ) {
		delete_transient( self::JOB_PREFIX . $token );
	}

	/**
	 * Process households until the time budget is spent. Re-planned right before
	 * writing, so the result reflects the site as it is now. Households that did
	 * not error and have nothing to change are not written.
	 *
	 * @return array|null The updated job.
	 */
	public static function run_batch( $token, $budget_seconds = 20 ) {
		$job = self::get_job( $token );
		if ( ! $job || $job['done'] ) {
			return $job;
		}

		@set_time_limit( 120 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

		$parsed     = self::parse( $job['csv'] );
		$groups     = self::group_by_household( $parsed['rows'] );
		$hids       = array_keys( $groups );
		$started    = microtime( true );
		$collisions = self::email_collisions( $groups );

		while ( $job['cursor'] < count( $hids ) && ( microtime( true ) - $started ) < $budget_seconds ) {
			$hid  = (string) $hids[ $job['cursor'] ];
			$plan = self::plan_household( $hid, $groups[ $hid ] );

			$plan = self::with_collisions( $plan, $collisions );

			$line = array( 'household' => $hid, 'status' => $plan['status'], 'created' => 0, 'updated' => 0, 'messages' => array_merge( $plan['errors'], $plan['warnings'] ) );

			if ( 'error' === $plan['status'] ) {
				++$job['totals']['failed'];
			} elseif ( 'unchanged' === $plan['status'] ) {
				++$job['totals']['skipped'];
			} else {
				$applied = self::apply_household( $plan, $job['actor'] );
				$line['created'] = $applied['created'];
				$line['updated'] = $applied['updated'];
				if ( $applied['errors'] ) {
					$line['status']   = 'error';
					$line['messages'] = array_merge( $line['messages'], $applied['errors'] );
					++$job['totals']['failed'];
				} else {
					$job['totals']['created'] += $applied['created'];
					$job['totals']['updated'] += $applied['updated'];
				}
			}

			++$job['totals']['households'];
			if ( 'unchanged' !== $line['status'] || $line['messages'] ) {
				$job['results'][] = $line;
			}
			++$job['cursor'];
		}

		$job['done'] = $job['cursor'] >= count( $hids );
		$job['total_households'] = count( $hids );

		if ( $job['done'] ) {
			agarwal_log_activity(
				'admin-members',
				'import_completed',
				array(
					'actor_user_id' => (int) $job['actor'],
					'description'   => sprintf( 'Member import finished: %d household(s); %d account(s) created, %d updated, %d unchanged, %d skipped with problems.', $job['totals']['households'], $job['totals']['created'], $job['totals']['updated'], $job['totals']['skipped'], $job['totals']['failed'] ),
				)
			);
		}

		set_transient( self::JOB_PREFIX . $token, $job, self::JOB_TTL );

		return $job;
	}

	/**
	 * The same email in two households would claim one account twice, merging
	 * two families. Maps household id => messages for every household that
	 * reuses an email first seen in another.
	 */
	private static function email_collisions( array $groups ) {
		$first = array();
		$found = array();
		foreach ( $groups as $hid => $rows ) {
			foreach ( $rows as $row ) {
				$email = strtolower( sanitize_email( $row['data']['email'] ?? '' ) );
				if ( '' === $email ) {
					continue;
				}
				if ( isset( $first[ $email ] ) && (string) $first[ $email ] !== (string) $hid ) {
					$found[ (string) $hid ][] = sprintf( 'Row %d: email %s is also used in household %s.', $row['line'], $email, $first[ $email ] );
				} else {
					$first[ $email ] = (string) $hid;
				}
			}
		}
		return $found;
	}

	private static function with_collisions( array $plan, array $collisions ) {
		if ( ! empty( $collisions[ $plan['household'] ] ) ) {
			$plan['errors'] = array_merge( $plan['errors'], $collisions[ $plan['household'] ] );
			$plan['status'] = 'error';
		}
		return $plan;
	}

	/* --------------------------------------------------------------------- *
	 * Template
	 * --------------------------------------------------------------------- */

	public static function template_csv() {
		$labels = array();
		foreach ( self::columns() as $target => $def ) {
			if ( '' !== $def[0] ) {
				$labels[ $target ] = $def[0];
			}
		}
		$blank = array_fill_keys( array_keys( $labels ), '' );
		$rows  = array(
			array( 'household_id' => '1', 'relation' => 'Self', 'first_name' => 'Rajesh', 'last_name' => 'Agarwal', 'email' => 'rajesh@example.com', 'mobile_number' => '0501234567', 'gender' => 'Male', 'date_of_birth' => '15/03/1978', 'uae_emirate' => 'Dubai', 'native_city' => 'Jaipur', 'native_state' => 'Rajasthan', 'gotra' => 'Garg', 'current_status' => 'Business Owner', 'industry' => 'Trading & Import/Export', 'company_name' => 'Agarwal Traders' ),
			array( 'household_id' => '1', 'relation' => 'Wife', 'first_name' => 'Sunita', 'last_name' => 'Agarwal', 'email' => 'sunita@example.com', 'mobile_number' => '0507654321', 'date_of_birth' => '02/09/1981', 'current_status' => 'Homemaker', 'industry' => 'Other' ),
			array( 'household_id' => '1', 'relation' => 'Son', 'first_name' => 'Aryan', 'last_name' => 'Agarwal', 'date_of_birth' => '21/06/2009', 'current_status' => 'Student' ),
		);

		$stream = fopen( 'php://temp', 'r+' );
		fputcsv( $stream, array_values( $labels ), ',', '"', '' );
		foreach ( $rows as $row ) {
			fputcsv( $stream, array_values( array_merge( $blank, $row ) ), ',', '"', '' );
		}
		rewind( $stream );
		$csv = stream_get_contents( $stream );
		fclose( $stream );

		return "\xEF\xBB\xBF" . $csv;
	}
}
