<?php
/**
 * Payments: membership plan/tier definitions.
 *
 * Data-driven per the build plan (supports N plans) — dummy plan data for
 * now. No `stripe_price_id` is set for any plan; Agarwal_Checkout builds
 * Stripe line items from `amount`/`currency`/`interval` via Stripe's
 * `price_data` (inline price), so no Stripe-side Price objects need to
 * exist before real keys are supplied.
 */

defined( 'ABSPATH' ) || exit;

class Agarwal_Plans {

	/**
	 * @return array[] List of plans: id, name, amount (AED), currency, interval ('month'|'year').
	 */
	public static function all() {
		$plans = array(
			array(
				'id'       => 'individual_annual',
				'name'     => __( 'Individual — Annual', 'bricks-child' ),
				'scope'    => 'individual',
				'amount'   => 150.00,
				'currency' => 'AED',
				'interval' => 'year',
			),
			array(
				'id'       => 'family_annual',
				'name'     => __( 'Family — Annual', 'bricks-child' ),
				'scope'    => 'family',
				'amount'   => 350.00,
				'currency' => 'AED',
				'interval' => 'year',
			),
		);

		/**
		 * Filter the available membership plans. Lets a later phase or
		 * deployment swap in real pricing without touching this module.
		 */
		return apply_filters( 'agarwal_membership_plans', $plans );
	}

	/**
	 * @return array|null
	 */
	public static function get( $plan_id ) {
		foreach ( self::all() as $plan ) {
			if ( $plan['id'] === $plan_id ) {
				return $plan;
			}
		}
		return null;
	}

	/**
	 * Plans a registrant may choose from on the onboarding Plan step, given
	 * whether they already added family members on the Family step just
	 * completed. A registrant who has added 1+ dependents is a family in
	 * substance, so 'individual'-scope plans are hidden entirely — showing
	 * Individual would let them under-pay for a family they've already
	 * added. A solo registrant (zero dependents so far) sees both — they may
	 * still choose Family pre-emptively (e.g. planning to add members later).
	 *
	 * @param bool $has_dependents
	 * @return array[]
	 */
	public static function available_for( $has_dependents ) {
		if ( ! $has_dependents ) {
			return self::all();
		}

		return array_values(
			array_filter(
				self::all(),
				static function ( $plan ) {
					return isset( $plan['scope'] ) && 'family' === $plan['scope'];
				}
			)
		);
	}
}
