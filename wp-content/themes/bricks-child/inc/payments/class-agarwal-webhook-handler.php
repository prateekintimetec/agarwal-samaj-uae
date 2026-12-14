<?php
/**
 * Payments: Stripe webhook REST endpoint.
 *
 * POST /wp-json/agarwal/v1/stripe-webhook — unauthenticated by design
 * (Stripe webhooks carry no WP auth), secured instead by signature
 * verification inside the active Stripe client. Can't be exercised by a
 * real Stripe webhook delivery from this machine (no public URL yet — see
 * ENVIRONMENT.md); real testing happens after a Rocket.net deploy. Locally,
 * Agarwal_Membership_Sync::handle_event() is what's unit-tested directly
 * against mocked payloads — this class is a thin, deliberately untested
 * HTTP wrapper around it.
 */

defined( 'ABSPATH' ) || exit;

class Agarwal_Webhook_Handler {

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_route' ) );
	}

	public static function register_route() {
		register_rest_route(
			'agarwal/v1',
			'/stripe-webhook',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'handle' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	public static function handle( WP_REST_Request $request ) {
		$payload    = $request->get_body();
		$sig_header = $request->get_header( 'stripe-signature' );

		$event = Agarwal_Stripe_Client_Factory::get()->construct_webhook_event( $payload, $sig_header );

		if ( is_wp_error( $event ) ) {
			// Signature/parse failure — log it (this is the #1 thing to check
			// when real webhooks "aren't working": wrong AGARWAL_STRIPE_WEBHOOK_SECRET).
			agarwal_log_activity(
				'payments',
				'webhook_rejected',
				array(
					'actor_user_id' => 0,
					'object_type'   => 'stripe_webhook',
					'description'   => 'Stripe webhook rejected: ' . $event->get_error_message(),
				)
			);
			return new WP_REST_Response( array( 'error' => $event->get_error_message() ), 400 );
		}

		// Other modules (event registrations) claim their own checkout sessions
		// first; anything they don't recognise falls through to membership sync.
		$handled = (bool) apply_filters( 'agarwal_stripe_webhook_event', false, $event );

		if ( ! $handled ) {
			$handled = Agarwal_Membership_Sync::handle_event( $event );
		}

		if ( ! $handled && function_exists( 'error_log' ) ) {
			// Unrecognized event type — ACK with 200 so Stripe doesn't retry it
			// forever. Not audit-logged (Stripe/the CLI fan out dozens of event
			// types we don't act on); a debug-log line is enough.
			error_log( sprintf( '[Agarwal Stripe webhook] received but not handled: %s', $event->type ?? 'unknown' ) );
		}

		return new WP_REST_Response(
			array(
				'received' => true,
				'handled'  => (bool) $handled,
			),
			200
		);
	}
}
