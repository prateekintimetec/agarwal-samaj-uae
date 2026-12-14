<?php

/**
 * Onboarding: the single source of truth for "what should the membership
 * call-to-action say and point at, for whoever is looking at the page right
 * now."
 *
 * Used by the site header's "Join Community" button (for logged-in visitors
 * — logged-out visitors keep the static external Google Form link, a
 * deliberate static-site-launch decision) and available for Module D / the
 * Module H polish pass to reuse rather than re-deriving visitor state.
 *
 * State matrix (authoritative — keep session-logs/onboarding-payment.md in
 * sync with this):
 *
 *  | Visitor state                                              | Label                     | Links to                         |
 *  |------------------------------------------------------------|---------------------------|----------------------------------|
 *  | Logged out                                                 | Become a Member           | /request-membership/             |
 *  | Logged in, onboarding step != complete                     | Continue Registration     | /complete-your-registration/     |
 *  | Logged in, non-primary family member                       | View Family Status        | /complete-your-registration/     |
 *  | Logged in, onboarding complete, no active membership       | Select a Plan             | /complete-your-registration/     |
 *  | Logged in, active membership                               | Membership                | / (placeholder — Module D TODO)  |
 */

defined('ABSPATH') || exit;

class Agarwal_Membership_CTA
{

	const PATH_REQUEST  = '/request-membership/';
	const PATH_REGISTER = '/complete-your-registration/';

	/** URL of the membership-request form (Module B's shortcode page). */
	public static function request_url()
	{
		return apply_filters('agarwal_request_membership_url', home_url(self::PATH_REQUEST));
	}

	/**
	 * URL of the onboarding page. `[agarwal_onboarding]` there already renders
	 * whichever step the user is on (Agarwal_Onboarding_State::get_step()), so
	 * a plain link resumes them at their real current step — no per-step query
	 * arg needed.
	 */
	public static function register_url()
	{
		return apply_filters('agarwal_onboarding_url', home_url(self::PATH_REGISTER));
	}

	/**
	 * Resolve the CTA for the current visitor.
	 *
	 * @param int|null $user_id Defaults to the current user. 0 / logged-out => the logged-out CTA.
	 * @return array{label:string,url:string}
	 */
	public static function resolve($user_id = null)
	{
		if (null === $user_id) {
			$user_id = is_user_logged_in() ? get_current_user_id() : 0;
		}
		$user_id = (int) $user_id;

		if (! $user_id) {
			return array(
				'label' => __('Become a Member', 'bricks-child'),
				'url'   => self::request_url(),
			);
		}

		// Non-primary family member (spouse/child linked to another user's
		// unit): nothing for them to "complete" — the primary is driving it.
		if (class_exists('Agarwal_Family')) {
			$unit = Agarwal_Family::get_unit_for_user($user_id);
			if ($unit && (int) $unit->primary_user_id !== $user_id) {
				return array(
					'label' => __('Complete Profile', 'bricks-child'),
					'url'   => self::register_url(),
				);
			}
		}

		// Mid-onboarding (info / otp / family / plan) — resumes at their step.
		// Label kept short ("Continue Registration", matches the dashboard
		// card's wording) so it never wraps the header row at normal viewport
		// widths alongside the other header buttons.
		if (! Agarwal_Onboarding_State::is_complete($user_id)) {
			return array(
				'label' => __('Continue Registration', 'bricks-child'),
				'url'   => self::register_url(),
			);
		}

		// Onboarding finished, but no live membership yet — e.g. they reached
		// the plan step and never paid, or a mock/incomplete Stripe flow.
		// "Select a Plan" names the concrete next action; the onboarding page
		// drops them straight on the plan step since that's their saved step.
		// Payment step switched off (Agarwal_Payments_Switch): there's no plan to
		// select, so a finished registrant just gets their membership page.
		if (! Agarwal_Onboarding_State::payment_step_enabled() && ! (class_exists('Agarwal_Membership') && Agarwal_Membership::has_active($user_id))) {
			return array(
				'label' => __('Membership', 'bricks-child'),
				'url'   => apply_filters('agarwal_member_account_url', home_url('/membership/')),
			);
		}

		if (! class_exists('Agarwal_Membership') || ! Agarwal_Membership::has_active($user_id)) {
			return array(
				'label' => __('Select a Plan', 'bricks-child'),
				'url'   => self::register_url(),
			);
		}

		// Active member. Their real destination is the Module D dashboard,
		// which doesn't exist yet.
		// TODO(Module D): point this at the member dashboard once it's built.
		return array(
			'label' => __('Membership', 'bricks-child'),
			'url'   => apply_filters('agarwal_member_account_url', home_url('/')),
		);
	}
}

/**
 * Convenience wrapper — `list( $label, $url ) = array_values( agarwal_membership_cta() );`
 * or just `agarwal_membership_cta()['label']`.
 *
 * @return array{label:string,url:string}
 */
function agarwal_membership_cta($user_id = null)
{
	return Agarwal_Membership_CTA::resolve($user_id);
}
