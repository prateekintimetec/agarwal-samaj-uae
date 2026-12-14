<?php
/**
 * Onboarding: the one on/off switch for WhatsApp mobile-number verification.
 *
 * While OFF (the default) the join form just collects the mobile number — no
 * "Send Code" / "Verify" step, no WhatsApp message — and the number is stored
 * unverified. Email confirmation is then the only ownership check (see
 * Agarwal_Email_Verification, required before payment). None of the OTP code
 * (clients, Agarwal_OTP, the verify endpoints) is removed; switching ON
 * restores the WhatsApp flow as-is.
 *
 * To switch ON once Meta has approved the WhatsApp sender, add to wp-config.php:
 *   define( 'AGARWAL_WHATSAPP_VERIFICATION_ENABLED', true );
 * (or return true from the `agarwal_whatsapp_verification_enabled` filter).
 *
 * Callers that may run without this module loaded (e.g. unit-test bootstraps)
 * should go through Agarwal_Quick_Registration::whatsapp_enabled(), which
 * treats a missing switch as "WhatsApp on", i.e. the original behaviour.
 */

defined( 'ABSPATH' ) || exit;

class Agarwal_WhatsApp_Switch {

	/** @return bool Whether mobile numbers are verified by WhatsApp OTP. */
	public static function enabled() {
		$on = defined( 'AGARWAL_WHATSAPP_VERIFICATION_ENABLED' ) && AGARWAL_WHATSAPP_VERIFICATION_ENABLED;

		return (bool) apply_filters( 'agarwal_whatsapp_verification_enabled', $on );
	}
}
