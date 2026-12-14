<?php
/**
 * Payments: fake Stripe client for local dev/testing.
 *
 * Used automatically whenever the real SDK-backed client isn't available
 * (no vendor/autoload.php and/or no API keys — see
 * Agarwal_Stripe_Client_Factory::get()). construct_webhook_event() does
 * NOT verify a signature — this is specifically the "mocked webhook
 * payloads locally" path from ENVIRONMENT.md, safe only because it's never
 * selected once real keys/secret are configured.
 */

defined( 'ABSPATH' ) || exit;

class Agarwal_Stripe_Client_Fake implements Agarwal_Stripe_Client_Interface {

	/** Prefix for the per-session transient that backs the local mock-checkout page. */
	const SESSION_TRANSIENT_PREFIX = 'agarwal_mock_checkout_';
	const SESSION_TTL              = HOUR_IN_SECONDS;

	public function create_checkout_session( array $args ) {
		$id = 'cs_test_fake_' . wp_generate_password( 24, false );

		// The real Stripe Checkout page knows the user/plan/return URLs for
		// the session; locally there's no such page, so stash the same context
		// against the session id. Agarwal_Mock_Checkout reads this to render a
		// stand-in "pay / cancel" screen and to synthesize the
		// checkout.session.completed event Stripe would otherwise webhook back.
		set_transient(
			self::SESSION_TRANSIENT_PREFIX . $id,
			array(
				'user_id'     => isset( $args['user_id'] ) ? (int) $args['user_id'] : 0,
				'plan_id'     => isset( $args['plan_id'] ) ? (string) $args['plan_id'] : '',
				'success_url' => isset( $args['success_url'] ) ? (string) $args['success_url'] : home_url( '/' ),
				'cancel_url'  => isset( $args['cancel_url'] ) ? (string) $args['cancel_url'] : home_url( '/' ),
			),
			self::SESSION_TTL
		);

		return (object) array(
			'id'  => $id,
			'url' => add_query_arg( 'agarwal_mock_checkout', $id, home_url( '/' ) ),
		);
	}

	/**
	 * Test/dev helper — read back a stashed mock-checkout session by id.
	 *
	 * @return array|null ['user_id','plan_id','success_url','cancel_url'] or null if unknown/expired.
	 */
	public static function get_session( $session_id ) {
		$stored = get_transient( self::SESSION_TRANSIENT_PREFIX . $session_id );
		return is_array( $stored ) ? $stored : null;
	}

	/** Dev/QA helper — drop a stashed session once the mock checkout is done with it. */
	public static function forget_session( $session_id ) {
		delete_transient( self::SESSION_TRANSIENT_PREFIX . $session_id );
	}

	/** Prefix for the per-session transient behind the local mock event checkout. */
	const EVENT_SESSION_PREFIX = 'agarwal_mock_event_checkout_';

	/**
	 * Local stand-in for Agarwal_Stripe_Client::create_event_checkout_session().
	 * Agarwal_Event_Payments renders the "pay / cancel" screen for the URL.
	 */
	public function create_event_checkout_session( array $args ) {
		$id = 'cs_test_fake_ev_' . wp_generate_password( 24, false );

		set_transient( self::EVENT_SESSION_PREFIX . $id, $args, self::SESSION_TTL );

		return (object) array(
			'id'  => $id,
			'url' => add_query_arg( 'agarwal_mock_event_checkout', $id, home_url( '/' ) ),
		);
	}

	/** @return array|null The args the session was created with, or null if unknown/expired. */
	public static function get_event_session( $session_id ) {
		$stored = get_transient( self::EVENT_SESSION_PREFIX . $session_id );
		return is_array( $stored ) ? $stored : null;
	}

	public static function forget_event_session( $session_id ) {
		delete_transient( self::EVENT_SESSION_PREFIX . $session_id );
	}

	public function retrieve_subscription( $subscription_id ) {
		return (object) array(
			'id'                 => $subscription_id,
			'status'             => 'active',
			'current_period_end' => time() + YEAR_IN_SECONDS,
		);
	}

	public function construct_webhook_event( $payload, $sig_header ) {
		$decoded = json_decode( $payload );

		if ( JSON_ERROR_NONE !== json_last_error() || ! is_object( $decoded ) ) {
			return new WP_Error( 'invalid_payload', __( 'Could not decode the webhook payload.', 'bricks-child' ) );
		}

		return $decoded;
	}
}
