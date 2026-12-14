<?php
/**
 * Payments: the one on/off switch for the membership payment step.
 *
 * While OFF (the default), registration ends after the Family step: the Plan /
 * payment screen, the "Subscribe" buttons and the plan-selection shortcode are
 * hidden, and a registrant is marked "registration complete" straight away.
 * None of the payment code (checkout, webhooks, billing portal, plans, Stripe
 * clients) is removed or changed — switching ON restores the old flow as-is.
 *
 * To switch ON when a payment gateway is ready, add to wp-config.php:
 *   define( 'AGARWAL_PAYMENTS_ENABLED', true );
 * (or return true from the `agarwal_payments_enabled` filter).
 *
 * Callers that may run without this module loaded (e.g. unit-test bootstraps)
 * should go through Agarwal_Onboarding_State::payment_step_enabled(), which
 * treats a missing switch as "payments on", i.e. the original behaviour.
 */

defined( 'ABSPATH' ) || exit;

class Agarwal_Payments_Switch {

	/** @return bool Whether the payment step is part of registration. */
	public static function enabled() {
		$on = defined( 'AGARWAL_PAYMENTS_ENABLED' ) && AGARWAL_PAYMENTS_ENABLED;

		return (bool) apply_filters( 'agarwal_payments_enabled', $on );
	}
}
