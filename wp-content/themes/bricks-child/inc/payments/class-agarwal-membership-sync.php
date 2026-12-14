<?php
/**
 * Payments: webhook event -> wp_agarwal_memberships / wp_agarwal_payments
 * lifecycle sync.
 *
 * Stripe Billing/Subscriptions handles renewal/retry/dunning itself (per
 * the build plan's architecture decision) — this class only mirrors the
 * resulting events into our tables and keeps the paid_member role in sync.
 * Deliberately takes plain decoded-JSON objects (not real \Stripe\Event
 * instances) so it's testable with hand-built mock payloads, matching
 * ENVIRONMENT.md's "mocked payloads locally" strategy.
 */

defined( 'ABSPATH' ) || exit;

class Agarwal_Membership_Sync {

	/** User meta: the Stripe customer id for this member (set on activation). */
	const META_STRIPE_CUSTOMER = '_agarwal_stripe_customer_id';

	/**
	 * @return bool True if the event type was recognized and handled.
	 */
	public static function handle_event( $event ) {
		if ( empty( $event->type ) || ! isset( $event->data->object ) ) {
			return false;
		}

		$object = $event->data->object;

		switch ( $event->type ) {
			case 'checkout.session.completed':
				self::handle_checkout_completed( $object );
				return true;

			case 'invoice.paid':
			case 'invoice.payment_succeeded':
				self::handle_invoice_paid( $object );
				return true;

			case 'invoice.payment_failed':
				self::handle_invoice_failed( $object );
				return true;

			case 'customer.subscription.updated':
				self::handle_subscription_updated( $object );
				return true;

			case 'customer.subscription.deleted':
				self::handle_subscription_deleted( $object );
				return true;

			default:
				return false;
		}
	}

	/**
	 * Public entry point for activating a membership from a completed Checkout
	 * Session — works with both the webhook `checkout.session.completed` object
	 * and a Session object retrieved from the API on the return page
	 * (Agarwal_Payment_Return). Idempotent: upsert_membership() dedupes by
	 * subscription id, and role / onboarding-step writes are safe to repeat.
	 *
	 * @return int membership_id (0 if the session lacked the metadata we need).
	 */
	public static function activate_from_checkout_session( $session ) {
		return (int) self::handle_checkout_completed( $session );
	}

	private static function handle_checkout_completed( $session ) {
		$user_id = self::user_id_from_metadata( $session );
		$plan_id = self::plan_id_from_metadata( $session );

		if ( ! $user_id || ! $plan_id ) {
			return 0;
		}

		// `->subscription` is an id string on the webhook object; be defensive
		// in case a caller passes an expanded Session/Subscription object.
		$subscription_id = $session->subscription ?? null;
		if ( is_object( $subscription_id ) ) {
			$subscription_id = $subscription_id->id ?? null;
		}

		// Stash the Stripe customer id (user meta, not a schema change) so the
		// member can be sent to the Stripe Billing Portal to cancel / manage
		// their subscription. See Agarwal_Billing_Portal.
		if ( ! empty( $session->customer ) ) {
			update_user_meta( $user_id, self::META_STRIPE_CUSTOMER, is_string( $session->customer ) ? $session->customer : ( $session->customer->id ?? '' ) );
		}

		$membership_id = self::upsert_membership(
			array(
				'user_id'                => $user_id,
				'plan'                   => $plan_id,
				'status'                 => 'active',
				'stripe_subscription_id' => $subscription_id,
				'start_date'             => current_time( 'Y-m-d' ),
				'auto_renew'             => 1,
			)
		);

		// The whole linked family unit rides on the primary's subscription —
		// promote every member's role, not just the payer's. Solo registrant
		// (no family unit) → just themselves, exactly as before.
		self::set_role_for_family( $user_id, 'paid_member' );

		if ( class_exists( 'Agarwal_Onboarding_State' ) ) {
			Agarwal_Onboarding_State::advance_to( $user_id, Agarwal_Onboarding_State::STEP_COMPLETE );
		}

		agarwal_log_activity(
			'payments',
			'membership_activated',
			array(
				'actor_user_id' => 0,
				'object_type'   => 'membership',
				'object_id'     => $membership_id,
				'description'   => sprintf( 'Membership activated for user #%d via checkout %s', $user_id, $session->id ?? '' ),
				'meta'          => array( 'stripe_subscription_id' => $subscription_id ),
			)
		);

		return $membership_id;
	}

	private static function handle_invoice_paid( $invoice ) {
		$user_id       = self::user_id_from_metadata( $invoice );
		$membership_id = self::membership_id_for_subscription( $invoice->subscription ?? null );

		if ( ! $user_id && $membership_id ) {
			global $wpdb;
			$user_id = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT user_id FROM ' . self::table_memberships() . ' WHERE id = %d', $membership_id ) );
		}

		if ( ! $user_id ) {
			return;
		}

		$amount   = isset( $invoice->amount_paid ) ? $invoice->amount_paid / 100 : 0;
		$currency = isset( $invoice->currency ) ? strtoupper( $invoice->currency ) : 'AED';

		$payment_id = self::insert_payment(
			array(
				'user_id'                  => $user_id,
				'membership_id'            => $membership_id,
				'amount'                   => $amount,
				'currency'                 => $currency,
				'stripe_payment_intent_id' => $invoice->payment_intent ?? null,
				'stripe_invoice_id'        => $invoice->id ?? null,
				'status'                   => 'succeeded',
				'payment_date'             => current_time( 'mysql' ),
				'raw_response'             => wp_json_encode( $invoice ),
			)
		);

		if ( $membership_id ) {
			self::update_membership( $membership_id, array( 'status' => 'active' ) );
			// A paid invoice is also a valid "this household is covered" signal
			// (e.g. if checkout.session.completed was missed) — keep the whole
			// linked family unit's role in sync, same fan-out as activation.
			self::set_role_for_family( $user_id, 'paid_member' );
		}

		agarwal_log_activity(
			'payments',
			'payment_recorded',
			array(
				'actor_user_id' => 0,
				'object_type'   => 'payment',
				'object_id'     => $payment_id,
				'description'   => sprintf( 'Payment recorded for user #%d (invoice %s)', $user_id, $invoice->id ?? '' ),
				'meta'          => array(
					'amount'                   => $amount,
					'currency'                 => $currency,
					'stripe_invoice_id'        => isset( $invoice->id ) ? $invoice->id : null,
					'stripe_payment_intent_id' => isset( $invoice->payment_intent ) ? $invoice->payment_intent : null,
				),
			)
		);
	}

	private static function handle_invoice_failed( $invoice ) {
		$user_id       = self::user_id_from_metadata( $invoice );
		$membership_id = self::membership_id_for_subscription( $invoice->subscription ?? null );

		if ( ! $user_id && $membership_id ) {
			global $wpdb;
			$user_id = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT user_id FROM ' . self::table_memberships() . ' WHERE id = %d', $membership_id ) );
		}

		if ( ! $user_id ) {
			return;
		}

		$amount   = isset( $invoice->amount_due ) ? $invoice->amount_due / 100 : 0;
		$currency = isset( $invoice->currency ) ? strtoupper( $invoice->currency ) : 'AED';

		$payment_id = self::insert_payment(
			array(
				'user_id'                  => $user_id,
				'membership_id'            => $membership_id,
				'amount'                   => $amount,
				'currency'                 => $currency,
				'stripe_payment_intent_id' => $invoice->payment_intent ?? null,
				'stripe_invoice_id'        => $invoice->id ?? null,
				'status'                   => 'failed',
				'payment_date'             => current_time( 'mysql' ),
				'raw_response'             => wp_json_encode( $invoice ),
			)
		);

		// Stripe itself retries/dunns the subscription — we just record the
		// failure, we don't change membership status here.
		agarwal_log_activity(
			'payments',
			'payment_failed',
			array(
				'actor_user_id' => 0,
				'object_type'   => 'payment',
				'object_id'     => $payment_id,
				'description'   => sprintf( 'Payment failed for user #%d (invoice %s)', $user_id, $invoice->id ?? '' ),
				'meta'          => array(
					'amount'                   => $amount,
					'currency'                 => $currency,
					'stripe_invoice_id'        => isset( $invoice->id ) ? $invoice->id : null,
					'stripe_payment_intent_id' => isset( $invoice->payment_intent ) ? $invoice->payment_intent : null,
				),
			)
		);
	}

	/**
	 * Apply a Subscription object's current state to our membership row —
	 * public so Agarwal_Billing_Portal can reconcile straight after a member
	 * returns from the Stripe portal, without waiting on the webhook. Routes
	 * to the same handlers the webhook uses.
	 */
	public static function reconcile_subscription( $subscription ) {
		$status = $subscription->status ?? '';
		if ( in_array( $status, array( 'canceled', 'incomplete_expired' ), true ) ) {
			self::handle_subscription_deleted( $subscription );
		} else {
			self::handle_subscription_updated( $subscription );
		}
	}

	private static function handle_subscription_updated( $subscription ) {
		$membership_id = self::membership_id_for_subscription( $subscription->id ?? null );
		if ( ! $membership_id ) {
			return;
		}

		$status = in_array( $subscription->status ?? '', array( 'active', 'trialing' ), true ) ? 'active' : $subscription->status;

		self::update_membership(
			$membership_id,
			array(
				'status'     => $status,
				'end_date'   => isset( $subscription->current_period_end ) ? gmdate( 'Y-m-d', $subscription->current_period_end ) : null,
				'auto_renew' => empty( $subscription->cancel_at_period_end ) ? 1 : 0,
			)
		);

		agarwal_log_activity(
			'payments',
			'membership_updated',
			array(
				'actor_user_id' => 0,
				'object_type'   => 'membership',
				'object_id'     => $membership_id,
				'description'   => sprintf( 'Membership #%d status synced to %s', $membership_id, $status ),
			)
		);
	}

	private static function handle_subscription_deleted( $subscription ) {
		global $wpdb;

		$membership_id = self::membership_id_for_subscription( $subscription->id ?? null );
		if ( ! $membership_id ) {
			return;
		}

		self::update_membership( $membership_id, array( 'status' => 'cancelled', 'auto_renew' => 0 ) );

		$user_id = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT user_id FROM ' . self::table_memberships() . ' WHERE id = %d', $membership_id ) );
		if ( $user_id ) {
			// Cancelling the primary's subscription drops the whole linked
			// family unit back to non_paid_member — access was never theirs
			// independently. Solo user → just themselves.
			self::set_role_for_family( $user_id, 'non_paid_member' );
		}

		agarwal_log_activity(
			'payments',
			'membership_cancelled',
			array(
				'actor_user_id' => 0,
				'object_type'   => 'membership',
				'object_id'     => $membership_id,
				'description'   => sprintf( 'Membership #%d cancelled', $membership_id ),
			)
		);
	}

	// -- helpers ------------------------------------------------------

	private static function table_memberships() {
		global $wpdb;
		return $wpdb->prefix . 'agarwal_memberships';
	}

	private static function table_payments() {
		global $wpdb;
		return $wpdb->prefix . 'agarwal_payments';
	}

	private static function user_id_from_metadata( $object ) {
		if ( isset( $object->metadata->user_id ) ) {
			return (int) $object->metadata->user_id;
		}
		return 0;
	}

	private static function plan_id_from_metadata( $object ) {
		return isset( $object->metadata->plan_id ) ? sanitize_key( $object->metadata->plan_id ) : '';
	}

	private static function membership_id_for_subscription( $subscription_id ) {
		if ( ! $subscription_id ) {
			return 0;
		}

		global $wpdb;
		return (int) $wpdb->get_var(
			$wpdb->prepare( 'SELECT id FROM ' . self::table_memberships() . ' WHERE stripe_subscription_id = %s ORDER BY id DESC LIMIT 1', $subscription_id )
		);
	}

	/**
	 * Insert a new membership row, or update the existing one for this
	 * subscription if a webhook is replayed / arrives out of order.
	 *
	 * @return int membership_id
	 */
	private static function upsert_membership( array $data ) {
		global $wpdb;

		$existing_id = ! empty( $data['stripe_subscription_id'] )
			? self::membership_id_for_subscription( $data['stripe_subscription_id'] )
			: 0;

		if ( $existing_id ) {
			self::update_membership( $existing_id, $data );
			return $existing_id;
		}

		$wpdb->insert(
			self::table_memberships(),
			array(
				'user_id'                => (int) $data['user_id'],
				'plan'                   => $data['plan'],
				'status'                 => $data['status'],
				'stripe_subscription_id' => $data['stripe_subscription_id'],
				'start_date'             => $data['start_date'] ?? null,
				'end_date'               => $data['end_date'] ?? null,
				'auto_renew'             => ! empty( $data['auto_renew'] ) ? 1 : 0,
				'created_at'             => current_time( 'mysql' ),
			),
			array( '%d', '%s', '%s', '%s', '%s', '%s', '%d', '%s' )
		);

		return (int) $wpdb->insert_id;
	}

	private static function update_membership( $membership_id, array $data ) {
		global $wpdb;

		$fields  = array();
		$formats = array();

		foreach ( array( 'status' => '%s', 'end_date' => '%s', 'auto_renew' => '%d', 'plan' => '%s', 'start_date' => '%s' ) as $key => $format ) {
			if ( array_key_exists( $key, $data ) ) {
				$fields[ $key ] = $data[ $key ];
				$formats[]      = $format;
			}
		}

		if ( ! $fields ) {
			return;
		}

		$wpdb->update( self::table_memberships(), $fields, array( 'id' => $membership_id ), $formats, array( '%d' ) );
	}

	private static function insert_payment( array $data ) {
		global $wpdb;

		$wpdb->insert(
			self::table_payments(),
			array(
				'user_id'                  => (int) $data['user_id'],
				'membership_id'            => $data['membership_id'] ?: null,
				'amount'                   => (float) $data['amount'],
				'currency'                 => $data['currency'],
				'stripe_payment_intent_id' => $data['stripe_payment_intent_id'],
				'stripe_invoice_id'        => $data['stripe_invoice_id'],
				'status'                   => $data['status'],
				'payment_date'             => $data['payment_date'],
				'raw_response'             => $data['raw_response'],
			),
			array( '%d', '%d', '%f', '%s', '%s', '%s', '%s', '%s', '%s' )
		);

		return (int) $wpdb->insert_id;
	}

	/**
	 * Apply a role change to every WP user linked to this user's family unit
	 * — the shared-access model: one paying primary, but the whole household
	 * gets `paid_member` while the subscription is live and drops back to
	 * `non_paid_member` when it's cancelled. `wp_agarwal_memberships` still
	 * holds exactly one row (the primary's); family members' access comes
	 * from this role sync, not from membership rows of their own.
	 *
	 * A user with no family unit (solo registrant) → just themselves,
	 * identical to the pre-fan-out behaviour.
	 *
	 * Public: besides the webhook-driven handlers above, also called
	 * directly by Agarwal_Family_Registration::add_members() to give a newly
	 * added family member immediate `paid_member` access when the primary's
	 * membership is already active, instead of waiting on the next webhook.
	 */
	public static function set_role_for_family( $user_id, $role ) {
		$user_ids = array( (int) $user_id );

		if ( class_exists( 'Agarwal_Family' ) ) {
			$unit = Agarwal_Family::get_unit_for_user( $user_id );
			if ( $unit ) {
				$linked = Agarwal_Family::get_member_user_ids( (int) $unit->id );
				if ( $linked ) {
					$user_ids = $linked;
				}
			}
		}

		foreach ( array_unique( $user_ids ) as $id ) {
			self::set_role( $id, $role );
		}
	}

	/**
	 * Sync a member's WP role to their membership status.
	 *
	 * NEVER touches an administrator — `WP_User::set_role()` replaces all
	 * roles, so without this guard an admin who runs through onboarding/
	 * checkout during QA (or a real admin who is also a member) would be
	 * demoted out of `administrator` and locked out of wp-admin. Their
	 * membership/payment rows are still written; only the role change is
	 * skipped. Same reasoning applies to any non member/non-admin role
	 * (editor, shop_manager, …) — we only ever flip between the two member
	 * roles, and only for users who are already one of them or have no role.
	 */
	private static function set_role( $user_id, $role ) {
		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return;
		}

		$member_roles = array( 'non_paid_member', 'paid_member' );
		$current      = (array) $user->roles;

		$is_member_or_roleless = empty( $current ) || array_intersect( $current, $member_roles );

		if ( ! $is_member_or_roleless ) {
			agarwal_log_activity(
				'payments',
				'role_sync_skipped',
				array(
					'actor_user_id' => 0,
					'object_type'   => 'user',
					'object_id'     => $user_id,
					'description'   => sprintf(
						'Role sync to %s skipped for user #%d — has non-member role(s): %s',
						$role,
						$user_id,
						implode( ', ', $current )
					),
				)
			);
			return;
		}

		if ( ! in_array( $role, $current, true ) ) {
			$user->set_role( $role );
		}
	}
}
