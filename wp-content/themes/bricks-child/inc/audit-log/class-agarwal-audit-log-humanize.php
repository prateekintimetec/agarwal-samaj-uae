<?php
/**
 * Admin Activity Log (Module 7) — turn the machine slugs stored in
 * wp_agarwal_audit_log into plain language for the viewer.
 *
 * DISPLAY ONLY. Nothing here is written back to the database — the log keeps
 * its slugs (`membership-requests`, `otp_verified`, …); this class maps them
 * to readable text for the screen and the per-row details list, with a
 * title-case fallback for anything not explicitly mapped so a new slug from a
 * future module still reads acceptably without a code change.
 */

defined( 'ABSPATH' ) || exit;

class Agarwal_Audit_Log_Humanize {

	/** Module slug => friendly "Area" name. */
	private static function module_map() {
		return array(
			'membership-requests' => __( 'Membership Requests', 'bricks-child' ),
			'onboarding'          => __( 'Onboarding', 'bricks-child' ),
			'payments'            => __( 'Payments', 'bricks-child' ),
			'admin-members'       => __( 'Member Management', 'bricks-child' ),
			'reports'             => __( 'Reports', 'bricks-child' ),
			'audit-log'           => __( 'Activity Log', 'bricks-child' ),
			'directory'           => __( 'Directory', 'bricks-child' ),
			'auth'                => __( 'Authentication', 'bricks-child' ),
			'content'             => __( 'Content', 'bricks-child' ),
			'users'               => __( 'Users & Accounts', 'bricks-child' ),
			'site-admin'          => __( 'Site Administration', 'bricks-child' ),
			'email'               => __( 'Email', 'bricks-child' ),
			'media'               => __( 'Media', 'bricks-child' ),
		);
	}

	/** Action slug => friendly "Activity" name (only the ones a plain title-case would get wrong). */
	private static function action_map() {
		return array(
			'submitted'                     => __( 'Request submitted', 'bricks-child' ),
			'approved'                      => __( 'Request approved', 'bricks-child' ),
			'rejected'                      => __( 'Request rejected', 'bricks-child' ),
			'info_saved'                    => __( 'Details saved', 'bricks-child' ),
			'otp_sent'                      => __( 'OTP sent', 'bricks-child' ),
			'otp_verified'                  => __( 'OTP verified', 'bricks-child' ),
			'family_member_linked'          => __( 'Family member linked', 'bricks-child' ),
			'family_registration_completed' => __( 'Family registration completed', 'bricks-child' ),
			'checkout_started'              => __( 'Checkout started', 'bricks-child' ),
			'mock_checkout_completed'       => __( 'Test checkout completed', 'bricks-child' ),
			'membership_activated'          => __( 'Membership activated', 'bricks-child' ),
			'payment_recorded'              => __( 'Payment recorded', 'bricks-child' ),
			'payment_failed'                => __( 'Payment failed', 'bricks-child' ),
			'membership_updated'            => __( 'Membership updated', 'bricks-child' ),
			'membership_cancelled'          => __( 'Membership cancelled', 'bricks-child' ),
			'role_sync_skipped'             => __( 'Role sync skipped', 'bricks-child' ),
			'billing_portal_opened'         => __( 'Billing portal opened', 'bricks-child' ),
			'billing_portal_failed'         => __( 'Billing portal failed', 'bricks-child' ),
			'webhook_rejected'              => __( 'Stripe webhook rejected', 'bricks-child' ),
			'deactivated'                   => __( 'Member deactivated', 'bricks-child' ),
			'activated'                     => __( 'Member reactivated', 'bricks-child' ),
			'blocked_role_grant'            => __( 'Role grant blocked', 'bricks-child' ),
			'unsanctioned_role_grant'       => __( 'Unsanctioned role grant', 'bricks-child' ),
			'export'                        => __( 'Exported', 'bricks-child' ),
			'login'                         => __( 'Signed in', 'bricks-child' ),
			'logout'                        => __( 'Signed out', 'bricks-child' ),
			'login_failed'                  => __( 'Failed sign-in', 'bricks-child' ),

			// content
			'created'                       => __( 'Content created', 'bricks-child' ),
			'published'                     => __( 'Content published', 'bricks-child' ),
			'status_changed'                => __( 'Status changed', 'bricks-child' ),
			'trashed'                       => __( 'Moved to trash', 'bricks-child' ),
			'restored'                      => __( 'Restored from trash', 'bricks-child' ),
			'deleted'                       => __( 'Permanently deleted', 'bricks-child' ),

			// users
			'user_created'                  => __( 'Account created', 'bricks-child' ),
			'user_updated'                  => __( 'Profile updated', 'bricks-child' ),
			'user_deleted'                  => __( 'Account deleted', 'bricks-child' ),
			'role_changed'                  => __( 'Role changed', 'bricks-child' ),
			'email_changed'                 => __( 'Email changed', 'bricks-child' ),
			'password_changed'              => __( 'Password changed', 'bricks-child' ),
			'password_reset_requested'      => __( 'Password reset requested', 'bricks-child' ),
			'password_reset_sent_for_user'  => __( 'Password reset sent (by admin)', 'bricks-child' ),
			'password_reset_completed'      => __( 'Password reset completed', 'bricks-child' ),

			// site-admin
			'plugin_activated'              => __( 'Plugin activated', 'bricks-child' ),
			'plugin_deactivated'            => __( 'Plugin deactivated', 'bricks-child' ),
			'plugin_deleted'                => __( 'Plugin deleted', 'bricks-child' ),
			'plugin_installed'              => __( 'Plugin installed', 'bricks-child' ),
			'plugin_updated'                => __( 'Plugin updated', 'bricks-child' ),
			'theme_deleted'                 => __( 'Theme deleted', 'bricks-child' ),
			'theme_installed'               => __( 'Theme installed', 'bricks-child' ),
			'theme_updated'                 => __( 'Theme updated', 'bricks-child' ),
			'theme_switched'                => __( 'Theme switched', 'bricks-child' ),
			'core_updated'                  => __( 'WordPress core updated', 'bricks-child' ),
			'setting_changed'               => __( 'Setting changed', 'bricks-child' ),

			// email / media
			'email_sent'                    => __( 'Email sent', 'bricks-child' ),
			'media_uploaded'                => __( 'Media uploaded', 'bricks-child' ),
			'media_deleted'                 => __( 'Media deleted', 'bricks-child' ),
		);
	}

	/** object_type slug => friendly "Related to" name. */
	private static function object_type_map() {
		return array(
			'membership_request' => __( 'Membership request', 'bricks-child' ),
			'user'               => __( 'Member', 'bricks-child' ),
			'family_member'      => __( 'Family member', 'bricks-child' ),
			'family_unit'        => __( 'Family', 'bricks-child' ),
			'checkout_session'   => __( 'Checkout session', 'bricks-child' ),
			'membership'         => __( 'Membership', 'bricks-child' ),
			'payment'            => __( 'Payment', 'bricks-child' ),
			'stripe_webhook'     => __( 'Stripe webhook', 'bricks-child' ),
			'membership_report'  => __( 'Membership report', 'bricks-child' ),
			'audit_log'          => __( 'Activity log', 'bricks-child' ),
			'post'               => __( 'Content item', 'bricks-child' ),
			'plugin'             => __( 'Plugin', 'bricks-child' ),
			'theme'              => __( 'Theme', 'bricks-child' ),
			'core'               => __( 'WordPress core', 'bricks-child' ),
			'option'             => __( 'Setting', 'bricks-child' ),
			'email'              => __( 'Email', 'bricks-child' ),
			'attachment'         => __( 'Media file', 'bricks-child' ),
		);
	}

	/** meta_json key => friendly label for the per-row details list. */
	private static function meta_key_map() {
		return array(
			'amount'                   => __( 'Amount', 'bricks-child' ),
			'currency'                 => __( 'Currency', 'bricks-child' ),
			'stripe_invoice_id'        => __( 'Stripe invoice ID', 'bricks-child' ),
			'stripe_payment_intent_id' => __( 'Stripe payment intent ID', 'bricks-child' ),
			'stripe_subscription_id'   => __( 'Stripe subscription ID', 'bricks-child' ),
			'stripe_session_id'        => __( 'Stripe session ID', 'bricks-child' ),
			'reason'                   => __( 'Reason', 'bricks-child' ),
			'remark'                   => __( 'Remark', 'bricks-child' ),
			'roles'                    => __( 'Roles', 'bricks-child' ),
			'old_roles'                => __( 'Previous roles', 'bricks-child' ),
			'attempted_role'           => __( 'Attempted role', 'bricks-child' ),
			'attempted_username'       => __( 'Attempted username', 'bricks-child' ),
			'is_cli'                   => __( 'Run via WP-CLI', 'bricks-child' ),
			'pagenow'                  => __( 'Admin screen', 'bricks-child' ),
			'format'                   => __( 'Format', 'bricks-child' ),
			'row_count'                => __( 'Rows', 'bricks-child' ),
			'filter_summary'           => __( 'Filters', 'bricks-child' ),
			'phone'                    => __( 'Phone', 'bricks-child' ),
			'post_type'                => __( 'Content type', 'bricks-child' ),
			'fields_changed'           => __( 'Fields changed', 'bricks-child' ),
			'old_status'               => __( 'Previous status', 'bricks-child' ),
			'new_status'               => __( 'New status', 'bricks-child' ),
			'old_title'                => __( 'Previous title', 'bricks-child' ),
			'new_title'                => __( 'New title', 'bricks-child' ),
			'old_slug'                 => __( 'Previous slug', 'bricks-child' ),
			'new_slug'                 => __( 'New slug', 'bricks-child' ),
			'old_email'                => __( 'Previous email', 'bricks-child' ),
			'new_email'                => __( 'New email', 'bricks-child' ),
			'old_roles'                => __( 'Previous roles', 'bricks-child' ),
			'new_roles'                => __( 'New roles', 'bricks-child' ),
			'role_added'               => __( 'Role added', 'bricks-child' ),
			'role_removed'             => __( 'Role removed', 'bricks-child' ),
			'old_display_name'         => __( 'Previous display name', 'bricks-child' ),
			'new_display_name'         => __( 'New display name', 'bricks-child' ),
			'old_value'                => __( 'Previous value', 'bricks-child' ),
			'new_value'                => __( 'New value', 'bricks-child' ),
			'option'                   => __( 'Setting', 'bricks-child' ),
			'plugin'                   => __( 'Plugin', 'bricks-child' ),
			'theme'                    => __( 'Theme', 'bricks-child' ),
			'old_theme'                => __( 'Previous theme', 'bricks-child' ),
			'new_theme'                => __( 'New theme', 'bricks-child' ),
			'packages'                 => __( 'Packages', 'bricks-child' ),
			'version'                  => __( 'Version', 'bricks-child' ),
			'network_wide'             => __( 'Network-wide', 'bricks-child' ),
			'recipients'               => __( 'Recipients', 'bricks-child' ),
			'subject'                  => __( 'Subject', 'bricks-child' ),
			'trigger'                  => __( 'Sent by', 'bricks-child' ),
			'filename'                 => __( 'Filename', 'bricks-child' ),
			'mime'                     => __( 'File type', 'bricks-child' ),
			'target_user_id'           => __( 'Target user ID', 'bricks-child' ),
			'admin_user_id'            => __( 'Admin user ID', 'bricks-child' ),
			'admin_login'              => __( 'Admin username', 'bricks-child' ),
			'target_login'             => __( 'Target username', 'bricks-child' ),
			'self_service'             => __( 'Self-service', 'bricks-child' ),
			'user_login'               => __( 'Username', 'bricks-child' ),
			'user_email'               => __( 'Email', 'bricks-child' ),
			'reassign'                 => __( 'Content reassigned to user ID', 'bricks-child' ),
		);
	}

	/* ------------------------------------------------------------------ */

	public static function module( $slug ) {
		$slug = (string) $slug;
		$map  = self::module_map();
		return $map[ $slug ] ?? self::title_case( $slug );
	}

	public static function action( $slug ) {
		$slug = (string) $slug;
		$map  = self::action_map();
		return $map[ $slug ] ?? self::sentence_case( $slug );
	}

	public static function object_type( $slug ) {
		$slug = (string) $slug;
		if ( '' === $slug ) {
			return '';
		}
		$map = self::object_type_map();
		return $map[ $slug ] ?? self::title_case( $slug );
	}

	/**
	 * meta_json (decoded) => ordered [ label => display value ] for the
	 * per-row details list. Money is paired as "AED 250.00", ISO-ish
	 * timestamps become dates, booleans become Yes/No, lists are joined.
	 *
	 * @param array $meta
	 * @return array<string,string>
	 */
	public static function meta_rows( array $meta ) {
		$out = array();

		$currency = isset( $meta['currency'] ) ? strtoupper( (string) $meta['currency'] ) : '';

		foreach ( $meta as $key => $value ) {
			$label = self::meta_label( $key );

			if ( 'currency' === $key ) {
				continue; // folded into the amount row below / not interesting alone
			}

			if ( 'amount' === $key && is_numeric( $value ) ) {
				$out[ $label ] = trim( ( $currency ?: '' ) . ' ' . number_format( (float) $value, 2 ) );
				continue;
			}

			if ( is_bool( $value ) ) {
				$out[ $label ] = $value ? __( 'Yes', 'bricks-child' ) : __( 'No', 'bricks-child' );
				continue;
			}

			if ( is_array( $value ) ) {
				$flat = array();
				foreach ( $value as $v ) {
					$flat[] = is_scalar( $v ) ? (string) $v : wp_json_encode( $v );
				}
				$out[ $label ] = implode( ', ', $flat );
				continue;
			}

			$str = (string) $value;

			if ( self::looks_like_timestamp( $str ) ) {
				$ts = strtotime( $str );
				if ( $ts ) {
					$str = date_i18n( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $ts );
				}
			}

			$out[ $label ] = $str;
		}

		// If a currency was present but no numeric amount row was produced,
		// still surface it rather than silently dropping it.
		if ( '' !== $currency && ! isset( $out[ self::meta_label( 'amount' ) ] ) ) {
			$out[ self::meta_label( 'currency' ) ] = $currency;
		}

		return $out;
	}

	private static function meta_label( $key ) {
		$map = self::meta_key_map();
		return $map[ $key ] ?? self::sentence_case( (string) $key );
	}

	/* ------------------------------------------------------------------ */

	/** "membership_report" / "membership-requests" => "Membership Report(s)". */
	public static function title_case( $slug ) {
		$s = trim( str_replace( array( '-', '_' ), ' ', (string) $slug ) );
		if ( '' === $s ) {
			return '';
		}
		$s = ucwords( $s );
		return self::fix_acronyms( $s );
	}

	/** "otp_verified" => "OTP verified" (sentence case, first word capitalised). */
	public static function sentence_case( $slug ) {
		$s = trim( str_replace( array( '-', '_' ), ' ', (string) $slug ) );
		if ( '' === $s ) {
			return '';
		}
		$s = ucfirst( $s );
		return self::fix_acronyms( $s );
	}

	private static function fix_acronyms( $s ) {
		return preg_replace_callback(
			'/\b(otp|csv|pdf|url|id|sms|cli|api)\b/i',
			static function ( $m ) {
				return strtoupper( $m[1] );
			},
			$s
		);
	}

	private static function looks_like_timestamp( $str ) {
		return (bool) preg_match( '/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}/', $str );
	}
}
