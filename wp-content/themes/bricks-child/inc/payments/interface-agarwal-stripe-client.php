<?php
/**
 * Payments: Stripe client contract.
 *
 * Lets Agarwal_Checkout / the webhook handler work against either the real
 * Stripe PHP SDK-backed client or a fake/local one — this is what "build
 * against Stripe test-mode with mocked webhook payloads locally" means in
 * code. See Agarwal_Stripe_Client_Factory::get() for which one is active.
 */

defined( 'ABSPATH' ) || exit;

interface Agarwal_Stripe_Client_Interface {

	/**
	 * Create a Stripe Checkout Session (mode=subscription).
	 *
	 * @param array $args {
	 *     @type int    $user_id
	 *     @type string $plan_id
	 *     @type string $customer_email
	 *     @type string $success_url
	 *     @type string $cancel_url
	 * }
	 * @return object|WP_Error Object with at least ->id and ->url.
	 */
	public function create_checkout_session( array $args );

	/**
	 * @return object|WP_Error Stripe Subscription object.
	 */
	public function retrieve_subscription( $subscription_id );

	/**
	 * Verify and decode a raw webhook payload into an event object.
	 *
	 * @param string $payload    Raw request body.
	 * @param string $sig_header Value of the Stripe-Signature header.
	 * @return object|WP_Error Object with ->type and ->data->object.
	 */
	public function construct_webhook_event( $payload, $sig_header );
}
