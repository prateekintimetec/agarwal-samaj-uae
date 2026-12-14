<?php
/**
 * Onboarding: WhatsApp OTP client.
 *
 * Sends the OTP as an approved WhatsApp template message through the
 * WhatsApp Biz API (POST /v1/public/message/). That API only delivers
 * messages, it has no "verify" endpoint, so this client generates the code,
 * keeps only a hash of it (transient, short expiry, attempt-limited) and
 * checks submissions itself.
 *
 * Inert until the constants below are defined (see Agarwal_OTP::get_client(),
 * which falls back to the fake client otherwise). Define them in
 * wp-config.php, never hardcode credentials here:
 *   AGARWAL_WHATSAPP_API_KEY        API key from the provider's Developer Settings.
 *   AGARWAL_WHATSAPP_TEMPLATE_NAME  Name of the approved AUTHENTICATION template.
 * Optional:
 *   AGARWAL_WHATSAPP_TEMPLATE_LANG  Template language code (default 'en').
 *   AGARWAL_WHATSAPP_TEMPLATE_BUTTON  true if the template has a "Copy code"
 *                                     button, which needs the code passed again.
 */

defined( 'ABSPATH' ) || exit;

class Agarwal_OTP_Client_WhatsApp implements Agarwal_OTP_Client_Interface {

	const API_URL          = 'https://api.whatsappbiz.com/v1/public/message/';
	const TRANSIENT_PREFIX = 'agarwal_otp_wa_';
	const EXPIRY_SECONDS   = 600;
	const MAX_ATTEMPTS     = 5;

	public static function is_configured() {
		return defined( 'AGARWAL_WHATSAPP_API_KEY' ) && AGARWAL_WHATSAPP_API_KEY
			&& defined( 'AGARWAL_WHATSAPP_TEMPLATE_NAME' ) && AGARWAL_WHATSAPP_TEMPLATE_NAME;
	}

	public function send( $phone ) {
		if ( ! self::is_configured() ) {
			return new WP_Error( 'whatsapp_not_configured', __( 'WhatsApp verification is not configured yet.', 'bricks-child' ) );
		}

		$code = (string) wp_rand( 100000, 999999 );

		$template = array(
			'name'         => AGARWAL_WHATSAPP_TEMPLATE_NAME,
			'languageCode' => defined( 'AGARWAL_WHATSAPP_TEMPLATE_LANG' ) && AGARWAL_WHATSAPP_TEMPLATE_LANG ? AGARWAL_WHATSAPP_TEMPLATE_LANG : 'en',
			'bodyValues'   => array( $code ),
		);

		if ( defined( 'AGARWAL_WHATSAPP_TEMPLATE_BUTTON' ) && AGARWAL_WHATSAPP_TEMPLATE_BUTTON ) {
			$template['buttonValues'] = array( '0' => array( $code ) );
		}

		$result = $this->request(
			array(
				'fullPhoneNumber' => ltrim( $phone, '+' ),
				'callbackData'    => 'agarwal_otp',
				'type'            => 'Template',
				'template'        => $template,
			)
		);

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		// Stored only after the provider accepted the message, so a failed
		// send never leaves a usable code behind.
		set_transient(
			self::TRANSIENT_PREFIX . md5( $phone ),
			array(
				'hash'     => wp_hash_password( $code ),
				'attempts' => 0,
			),
			self::EXPIRY_SECONDS
		);

		return true;
	}

	public function check( $phone, $code ) {
		$key    = self::TRANSIENT_PREFIX . md5( $phone );
		$stored = get_transient( $key );

		if ( ! is_array( $stored ) || empty( $stored['hash'] ) ) {
			return new WP_Error( 'invalid_code', __( 'This code has expired. Please request a new one.', 'bricks-child' ) );
		}

		if ( (int) $stored['attempts'] >= self::MAX_ATTEMPTS ) {
			delete_transient( $key );
			return new WP_Error( 'invalid_code', __( 'Too many incorrect attempts. Please request a new code.', 'bricks-child' ) );
		}

		if ( ! wp_check_password( trim( (string) $code ), $stored['hash'] ) ) {
			$stored['attempts'] = (int) $stored['attempts'] + 1;
			set_transient( $key, $stored, self::EXPIRY_SECONDS );
			return new WP_Error( 'invalid_code', __( 'That code is incorrect. Please try again.', 'bricks-child' ) );
		}

		delete_transient( $key );

		return true;
	}

	/**
	 * @return array|WP_Error Decoded JSON body on 2xx, WP_Error otherwise.
	 */
	private function request( array $body ) {
		$result = wp_remote_post(
			self::API_URL,
			array(
				'timeout' => 15,
				'headers' => array(
					'Authorization' => 'Basic ' . AGARWAL_WHATSAPP_API_KEY,
					'Content-Type'  => 'application/json',
				),
				'body'    => wp_json_encode( $body ),
			)
		);

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$status  = wp_remote_retrieve_response_code( $result );
		$decoded = json_decode( wp_remote_retrieve_body( $result ), true );

		if ( $status < 200 || $status >= 300 || ( is_array( $decoded ) && isset( $decoded['result'] ) && ! $decoded['result'] ) ) {
			$message = is_array( $decoded ) && ! empty( $decoded['message'] ) ? $decoded['message'] : __( 'WhatsApp request failed.', 'bricks-child' );
			return new WP_Error( 'whatsapp_error', $message, array( 'status' => $status ) );
		}

		return is_array( $decoded ) ? $decoded : array();
	}
}
