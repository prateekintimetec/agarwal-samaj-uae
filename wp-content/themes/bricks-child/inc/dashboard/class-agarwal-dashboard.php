<?php
/**
 * Dashboard: the canonical URL of the member dashboard page.
 *
 * Module C deliberately left a seam for this — the `agarwal_member_account_url`
 * filter and a `// TODO(Module D)` marker in Agarwal_Membership_CTA::resolve()
 * ("My Account" CTA + the post-login redirect for active members). The
 * dashboard module wires that filter here (see loader.php) instead of editing
 * Module C's file.
 *
 * Page slug default is /membership/; overridable via `agarwal_dashboard_url`
 * for a deployment that puts the [agarwal_dashboard] shortcode elsewhere.
 * (Renamed from /my-account/ in the manual-test-fixes pass — the page is
 * "My Membership", and "/my-account/" read like a generic WooCommerce-style
 * account area.)
 */

defined( 'ABSPATH' ) || exit;

class Agarwal_Dashboard {

	const PATH = '/membership/';

	/** Canonical URL of the page carrying [agarwal_dashboard]. */
	public static function url() {
		return apply_filters( 'agarwal_dashboard_url', home_url( self::PATH ) );
	}

	/**
	 * Filter callback for `agarwal_member_account_url` (Module C's seam) and
	 * `agarwal_billing_portal_return_url` (so a member returns to the dashboard
	 * after managing billing on Stripe, not to the onboarding page). Ignores
	 * the passed-in value on purpose — the dashboard URL is always the answer.
	 */
	public static function filter_url( $url = '' ) {
		return self::url();
	}
}
