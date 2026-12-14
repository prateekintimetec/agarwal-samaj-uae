<?php
/**
 * Payments: picks the real or fake Stripe client.
 */

defined( 'ABSPATH' ) || exit;

class Agarwal_Stripe_Client_Factory {

	/**
	 * @return Agarwal_Stripe_Client_Interface
	 */
	public static function get() {
		$client = Agarwal_Stripe_Client::is_available() ? new Agarwal_Stripe_Client() : new Agarwal_Stripe_Client_Fake();

		return apply_filters( 'agarwal_stripe_client', $client );
	}
}
