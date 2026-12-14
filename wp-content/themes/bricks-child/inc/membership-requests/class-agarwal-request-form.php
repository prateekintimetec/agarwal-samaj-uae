<?php
/**
 * Public membership entry form — open registration (no admin approval).
 *
 * Still rendered by the existing [agarwal_membership_request_form] shortcode
 * (so the /request-membership/ page needs no change), but it is no longer a
 * "request": the visitor enters first name, last name, email and UAE mobile,
 * verifies the mobile by WhatsApp OTP, then "Continue Registration" creates
 * their account, logs them in and sends them to the 4-step registration flow
 * (Agarwal_Quick_Registration owns the logic).
 *
 * Everything is driven over admin-post.php JSON endpoints by assets/join.js
 * (the OTP needs JS anyway), so a validation error never wipes the form.
 *
 * Reuses Module C's onboarding.css for the same look as the rest of the flow.
 */

defined( 'ABSPATH' ) || exit;

class Agarwal_Request_Form {

	const NONCE_ACTION = 'agarwal_join';

	public static function init() {
		add_shortcode( 'agarwal_membership_request_form', array( __CLASS__, 'render' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'maybe_enqueue_assets' ) );

		foreach ( array( 'send_code', 'verify_code', 'submit' ) as $step ) {
			add_action( "admin_post_nopriv_agarwal_join_{$step}", array( __CLASS__, "handle_{$step}" ) );
			add_action( "admin_post_agarwal_join_{$step}", array( __CLASS__, "handle_{$step}" ) );
		}
	}

	public static function maybe_enqueue_assets() {
		if ( ! is_singular() || ! has_shortcode( get_post()->post_content, 'agarwal_membership_request_form' ) ) {
			return;
		}

		$dir = get_stylesheet_directory() . '/inc/onboarding/assets/';
		$uri = get_stylesheet_directory_uri() . '/inc/onboarding/assets/';

		if ( file_exists( $dir . 'onboarding.css' ) ) {
			wp_enqueue_style( 'agarwal-onboarding', $uri . 'onboarding.css', array(), filemtime( $dir . 'onboarding.css' ) );
		}
		if ( file_exists( $dir . 'join.js' ) ) {
			wp_enqueue_script( 'agarwal-join', $uri . 'join.js', array(), filemtime( $dir . 'join.js' ), true );
		}
	}

	/** Local/staging only: surface the fake client's code so the flow can be walked through without a phone. */
	private static function is_dev_environment() {
		return function_exists( 'wp_get_environment_type' ) && 'production' !== wp_get_environment_type();
	}

	public static function render() {
		// Already registered and signed in: no second signup, just resume.
		if ( is_user_logged_in() ) {
			ob_start();
			?>
			<div class="agarwal-onboarding">
				<div class="agarwal-onboarding__card">
					<h2><?php esc_html_e( "You're already registered", 'bricks-child' ); ?></h2>
					<p><?php esc_html_e( 'You have an account and are signed in. Continue from where you left off.', 'bricks-child' ); ?></p>
					<p><a class="agarwal-btn" href="<?php echo esc_url( Agarwal_Membership_CTA::register_url() ); ?>"><?php esc_html_e( 'Continue Registration', 'bricks-child' ); ?></a></p>
				</div>
			</div>
			<?php
			return ob_get_clean();
		}

		$whatsapp = Agarwal_Quick_Registration::whatsapp_enabled();

		ob_start();
		?>
		<div class="agarwal-onboarding">
			<div class="agarwal-onboarding__card">
				<h2><?php esc_html_e( 'Join Agarwal Samaj UAE', 'bricks-child' ); ?></h2>
				<p class="agarwal-onboarding__hint">
					<?php
					echo esc_html(
						$whatsapp
							? __( 'Tell us who you are and verify your mobile number on WhatsApp. Then continue to complete your registration and become a member.', 'bricks-child' )
							: __( 'Tell us who you are, then continue to complete your registration and become a member.', 'bricks-child' )
					);
					?>
				</p>

				<noscript>
					<p class="agarwal-form-notice agarwal-form-notice--error"><?php esc_html_e( 'Please enable JavaScript to register.', 'bricks-child' ); ?></p>
				</noscript>

				<p class="agarwal-form-notice agarwal-form-notice--error agarwal-join__error" role="alert" style="display:none;"></p>

				<form class="agarwal-join-form" data-whatsapp="<?php echo $whatsapp ? '1' : '0'; ?>" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" novalidate>
					<input type="hidden" class="agarwal-join__nonce" value="<?php echo esc_attr( wp_create_nonce( self::NONCE_ACTION ) ); ?>">
					<input type="hidden" class="agarwal-join__token" value="">
					<input type="hidden" class="agarwal-join__login-url" value="<?php echo esc_url( Agarwal_Membership_CTA::register_url() ); ?>">

					<div class="agarwal-field">
						<label for="agarwal_join_first_name"><?php esc_html_e( 'First Name', 'bricks-child' ); ?> *</label>
						<input type="text" id="agarwal_join_first_name" autocomplete="given-name" required>
					</div>
					<div class="agarwal-field">
						<label for="agarwal_join_last_name"><?php esc_html_e( 'Last Name', 'bricks-child' ); ?> *</label>
						<input type="text" id="agarwal_join_last_name" autocomplete="family-name" required>
					</div>
					<div class="agarwal-field">
						<label for="agarwal_join_email"><?php esc_html_e( 'Email Address', 'bricks-child' ); ?> *</label>
						<input type="email" id="agarwal_join_email" autocomplete="email" required>
						<p class="agarwal-field__hint"><?php esc_html_e( "We'll email you a link to confirm your address and set your password.", 'bricks-child' ); ?></p>
					</div>
					<div class="agarwal-field">
						<label for="agarwal_join_email_confirm"><?php esc_html_e( 'Confirm Email Address', 'bricks-child' ); ?> *</label>
						<input type="email" id="agarwal_join_email_confirm" autocomplete="off" required>
					</div>

					<div class="agarwal-field agarwal-family-otp agarwal-join__phone-field">
						<label for="agarwal_join_phone"><?php echo esc_html( $whatsapp ? __( 'Mobile Number (WhatsApp)', 'bricks-child' ) : __( 'Mobile Number', 'bricks-child' ) ); ?> *</label>
						<div class="agarwal-family-otp__row">
							<input type="tel" id="agarwal_join_phone" class="agarwal-family-otp__phone" placeholder="05XXXXXXXX" autocomplete="tel" required>
							<?php if ( $whatsapp ) : ?>
								<button type="button" class="agarwal-family-otp__send agarwal-join__send"><?php esc_html_e( 'Send Code', 'bricks-child' ); ?></button>
							<?php endif; ?>
						</div>
						<?php if ( $whatsapp ) : ?>
						<div class="agarwal-family-otp__row agarwal-family-otp__verify-row agarwal-join__verify-row" style="display:none;">
							<input type="text" id="agarwal_join_code" class="agarwal-family-otp__code" inputmode="numeric" autocomplete="one-time-code" placeholder="<?php esc_attr_e( 'Verification code', 'bricks-child' ); ?>">
							<button type="button" class="agarwal-family-otp__verify agarwal-join__verify"><?php esc_html_e( 'Verify', 'bricks-child' ); ?></button>
						</div>
						<?php endif; ?>
						<p class="agarwal-family-otp__status agarwal-join__status"></p>
					</div>

					<div class="agarwal-form-actions">
						<button type="submit" class="agarwal-btn agarwal-join__continue"<?php echo $whatsapp ? ' disabled' : ''; ?>><?php esc_html_e( 'Continue Registration', 'bricks-child' ); ?></button>
					</div>
					<?php if ( $whatsapp ) : ?>
						<p class="agarwal-field__hint"><?php esc_html_e( 'Verify your mobile number to enable this button.', 'bricks-child' ); ?></p>
					<?php endif; ?>
				</form>
			</div>
		</div>
		<?php
		return ob_get_clean();
	}

	// -- JSON endpoints ---------------------------------------------------

	private static function check_nonce() {
		if ( ! isset( $_POST['_wpnonce'] ) || ! wp_verify_nonce( wp_unslash( $_POST['_wpnonce'] ), self::NONCE_ACTION ) ) {
			wp_send_json_error( array( 'message' => __( 'Your session expired. Please reload the page and try again.', 'bricks-child' ) ), 403 );
		}
	}

	private static function post( $key ) {
		return isset( $_POST[ $key ] ) ? wp_unslash( $_POST[ $key ] ) : '';
	}

	public static function handle_send_code() {
		self::check_nonce();

		$phone = Agarwal_Quick_Registration::send_code( self::post( 'phone' ) );
		if ( is_wp_error( $phone ) ) {
			wp_send_json_error( array( 'message' => $phone->get_error_message(), 'code' => $phone->get_error_code() ) );
		}

		$response = array( 'message' => __( 'A verification code has been sent to your WhatsApp.', 'bricks-child' ) );

		if ( self::is_dev_environment() && ! Agarwal_OTP_Client_WhatsApp::is_configured() ) {
			$dev_code = Agarwal_OTP_Client_Fake::get_last_code( $phone );
			if ( $dev_code ) {
				$response['dev_code'] = $dev_code;
			}
		}

		wp_send_json_success( $response );
	}

	public static function handle_verify_code() {
		self::check_nonce();

		$token = Agarwal_Quick_Registration::verify_code( self::post( 'phone' ), self::post( 'code' ) );
		if ( is_wp_error( $token ) ) {
			wp_send_json_error( array( 'message' => $token->get_error_message() ) );
		}

		wp_send_json_success( array( 'token' => $token, 'message' => __( 'Mobile number verified.', 'bricks-child' ) ) );
	}

	public static function handle_submit() {
		self::check_nonce();

		if ( is_user_logged_in() ) {
			wp_send_json_success( array( 'redirect' => Agarwal_Membership_CTA::register_url() ) );
		}

		$user_id = Agarwal_Quick_Registration::register(
			self::post( 'first_name' ),
			self::post( 'last_name' ),
			self::post( 'email' ),
			self::post( 'phone' ),
			self::post( 'token' )
		);

		if ( is_wp_error( $user_id ) ) {
			wp_send_json_error( array( 'message' => $user_id->get_error_message(), 'code' => $user_id->get_error_code() ) );
		}

		// Emailed AFTER the account exists so a mail failure can never block
		// the registration — it's the email-ownership check, not a gate.
		wp_new_user_notification( $user_id, null, 'user' );

		wp_set_current_user( $user_id );
		wp_set_auth_cookie( $user_id, true );

		wp_send_json_success( array( 'redirect' => Agarwal_Membership_CTA::register_url() ) );
	}
}
