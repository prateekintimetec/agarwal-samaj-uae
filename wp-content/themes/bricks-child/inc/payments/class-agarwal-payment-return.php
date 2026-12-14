<?php
/**
 * Payments: handle the browser coming back from the real Stripe hosted
 * Checkout page.
 *
 * Stripe redirects to `success_url` / `cancel_url` (set in Agarwal_Checkout)
 * — `/complete-your-registration/?agarwal_payment=success&session_id=cs_...`
 * or `...?agarwal_payment=cancelled`. The `checkout.session.completed`
 * webhook is still the source of truth for activation, but it can arrive a
 * beat after the redirect (or, locally, only while `stripe listen` is
 * running), so on the success return we also retrieve the session straight
 * from Stripe and activate from it if it's paid and not yet synced.
 *
 * Only wired up in real-Stripe mode. In local/mock mode the fake client
 * never emits these URLs — Agarwal_Mock_Checkout owns that path.
 */

defined( 'ABSPATH' ) || exit;

class Agarwal_Payment_Return {

	public static function init() {
		if ( ! class_exists( 'Agarwal_Stripe_Client' ) || ! Agarwal_Stripe_Client::is_available() ) {
			return;
		}

		add_action( 'template_redirect', array( __CLASS__, 'maybe_handle' ) );
	}

	private static function register_url() {
		if ( class_exists( 'Agarwal_Membership_CTA' ) ) {
			return Agarwal_Membership_CTA::register_url();
		}
		return home_url( '/complete-your-registration/' );
	}

	/**
	 * A member whose session lapsed on the round trip to Stripe's hosted
	 * Checkout page and back must never land on wp-login.php (client demo
	 * feedback) — send them to /membership/'s own embedded login form
	 * instead, carrying this exact return URL (with its session_id) as the
	 * post-login destination so checkout reconciliation still runs once
	 * they're back in.
	 */
	private static function redirect_to_login() {
		wp_safe_redirect( self::login_redirect_url( wp_unslash( $_SERVER['REQUEST_URI'] ?? '/' ) ) );
	}

	/**
	 * @param string $current_request_uri The request being bounced (e.g. `$_SERVER['REQUEST_URI']`).
	 * @return string /membership/ (or the agarwal_member_account_url override), carrying
	 *                $current_request_uri as its own `redirect_to`. Pure — no redirect/exit
	 *                — so it's directly unit-testable.
	 */
	public static function login_redirect_url( $current_request_uri ) {
		$current_url = home_url( esc_url_raw( $current_request_uri ) );
		$login_url   = apply_filters( 'agarwal_member_account_url', home_url( '/membership/' ) );

		return add_query_arg( 'redirect_to', rawurlencode( $current_url ), $login_url );
	}

	public static function maybe_handle() {
		$status = isset( $_GET['agarwal_payment'] ) ? sanitize_key( wp_unslash( $_GET['agarwal_payment'] ) ) : '';
		if ( '' === $status ) {
			return;
		}

		if ( ! is_user_logged_in() ) {
			self::redirect_to_login();
			exit;
		}

		if ( 'cancelled' === $status ) {
			wp_safe_redirect( add_query_arg( 'agarwal_step', 'checkout_cancelled', self::register_url() ) );
			exit;
		}

		if ( 'success' !== $status ) {
			return;
		}

		$user_id    = get_current_user_id();
		$session_id = isset( $_GET['session_id'] ) ? sanitize_text_field( wp_unslash( $_GET['session_id'] ) ) : '';

		// Webhook already synced it (or a previous return did) — nothing to do.
		if ( class_exists( 'Agarwal_Membership' ) && Agarwal_Membership::has_active( $user_id ) ) {
			wp_safe_redirect( add_query_arg( 'agarwal_step', 'membership_active', self::register_url() ) );
			exit;
		}

		$reconciled = false;

		if ( $session_id && 0 === strpos( $session_id, 'cs_' ) ) {
			$client = Agarwal_Stripe_Client_Factory::get();

			if ( method_exists( $client, 'retrieve_checkout_session' ) ) {
				$session = $client->retrieve_checkout_session( $session_id );

				if ( ! is_wp_error( $session )
					&& isset( $session->metadata->user_id )
					&& (int) $session->metadata->user_id === (int) $user_id
					&& in_array( ( $session->payment_status ?? '' ), array( 'paid', 'no_payment_required' ), true )
				) {
					Agarwal_Membership_Sync::activate_from_checkout_session( $session );
					$reconciled = true;
				}
			}
		}

		$step = $reconciled ? 'membership_active' : 'payment_processing';
		wp_safe_redirect( add_query_arg( 'agarwal_step', $step, self::register_url() ) );
		exit;
	}
}
