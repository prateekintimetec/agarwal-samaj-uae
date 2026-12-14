<?php
/**
 * Payments: real Stripe PHP SDK-backed client.
 *
 * Requires the official `stripe/stripe-php` package (see composer.json in
 * the theme root) via `vendor/autoload.php`, plus AGARWAL_STRIPE_SECRET_KEY
 * / AGARWAL_STRIPE_WEBHOOK_SECRET defined in wp-config.php. Neither is
 * present in this dev environment yet (no Composer installed on this
 * machine — see this module's session log) — is_available() reports that,
 * and Agarwal_Stripe_Client_Factory falls back to the fake client until
 * both are in place. Never hardcode credentials here.
 */

defined( 'ABSPATH' ) || exit;

class Agarwal_Stripe_Client implements Agarwal_Stripe_Client_Interface {

	/** @var \Stripe\StripeClient */
	private $client;

	public static function is_available() {
		return class_exists( '\\Stripe\\StripeClient' )
			&& defined( 'AGARWAL_STRIPE_SECRET_KEY' ) && AGARWAL_STRIPE_SECRET_KEY;
	}

	public function __construct() {
		if ( ! self::is_available() ) {
			throw new RuntimeException( 'Stripe PHP SDK / AGARWAL_STRIPE_SECRET_KEY not available. Check Agarwal_Stripe_Client::is_available() before constructing.' );
		}

		$this->client = new \Stripe\StripeClient( AGARWAL_STRIPE_SECRET_KEY );
	}

	public function create_checkout_session( array $args ) {
		$plan = Agarwal_Plans::get( $args['plan_id'] );
		if ( ! $plan ) {
			return new WP_Error( 'invalid_plan', __( 'That membership plan no longer exists.', 'bricks-child' ) );
		}

		try {
			return $this->client->checkout->sessions->create(
				array(
					'mode'                 => 'subscription',
					'customer_email'       => $args['customer_email'],
					'client_reference_id'  => (string) $args['user_id'],
					'success_url'          => $args['success_url'],
					'cancel_url'           => $args['cancel_url'],
					'line_items'           => array(
						array(
							'quantity'   => 1,
							'price_data' => array(
								'currency'    => strtolower( $plan['currency'] ),
								'unit_amount' => (int) round( $plan['amount'] * 100 ),
								'recurring'   => array( 'interval' => $plan['interval'] ),
								'product_data' => array( 'name' => $plan['name'] ),
							),
						),
					),
					'metadata'             => array( 'user_id' => (string) $args['user_id'], 'plan_id' => $plan['id'] ),
					'subscription_data'    => array(
						'metadata' => array( 'user_id' => (string) $args['user_id'], 'plan_id' => $plan['id'] ),
					),
				)
			);
		} catch ( \Stripe\Exception\ApiErrorException $e ) {
			return new WP_Error( 'stripe_error', $e->getMessage() );
		}
	}

	/**
	 * One-off Checkout Session (mode=payment) for an event registration.
	 * Deliberately not on Agarwal_Stripe_Client_Interface (membership code and
	 * its test doubles implement that); callers check method_exists().
	 *
	 * @param array $args {
	 *     @type int    $registration_id
	 *     @type int    $event_id
	 *     @type string $event_title
	 *     @type string $customer_email
	 *     @type float  $unit_amount    Price per person.
	 *     @type int    $quantity       Number of people.
	 *     @type string $currency
	 *     @type string $success_url, $cancel_url
	 * }
	 * @return object|WP_Error Object with ->id and ->url.
	 */
	public function create_event_checkout_session( array $args ) {
		$meta = array(
			'type'            => 'event_registration',
			'registration_id' => (string) $args['registration_id'],
			'event_id'        => (string) $args['event_id'],
		);

		try {
			return $this->client->checkout->sessions->create(
				array(
					'mode'                => 'payment',
					'customer_email'      => $args['customer_email'],
					'client_reference_id' => 'evreg_' . $args['registration_id'],
					'success_url'         => $args['success_url'],
					'cancel_url'          => $args['cancel_url'],
					'expires_at'          => time() + HOUR_IN_SECONDS,
					'line_items'          => array(
						array(
							'quantity'   => (int) $args['quantity'],
							'price_data' => array(
								'currency'     => strtolower( $args['currency'] ),
								'unit_amount'  => (int) round( $args['unit_amount'] * 100 ),
								'product_data' => array( 'name' => $args['event_title'] . ' - registration' ),
							),
						),
					),
					'metadata'            => $meta,
					'payment_intent_data' => array( 'metadata' => $meta ),
				)
			);
		} catch ( \Stripe\Exception\ApiErrorException $e ) {
			return new WP_Error( 'stripe_error', $e->getMessage() );
		}
	}

	public function retrieve_subscription( $subscription_id ) {
		try {
			return $this->client->subscriptions->retrieve( $subscription_id );
		} catch ( \Stripe\Exception\ApiErrorException $e ) {
			return new WP_Error( 'stripe_error', $e->getMessage() );
		}
	}

	/**
	 * Retrieve a Checkout Session — used by Agarwal_Payment_Return to
	 * reconcile the success page against Stripe without waiting on the
	 * webhook. Not expanded: `->subscription` / `->customer` come back as id
	 * strings, matching the shape the webhook `checkout.session.completed`
	 * object has (which Agarwal_Membership_Sync expects).
	 *
	 * @return \Stripe\Checkout\Session|WP_Error
	 */
	public function retrieve_checkout_session( $session_id ) {
		try {
			return $this->client->checkout->sessions->retrieve( $session_id );
		} catch ( \Stripe\Exception\ApiErrorException $e ) {
			return new WP_Error( 'stripe_error', $e->getMessage() );
		}
	}

	/**
	 * Create a Stripe Billing (Customer) Portal session — the hosted page
	 * where a member can cancel their subscription, switch to
	 * cancel-at-period-end, update their card, and download invoices.
	 *
	 * Requires the portal to have been configured once in the Stripe
	 * Dashboard (Settings → Billing → Customer portal → Save) — otherwise
	 * Stripe returns "default configuration has not been created".
	 *
	 * @return \Stripe\BillingPortal\Session|WP_Error  ->url is where to send the member.
	 */
	public function create_billing_portal_session( $customer_id, $return_url ) {
		if ( ! $customer_id ) {
			return new WP_Error( 'no_customer', __( 'No Stripe customer is linked to this membership yet.', 'bricks-child' ) );
		}

		try {
			return $this->client->billingPortal->sessions->create(
				array(
					'customer'   => $customer_id,
					'return_url' => $return_url,
				)
			);
		} catch ( \Stripe\Exception\ApiErrorException $e ) {
			return new WP_Error( 'stripe_error', $e->getMessage() );
		}
	}

	/**
	 * Lightweight connectivity/credential check — retrieves the Stripe
	 * account the secret key belongs to.
	 *
	 * @return array|WP_Error { id, livemode, business/display name if set }
	 */
	public function ping() {
		try {
			$account = $this->client->accounts->retrieve();
			return array(
				'id'      => $account->id,
				'mode'    => ( 0 === strpos( AGARWAL_STRIPE_SECRET_KEY, 'sk_live_' ) ) ? 'live' : 'test',
				'name'    => $account->business_profile->name ?? ( $account->settings->dashboard->display_name ?? '' ),
				'country' => $account->country ?? '',
			);
		} catch ( \Stripe\Exception\ApiErrorException $e ) {
			return new WP_Error( 'stripe_error', $e->getMessage() );
		}
	}

	public function construct_webhook_event( $payload, $sig_header ) {
		if ( ! defined( 'AGARWAL_STRIPE_WEBHOOK_SECRET' ) || ! AGARWAL_STRIPE_WEBHOOK_SECRET ) {
			return new WP_Error( 'webhook_secret_missing', __( 'Stripe webhook signing secret is not configured.', 'bricks-child' ) );
		}

		try {
			return \Stripe\Webhook::constructEvent( $payload, $sig_header, AGARWAL_STRIPE_WEBHOOK_SECRET );
		} catch ( \UnexpectedValueException $e ) {
			return new WP_Error( 'invalid_payload', $e->getMessage() );
		} catch ( \Stripe\Exception\SignatureVerificationException $e ) {
			return new WP_Error( 'invalid_signature', $e->getMessage() );
		}
	}
}
