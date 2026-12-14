<?php
/**
 * Onboarding: registrar's own profile field registry ("Your Information",
 * onboarding step 1).
 *
 * Sourced directly from the site's live Google Form intake (fields 1-13:
 * Email, Full Name, DOB, Mobile Number, Emirates of Residence, Native
 * City/State, Gotra, Current Status, Designation/Role, Company/Business
 * Name, LinkedIn) rather than invented — see session-logs/onboarding-payment.md
 * for the full field-by-field mapping. The 18-gotra list matches the
 * homepage's published "Our 18 Gotras" spellings (same set as the Google
 * Form, which uses slash-alternates for a few — homepage already picked
 * one canonical spelling per gotra).
 *
 * A handful of fields beyond what the Google Form asks (blood group,
 * emergency contact, visa status, etc.) are kept from this module's
 * original design as optional/supplementary — not required, since the
 * live form doesn't ask for them.
 *
 * Single source of truth — used by both the front-end form renderer/
 * validator (Agarwal_Profile) and, later, any admin/dashboard view.
 * Values are stored as user meta (see Agarwal_Profile), not via Meta Box
 * — see this module's session log for why (installed Meta Box free core
 * has no user-object storage, no group/repeater field type, and no
 * front-end submission capability).
 */

defined( 'ABSPATH' ) || exit;

class Agarwal_Profile_Fields {

	/**
	 * Statuses with no industry to give (no Industry field, nothing stored): a
	 * student, a homemaker, a child not yet in school.
	 */
	const NO_INDUSTRY_STATUSES = array( 'student', 'homemaker', 'not_in_school' );

	/** Statuses that only make sense for a young child (a Son or Daughter row), never offered to an adult. */
	const CHILD_ONLY_STATUSES = array( 'not_in_school' );

	const TYPE_TEXT      = 'text';
	const TYPE_TEXTAREA  = 'textarea';
	const TYPE_DATE      = 'date';
	const TYPE_SELECT    = 'select';
	const TYPE_UAE_PHONE = 'uae_phone';

	/**
	 * The 18 Agarwal gotras, in the homepage's published order/spelling.
	 * Canonical list now lives in Foundation's shared dataset
	 * (agarwal_get_gotras()) so Module B's request form can consume the same
	 * source; kept as a thin pass-through (with an inline fallback) for
	 * existing callers.
	 *
	 * @return string[]
	 */
	public static function get_gotras() {
		if ( function_exists( 'agarwal_get_gotras' ) ) {
			return agarwal_get_gotras();
		}

		return array(
			'Garg', 'Goyal (Goel)', 'Jindal', 'Bansal', 'Mittal', 'Mangal',
			'Airan (Aeran)', 'Madhukul', 'Kuchhal (Kuchchal)', 'Tingal',
			'Bindal', 'Tayal', 'Singhal', 'Nagal', 'Bhandal', 'Dharan',
			'Kansal', 'Goyan',
		);
	}

	/**
	 * Common industries for the "Industry" dropdown on the Your Information step.
	 *
	 * @return string[]
	 */
	public static function get_industries() {
		return array(
			__( 'Accounting & Finance', 'bricks-child' ),
			__( 'Advertising & Marketing', 'bricks-child' ),
			__( 'Agriculture', 'bricks-child' ),
			__( 'Architecture & Construction', 'bricks-child' ),
			__( 'Automotive', 'bricks-child' ),
			__( 'Aviation & Aerospace', 'bricks-child' ),
			__( 'Banking', 'bricks-child' ),
			__( 'Chemicals & Petrochemicals', 'bricks-child' ),
			__( 'Consulting', 'bricks-child' ),
			__( 'Consumer Goods & FMCG', 'bricks-child' ),
			__( 'Education & Training', 'bricks-child' ),
			__( 'Energy, Oil & Gas', 'bricks-child' ),
			__( 'Engineering', 'bricks-child' ),
			__( 'Entertainment & Media', 'bricks-child' ),
			__( 'Food & Beverage', 'bricks-child' ),
			__( 'Government & Public Sector', 'bricks-child' ),
			__( 'Healthcare & Pharmaceuticals', 'bricks-child' ),
			__( 'Hospitality & Tourism', 'bricks-child' ),
			__( 'Human Resources & Recruitment', 'bricks-child' ),
			__( 'Information Technology & Software', 'bricks-child' ),
			__( 'Insurance', 'bricks-child' ),
			__( 'Jewellery, Gold & Diamonds', 'bricks-child' ),
			__( 'Legal Services', 'bricks-child' ),
			__( 'Logistics & Supply Chain', 'bricks-child' ),
			__( 'Manufacturing', 'bricks-child' ),
			__( 'Metals, Steel & Mining', 'bricks-child' ),
			__( 'Non-profit & Social Services', 'bricks-child' ),
			__( 'Real Estate', 'bricks-child' ),
			__( 'Retail & Wholesale', 'bricks-child' ),
			__( 'Telecommunications', 'bricks-child' ),
			__( 'Textiles & Garments', 'bricks-child' ),
			__( 'Trading & Import/Export', 'bricks-child' ),
		);
	}

	/**
	 * The Industry dropdown options (stored value => label): "Other" first, so
	 * people with no industry (retired, between jobs…) find it at
	 * once, then the common industries alphabetically. The stored value for the
	 * first option stays the plain word "Other".
	 *
	 * @return array<string,string>
	 */
	public static function get_industry_options() {
		$list = self::get_industries();
		return array( 'Other' => __( 'Other (e.g. retired, between jobs)', 'bricks-child' ) ) + array_combine( $list, $list );
	}

	/**
	 * @return array<string,array> Field key => definition.
	 */
	public static function get_fields() {
		static $fields = null;

		if ( null !== $fields ) {
			return $fields;
		}

		$blood_groups = array( 'A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-' );
		$gotras       = self::get_gotras();
		$industry_opts = self::get_industry_options();

		$fields = array(
			// -- Matches the live Google Form intake (required, in its order) --
			// Sourced from the WP account's own first_name/last_name (set by
			// Module B's approve()), never from meta — see Agarwal_Profile::
			// account_full_name(). Never editable here and never legitimately
			// missing, so it's excluded from required-field checks entirely;
			// 'account_sourced' is the marker every consumer (save/get/
			// is_complete, the onboarding renderer, the dashboard) checks
			// instead of treating this like a normal meta-backed field.
			'full_name_emirates_id' => array( 'label' => __( 'Full Name', 'bricks-child' ), 'type' => self::TYPE_TEXT, 'required' => false, 'account_sourced' => true ),
			'mobile_number'         => array( 'label' => __( 'Mobile Number', 'bricks-child' ), 'type' => self::TYPE_UAE_PHONE, 'required' => true ),
			'gender'                => array( 'label' => __( 'Gender', 'bricks-child' ), 'type' => self::TYPE_SELECT, 'required' => true, 'options' => array( 'male' => __( 'Male', 'bricks-child' ), 'female' => __( 'Female', 'bricks-child' ), 'other' => __( 'Other', 'bricks-child' ) ) ),
			'date_of_birth'         => array( 'label' => __( 'Date of Birth', 'bricks-child' ), 'type' => self::TYPE_DATE, 'required' => true ),
			'uae_emirate'           => array( 'label' => __( 'Emirate of Residence', 'bricks-child' ), 'type' => self::TYPE_SELECT, 'required' => true, 'options_callback' => 'agarwal_get_uae_emirates' ),
			'native_city'           => array( 'label' => __( 'Native City (or Town) in India', 'bricks-child' ), 'type' => self::TYPE_TEXT, 'required' => true ),
			'native_state'          => array( 'label' => __( 'Native State/UT in India', 'bricks-child' ), 'type' => self::TYPE_SELECT, 'required' => true, 'options_callback' => 'agarwal_get_india_states' ),
			// Collected at membership-request time now (Module B), then carried
			// forward into `_agarwal_profile_gotra` on approval — so it's shown
			// read-only here rather than re-asked. Still validated/asked if a
			// user somehow reaches onboarding with no stored gotra (e.g. an
			// account created outside the request flow). See Agarwal_Profile.
			'gotra'                 => array( 'label' => __( 'Gotra', 'bricks-child' ), 'type' => self::TYPE_SELECT, 'required' => true, 'readonly_if_set' => true, 'options' => array_combine( $gotras, $gotras ) ),
			'current_status'        => array( 'label' => __( 'Current Status', 'bricks-child' ), 'type' => self::TYPE_SELECT, 'required' => true, 'options' => array(
				'business_owner' => __( 'Business Owner', 'bricks-child' ),
				'salaried'       => __( 'Salaried Professional', 'bricks-child' ),
				'consultant'     => __( 'Consultant/Freelancer', 'bricks-child' ),
				'homemaker'      => __( 'Homemaker', 'bricks-child' ),
				'student'        => __( 'Student', 'bricks-child' ),
				'not_in_school'  => __( 'Not yet in school', 'bricks-child' ),
				'retired'        => __( 'Retired', 'bricks-child' ),
				'other'          => __( 'Others', 'bricks-child' ),
			) ),
			'industry'              => array( 'label' => __( 'Industry', 'bricks-child' ), 'type' => self::TYPE_SELECT, 'required' => true, 'hide_if' => array( 'current_status' => self::NO_INDUSTRY_STATUSES ), 'highlight_option' => 'Other', 'options' => $industry_opts ),
			'designation_role'      => array( 'label' => __( 'Designation/Role', 'bricks-child' ), 'type' => self::TYPE_TEXT, 'required' => false, 'show_if' => array( 'current_status' => array( 'salaried' ) ), 'required_if' => array( 'current_status' => array( 'salaried' ) ) ),
			'company_name'          => array( 'label' => __( 'Company/Business Name', 'bricks-child' ), 'type' => self::TYPE_TEXT, 'required' => true ),
			'linkedin_url'          => array( 'label' => __( 'LinkedIn Profile Link', 'bricks-child' ), 'type' => self::TYPE_TEXT, 'required' => false ),

			// -- Supplementary fields (not on the Google Form — kept optional) --
			'blood_group'              => array( 'label' => __( 'Blood Group', 'bricks-child' ), 'type' => self::TYPE_SELECT, 'required' => false, 'options' => array_combine( $blood_groups, $blood_groups ) ),
			'marital_status'           => array( 'label' => __( 'Marital Status', 'bricks-child' ), 'type' => self::TYPE_SELECT, 'required' => false, 'options' => array( 'single' => __( 'Single', 'bricks-child' ), 'married' => __( 'Married', 'bricks-child' ), 'other' => __( 'Other', 'bricks-child' ) ) ),
			'uae_address'              => array( 'label' => __( 'UAE Residential Address', 'bricks-child' ), 'type' => self::TYPE_TEXTAREA, 'required' => false ),
			'uae_visa_status'          => array( 'label' => __( 'UAE Visa Status', 'bricks-child' ), 'type' => self::TYPE_SELECT, 'required' => false, 'options' => array( 'employment' => __( 'Employment', 'bricks-child' ), 'investor' => __( 'Investor', 'bricks-child' ), 'dependent' => __( 'Dependent', 'bricks-child' ), 'golden_visa' => __( 'Golden Visa', 'bricks-child' ), 'other' => __( 'Other', 'bricks-child' ) ) ),
			'alternate_contact'        => array( 'label' => __( 'Alternate Contact Number', 'bricks-child' ), 'type' => self::TYPE_TEXT, 'required' => false ),
			'emergency_contact_name'   => array( 'label' => __( 'Emergency Contact Name', 'bricks-child' ), 'type' => self::TYPE_TEXT, 'required' => false ),
			'emergency_contact_number' => array( 'label' => __( 'Emergency Contact Number', 'bricks-child' ), 'type' => self::TYPE_TEXT, 'required' => false ),
			'hobbies'                  => array( 'label' => __( 'Hobbies / Interests', 'bricks-child' ), 'type' => self::TYPE_TEXTAREA, 'required' => false ),
		);

		return $fields;
	}

	/**
	 * @return array<string,string> Resolved options for a select field (static or via callback).
	 */
	public static function get_options( $key ) {
		$fields = self::get_fields();
		if ( empty( $fields[ $key ] ) ) {
			return array();
		}

		$field = $fields[ $key ];

		if ( ! empty( $field['options_callback'] ) && is_callable( $field['options_callback'] ) ) {
			$values = call_user_func( $field['options_callback'] );
			return array_combine( $values, $values );
		}

		return $field['options'] ?? array();
	}

	/**
	 * Current Status choices when a member fills in their OWN details. "Not yet in
	 * school" is for a young child, so an adult is never offered it; a child who
	 * already has it set keeps it (so saving their own details still works).
	 *
	 * @param string $current The member's currently stored status ('' if none).
	 * @return array<string,string>
	 */
	public static function own_status_options( $current = '' ) {
		$options = self::get_options( 'current_status' );
		foreach ( self::CHILD_ONLY_STATUSES as $slug ) {
			if ( (string) $current !== $slug ) {
				unset( $options[ $slug ] );
			}
		}
		return $options;
	}

	/**
	 * Whether a conditional rule (field key => allowed values) is satisfied by $values.
	 *
	 * @param array|null $rule   e.g. array( 'current_status' => array( 'salaried' ) ). Null/empty = no rule.
	 * @param array      $values Field key => current value.
	 */
	public static function rule_met( $rule, array $values ) {
		if ( empty( $rule ) || ! is_array( $rule ) ) {
			return false;
		}
		foreach ( $rule as $dep_key => $allowed ) {
			if ( ! in_array( (string) ( $values[ $dep_key ] ?? '' ), (array) $allowed, true ) ) {
				return false;
			}
		}
		return true;
	}

	/** Whether the field is shown at all, given the current values (`hide_if` met = hidden; no `show_if` = shown). */
	public static function is_visible( $key, array $values ) {
		$fields = self::get_fields();
		if ( ! empty( $fields[ $key ]['hide_if'] ) && self::rule_met( $fields[ $key ]['hide_if'], $values ) ) {
			return false;
		}
		if ( empty( $fields[ $key ]['show_if'] ) ) {
			return true;
		}
		return self::rule_met( $fields[ $key ]['show_if'], $values );
	}

	/** Whether the field is currently required: always-required, or its `required_if` rule is met. Hidden fields are never required. */
	public static function is_required( $key, array $values ) {
		$fields = self::get_fields();
		if ( empty( $fields[ $key ] ) || ! self::is_visible( $key, $values ) ) {
			return false;
		}
		$field = $fields[ $key ];
		return ! empty( $field['required'] ) || self::rule_met( $field['required_if'] ?? null, $values );
	}

	public static function get_keys() {
		return array_keys( self::get_fields() );
	}
}
