<?php
/**
 * Payments: at-a-glance Stripe connection status for administrators.
 *
 * Shows a wp-admin notice: whether AGARWAL_STRIPE_SECRET_KEY /
 * AGARWAL_STRIPE_WEBHOOK_SECRET are set, and — if the secret key is set —
 * the result of a live `\Stripe\Account::retrieve()` (account id, test/live
 * mode). The API result is cached for 5 minutes so it isn't hit on every
 * admin page load. Purely informational; nothing here changes behaviour.
 */

defined( 'ABSPATH' ) || exit;

class Agarwal_Stripe_Status {

	const CACHE_KEY = 'agarwal_stripe_status';
	const CACHE_TTL = 5 * MINUTE_IN_SECONDS;

	public static function init() {
		add_action( 'admin_notices', array( __CLASS__, 'render_notice' ) );
		// Drop the cached ping whenever the secret constant changes value.
		add_action( 'admin_init', array( __CLASS__, 'bust_cache_if_key_changed' ) );
	}

	/**
	 * @return array {
	 *   @type bool        $secret_set
	 *   @type bool        $webhook_secret_set
	 *   @type bool        $sdk_loaded
	 *   @type string      $mode        'test' | 'live' | ''
	 *   @type array|WP_Error|null $account  ping() result, or null if not attempted
	 * }
	 */
	public static function get( $force = false ) {
		if ( ! $force ) {
			$cached = get_transient( self::CACHE_KEY );
			if ( is_array( $cached ) ) {
				return $cached;
			}
		}

		$secret_set  = defined( 'AGARWAL_STRIPE_SECRET_KEY' ) && AGARWAL_STRIPE_SECRET_KEY;
		$webhook_set = defined( 'AGARWAL_STRIPE_WEBHOOK_SECRET' ) && AGARWAL_STRIPE_WEBHOOK_SECRET;
		$sdk_loaded  = class_exists( '\\Stripe\\StripeClient' );

		$status = array(
			'secret_set'         => (bool) $secret_set,
			'webhook_secret_set' => (bool) $webhook_set,
			'sdk_loaded'         => $sdk_loaded,
			'mode'               => $secret_set ? ( 0 === strpos( AGARWAL_STRIPE_SECRET_KEY, 'sk_live_' ) ? 'live' : 'test' ) : '',
			'account'            => null,
		);

		if ( $secret_set && $sdk_loaded && Agarwal_Stripe_Client::is_available() ) {
			$status['account'] = ( new Agarwal_Stripe_Client() )->ping();
		}

		set_transient( self::CACHE_KEY, $status, self::CACHE_TTL );
		return $status;
	}

	public static function bust_cache_if_key_changed() {
		$fingerprint = ( defined( 'AGARWAL_STRIPE_SECRET_KEY' ) ? md5( AGARWAL_STRIPE_SECRET_KEY ) : 'none' )
			. ':' . ( defined( 'AGARWAL_STRIPE_WEBHOOK_SECRET' ) ? md5( AGARWAL_STRIPE_WEBHOOK_SECRET ) : 'none' );

		if ( get_option( 'agarwal_stripe_key_fingerprint' ) !== $fingerprint ) {
			update_option( 'agarwal_stripe_key_fingerprint', $fingerprint, false );
			delete_transient( self::CACHE_KEY );
		}
	}

	public static function render_notice() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$s = self::get();

		// Fully wired and reachable — quiet success, only on the Tools page.
		if ( $s['secret_set'] && $s['webhook_secret_set'] && is_array( $s['account'] ) ) {
			$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
			if ( ! $screen || 'tools' !== $screen->id ) {
				return;
			}
			printf(
				'<div class="notice notice-success"><p><strong>Agarwal Stripe:</strong> connected in <strong>%s mode</strong> (account %s%s). Webhook secret is set.</p></div>',
				esc_html( $s['mode'] ),
				esc_html( $s['account']['id'] ),
				$s['account']['name'] ? esc_html( ' — ' . $s['account']['name'] ) : ''
			);
			return;
		}

		// Nothing configured — say nothing (mock/local mode is a valid state).
		if ( ! $s['secret_set'] && ! $s['webhook_secret_set'] ) {
			return;
		}

		// Partially configured or erroring — surface it everywhere in admin.
		$lines = array();
		$lines[] = $s['secret_set'] ? 'secret key set (' . esc_html( $s['mode'] ) . ' mode)' : '<strong>secret key missing</strong>';
		$lines[] = $s['webhook_secret_set'] ? 'webhook signing secret set' : '<strong>webhook signing secret missing</strong>';
		if ( ! $s['sdk_loaded'] ) {
			$lines[] = '<strong>Stripe PHP SDK not loaded</strong> (run composer install in the child theme)';
		}
		if ( is_wp_error( $s['account'] ) ) {
			$lines[] = '<strong>API check failed:</strong> ' . esc_html( $s['account']->get_error_message() );
		}

		printf(
			'<div class="notice notice-warning"><p><strong>Agarwal Stripe — setup incomplete:</strong> %s.</p></div>',
			wp_kses_post( implode( '; ', $lines ) )
		);
	}
}
