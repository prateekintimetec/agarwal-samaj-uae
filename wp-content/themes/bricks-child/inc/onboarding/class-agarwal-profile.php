<?php
/**
 * Onboarding: registrar's own "Your Information" save/read, validated
 * against Agarwal_Profile_Fields. Stored as user meta (`_agarwal_profile_{key}`).
 * HTTP-agnostic.
 *
 * Deliberately does NOT advance the onboarding step itself — saving this
 * step's fields (including the mobile number) only gets you a validated,
 * stored mobile_number; the shortcode handler is responsible for then
 * triggering Agarwal_OTP::send() with it, and only a successful OTP
 * *verify* advances past this step. See class-agarwal-onboarding-shortcodes.php.
 */

defined( 'ABSPATH' ) || exit;

class Agarwal_Profile {

	const META_PREFIX = '_agarwal_profile_';

	/**
	 * Validate and save a full "Your Information" submission.
	 *
	 * @param array $posted Raw (unsanitized) field key => value.
	 * @return true|WP_Error WP_Error( 'validation_failed', ..., $field_errors ) on failure.
	 */
	public static function save( $user_id, array $posted ) {
		$fields = Agarwal_Profile_Fields::get_fields();
		$clean  = array();
		$clear  = array();
		$errors = array();

		foreach ( $fields as $key => $field ) {
			// Sourced from the WP account (e.g. the registrant's name) — never
			// meta-backed, so there's nothing here to validate or store; any
			// submitted value (tampered or not) is ignored outright.
			if ( ! empty( $field['account_sourced'] ) ) {
				continue;
			}

			// Fields collected upstream (e.g. Gotra, captured at membership-
			// request time) are shown read-only on this step once stored —
			// ignore any submitted value and never require/overwrite them.
			// If nothing is stored yet, fall through and treat them normally.
			if ( ! empty( $field['readonly_if_set'] )
				&& '' !== (string) get_user_meta( $user_id, self::META_PREFIX . $key, true ) ) {
				continue;
			}

			// Conditional fields (e.g. Designation only for a Salaried Professional):
			// judged against the status being submitted now, falling back to what's saved.
			$ctx = $clean + self::get( $user_id );

			// Hidden by its rule: never stored, and any earlier value is cleared.
			if ( ! Agarwal_Profile_Fields::is_visible( $key, $ctx ) ) {
				$clear[] = $key;
				continue;
			}

			$raw   = isset( $posted[ $key ] ) ? wp_unslash( $posted[ $key ] ) : '';
			$value = self::sanitize_value( $field['type'], $raw );

			if ( is_wp_error( $value ) ) {
				$errors[ $key ] = $value->get_error_message();
				continue;
			}

			if ( Agarwal_Profile_Fields::is_required( $key, $ctx ) && '' === $value ) {
				$errors[ $key ] = sprintf( __( '%s is required.', 'bricks-child' ), $field['label'] );
				continue;
			}

			if ( self::TYPE_SELECT_INVALID === self::validate_select( $field, $value ) ) {
				$errors[ $key ] = sprintf( __( '%s is not a valid choice.', 'bricks-child' ), $field['label'] );
				continue;
			}

			if ( 'current_status' === $key && '' !== $value
				&& ! isset( Agarwal_Profile_Fields::own_status_options( (string) get_user_meta( $user_id, self::META_PREFIX . 'current_status', true ) )[ $value ] ) ) {
				$errors[ $key ] = sprintf( __( '%s is not a valid choice.', 'bricks-child' ), $field['label'] );
				continue;
			}

			$clean[ $key ] = $value;
		}

		if ( $errors ) {
			return new WP_Error( 'validation_failed', __( 'Please correct the highlighted fields.', 'bricks-child' ), $errors );
		}

		foreach ( $clean as $key => $value ) {
			update_user_meta( $user_id, self::META_PREFIX . $key, $value );
		}
		foreach ( $clear as $key ) {
			delete_user_meta( $user_id, self::META_PREFIX . $key );
		}

		agarwal_log_activity(
			'onboarding',
			'info_saved',
			array(
				'actor_user_id' => $user_id,
				'object_type'   => 'user',
				'object_id'     => $user_id,
				'description'   => 'Registrar information saved',
			)
		);

		return true;
	}

	/**
	 * @return array<string,string> Field key => stored value (missing fields omitted).
	 */
	public static function get( $user_id ) {
		$values = array();
		foreach ( Agarwal_Profile_Fields::get_keys() as $key ) {
			$value = get_user_meta( $user_id, self::META_PREFIX . $key, true );
			if ( '' !== $value ) {
				$values[ $key ] = $value;
			}
		}
		return $values;
	}

	/**
	 * The registrant's name as it actually exists on their WP account — the
	 * ONE source every display surface (onboarding, dashboard, directory)
	 * must use, never a separately re-typed value. Falls back to
	 * display_name for the rare case first/last name aren't both set.
	 *
	 * @return string
	 */
	public static function account_full_name( $user_id ) {
		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return '';
		}

		$name = trim( $user->first_name . ' ' . $user->last_name );
		return '' !== $name ? $name : $user->display_name;
	}

	public static function is_complete( $user_id ) {
		$values = self::get( $user_id );
		foreach ( Agarwal_Profile_Fields::get_fields() as $key => $field ) {
			if ( Agarwal_Profile_Fields::is_required( $key, $values ) && empty( $values[ $key ] ) ) {
				return false;
			}
		}
		return true;
	}

	const TYPE_SELECT_INVALID = 'invalid';
	const TYPE_SELECT_VALID   = 'valid';

	private static function validate_select( array $field, $value ) {
		if ( Agarwal_Profile_Fields::TYPE_SELECT !== $field['type'] || '' === $value ) {
			return self::TYPE_SELECT_VALID;
		}

		$options = isset( $field['options'] ) ? $field['options'] : array();
		if ( empty( $options ) && ! empty( $field['options_callback'] ) ) {
			// Dynamic option sets (e.g. India states) are validated by key existing
			// among the callback's current values rather than a hardcoded list.
			$values = is_callable( $field['options_callback'] ) ? call_user_func( $field['options_callback'] ) : array();
			return in_array( $value, $values, true ) ? self::TYPE_SELECT_VALID : self::TYPE_SELECT_INVALID;
		}

		return array_key_exists( $value, $options ) ? self::TYPE_SELECT_VALID : self::TYPE_SELECT_INVALID;
	}

	/**
	 * @return string|WP_Error Sanitized/normalized value, or a validation WP_Error.
	 */
	private static function sanitize_value( $type, $raw ) {
		switch ( $type ) {
			case Agarwal_Profile_Fields::TYPE_TEXTAREA:
				return sanitize_textarea_field( $raw );
			case Agarwal_Profile_Fields::TYPE_DATE:
				return preg_match( '/^\d{4}-\d{2}-\d{2}$/', $raw ) ? $raw : '';
			case Agarwal_Profile_Fields::TYPE_UAE_PHONE:
				if ( '' === trim( (string) $raw ) ) {
					return '';
				}
				return Agarwal_OTP::normalize_uae_phone( $raw );
			case Agarwal_Profile_Fields::TYPE_SELECT:
			case Agarwal_Profile_Fields::TYPE_TEXT:
			default:
				return sanitize_text_field( $raw );
		}
	}
}
