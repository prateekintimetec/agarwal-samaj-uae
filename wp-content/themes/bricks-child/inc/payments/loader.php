<?php
/**
 * Payments module loader.
 *
 * Owns: /inc/payments/*, wp_agarwal_memberships / wp_agarwal_payments
 * reads/writes (tables created by the Foundation module).
 * See Agarwal_Samaj_Phase2_Multi_Session_Orchestration.md, Section 2.
 */

defined( 'ABSPATH' ) || exit;

// Composer-vendored dependencies (stripe/stripe-php). Guarded — see
// class-agarwal-stripe-client.php::is_available(), which the rest of this
// module already checks before touching any \Stripe\* class.
if ( file_exists( __DIR__ . '/../../vendor/autoload.php' ) ) {
	require_once __DIR__ . '/../../vendor/autoload.php';
}

require_once __DIR__ . '/class-agarwal-payments-switch.php';
require_once __DIR__ . '/class-agarwal-plans.php';
require_once __DIR__ . '/interface-agarwal-stripe-client.php';
require_once __DIR__ . '/class-agarwal-stripe-client-fake.php';
require_once __DIR__ . '/class-agarwal-stripe-client.php';
require_once __DIR__ . '/class-agarwal-stripe-client-factory.php';
require_once __DIR__ . '/class-agarwal-membership.php';
require_once __DIR__ . '/class-agarwal-membership-sync.php';
require_once __DIR__ . '/class-agarwal-checkout.php';
require_once __DIR__ . '/class-agarwal-webhook-handler.php';
require_once __DIR__ . '/class-agarwal-mock-checkout.php';
require_once __DIR__ . '/class-agarwal-payment-return.php';
require_once __DIR__ . '/class-agarwal-billing-portal.php';
require_once __DIR__ . '/class-agarwal-payment-shortcodes.php';
require_once __DIR__ . '/class-agarwal-stripe-status.php';

Agarwal_Webhook_Handler::init();
Agarwal_Mock_Checkout::init();
Agarwal_Payment_Return::init();
Agarwal_Billing_Portal::init();
Agarwal_Payment_Shortcodes::init();

if ( is_admin() ) {
	Agarwal_Stripe_Status::init();
}
