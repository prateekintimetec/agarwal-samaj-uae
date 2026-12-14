<?php
/**
 * Dashboard: read-only data assembly + server-side visibility gating for
 * the member dashboard ([agarwal_dashboard]).
 *
 * This module OWNS no database tables — it only READS Modules B/C data
 * (wp_agarwal_* tables through their public read APIs, `_agarwal_profile_*`
 * meta through Agarwal_Profile). Nothing here writes anywhere.
 *
 * The visibility rules the build plan (Section 2) requires to be enforced
 * in the data/query layer — never merely hidden in a template, so they
 * can't leak via search/REST/AJAX — live here:
 *
 *   - Payment history is OWNER-ONLY. For a family membership only the
 *     primary (the payer) can retrieve invoice-level rows; a non-primary
 *     family member gets NO rows from payment_history(), only a
 *     "billed to <primary>" note. A logged-out request gets nothing.
 *   - Membership coverage for a non-primary family member resolves to the
 *     PRIMARY's single membership row — family members have no row of their
 *     own (their access is role-only, fanned out by
 *     Agarwal_Membership_Sync). We never query
 *     wp_agarwal_memberships.user_id for a non-primary.
 *
 * assemble_family_view() is deliberately a standalone, unit-id-keyed static
 * method so the future Directory module can reuse the exact assembly.
 */

defined( 'ABSPATH' ) || exit;

class Agarwal_Dashboard_Data {

	/** Membership statuses that mean "currently covered" — mirrors Agarwal_Membership::ACTIVE_STATUSES. */
	const ACTIVE_STATUSES = array( 'active', 'trialing' );

	/**
	 * Assemble the full dashboard view model for a user, or a WP_Error if the
	 * request isn't allowed to see one (logged out, or unknown account).
	 *
	 * @param int|null $user_id Defaults to the current user.
	 * @return array|WP_Error
	 */
	public static function for_user( $user_id = null ) {
		$user_id = self::resolve_user_id( $user_id );

		if ( ! $user_id ) {
			return new WP_Error( 'not_logged_in', __( 'Please log in to view your membership dashboard.', 'bricks-child' ) );
		}

		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return new WP_Error( 'unknown_user', __( 'We could not find your member account.', 'bricks-child' ) );
		}

		$unit       = class_exists( 'Agarwal_Family' ) ? Agarwal_Family::get_unit_for_user( $user_id ) : null;
		$in_family  = (bool) $unit;
		// A solo registrant (no unit) "owns" their membership just like a primary does.
		$is_primary = ! $in_family || (int) $unit->primary_user_id === $user_id;
		$owner_id   = $is_primary ? $user_id : (int) $unit->primary_user_id;

		// Gated on the OWNER's (the primary's, for a non-primary) own onboarding
		// state, never the viewing user's literal state — a non-primary family
		// member never goes through the info/OTP/family/plan flow themselves,
		// so their own Agarwal_Onboarding_State::is_complete() is permanently
		// false regardless of whether their household's membership is active.
		// See Agarwal_Onboarding_State::is_registration_owner_complete().
		$onboarding_complete = ! class_exists( 'Agarwal_Onboarding_State' )
			|| Agarwal_Onboarding_State::is_complete( $owner_id );

		$has_membership_row = class_exists( 'Agarwal_Membership' ) && Agarwal_Membership::has_any( $owner_id );

		return array(
			'user_id'             => $user_id,
			'display_name'        => $user->display_name,
			'in_family'           => $in_family,
			'is_primary'          => $is_primary,
			'onboarding_complete' => (bool) $onboarding_complete,
			'profile'             => self::profile_view( $user_id ),
			'membership'          => self::membership_view( $is_primary, $owner_id, $in_family ),
			'payments'            => self::payment_history( $user_id ),
			'family'              => $in_family ? self::assemble_family_view( (int) $unit->id, $user_id ) : null,
			// Manage/cancel via the Stripe portal is the payer's action only,
			// and only meaningful once a membership row exists.
			'can_manage_billing'  => $is_primary && $has_membership_row,
		);
	}

	/**
	 * The member's own profile fields, read-only, with a completeness flag.
	 * `is_complete` here is always the VIEWED user's own field completeness —
	 * a non-primary's is independent of the primary's, same as a primary's.
	 *
	 * @return array{fields:array,is_complete:bool,missing_labels:string[],complete_url:string,can_self_complete:bool}
	 */
	private static function profile_view( $user_id ) {
		$stored  = class_exists( 'Agarwal_Profile' ) ? Agarwal_Profile::get( $user_id ) : array();
		$fields  = array();
		$missing = array();

		if ( class_exists( 'Agarwal_Profile_Fields' ) ) {
			foreach ( Agarwal_Profile_Fields::get_fields() as $key => $field ) {
				// Account-sourced (the registrant's name) is never meta, never
				// missing, and already shown correctly as `display_name` above —
				// listing it again here would just reintroduce a second,
				// independently-drifting name source.
				if ( ! empty( $field['account_sourced'] ) ) {
					continue;
				}

				// Hidden by their status (e.g. Industry for a homemaker): not listed, even if an older value is still stored.
				if ( ! Agarwal_Profile_Fields::is_visible( $key, $stored ) ) {
					continue;
				}

				$value = isset( $stored[ $key ] ) ? $stored[ $key ] : '';

				if ( '' === $value ) {
					if ( Agarwal_Profile_Fields::is_required( $key, $stored ) ) {
						$missing[] = $field['label'];
					}
					continue;
				}

				$options  = Agarwal_Profile_Fields::get_options( $key );
				$fields[] = array(
					'key'   => $key,
					'label' => $field['label'],
					'value' => isset( $options[ $value ] ) ? $options[ $value ] : $value,
				);
			}
		}

		return array(
			'fields'         => $fields,
			'is_complete'    => empty( $missing ),
			'missing_labels' => $missing,
			'complete_url'   => class_exists( 'Agarwal_Membership_CTA' )
				? Agarwal_Membership_CTA::register_url()
				: home_url( '/' ),
			// Every family member — primary or not — now has their own
			// full profile to complete (Agarwal_Onboarding_Shortcodes'
			// edit-mode view, reached the same "Edit Profile" way as the
			// primary; a non-primary's own onboarding step stays STEP_INFO
			// forever, but Agarwal_Onboarding_State::start_editing() gates on
			// the household's registration owner, not the literal viewer).
			'can_self_complete' => true,
		);
	}

	/**
	 * Membership status & validity.
	 *
	 * For a primary/solo: their own row. For a non-primary family member: the
	 * PRIMARY's row, surfaced as their coverage with `is_own => false` and the
	 * primary's name in `held_by`.
	 *
	 * @return array|null Null only if the payments module isn't loaded.
	 */
	private static function membership_view( $is_primary, $owner_id, $in_family ) {
		if ( ! class_exists( 'Agarwal_Membership' ) ) {
			return null;
		}

		$held_by = '';
		if ( ! $is_primary ) {
			$primary = get_userdata( $owner_id );
			$held_by = $primary ? $primary->display_name : '';
		}

		$row = Agarwal_Membership::latest_for_user( $owner_id );

		if ( ! $row ) {
			return array(
				'has_row'   => false,
				'is_own'    => $is_primary,
				'is_family' => $in_family,
				'held_by'   => $held_by,
				'is_active' => false,
			);
		}

		$plan = class_exists( 'Agarwal_Plans' ) ? Agarwal_Plans::get( $row->plan ) : null;

		return array(
			'has_row'      => true,
			'is_own'       => $is_primary,
			'is_family'    => $in_family,
			'held_by'      => $held_by,
			'plan_id'      => $row->plan,
			'plan_label'   => $plan ? $plan['name'] : $row->plan,
			'plan_price'   => $plan
				? sprintf( '%s %s / %s', number_format( (float) $plan['amount'], 2 ), $plan['currency'], $plan['interval'] )
				: '',
			'status'       => $row->status,
			'status_label' => self::membership_status_label( $row->status ),
			'is_active'    => in_array( $row->status, self::ACTIVE_STATUSES, true ),
			'start_date'   => self::clean_date( $row->start_date ),
			'end_date'     => self::clean_date( $row->end_date ),
			'expiry_date'  => self::clean_date( $row->end_date ) ?: self::default_expiry_date(),
			'auto_renew'   => (bool) $row->auto_renew,
		);
	}

	/**
	 * Every membership runs to the same date (30 June 2027) unless a membership row has its own end date.
	 * Change it in one place, or with the `agarwal_default_membership_expiry` filter.
	 */
	const DEFAULT_EXPIRY = '2027-06-30';

	public static function default_expiry_date() {
		return (string) apply_filters( 'agarwal_default_membership_expiry', self::DEFAULT_EXPIRY );
	}

	/**
	 * OWNER-ONLY invoice history. The gate is HERE, in the data layer:
	 *
	 *   - logged out                 -> visible:false, no rows
	 *   - non-primary family member   -> visible:false, no rows, billed_to set
	 *   - primary / solo registrant   -> visible:true, their payment rows (0..n)
	 *
	 * Payments are always stored against the payer's user_id
	 * (Agarwal_Membership_Sync), so a primary's query returns exactly the
	 * household's invoices and a non-primary's query is never even run.
	 *
	 * @param int|null $requesting_user_id Defaults to the current user.
	 * @return array{visible:bool,rows:array,billed_to:string}
	 */
	public static function payment_history( $requesting_user_id = null ) {
		$requesting_user_id = self::resolve_user_id( $requesting_user_id );

		$denied = array( 'visible' => false, 'rows' => array(), 'billed_to' => '' );

		if ( ! $requesting_user_id ) {
			return $denied;
		}

		if ( class_exists( 'Agarwal_Family' ) ) {
			$unit = Agarwal_Family::get_unit_for_user( $requesting_user_id );
			if ( $unit && (int) $unit->primary_user_id !== $requesting_user_id ) {
				$primary             = get_userdata( (int) $unit->primary_user_id );
				$denied['billed_to'] = $primary ? $primary->display_name : '';
				return $denied; // a non-primary NEVER receives invoice-level rows
			}
		}

		global $wpdb;
		$table = $wpdb->prefix . 'agarwal_payments';
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT amount, currency, status, stripe_invoice_id, payment_date
				 FROM {$table} WHERE user_id = %d ORDER BY payment_date DESC, id DESC",
				$requesting_user_id
			)
		);

		$clean = array();
		foreach ( (array) $rows as $r ) {
			$clean[] = array(
				'amount'       => (float) $r->amount,
				'currency'     => $r->currency ? $r->currency : 'AED',
				'status'       => $r->status,
				'status_label' => self::payment_status_label( $r->status ),
				'invoice_id'   => $r->stripe_invoice_id,
				'date'         => self::clean_datetime( $r->payment_date ),
			);
		}

		return array( 'visible' => true, 'rows' => $clean, 'billed_to' => '' );
	}

	/**
	 * Relational view of a family unit: each member's name + relation, primary
	 * first. Shown to EVERY member of the unit — it's just names and
	 * relationships within one's own household, not owner-gated.
	 *
	 * Deliberately standalone and keyed only by unit id (+ an optional viewer
	 * id for the "you" marker) so the Directory module can reuse this exact
	 * assembly. Do NOT fold dashboard-only concerns in here.
	 *
	 * `relation_label` is normally stored-relative-to-the-primary, exactly as
	 * `wp_agarwal_family_members.relation` itself is (unchanged default
	 * behaviour — every existing caller, incl. the dashboard's own "My
	 * Family" card, gets this). Pass `$relative_to_user_id` to instead get
	 * every OTHER member's relation computed relative to THAT person (the
	 * Directory's single-member profile view, where the profile being shown
	 * may not be the primary's) via Agarwal_Family::relation_label_for_viewer()
	 * — see that method's docblock for the generation model and the
	 * documented in-law/anomaly fallback cases. That person's own row is
	 * omitted (no self-relation row when a profile shows its own family).
	 *
	 * @param int      $family_unit_id
	 * @param int      $viewer_user_id      Optional — flags which row is the browsing viewer ("you").
	 * @param int|null $relative_to_user_id Optional — whose viewpoint relation_label is computed from; defaults to primary-relative (today's behaviour).
	 * @return array{members:array<int,array{user_id:int,name:string,relation:string,relation_label:string,is_self:bool,is_you:bool}>}
	 */
	public static function assemble_family_view( $family_unit_id, $viewer_user_id = 0, $relative_to_user_id = null ) {
		$out = array( 'members' => array() );

		if ( ! class_exists( 'Agarwal_Family' ) ) {
			return $out;
		}

		$labels  = Agarwal_Family::selectable_relation_labels();
		$members = Agarwal_Family::get_members( (int) $family_unit_id );

		// Resolve the reference member's own stored relation (what THEY are to
		// the primary) — the basis for computing every other member's relation
		// to them instead of to the primary. Null / not found / the primary
		// themself -> unchanged, primary-relative behaviour.
		$reference_relation = null;
		if ( null !== $relative_to_user_id ) {
			foreach ( $members as $m ) {
				if ( (int) $m->user_id === (int) $relative_to_user_id ) {
					$reference_relation = $m->relation;
					break;
				}
			}
		}
		$is_relative_view = ( $reference_relation && Agarwal_Family::RELATION_SELF !== $reference_relation );
		$primary_gender    = $is_relative_view ? Agarwal_Family::infer_primary_gender( (int) $family_unit_id ) : '';

		foreach ( $members as $m ) {
			if ( $is_relative_view && (int) $m->user_id === (int) $relative_to_user_id ) {
				continue; // no self-relation row when a profile shows its own family
			}

			$is_self = ( Agarwal_Family::RELATION_SELF === $m->relation );

			$relation_label = $is_relative_view
				? Agarwal_Family::relation_label_for_viewer( $reference_relation, $m->relation, $primary_gender )
				: ( $is_self
					? __( 'Primary Member', 'bricks-child' )
					: ( isset( $labels[ $m->relation ] ) ? $labels[ $m->relation ] : ucfirst( $m->relation ) ) );

			$out['members'][] = array(
				'user_id'        => (int) $m->user_id,
				'name'           => $m->display_name,
				'relation'       => $m->relation,
				'relation_label' => $relation_label,
				'is_self'        => $is_self,
				'is_you'         => ( (int) $viewer_user_id && (int) $m->user_id === (int) $viewer_user_id ),
			);
		}

		return $out;
	}

	// -- helpers --------------------------------------------------------

	private static function resolve_user_id( $user_id ) {
		if ( null === $user_id ) {
			return is_user_logged_in() ? (int) get_current_user_id() : 0;
		}
		return (int) $user_id;
	}

	private static function membership_status_label( $status ) {
		$map = array(
			'active'    => __( 'Active', 'bricks-child' ),
			'trialing'  => __( 'Trial', 'bricks-child' ),
			'past_due'  => __( 'Payment overdue', 'bricks-child' ),
			'unpaid'    => __( 'Unpaid', 'bricks-child' ),
			'cancelled' => __( 'Cancelled', 'bricks-child' ),
			'canceled'  => __( 'Cancelled', 'bricks-child' ),
			'expired'   => __( 'Expired', 'bricks-child' ),
			'incomplete' => __( 'Incomplete', 'bricks-child' ),
		);
		return isset( $map[ $status ] ) ? $map[ $status ] : ucwords( str_replace( array( '_', '-' ), ' ', (string) $status ) );
	}

	private static function payment_status_label( $status ) {
		$map = array(
			'succeeded' => __( 'Paid', 'bricks-child' ),
			'failed'    => __( 'Failed', 'bricks-child' ),
			'pending'   => __( 'Pending', 'bricks-child' ),
			'refunded'  => __( 'Refunded', 'bricks-child' ),
		);
		return isset( $map[ $status ] ) ? $map[ $status ] : ucwords( str_replace( array( '_', '-' ), ' ', (string) $status ) );
	}

	private static function clean_date( $value ) {
		return ( $value && '0000-00-00' !== $value ) ? $value : null;
	}

	private static function clean_datetime( $value ) {
		return ( $value && '0000-00-00 00:00:00' !== $value ) ? $value : null;
	}
}
