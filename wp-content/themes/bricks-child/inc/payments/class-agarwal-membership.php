<?php
/**
 * Payments: read-side helper for wp_agarwal_memberships.
 *
 * Agarwal_Membership_Sync owns the writes (driven by Stripe webhook /
 * mock-checkout events); this class is the small read API the rest of the
 * build (the membership CTA now, Module D's dashboard later) uses to ask
 * "does this user have a live membership?" without re-implementing the query.
 */

defined( 'ABSPATH' ) || exit;

class Agarwal_Membership {

	/** Membership statuses that mean "this person is currently a member." */
	const ACTIVE_STATUSES = array( 'active', 'trialing' );

	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'agarwal_memberships';
	}

	/**
	 * @return object|null The user's most recent membership row, or null.
	 */
	public static function latest_for_user( $user_id ) {
		global $wpdb;
		return $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE user_id = %d ORDER BY id DESC LIMIT 1', (int) $user_id )
		);
	}

	/**
	 * @return object|null The user's active/trialing membership row, or null if they have none.
	 */
	public static function active_for_user( $user_id ) {
		$row = self::latest_for_user( $user_id );
		return ( $row && in_array( $row->status, self::ACTIVE_STATUSES, true ) ) ? $row : null;
	}

	public static function has_active( $user_id ) {
		return null !== self::active_for_user( $user_id );
	}

	/** True if the user has any membership row at all (active, cancelled, past_due…). */
	public static function has_any( $user_id ) {
		return null !== self::latest_for_user( $user_id );
	}

	/**
	 * The Stripe customer id for this member, for the Billing Portal.
	 * Prefers the stored user meta; if missing (membership created before we
	 * captured it), derives it from the subscription via the API and backfills.
	 *
	 * @return string '' if none can be resolved.
	 */
	public static function stripe_customer_id( $user_id ) {
		$user_id  = (int) $user_id;
		$customer = (string) get_user_meta( $user_id, Agarwal_Membership_Sync::META_STRIPE_CUSTOMER, true );
		if ( '' !== $customer ) {
			return $customer;
		}

		$row = self::latest_for_user( $user_id );
		if ( ! $row || empty( $row->stripe_subscription_id ) ) {
			return '';
		}

		if ( ! class_exists( 'Agarwal_Stripe_Client' ) || ! Agarwal_Stripe_Client::is_available() ) {
			return '';
		}

		$subscription = Agarwal_Stripe_Client_Factory::get()->retrieve_subscription( $row->stripe_subscription_id );
		if ( is_wp_error( $subscription ) || empty( $subscription->customer ) ) {
			return '';
		}

		$customer = is_string( $subscription->customer ) ? $subscription->customer : ( $subscription->customer->id ?? '' );
		if ( '' !== $customer ) {
			update_user_meta( $user_id, Agarwal_Membership_Sync::META_STRIPE_CUSTOMER, $customer );
		}
		return $customer;
	}
}
