<?php
/**
 * Payments: local stand-in for the hosted Stripe Checkout page.
 *
 * Only active when the fake Stripe client is in use (no real
 * AGARWAL_STRIPE_SECRET_KEY — see Agarwal_Stripe_Client::is_available()).
 * Once real keys are configured this whole class self-disables and the
 * browser goes to the genuine Stripe Checkout URL instead.
 *
 * Why this exists: Agarwal_Checkout::start() -> the fake client returns a
 * URL like `/?agarwal_mock_checkout=cs_test_fake_...`. Nothing used to
 * handle that query var, so WordPress just served the home page and the
 * onboarding step never advanced past 'plan' (that only happens on the
 * `checkout.session.completed` webhook, which can't reach this machine).
 * This class renders a real "pay / cancel" screen for that URL and, on
 * "pay", synthesizes the same checkout.session.completed (+ invoice.paid)
 * events Stripe would have webhooked back, so the local flow completes
 * end-to-end.
 */

defined( 'ABSPATH' ) || exit;

class Agarwal_Mock_Checkout {

	const QUERY_VAR      = 'agarwal_mock_checkout';
	const NONCE_COMPLETE = 'agarwal_mock_checkout_complete';
	const NONCE_CANCEL   = 'agarwal_mock_checkout_cancel';

	public static function init() {
		// Real Stripe configured -> the browser never lands here; don't register anything.
		if ( class_exists( 'Agarwal_Stripe_Client' ) && Agarwal_Stripe_Client::is_available() ) {
			return;
		}

		// Safety net: never expose the "Simulate successful payment" stand-in on
		// a production site. If real keys somehow aren't set there (bad deploy),
		// members get a plain error from Agarwal_Checkout instead of a fake
		// pay screen. Local/staging keep the stand-in.
		if ( function_exists( 'wp_get_environment_type' ) && 'production' === wp_get_environment_type() ) {
			return;
		}

		add_action( 'template_redirect', array( __CLASS__, 'maybe_render_landing' ) );
		add_action( 'admin_post_agarwal_mock_checkout_complete', array( __CLASS__, 'handle_complete' ) );
		add_action( 'admin_post_agarwal_mock_checkout_cancel', array( __CLASS__, 'handle_cancel' ) );
	}

	/** True when this request is a mock-checkout landing (`?agarwal_mock_checkout=<id>`). */
	private static function requested_session_id() {
		return isset( $_GET[ self::QUERY_VAR ] ) ? sanitize_text_field( wp_unslash( $_GET[ self::QUERY_VAR ] ) ) : '';
	}

	public static function maybe_render_landing() {
		$session_id = self::requested_session_id();
		if ( '' === $session_id ) {
			return;
		}

		if ( ! is_user_logged_in() ) {
			self::redirect_to_login();
			exit;
		}

		$session = Agarwal_Stripe_Client_Fake::get_session( $session_id );
		$user_id = get_current_user_id();

		if ( ! $session || (int) $session['user_id'] !== (int) $user_id ) {
			self::render_page(
				__( 'Checkout session not found', 'bricks-child' ),
				'<p>' . esc_html__( 'This mock checkout link has expired or was not created for your account. Please start again from the plan selection screen.', 'bricks-child' ) . '</p>'
				. '<p><a class="agarwal-btn" href="' . esc_url( self::register_url() ) . '">' . esc_html__( 'Back to registration', 'bricks-child' ) . '</a></p>'
			);
			exit;
		}

		$plan = Agarwal_Plans::get( $session['plan_id'] );
		if ( ! $plan ) {
			self::render_page(
				__( 'Plan unavailable', 'bricks-child' ),
				'<p>' . esc_html__( 'That membership plan is no longer available. Please choose another.', 'bricks-child' ) . '</p>'
				. '<p><a class="agarwal-btn" href="' . esc_url( self::register_url() ) . '">' . esc_html__( 'Back to registration', 'bricks-child' ) . '</a></p>'
			);
			exit;
		}

		$price = number_format( (float) $plan['amount'], 2 ) . ' ' . $plan['currency'] . ' / ' . $plan['interval'];

		ob_start();
		?>
		<p class="agarwal-form-notice agarwal-form-notice--info">
			<?php esc_html_e( 'Test mode — no real payment is taken. This screen stands in for the Stripe Checkout page while Stripe keys are not configured.', 'bricks-child' ); ?>
		</p>
		<div class="agarwal-plan-card">
			<div class="agarwal-plan-card__info">
				<h3><?php echo esc_html( $plan['name'] ); ?></h3>
				<div class="agarwal-plan-card__price"><?php echo esc_html( $price ); ?></div>
			</div>
		</div>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="agarwal_mock_checkout_complete">
			<input type="hidden" name="agarwal_session_id" value="<?php echo esc_attr( $session_id ); ?>">
			<?php wp_nonce_field( self::NONCE_COMPLETE ); ?>
			<button type="submit" class="agarwal-btn"><?php esc_html_e( 'Simulate successful payment', 'bricks-child' ); ?></button>
		</form>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="agarwal_mock_checkout_cancel">
			<input type="hidden" name="agarwal_session_id" value="<?php echo esc_attr( $session_id ); ?>">
			<?php wp_nonce_field( self::NONCE_CANCEL ); ?>
			<button type="submit" class="agarwal-btn agarwal-btn--ghost"><?php esc_html_e( 'Cancel', 'bricks-child' ); ?></button>
		</form>
		<?php
		self::render_page( __( 'Mock Checkout', 'bricks-child' ), ob_get_clean() );
		exit;
	}

	public static function handle_complete() {
		self::require_login_and_nonce( self::NONCE_COMPLETE );

		$user_id    = get_current_user_id();
		$session_id = isset( $_POST['agarwal_session_id'] ) ? sanitize_text_field( wp_unslash( $_POST['agarwal_session_id'] ) ) : '';

		$done = self::complete_session( $user_id, $session_id );

		if ( is_wp_error( $done ) ) {
			wp_safe_redirect( self::register_url() );
			exit;
		}

		wp_safe_redirect( add_query_arg( 'agarwal_step', 'membership_active', self::register_url() ) );
		exit;
	}

	/**
	 * Apply a completed mock checkout: synthesize the same
	 * checkout.session.completed (+ invoice.paid) events Stripe would webhook
	 * back for this session, so Agarwal_Membership_Sync activates the
	 * membership, records the payment, promotes the role and advances
	 * onboarding to 'complete'. HTTP-agnostic so it's unit-testable.
	 *
	 * @return true|WP_Error
	 */
	public static function complete_session( $user_id, $session_id ) {
		$user_id = (int) $user_id;
		$session = Agarwal_Stripe_Client_Fake::get_session( $session_id );

		if ( ! $session || (int) $session['user_id'] !== $user_id ) {
			return new WP_Error( 'unknown_session', __( 'This mock checkout session is not valid for your account.', 'bricks-child' ) );
		}

		$plan            = Agarwal_Plans::get( $session['plan_id'] );
		$subscription_id = 'sub_mock_' . wp_generate_password( 16, false );
		$invoice_id      = 'in_mock_' . wp_generate_password( 16, false );
		$amount_fils     = $plan ? (int) round( (float) $plan['amount'] * 100 ) : 0;
		$currency        = $plan ? strtolower( $plan['currency'] ) : 'aed';

		// The exact shape Agarwal_Membership_Sync expects — decoded-JSON-style
		// nested objects, matching what a real Stripe webhook payload becomes.
		Agarwal_Membership_Sync::handle_event(
			self::event(
				'checkout.session.completed',
				array(
					'id'           => $session_id,
					'subscription' => $subscription_id,
					'metadata'     => array( 'user_id' => (string) $user_id, 'plan_id' => $session['plan_id'] ),
				)
			)
		);

		Agarwal_Membership_Sync::handle_event(
			self::event(
				'invoice.paid',
				array(
					'id'             => $invoice_id,
					'subscription'   => $subscription_id,
					'amount_paid'    => $amount_fils,
					'currency'       => $currency,
					'payment_intent' => 'pi_mock_' . wp_generate_password( 16, false ),
					'metadata'       => array( 'user_id' => (string) $user_id ),
				)
			)
		);

		Agarwal_Stripe_Client_Fake::forget_session( $session_id );

		agarwal_log_activity(
			'payments',
			'mock_checkout_completed',
			array(
				'actor_user_id' => $user_id,
				'object_type'   => 'checkout_session',
				'description'   => sprintf( 'Mock checkout completed for user #%d (session %s)', $user_id, $session_id ),
				'meta'          => array( 'plan_id' => $session['plan_id'], 'session_id' => $session_id ),
			)
		);

		return true;
	}

	public static function handle_cancel() {
		self::require_login_and_nonce( self::NONCE_CANCEL );

		$session_id = isset( $_POST['agarwal_session_id'] ) ? sanitize_text_field( wp_unslash( $_POST['agarwal_session_id'] ) ) : '';
		if ( '' !== $session_id ) {
			Agarwal_Stripe_Client_Fake::forget_session( $session_id );
		}

		wp_safe_redirect( add_query_arg( 'agarwal_step', 'checkout_cancelled', self::register_url() ) );
		exit;
	}

	// -- helpers ---------------------------------------------------------

	private static function event( $type, array $object ) {
		return json_decode( wp_json_encode( array( 'type' => $type, 'data' => array( 'object' => $object ) ) ) );
	}

	private static function register_url() {
		if ( class_exists( 'Agarwal_Membership_CTA' ) ) {
			return Agarwal_Membership_CTA::register_url();
		}
		return home_url( '/complete-your-registration/' );
	}

	/**
	 * A member whose session lapsed en route to this mock checkout stand-in
	 * must never land on wp-login.php (client demo feedback, same fix as
	 * Agarwal_Payment_Return's real-Stripe equivalent) — send them to
	 * /membership/'s own embedded login form, carrying this exact URL back
	 * as the post-login destination.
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

	private static function require_login_and_nonce( $nonce_action ) {
		if ( ! is_user_logged_in() ) {
			wp_die( esc_html__( 'You must be logged in to do this.', 'bricks-child' ), 403 );
		}
		if ( ! isset( $_POST['_wpnonce'] ) || ! wp_verify_nonce( wp_unslash( $_POST['_wpnonce'] ), $nonce_action ) ) {
			wp_die( esc_html__( 'Security check failed. Please go back and try again.', 'bricks-child' ), 403 );
		}
	}

	/**
	 * Renders a minimal themed page (site header/footer + a branded card) and
	 * leaves the caller to exit. $body_html is built by this class with all
	 * dynamic values already escaped — it is echoed as-is (it contains a
	 * <form>, so it can't go through wp_kses_post()).
	 */
	private static function render_page( $title, $body_html ) {
		$theme_uri = get_stylesheet_directory_uri();
		$theme_dir = get_stylesheet_directory();
		wp_enqueue_style( 'agarwal-onboarding', $theme_uri . '/inc/onboarding/assets/onboarding.css', array(), filemtime( $theme_dir . '/inc/onboarding/assets/onboarding.css' ) );
		wp_enqueue_style( 'agarwal-payments', $theme_uri . '/inc/payments/assets/payments.css', array(), filemtime( $theme_dir . '/inc/payments/assets/payments.css' ) );

		status_header( 200 );
		get_header();
		?>
		<main id="brx-content" class="agarwal-mock-checkout-page" style="max-width:640px;margin:60px auto;padding:0 20px;">
			<div class="agarwal-onboarding">
				<div class="agarwal-onboarding__card">
					<h2><?php echo esc_html( $title ); ?></h2>
					<?php echo $body_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built in-class, all dynamic values escaped at source; contains a <form>. ?>
				</div>
			</div>
		</main>
		<?php
		get_footer();
	}
}
