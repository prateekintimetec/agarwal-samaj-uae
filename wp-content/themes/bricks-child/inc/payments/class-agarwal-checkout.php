<?php
/**
 * Payments: plan selection -> Stripe Checkout Session orchestration.
 *
 * HTTP-agnostic; the shortcode/admin-post layer only handles $_POST and
 * the redirect to the returned Checkout URL.
 */

defined( 'ABSPATH' ) || exit;

class Agarwal_Checkout {

	/**
	 * @return string|WP_Error The Checkout Session URL to redirect the user to.
	 */
	public static function start( $user_id, $plan_id ) {
		$plan = Agarwal_Plans::get( $plan_id );
		if ( ! $plan ) {
			return new WP_Error( 'invalid_plan', __( 'That membership plan no longer exists.', 'bricks-child' ) );
		}

		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return new WP_Error( 'invalid_user', __( 'User not found.', 'bricks-child' ) );
		}

		// With WhatsApp verification off, email confirmation is the only ownership
		// check, so it has to come before any money moves.
		if ( class_exists( 'Agarwal_Quick_Registration' ) && Agarwal_Quick_Registration::needs_email_verification( $user_id ) ) {
			return new WP_Error( 'email_not_verified', __( 'Please confirm your email address before paying.', 'bricks-child' ) );
		}

		// On a production site the fake client must never be used — if real
		// Stripe keys aren't configured, fail loudly rather than handing the
		// member a mock/dead checkout URL.
		if ( function_exists( 'wp_get_environment_type' ) && 'production' === wp_get_environment_type()
			&& class_exists( 'Agarwal_Stripe_Client' ) && ! Agarwal_Stripe_Client::is_available() ) {
			return new WP_Error( 'payments_unconfigured', __( 'Online payments are temporarily unavailable. Please try again later or contact the Agarwal Samaj UAE team.', 'bricks-child' ) );
		}

		// Where Stripe's hosted Checkout page sends the browser afterwards.
		// The onboarding page (not the home page) so a real member sees their
		// updated state; Agarwal_Payment_Return reconciles the `success` case
		// against the retrieved session in case the webhook is still in flight.
		// The fake/local client ignores these and returns its own mock URL.
		$return_base   = class_exists( 'Agarwal_Membership_CTA' ) ? Agarwal_Membership_CTA::register_url() : home_url( '/complete-your-registration/' );
		$success_url   = add_query_arg( 'agarwal_payment', 'success', $return_base );
		$success_url  .= ( false === strpos( $success_url, '?' ) ? '?' : '&' ) . 'session_id={CHECKOUT_SESSION_ID}';
		$cancel_url    = add_query_arg( 'agarwal_payment', 'cancelled', $return_base );

		$session = Agarwal_Stripe_Client_Factory::get()->create_checkout_session(
			array(
				'user_id'        => $user_id,
				'plan_id'        => $plan_id,
				'customer_email' => $user->user_email,
				'success_url'    => $success_url,
				'cancel_url'     => $cancel_url,
			)
		);

		if ( is_wp_error( $session ) ) {
			return $session;
		}

		agarwal_log_activity(
			'payments',
			'checkout_started',
			array(
				'actor_user_id' => $user_id,
				'object_type'   => 'checkout_session',
				'description'   => sprintf( 'Checkout started for plan %s (session %s)', $plan_id, $session->id ),
				'meta'          => array( 'plan_id' => $plan_id, 'session_id' => $session->id ),
			)
		);

		return $session->url;
	}
}
