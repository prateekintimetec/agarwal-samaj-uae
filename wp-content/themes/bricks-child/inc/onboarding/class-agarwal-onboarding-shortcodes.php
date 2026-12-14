<?php
/**
 * Onboarding: front-end shortcode + admin-post.php handlers.
 *
 * `[agarwal_onboarding]` renders whichever step the logged-in user is
 * currently on: "Your Information" (registrar's own details, incl. mobile
 * number) -> phone OTP verification -> family details (spouse/children,
 * only reachable once the phone is verified) -> plan selection -> done.
 * Only logged-in users get past step 1, since this flow picks up right
 * after Module B's password-setup email.
 *
 * Styled with the site's own brand tokens (see assets/onboarding.css) so
 * it drops cleanly into a bare WP page today or a Bricks Shortcode
 * element later — the form markup itself doesn't depend on which.
 */

defined( 'ABSPATH' ) || exit;

class Agarwal_Onboarding_Shortcodes {

	const NONCE_INFO        = 'agarwal_save_info';
	const NONCE_OTP         = 'agarwal_verify_otp';
	const NONCE_FAMILY      = 'agarwal_register_family';
	const NONCE_BACK_TO_INFO = 'agarwal_back_to_info';
	const NONCE_EDIT_START  = 'agarwal_start_edit_profile';
	const NONCE_EDIT_STOP   = 'agarwal_stop_edit_profile';
	const NONCE_ADD_FAMILY  = 'agarwal_add_family_member';
	const NONCE_CHANGE_EMAIL = 'agarwal_change_email';
	const NONCE_UPDATE_FAMILY = 'agarwal_update_family_member';

	const CONTACT_EMAIL = 'uaeagarwalsamaj@gmail.com';

	public static function init() {
		add_shortcode( 'agarwal_onboarding', array( __CLASS__, 'render' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'maybe_enqueue_assets' ) );

		add_action( 'admin_post_agarwal_save_info', array( __CLASS__, 'handle_save_info' ) );
		add_action( 'admin_post_agarwal_resend_otp', array( __CLASS__, 'handle_resend_otp' ) );
		add_action( 'admin_post_agarwal_verify_otp', array( __CLASS__, 'handle_verify_otp' ) );
		add_action( 'admin_post_agarwal_register_family', array( __CLASS__, 'handle_register_family' ) );
		add_action( 'admin_post_agarwal_back_to_info', array( __CLASS__, 'handle_back_to_info' ) );
		add_action( 'admin_post_agarwal_start_edit_profile', array( __CLASS__, 'handle_start_edit_profile' ) );
		add_action( 'admin_post_agarwal_stop_edit_profile', array( __CLASS__, 'handle_stop_edit_profile' ) );
		add_action( 'admin_post_agarwal_add_family_member', array( __CLASS__, 'handle_add_family_member' ) );
		add_action( 'admin_post_agarwal_change_email', array( __CLASS__, 'handle_change_email' ) );
		add_action( 'admin_post_agarwal_update_family_member', array( __CLASS__, 'handle_update_family_member' ) );
	}

	/**
	 * Dev/QA tools — the "Generate dummy data" buttons (Info/Family steps)
	 * and the OTP debug hint — only ever render when WordPress's own
	 * environment-type setting isn't 'production'. Already set to 'local' in
	 * this project's wp-config.php; nothing to configure. Production no
	 * longer ships a step-skipping toolbar at all (removed — see
	 * session-logs/manual-test-notes-2.md item #12).
	 */
	private static function is_dev_environment() {
		return function_exists( 'wp_get_environment_type' ) && 'production' !== wp_get_environment_type();
	}

	/** Only loads on pages that actually use the shortcode — never site-wide. */
	public static function maybe_enqueue_assets() {
		if ( ! is_singular() || ! has_shortcode( get_post()->post_content, 'agarwal_onboarding' ) ) {
			return;
		}

		wp_enqueue_style( 'agarwal-onboarding', get_stylesheet_directory_uri() . '/inc/onboarding/assets/onboarding.css', array(), filemtime( get_stylesheet_directory() . '/inc/onboarding/assets/onboarding.css' ) );
		wp_enqueue_script( 'agarwal-onboarding', get_stylesheet_directory_uri() . '/inc/onboarding/assets/onboarding.js', array(), filemtime( get_stylesheet_directory() . '/inc/onboarding/assets/onboarding.js' ), true );

		// Square crop step for profile pictures (bundled Cropper.js, no CDN).
		$assets_dir = get_stylesheet_directory() . '/inc/onboarding/assets/';
		$assets_uri = get_stylesheet_directory_uri() . '/inc/onboarding/assets/';
		wp_enqueue_style( 'agarwal-cropper', $assets_uri . 'vendor/cropper.min.css', array(), '1.6.2' );
		wp_enqueue_script( 'agarwal-cropper', $assets_uri . 'vendor/cropper.min.js', array(), '1.6.2', true );
		wp_enqueue_script( 'agarwal-picture-crop', $assets_uri . 'picture-crop.js', array( 'agarwal-cropper' ), filemtime( $assets_dir . 'picture-crop.js' ), true );
	}

	public static function render() {
		if ( ! is_user_logged_in() ) {
			return self::render_logged_out();
		}

		$user_id = get_current_user_id();

		// A non-primary family member (spouse/child linked to someone else's
		// unit) never moves through the info/OTP/family/plan steps
		// themselves — the primary drives the household's registration. Once
		// the primary's registration is done, though, they get their own
		// profile via the same edit-mode view the primary uses (reached via
		// "Edit Profile" on /membership/, same as the primary — see
		// Agarwal_Onboarding_State::start_editing()); until then, a plain
		// status landing.
		$family_unit = Agarwal_Family::get_unit_for_user( $user_id );
		if ( $family_unit && (int) $family_unit->primary_user_id !== (int) $user_id ) {
			return self::render_non_primary( $user_id, $family_unit );
		}

		$step = Agarwal_Onboarding_State::get_step( $user_id );

		// Payment step switched off: someone already parked on the Plan step
		// (reached it before the switch) is simply finished.
		if ( Agarwal_Onboarding_State::STEP_PLAN === $step && ! Agarwal_Onboarding_State::payment_step_enabled() ) {
			Agarwal_Onboarding_State::advance_to( $user_id, Agarwal_Onboarding_State::STEP_COMPLETE );
			$step = Agarwal_Onboarding_State::get_step( $user_id );
		}

		$sub_step = ( Agarwal_Onboarding_State::STEP_INFO === $step && Agarwal_OTP::get_pending_phone( $user_id ) ) ? 'otp' : $step;

		ob_start();
		?>
		<div class="agarwal-onboarding">
			<?php
			if ( ! ( Agarwal_Onboarding_State::STEP_COMPLETE === $step && Agarwal_Onboarding_State::is_editing( $user_id ) ) ) {
				self::render_step_indicator( $sub_step );
			}
			?>
			<div class="agarwal-onboarding__card">
				<?php
				$status = isset( $_GET['agarwal_step'] ) ? sanitize_key( wp_unslash( $_GET['agarwal_step'] ) ) : '';
				switch ( $step ) {
					case Agarwal_Onboarding_State::STEP_FAMILY:
						self::render_family( $user_id );
						break;
					case Agarwal_Onboarding_State::STEP_PLAN:
						echo '<h2>' . esc_html__( 'Choose Your Membership Plan', 'bricks-child' ) . '</h2>';
						self::notice( $status );
						if ( Agarwal_Quick_Registration::needs_email_verification( $user_id ) ) {
							self::render_email_verification_gate( $user_id );
						} else {
							echo do_shortcode( '[agarwal_plan_selection]' );
						}
						break;
					case Agarwal_Onboarding_State::STEP_COMPLETE:
						if ( Agarwal_Onboarding_State::is_editing( $user_id ) ) {
							self::render_edit( $user_id );
							break;
						}
						echo '<h2>' . esc_html__( "You're All Set", 'bricks-child' ) . '</h2>';
						self::notice( $status );
						$payments_on = Agarwal_Onboarding_State::payment_step_enabled();
						echo '<p>' . esc_html__( 'Your registration is complete. Welcome to Agarwal Samaj UAE!', 'bricks-child' ) . '</p>';
						if ( ! $payments_on ) {
							echo '<p>' . esc_html__( 'Online membership payments are not open yet. We will be in touch as soon as they are.', 'bricks-child' ) . '</p>';
						}
						// Send them to their membership page, not straight to the
						// Stripe portal — cancellation lives behind the
						// "Cancel Membership" button on /membership/ (fix #2).
						printf(
							'<p><a class="agarwal-btn agarwal-btn--ghost" href="%s">%s</a></p>',
							esc_url( apply_filters( 'agarwal_member_account_url', home_url( '/' ) ) ),
							$payments_on ? esc_html__( 'Manage Membership', 'bricks-child' ) : esc_html__( 'Go to My Membership Page', 'bricks-child' )
						);
						break;
					case Agarwal_Onboarding_State::STEP_INFO:
					default:
						if ( 'otp' === $sub_step ) {
							self::render_otp( $user_id );
						} else {
							self::render_info( $user_id );
						}
						break;
				}
				?>
			</div>
		</div>
		<?php
		return ob_get_clean();
	}

	// -- logged out ------------------------------------------------------

	private static function render_logged_out() {
		$login_failed = isset( $_GET[ Agarwal_Login_Failure_Redirect::FLAG ] );

		ob_start();
		?>
		<div class="agarwal-onboarding">
			<div class="agarwal-onboarding__card">
				<?php if ( $login_failed ) : ?>
					<p class="agarwal-form-notice agarwal-form-notice--error"><?php esc_html_e( 'That email or password wasn\'t right. Please try again.', 'bricks-child' ); ?></p>
				<?php endif; ?>
				<p><?php esc_html_e( 'Please log in to continue your membership registration.', 'bricks-child' ); ?></p>
				<div class="agarwal-embedded-login">
					<?php echo wp_login_form( array( 'echo' => false ) ); ?>
				</div>
				<?php self::render_pending_approval_hint(); ?>
			</div>
		</div>
		<?php
		return ob_get_clean();
	}

	/** Plan step while the member's email is unconfirmed: payment waits until they confirm it. */
	private static function render_email_verification_gate( $user_id ) {
		$user = get_userdata( $user_id );
		?>
		<div class="agarwal-email-confirm-box">
			<p>
				<strong><?php esc_html_e( 'Please confirm your email address before paying.', 'bricks-child' ); ?></strong>
				<?php
				/* translators: %s: member's email address */
				printf( esc_html__( 'We will email a confirmation link to %s. Open it, then come back here to choose your plan.', 'bricks-child' ), '<strong>' . esc_html( $user ? $user->user_email : '' ) . '</strong>' );
				?>
			</p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="<?php echo esc_attr( Agarwal_Email_Verification::ACTION ); ?>">
				<?php wp_nonce_field( Agarwal_Email_Verification::NONCE_ACTION ); ?>
				<button type="submit" class="agarwal-btn"><?php esc_html_e( 'Email me the confirmation link', 'bricks-child' ); ?></button>
			</form>
			<p class="agarwal-field__hint"><?php printf( wp_kses_post( __( 'Wrong address? <a href="%s">Contact us</a> and we will correct it.', 'bricks-child' ) ), esc_url( 'mailto:' . self::CONTACT_EMAIL ) ); ?></p>
		</div>
		<?php
	}

	/** Quiet secondary note for a visitor who hasn't registered yet. */
	private static function render_pending_approval_hint() {
		printf(
			'<p class="agarwal-embedded-login__hint">%s</p>',
			wp_kses_post(
				sprintf(
					/* translators: %s: link to the registration page */
					__( 'New here? %s — it only takes a minute, no approval needed.', 'bricks-child' ),
					sprintf( '<a href="%s">%s</a>', esc_url( Agarwal_Membership_CTA::request_url() ), esc_html__( 'Register now', 'bricks-child' ) )
				)
			)
		);
	}

	/**
	 * Entry point for a non-primary family member hitting the onboarding
	 * page directly: already editing their own profile -> the same edit-mode
	 * view the primary gets (Info fields only — Family Members management
	 * stays primary-only); primary's registration still incomplete -> the
	 * "nothing to do yet" landing; primary done but they haven't started
	 * editing yet -> a landing with the "Complete your profile" entry point
	 * (the dashboard's own "Edit Profile" button reaches the same place).
	 */
	private static function render_non_primary( $user_id, $family_unit ) {
		if ( Agarwal_Onboarding_State::is_editing( $user_id ) ) {
			ob_start();
			?>
			<div class="agarwal-onboarding">
				<div class="agarwal-onboarding__card">
					<?php self::render_edit( $user_id, false ); ?>
				</div>
			</div>
			<?php
			return ob_get_clean();
		}

		return self::render_family_member_landing( $family_unit, $user_id );
	}

	/**
	 * Landing for a non-primary family member who isn't (yet) in edit mode.
	 * Copy depends on whether their PRIMARY's registration is actually done —
	 * see Agarwal_Onboarding_State::is_registration_owner_complete().
	 */
	private static function render_family_member_landing( $family_unit, $user_id = 0 ) {
		$primary      = get_userdata( (int) $family_unit->primary_user_id );
		$primary_name = $primary ? $primary->display_name : '';
		$primary_done = $user_id && Agarwal_Onboarding_State::is_registration_owner_complete( $user_id );

		ob_start();
		?>
		<div class="agarwal-onboarding">
			<div class="agarwal-onboarding__card">
				<h2><?php esc_html_e( 'Your Family Membership', 'bricks-child' ); ?></h2>
				<?php if ( $primary_name ) : ?>
					<p>
						<?php
						/* translators: %s: primary family member's name */
						printf( esc_html__( "You're registered as part of the %s family.", 'bricks-child' ), '<strong>' . esc_html( $primary_name ) . '</strong>' );
						?>
					</p>
				<?php else : ?>
					<p><?php esc_html_e( "You're registered as part of a family membership.", 'bricks-child' ); ?></p>
				<?php endif; ?>

				<?php if ( $primary_done ) : ?>
					<p><?php esc_html_e( "Your family's membership is active. You can now complete your own profile.", 'bricks-child' ); ?></p>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<input type="hidden" name="action" value="agarwal_start_edit_profile">
						<?php wp_nonce_field( self::NONCE_EDIT_START ); ?>
						<button type="submit" class="agarwal-btn"><?php esc_html_e( 'Complete Your Profile', 'bricks-child' ); ?></button>
					</form>
				<?php else : ?>
					<p><?php esc_html_e( 'The primary member of your household is completing your family\'s membership. There\'s nothing you need to do here right now — once the membership is active you\'ll be able to sign in and see your details.', 'bricks-child' ); ?></p>
					<p><?php esc_html_e( 'If you think this is a mistake, please contact the Agarwal Samaj UAE team.', 'bricks-child' ); ?></p>
				<?php endif; ?>
			</div>
		</div>
		<?php
		return ob_get_clean();
	}

	private static function render_step_indicator( $sub_step ) {
		$steps = array(
			'info'   => __( 'Your Info', 'bricks-child' ),
			'family' => __( 'Family', 'bricks-child' ),
			'plan'   => __( 'Plan', 'bricks-child' ),
		);
		// No Plan step in the indicator while the payment step is switched off.
		if ( ! Agarwal_Onboarding_State::payment_step_enabled() ) {
			unset( $steps['plan'] );
		}
		// The phone is verified up front on the join form, so there is no separate
		// "Verify" step; the legacy OTP screen (an account that reached Info
		// without a verified phone) counts as part of Info.
		if ( 'otp' === $sub_step ) {
			$sub_step = 'info';
		}
		$order         = array_keys( $steps );
		$current_index = array_search( $sub_step, $order, true );
		if ( false === $current_index ) {
			$current_index = Agarwal_Onboarding_State::STEP_COMPLETE === $sub_step ? count( $order ) : 0;
		}

		echo '<div class="agarwal-onboarding__steps">';
		$i = 0;
		foreach ( $steps as $slug => $label ) {
			$class = 'agarwal-onboarding__step-dot';
			if ( $i === $current_index ) {
				$class .= ' is-active';
			} elseif ( $i < $current_index ) {
				$class .= ' is-done';
			}
			printf(
				'<span class="%s"><span class="num">%s</span> %s</span>',
				esc_attr( $class ),
				$i < $current_index ? '&#10003;' : (int) ( $i + 1 ),
				esc_html( $label )
			);
			++$i;
		}
		echo '</div>';
	}

	/** A muted text-style "back" button — real navigation, not the dev toolbar. */
	private static function render_back_link( $post_action, $nonce_action, $label ) {
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="agarwal-back-form">
			<input type="hidden" name="action" value="<?php echo esc_attr( $post_action ); ?>">
			<?php wp_nonce_field( $nonce_action ); ?>
			<button type="submit" class="agarwal-back-link">&larr; <?php echo esc_html( $label ); ?></button>
		</form>
		<?php
	}

	/**
	 * Dev-only "Generate dummy data" button for the current real step
	 * (Info/Family) — fills the step's own fields via JS
	 * (assets/onboarding.js), then the tester submits normally through real
	 * validation. Never shown in production (see is_dev_environment()).
	 *
	 * @param string $scope 'info' or 'family' — matches the JS's
	 *                      data-agarwal-dev-fill selector.
	 */
	private static function render_dev_fill_button( $scope ) {
		if ( ! self::is_dev_environment() ) {
			return;
		}
		printf(
			'<button type="button" class="agarwal-dev-fill" data-agarwal-dev-fill="%s">%s</button>',
			esc_attr( $scope ),
			esc_html__( 'Generate dummy data', 'bricks-child' )
		);
	}

	// -- Step 1: your information -----------------------------------------

	private static function render_info( $user_id ) {
		$status = isset( $_GET['agarwal_step'] ) ? sanitize_key( wp_unslash( $_GET['agarwal_step'] ) ) : '';

		// After a failed submission, re-show exactly what was typed (not the
		// last saved values) plus which fields actually failed — see
		// handle_save_info(). One-time: get_sticky_state() consumes it, so a
		// plain page reload afterward falls back to the real saved values.
		$sticky = self::get_sticky_state( $user_id, 'info' );
		$values = $sticky ? $sticky['posted'] : Agarwal_Profile::get( $user_id );
		$errors = $sticky ? $sticky['errors'] : array();
		?>
		<h2><?php esc_html_e( 'Your Information', 'bricks-child' ); ?></h2>
		<?php self::render_dev_fill_button( 'info' ); ?>
		<?php self::notice( $status ); ?>
		<?php self::render_unconfirmed_email_box( $user_id ); ?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" enctype="multipart/form-data">
			<input type="hidden" name="action" value="agarwal_save_info">
			<?php wp_nonce_field( self::NONCE_INFO ); ?>

			<?php $verified_phone = self::verified_phone( $user_id ); ?>
			<?php foreach ( Agarwal_Profile_Fields::get_fields() as $key => $field ) : ?>
				<?php
				// The account-sourced name is never meta, never editable, and
				// never asked for — always read-only from the real account.
				// Gotra (and any future upstream-collected field) is captured at
				// membership-request time and stored on approval — show it
				// read-only here instead of re-asking, unless the account got
				// here without a stored value (created outside the request flow).
				$account_sourced = ! empty( $field['account_sourced'] );
				$stored_upstream = ! empty( $field['readonly_if_set'] )
					? (string) get_user_meta( $user_id, Agarwal_Profile::META_PREFIX . $key, true )
					: '';
				$field_error = $errors[ $key ] ?? '';
				?>
				<div class="agarwal-field<?php echo $field_error ? ' agarwal-field--error' : ''; ?>"<?php echo self::conditional_attrs( $key, $field, $values ); ?>>
					<label for="agarwal_info_<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $field['label'] ); ?><?php echo self::required_marker( $key, $field, $values, $stored_upstream ); ?></label>
					<?php if ( $account_sourced ) : ?>
						<p class="agarwal-field__static"><?php echo esc_html( Agarwal_Profile::account_full_name( $user_id ) ); ?></p>
						<p class="agarwal-field__hint"><?php esc_html_e( 'Provided when you registered.', 'bricks-child' ); ?></p>
					<?php elseif ( 'mobile_number' === $key && '' !== $verified_phone ) : ?>
						<p class="agarwal-field__static"><?php echo esc_html( $verified_phone ); ?> <span class="agarwal-verified-badge">&#10003; <?php esc_html_e( 'Verified', 'bricks-child' ); ?></span></p>
						<p class="agarwal-field__hint"><?php esc_html_e( 'Verified on WhatsApp when you registered.', 'bricks-child' ); ?></p>
					<?php elseif ( '' !== $stored_upstream ) : ?>
						<?php $opts = Agarwal_Profile_Fields::get_options( $key ); ?>
						<p class="agarwal-field__static"><?php echo esc_html( $opts[ $stored_upstream ] ?? $stored_upstream ); ?></p>
						<p class="agarwal-field__hint"><?php esc_html_e( 'Already on file.', 'bricks-child' ); ?></p>
					<?php else : ?>
						<?php self::render_field( $key, $field, $values[ $key ] ?? '' ); ?>
					<?php endif; ?>
					<?php if ( $field_error ) : ?>
						<p class="agarwal-field-error"><?php echo esc_html( $field_error ); ?></p>
					<?php endif; ?>
				</div>
				<?php
				// Optional profile picture, right after Date of Birth (4th field).
				if ( 'date_of_birth' === $key ) {
					Agarwal_Profile_Picture::render_field( 'agarwal_profile_picture', $user_id );
				}
				?>
			<?php endforeach; ?>

			<div class="agarwal-form-actions">
				<button type="submit" class="agarwal-btn"><?php esc_html_e( 'Continue', 'bricks-child' ); ?></button>
			</div>
		</form>
		<?php
	}

	/**
	 * data-* attributes (and an initial display:none) for a field governed by a
	 * `show_if` / `required_if` rule — onboarding.js re-evaluates them as the
	 * controlling dropdown (Current Status) changes.
	 */
	private static function conditional_attrs( $key, array $field, array $values ) {
		$attrs = '';

		if ( ! empty( $field['show_if'] ) ) {
			$attrs .= ' data-show-if="' . esc_attr( wp_json_encode( $field['show_if'] ) ) . '"';
		}
		if ( ! empty( $field['hide_if'] ) ) {
			$attrs .= ' data-hide-if="' . esc_attr( wp_json_encode( $field['hide_if'] ) ) . '"';
		}
		if ( ( ! empty( $field['show_if'] ) || ! empty( $field['hide_if'] ) ) && ! Agarwal_Profile_Fields::is_visible( $key, $values ) ) {
			$attrs .= ' style="display:none;"';
		}

		if ( ! empty( $field['required_if'] ) ) {
			$attrs .= ' data-required-if="' . esc_attr( wp_json_encode( $field['required_if'] ) ) . '"';
		}

		return $attrs;
	}

	/** The " *" after a label: static when always required, a JS-toggled span when only conditionally required. */
	private static function required_marker( $key, array $field, array $values, $stored_upstream ) {
		if ( '' !== $stored_upstream ) {
			return '';
		}

		if ( ! empty( $field['required'] ) ) {
			return ' *';
		}

		if ( ! empty( $field['required_if'] ) ) {
			return sprintf(
				'<span class="agarwal-req"%s> *</span>',
				Agarwal_Profile_Fields::is_required( $key, $values ) ? '' : ' style="display:none;"'
			);
		}

		return '';
	}

	private static function render_field( $key, array $field, $value ) {
		$id   = 'agarwal_info_' . $key;
		$name = 'agarwal_info[' . $key . ']';

		if ( Agarwal_Profile_Fields::TYPE_TEXTAREA === $field['type'] ) {
			printf( '<textarea id="%s" name="%s">%s</textarea>', esc_attr( $id ), esc_attr( $name ), esc_textarea( $value ) );
			return;
		}

		if ( Agarwal_Profile_Fields::TYPE_SELECT === $field['type'] ) {
			printf( '<select id="%s" name="%s"><option value="">%s</option>', esc_attr( $id ), esc_attr( $name ), esc_html__( '— Select —', 'bricks-child' ) );
			// Your own Current Status never offers the "child not yet in school" choice (see own_status_options()).
			$options = ( 'current_status' === $key ) ? Agarwal_Profile_Fields::own_status_options( (string) $value ) : Agarwal_Profile_Fields::get_options( $key );
			foreach ( $options as $opt_value => $opt_label ) {
				$style = ( ! empty( $field['highlight_option'] ) && (string) $field['highlight_option'] === (string) $opt_value ) ? ' style="font-weight:700;background:#fff3cd;"' : '';
				printf( '<option value="%s" %s%s>%s</option>', esc_attr( $opt_value ), selected( $value, $opt_value, false ), $style, esc_html( $opt_label ) );
			}
			echo '</select>';
			return;
		}

		if ( Agarwal_Profile_Fields::TYPE_UAE_PHONE === $field['type'] ) {
			printf( '<input type="tel" id="%s" name="%s" placeholder="05XXXXXXXX" value="%s">', esc_attr( $id ), esc_attr( $name ), esc_attr( $value ) );
			return;
		}

		$type = Agarwal_Profile_Fields::TYPE_DATE === $field['type'] ? 'date' : 'text';
		printf( '<input type="%s" id="%s" name="%s" value="%s">', esc_attr( $type ), esc_attr( $id ), esc_attr( $name ), esc_attr( $value ) );
	}

	public static function handle_save_info() {
		self::require_login_and_nonce( self::NONCE_INFO );

		$user_id = get_current_user_id();
		$posted  = isset( $_POST['agarwal_info'] ) && is_array( $_POST['agarwal_info'] ) ? wp_unslash( $_POST['agarwal_info'] ) : array();

		// A user re-visiting Info from /membership/'s "Edit Profile" — save
		// only, never (re-)trigger phone OTP verification or touch the
		// onboarding step; they're not moving through the flow. Gated on
		// is_registration_owner_complete() rather than is_complete($user_id)
		// directly so a non-primary family member (whose own step never
		// leaves STEP_INFO) is still recognised as "editing" once their
		// household's registration is done.
		$editing = Agarwal_Onboarding_State::is_registration_owner_complete( $user_id ) && Agarwal_Onboarding_State::is_editing( $user_id );

		// A number already verified by WhatsApp OTP (on the join form) is locked
		// on the registration step: whatever was posted, the verified number is
		// what gets saved, so it can never drift from what was verified.
		$verified_phone = self::verified_phone( $user_id );
		if ( ! $editing && '' !== $verified_phone ) {
			$posted['mobile_number'] = $verified_phone;
		}

		// Validate the picture before saving anything, so a bad file doesn't
		// leave Info half-saved.
		$picture = isset( $_FILES['agarwal_profile_picture'] ) ? $_FILES['agarwal_profile_picture'] : null;
		$valid   = Agarwal_Profile_Picture::validate( $picture );
		if ( is_wp_error( $valid ) ) {
			self::set_sticky_state( $user_id, $editing ? 'edit_info' : 'info', $posted );
			self::redirect_with_status( 'invalid_picture' );
		}

		$result = Agarwal_Profile::save( $user_id, $posted );
		if ( is_wp_error( $result ) ) {
			self::set_sticky_state( $user_id, $editing ? 'edit_info' : 'info', $posted, (array) $result->get_error_data() );
			self::redirect_with_status( $result->get_error_code() );
		}

		if ( ! empty( $_POST['agarwal_remove_profile_picture'] ) ) {
			Agarwal_Profile_Picture::remove( $user_id );
		}
		$saved_picture = Agarwal_Profile_Picture::save_upload( $user_id, $picture );
		if ( is_wp_error( $saved_picture ) ) {
			self::redirect_with_status( 'invalid_picture' );
		}

		if ( $editing ) {
			self::finish_edit( $user_id, 'profile_updated' );
		}

		$mobile = Agarwal_Profile::get( $user_id )['mobile_number'] ?? '';

		// Phone already verified up front (or WhatsApp verification is switched
		// off): no OTP, straight to Family.
		if ( ! Agarwal_Quick_Registration::whatsapp_enabled() || ( '' !== $mobile && Agarwal_OTP::is_verified( $user_id, $mobile ) ) ) {
			Agarwal_Onboarding_State::advance_to( $user_id, Agarwal_Onboarding_State::STEP_FAMILY );
			self::redirect_with_status( 'info_saved' );
		}

		// Legacy path (an account that reached Info without a verified phone).
		$sent = Agarwal_OTP::send( $user_id, $mobile );

		self::redirect_with_status( is_wp_error( $sent ) ? $sent->get_error_code() : 'otp_sent' );
	}

	/** The user's WhatsApp-verified mobile number (E.164), or '' if they have none. */
	private static function verified_phone( $user_id ) {
		return (string) get_user_meta( $user_id, Agarwal_OTP::META_VERIFIED_PHONE, true );
	}

	/**
	 * For a self-registered member whose email isn't confirmed yet: show where the
	 * confirmation link went, with a way to correct a typo (and get a fresh link).
	 */
	private static function render_unconfirmed_email_box( $user_id ) {
		if ( ! get_user_meta( $user_id, Agarwal_Quick_Registration::META_SELF_REGISTERED, true ) || Agarwal_Quick_Registration::is_email_verified( $user_id ) ) {
			return;
		}

		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return;
		}
		?>
		<div class="agarwal-email-confirm-box">
			<p>
				<?php
				/* translators: %s: member's email address */
				printf( esc_html__( 'We sent a link to %s to confirm your email and set your password. Please check your inbox (and spam folder).', 'bricks-child' ), '<strong>' . esc_html( $user->user_email ) . '</strong>' );
				?>
			</p>
			<details>
				<summary><?php esc_html_e( 'Wrong email address? Change it', 'bricks-child' ); ?></summary>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="agarwal-email-change-form">
					<input type="hidden" name="action" value="agarwal_change_email">
					<?php wp_nonce_field( self::NONCE_CHANGE_EMAIL ); ?>
					<div class="agarwal-field">
						<label for="agarwal_new_email"><?php esc_html_e( 'Correct email address', 'bricks-child' ); ?></label>
						<input type="email" id="agarwal_new_email" name="agarwal_new_email" required>
					</div>
					<div class="agarwal-field">
						<label for="agarwal_new_email_confirm"><?php esc_html_e( 'Confirm email address', 'bricks-child' ); ?></label>
						<input type="email" id="agarwal_new_email_confirm" name="agarwal_new_email_confirm" required>
					</div>
					<button type="submit" class="agarwal-btn agarwal-btn--ghost"><?php esc_html_e( 'Update and resend link', 'bricks-child' ); ?></button>
				</form>
			</details>
		</div>
		<?php
	}

	public static function handle_change_email() {
		self::require_login_and_nonce( self::NONCE_CHANGE_EMAIL );

		$user_id = get_current_user_id();
		$email   = isset( $_POST['agarwal_new_email'] ) ? wp_unslash( $_POST['agarwal_new_email'] ) : '';
		$confirm = isset( $_POST['agarwal_new_email_confirm'] ) ? wp_unslash( $_POST['agarwal_new_email_confirm'] ) : '';

		if ( strtolower( trim( $email ) ) !== strtolower( trim( $confirm ) ) ) {
			self::redirect_with_status( 'email_mismatch' );
		}

		$result = Agarwal_Quick_Registration::change_unverified_email( $user_id, $email );
		if ( is_wp_error( $result ) ) {
			self::redirect_with_status( $result->get_error_code() );
		}

		// The password was rotated, which invalidated this session's cookie:
		// re-issue it so the member stays signed in, then send a fresh link.
		wp_set_current_user( $user_id );
		wp_set_auth_cookie( $user_id, true );
		wp_new_user_notification( $user_id, null, 'user' );

		self::redirect_with_status( 'email_changed' );
	}

	// -- Step 2: OTP verification ---------------------------------------

	private static function render_otp( $user_id ) {
		$status = isset( $_GET['agarwal_step'] ) ? sanitize_key( wp_unslash( $_GET['agarwal_step'] ) ) : '';
		$phone  = Agarwal_OTP::get_pending_phone( $user_id );

		self::render_back_link( 'agarwal_back_to_info', self::NONCE_BACK_TO_INFO, __( 'Edit Your Information', 'bricks-child' ) );
		?>
		<h2><?php esc_html_e( 'Verify Your Phone', 'bricks-child' ); ?></h2>
		<p><?php echo esc_html( sprintf( __( 'Enter the verification code sent to %s.', 'bricks-child' ), $phone ) ); ?></p>
		<?php
		if ( self::is_dev_environment() && ! Agarwal_OTP_Client_WhatsApp::is_configured() ) {
			$dev_code = Agarwal_OTP_Client_Fake::get_last_code( $phone );
			if ( $dev_code ) {
				printf(
					'<p class="agarwal-dev-hint">%s</p>',
					esc_html( sprintf( __( 'Dev hint: your test code is %s (WhatsApp isn\'t configured yet, so nothing was actually sent).', 'bricks-child' ), $dev_code ) )
				);
			}
		}
		self::notice( $status );
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="agarwal_verify_otp">
			<?php wp_nonce_field( self::NONCE_OTP ); ?>
			<div class="agarwal-field">
				<label for="agarwal_otp_code"><?php esc_html_e( 'Verification Code', 'bricks-child' ); ?></label>
				<input type="text" id="agarwal_otp_code" name="agarwal_otp_code" inputmode="numeric" required>
			</div>
			<div class="agarwal-form-actions">
				<button type="submit" class="agarwal-btn"><?php esc_html_e( 'Verify', 'bricks-child' ); ?></button>
			</div>
		</form>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="agarwal_resend_otp">
			<?php wp_nonce_field( self::NONCE_OTP ); ?>
			<div class="agarwal-form-actions">
				<button type="submit" class="agarwal-btn agarwal-btn--ghost"><?php esc_html_e( 'Resend Code', 'bricks-child' ); ?></button>
			</div>
		</form>
		<?php
	}

	public static function handle_resend_otp() {
		self::require_login_and_nonce( self::NONCE_OTP );

		$user_id = get_current_user_id();
		$phone   = Agarwal_OTP::get_pending_phone( $user_id );

		if ( ! $phone ) {
			self::redirect_with_status( 'no_pending_otp' );
		}

		$result = Agarwal_OTP::send( $user_id, $phone );
		self::redirect_with_status( is_wp_error( $result ) ? $result->get_error_code() : 'otp_sent' );
	}

	public static function handle_verify_otp() {
		self::require_login_and_nonce( self::NONCE_OTP );

		$user_id = get_current_user_id();
		$code    = isset( $_POST['agarwal_otp_code'] ) ? wp_unslash( $_POST['agarwal_otp_code'] ) : '';

		$verified = Agarwal_OTP::verify( $user_id, $code );
		if ( is_wp_error( $verified ) ) {
			self::redirect_with_status( $verified->get_error_code() );
		}

		Agarwal_Onboarding_State::advance_to( $user_id, Agarwal_Onboarding_State::STEP_FAMILY );

		self::redirect_with_status( 'info_verified' );
	}

	/**
	 * Real "back" for a stuck/wrong-info OTP screen — cancels the pending
	 * code (doesn't verify anything) and returns to the info form, which
	 * re-populates from what was already saved.
	 */
	public static function handle_back_to_info() {
		self::require_login_and_nonce( self::NONCE_BACK_TO_INFO );

		$user_id = get_current_user_id();
		Agarwal_OTP::cancel_pending( $user_id );

		self::redirect_with_status( '' );
	}

	// -- Step 3: family details -----------------------------------------

	private static function render_family( $user_id ) {
		$status = isset( $_GET['agarwal_step'] ) ? sanitize_key( wp_unslash( $_GET['agarwal_step'] ) ) : '';

		// After a failed submission, re-show exactly what was typed — see
		// handle_register_family(). Family errors aren't field-specific (a
		// duplicate email or a missing relationship doesn't point at one row),
		// so this restores the whole form rather than highlighting one field.
		$sticky = self::get_sticky_state( $user_id, 'family' );
		$rows   = ( $sticky && ! empty( $sticky['posted'] ) && is_array( $sticky['posted'] ) )
			? array_values( $sticky['posted'] )
			: array( array() ); // always at least one blank row
		?>
		<h2><?php esc_html_e( 'Family Details', 'bricks-child' ); ?></h2>
		<p class="agarwal-onboarding__hint">
			<?php
			echo esc_html(
				Agarwal_Family_Logins::enabled()
					? __( 'Add the members of your immediate family — each one gets their own login, and their membership access rides on yours. You can skip this and add family later.', 'bricks-child' )
					: __( 'Add the members of your immediate family — their membership rides on yours. You can skip this and add family later.', 'bricks-child' )
			);
			?>
		</p>
		<?php self::render_dev_fill_button( 'family' ); ?>

		<?php self::notice( $status ); ?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" enctype="multipart/form-data">
			<input type="hidden" name="action" value="agarwal_register_family">
			<?php wp_nonce_field( self::NONCE_FAMILY ); ?>

			<div class="agarwal-family-members" data-next-index="<?php echo (int) count( $rows ); ?>">
				<?php foreach ( $rows as $i => $row ) : ?>
					<?php self::family_member_row( (int) $i, is_array( $row ) ? $row : array() ); ?>
				<?php endforeach; ?>

				<?php // Hidden template cloned by onboarding.js for each "+ Add Another Family Member" click. ?>
				<?php self::family_member_row( '__INDEX__', array(), true ); ?>

				<button type="button" class="agarwal-add-member">+ <?php esc_html_e( 'Add Another Family Member', 'bricks-child' ); ?></button>
			</div>

			<div class="agarwal-fairuse-notice" role="note">
				<strong><?php esc_html_e( 'Add only your immediate family: spouse, children, and parents.', 'bricks-child' ); ?></strong>
				<?php esc_html_e( 'Each person you add gets their own membership through your subscription, so every name and relationship must be accurate. Adding anyone who is not close family can result in your membership being permanently cancelled.', 'bricks-child' ); ?>
			</div>

			<div class="agarwal-form-actions">
				<button type="submit" class="agarwal-btn"><?php esc_html_e( 'Continue', 'bricks-child' ); ?></button>
			</div>
		</form>
		<?php
	}

	/**
	 * One repeatable family-member block: First Name, Last Name, Email, Date of
	 * Birth and a required Relationship dropdown (Husband/Wife/Son/Daughter/
	 * Father/Mother). Name is collected as first + last (matching the primary
	 * registrant's account name format); Gender is NOT asked here — it's
	 * derived from the relationship server-side
	 * (Agarwal_Family::gender_for_relation()).
	 *
	 * @param int|string $index      Row index, or '__INDEX__' for the JS clone template.
	 * @param array      $row        ['first_name','last_name','email','dob','relation'] to pre-fill.
	 * @param bool       $is_template Render the hidden clone source.
	 */
	private static function family_member_row( $index, array $row = array(), $is_template = false, $edit_mode = false ) {
		$name  = "agarwal_family_member[{$index}]";
		$get   = fn( $k ) => $row[ $k ] ?? '';
		$class = 'agarwal-family-member-row' . ( $is_template ? ' agarwal-family-member-row--template' : '' );
		// Template inputs are disabled so the placeholder row never submits;
		// onboarding.js clears `disabled` on every clone.
		$disabled = $is_template ? ' disabled' : '';
		?>
		<div class="<?php echo esc_attr( $class ); ?>">
			<?php if ( ! $edit_mode ) : ?>
				<div class="agarwal-family-member-row__head">
					<span class="agarwal-family-member-row__title"><?php esc_html_e( 'Family Member', 'bricks-child' ); ?></span>
					<button type="button" class="agarwal-remove-member"><?php esc_html_e( 'Remove', 'bricks-child' ); ?></button>
				</div>
			<?php endif; ?>
			<div class="agarwal-field">
				<label><?php esc_html_e( 'First Name', 'bricks-child' ); ?> *</label>
				<input type="text" name="<?php echo esc_attr( $name ); ?>[first_name]" value="<?php echo esc_attr( $get( 'first_name' ) ); ?>"<?php echo $disabled; ?>>
			</div>
			<div class="agarwal-field">
				<label><?php esc_html_e( 'Last Name', 'bricks-child' ); ?> *</label>
				<input type="text" name="<?php echo esc_attr( $name ); ?>[last_name]" value="<?php echo esc_attr( $get( 'last_name' ) ); ?>"<?php echo $disabled; ?>>
			</div>
			<div class="agarwal-field">
				<label><?php esc_html_e( 'Email', 'bricks-child' ); ?><span class="agarwal-family-contact-req"<?php echo in_array( $get( 'relation' ), array( 'son', 'daughter' ), true ) ? ' style="display:none;"' : ''; ?>> *</span></label>
				<input type="email" name="<?php echo esc_attr( $name ); ?>[email]" value="<?php echo esc_attr( $get( 'email' ) ); ?>"<?php echo $disabled; ?>>
			</div>
			<div class="agarwal-field">
				<label><?php esc_html_e( 'Mobile Number', 'bricks-child' ); ?><span class="agarwal-family-contact-req"<?php echo in_array( $get( 'relation' ), array( 'son', 'daughter' ), true ) ? ' style="display:none;"' : ''; ?>> *</span></label>
				<input type="tel" name="<?php echo esc_attr( $name ); ?>[mobile_number]" value="<?php echo esc_attr( $get( 'mobile_number' ) ); ?>" placeholder="05XXXXXXXX"<?php echo $disabled; ?>>
			</div>
			<div class="agarwal-field">
				<label><?php esc_html_e( 'Date of Birth', 'bricks-child' ); ?> *</label>
				<input type="date" name="<?php echo esc_attr( $name ); ?>[dob]" value="<?php echo esc_attr( $get( 'dob' ) ); ?>"<?php echo $disabled; ?>>
			</div>
			<?php Agarwal_Profile_Picture::render_field( "agarwal_family_photo[{$index}]", 0, $is_template ); ?>
			<div class="agarwal-field">
				<label><?php esc_html_e( 'Relationship', 'bricks-child' ); ?> *</label>
				<?php if ( $edit_mode ) : ?>
					<input type="hidden" name="<?php echo esc_attr( $name ); ?>[relation]" value="<?php echo esc_attr( $get( 'relation' ) ); ?>">
				<?php endif; ?>
				<select <?php echo $edit_mode ? '' : 'name="' . esc_attr( $name ) . '[relation]" '; ?>class="agarwal-family-relation"<?php echo $disabled . ( $edit_mode ? ' disabled' : '' ); ?>>
					<option value=""><?php esc_html_e( '— Select —', 'bricks-child' ); ?></option>
					<?php foreach ( Agarwal_Family::selectable_relation_labels() as $slug => $label ) : ?>
						<option value="<?php echo esc_attr( $slug ); ?>" <?php selected( $get( 'relation' ), $slug ); ?>><?php echo esc_html( $label ); ?></option>
					<?php endforeach; ?>
				</select>
			</div>
			<div class="agarwal-field">
				<label><?php esc_html_e( 'Gender', 'bricks-child' ); ?> *</label>
				<select name="<?php echo esc_attr( $name ); ?>[gender]" class="agarwal-family-gender"<?php echo $disabled; ?>>
					<option value=""><?php esc_html_e( '— Select —', 'bricks-child' ); ?></option>
					<?php foreach ( array( 'male' => __( 'Male', 'bricks-child' ), 'female' => __( 'Female', 'bricks-child' ), 'other' => __( 'Other', 'bricks-child' ) ) as $g_slug => $g_label ) : ?>
						<option value="<?php echo esc_attr( $g_slug ); ?>" <?php selected( $get( 'gender' ), $g_slug ); ?>><?php echo esc_html( $g_label ); ?></option>
					<?php endforeach; ?>
				</select>
			</div>
			<?php
			$row_status       = (string) $get( 'current_status' );
			$status_options   = Agarwal_Profile_Fields::get_options( 'current_status' );
			$industry_options = Agarwal_Profile_Fields::get_options( 'industry' );
			?>
			<div class="agarwal-field">
				<label><?php esc_html_e( 'Current Status', 'bricks-child' ); ?> *</label>
				<select name="<?php echo esc_attr( $name ); ?>[current_status]" class="agarwal-family-status"<?php echo $disabled; ?>>
					<option value=""><?php esc_html_e( '— Select —', 'bricks-child' ); ?></option>
					<?php foreach ( $status_options as $s_slug => $s_label ) : ?>
						<?php
						// Child-only choices (e.g. "Not yet in school") stay hidden until a Son or Daughter is picked; onboarding.js toggles them.
						$child_only = in_array( $s_slug, Agarwal_Profile_Fields::CHILD_ONLY_STATUSES, true );
						$hidden     = $child_only && ! in_array( $get( 'relation' ), array( 'son', 'daughter' ), true );
						?>
						<option value="<?php echo esc_attr( $s_slug ); ?>" <?php selected( $row_status, $s_slug ); ?><?php echo $child_only ? ' data-child-only="1"' : ''; ?><?php echo $hidden ? ' hidden disabled' : ''; ?>><?php echo esc_html( $s_label ); ?></option>
					<?php endforeach; ?>
				</select>
			</div>
			<div class="agarwal-field agarwal-family-designation"<?php echo 'salaried' === $row_status ? '' : ' style="display:none;"'; ?>>
				<label><?php esc_html_e( 'Designation/Role', 'bricks-child' ); ?> *</label>
				<input type="text" name="<?php echo esc_attr( $name ); ?>[designation_role]" value="<?php echo esc_attr( $get( 'designation_role' ) ); ?>"<?php echo $disabled; ?>>
			</div>
			<div class="agarwal-field agarwal-family-industry"<?php echo in_array( $row_status, Agarwal_Profile_Fields::NO_INDUSTRY_STATUSES, true ) ? ' style="display:none;"' : ''; ?>>
				<label><?php esc_html_e( 'Industry', 'bricks-child' ); ?> *</label>
				<select name="<?php echo esc_attr( $name ); ?>[industry]"<?php echo $disabled; ?>>
					<option value=""><?php esc_html_e( '— Select —', 'bricks-child' ); ?></option>
					<?php foreach ( $industry_options as $i_slug => $i_label ) : ?>
						<option value="<?php echo esc_attr( $i_slug ); ?>" <?php selected( $get( 'industry' ), $i_slug ); ?><?php echo 'Other' === $i_slug ? ' style="font-weight:700;background:#fff3cd;"' : ''; ?>><?php echo esc_html( $i_label ); ?></option>
					<?php endforeach; ?>
				</select>
			</div>
		</div>
		<?php
	}

	public static function handle_register_family() {
		self::require_login_and_nonce( self::NONCE_FAMILY );

		$user_id = get_current_user_id();
		$raw     = self::collect_raw_member_post_fields();

		$result = Agarwal_Family_Registration::register( $user_id, self::members_from_raw( $raw ) );

		if ( is_wp_error( $result ) ) {
			self::set_sticky_state( $user_id, 'family', $raw );
		}

		self::redirect_with_status( is_wp_error( $result ) ? $result->get_error_code() : 'family_registered' );
	}

	/**
	 * Sanitized list of every submitted family-member row, blank rows included
	 * — used both to re-populate the form after a failed submission and (via
	 * members_from_raw()) as the source for registration.
	 *
	 * @return array<int,array{first_name:string,last_name:string,email:string,dob:string,relation:string}>
	 */
	private static function collect_raw_member_post_fields() {
		$rows = ( isset( $_POST['agarwal_family_member'] ) && is_array( $_POST['agarwal_family_member'] ) )
			? wp_unslash( $_POST['agarwal_family_member'] )
			: array();

		$clean = array();
		foreach ( $rows as $row_index => $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$clean[] = array(
				'row_index'     => $row_index,
				'first_name'    => sanitize_text_field( $row['first_name'] ?? '' ),
				'last_name'     => sanitize_text_field( $row['last_name'] ?? '' ),
				'email'         => sanitize_email( $row['email'] ?? '' ),
				'dob'           => sanitize_text_field( $row['dob'] ?? '' ),
				'relation'      => sanitize_key( $row['relation'] ?? '' ),
				'gender'        => sanitize_key( $row['gender'] ?? '' ),
				'current_status'   => sanitize_key( $row['current_status'] ?? '' ),
				'designation_role' => sanitize_text_field( $row['designation_role'] ?? '' ),
				'industry'         => sanitize_text_field( $row['industry'] ?? '' ),
				'mobile_number' => sanitize_text_field( $row['mobile_number'] ?? '' ),
			);
		}
		return $clean;
	}

	// -- Edit mode: a STEP_COMPLETE user re-visiting Info/Family from /membership/ --

	public static function handle_start_edit_profile() {
		self::require_login_and_nonce( self::NONCE_EDIT_START );

		$user_id = get_current_user_id();
		if ( ! Agarwal_Onboarding_State::start_editing( $user_id ) ) {
			wp_die( esc_html__( 'Your registration is not yet complete.', 'bricks-child' ), 403 );
		}

		// Which screen to open: the member's own details unless the button asked
		// for a family member / the add form AND the member is allowed to.
		$view   = isset( $_POST['agarwal_edit_view'] ) ? sanitize_key( wp_unslash( $_POST['agarwal_edit_view'] ) ) : '';
		$member = isset( $_POST['agarwal_edit_member'] ) ? (int) $_POST['agarwal_edit_member'] : 0;
		$args   = array();
		if ( 'member' === $view && self::can_edit_family_member( $user_id, $member ) ) {
			$args = array( 'agarwal_edit' => 'member', 'agarwal_edit_member' => $member );
		} elseif ( 'add' === $view && 'not_primary' !== self::add_family_block_reason( $user_id ) ) {
			$args = array( 'agarwal_edit' => 'add' );
		}

		wp_safe_redirect( add_query_arg( $args, Agarwal_Membership_CTA::register_url() ) );
		exit;
	}

	/**
	 * A save worked: leave edit mode and go back to /membership/, which shows a
	 * confirmation for $status (see Agarwal_Dashboard_Shortcodes).
	 */
	private static function finish_edit( $user_id, $status ) {
		Agarwal_Onboarding_State::stop_editing( $user_id );
		// Whatever an earlier failed attempt left behind must not resurface later.
		delete_transient( "agarwal_sticky_edit_info_{$user_id}" );
		delete_transient( "agarwal_sticky_edit_family_{$user_id}" );
		$account = apply_filters( 'agarwal_member_account_url', home_url( '/membership/' ) );
		wp_safe_redirect( add_query_arg( 'agarwal_saved', $status, $account ) );
		exit;
	}

	public static function handle_stop_edit_profile() {
		self::require_login_and_nonce( self::NONCE_EDIT_STOP );

		Agarwal_Onboarding_State::stop_editing( get_current_user_id() );

		wp_safe_redirect( apply_filters( 'agarwal_member_account_url', home_url( '/membership/' ) ) );
		exit;
	}

	/**
	 * Who may edit whom on the Edit Profile screens.
	 *
	 * Only the unit's primary edits family members, never themselves through the
	 * member form, never someone who signed themselves up (they own their own
	 * account), and never anyone outside their own household.
	 */
	public static function can_edit_family_member( $viewer_id, $member_user_id ) {
		$unit = class_exists( 'Agarwal_Family' ) ? Agarwal_Family::get_unit_for_user( (int) $viewer_id ) : null;
		if ( ! $unit || (int) $unit->primary_user_id !== (int) $viewer_id ) {
			return false;
		}
		foreach ( Agarwal_Family::get_members( (int) $unit->id ) as $m ) {
			if ( (int) $m->user_id === (int) $member_user_id ) {
				return Agarwal_Family::RELATION_SELF !== $m->relation
					&& ! get_user_meta( (int) $member_user_id, Agarwal_Quick_Registration::META_SELF_REGISTERED, true );
			}
		}
		return false;
	}

	/**
	 * Why $viewer_id cannot add family members right now: '' if they can,
	 * 'not_primary' (no household of their own to add to) or 'individual_plan'.
	 */
	public static function add_family_block_reason( $viewer_id ) {
		$unit = class_exists( 'Agarwal_Family' ) ? Agarwal_Family::get_unit_for_user( (int) $viewer_id ) : null;
		if ( ! $unit || (int) $unit->primary_user_id !== (int) $viewer_id ) {
			return 'not_primary';
		}
		return self::individual_plan_blocks_adding_members( (int) $viewer_id ) ? 'individual_plan' : '';
	}

	/**
	 * The Edit Profile page: ONE screen at a time, each with a single form whose
	 * Save sits at the bottom beside a Cancel.
	 *   profile (default) — the member's own details,
	 *   member            — one family member's details (primary only),
	 *   add               — add family members (primary only).
	 * ?agarwal_edit= (and ?agarwal_edit_member=) on the registration page choose
	 * the screen; the entry buttons on /membership/ set them (see
	 * handle_start_edit_profile()). A successful save sends the member back to
	 * /membership/ with a confirmation (see finish_edit()).
	 *
	 * @param bool $show_family False for a non-primary, who only ever gets their own details.
	 */
	private static function render_edit( $user_id, $show_family = true ) {
		$status = isset( $_GET['agarwal_step'] ) ? sanitize_key( wp_unslash( $_GET['agarwal_step'] ) ) : '';
		$view   = ( $show_family && isset( $_GET['agarwal_edit'] ) ) ? sanitize_key( wp_unslash( $_GET['agarwal_edit'] ) ) : 'profile';
		$member = isset( $_GET['agarwal_edit_member'] ) ? (int) $_GET['agarwal_edit_member'] : 0;
		?>
		<div class="agarwal-edit-profile" data-unsaved-message="<?php echo esc_attr__( 'You have unsaved changes. If you leave without saving, they will be lost. Leave anyway?', 'bricks-child' ); ?>">
			<?php // Cancel / back leaves without saving. One shared form; the buttons point at it with form="…". ?>
			<form id="agarwal-cancel-edit" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" hidden>
				<input type="hidden" name="action" value="agarwal_stop_edit_profile">
				<?php wp_nonce_field( self::NONCE_EDIT_STOP ); ?>
			</form>
			<p class="agarwal-edit-back"><button type="submit" form="agarwal-cancel-edit" class="agarwal-back-link">&larr; <?php esc_html_e( 'Back to My Membership', 'bricks-child' ); ?></button></p>
			<?php
			if ( 'member' === $view ) {
				self::render_edit_member( $user_id, $member, $status );
			} elseif ( 'add' === $view ) {
				self::render_edit_add( $user_id, $status );
			} else {
				self::render_edit_details( $user_id, $status );
			}
			?>
		</div>
		<?php
	}

	private static function render_cancel_button() {
		printf(
			'<button type="submit" form="agarwal-cancel-edit" class="agarwal-btn agarwal-btn--ghost">%s</button>',
			esc_html__( 'Cancel', 'bricks-child' )
		);
	}

	/** Screen: the member's own details. */
	private static function render_edit_details( $user_id, $status ) {
		echo '<h2>' . esc_html__( 'Edit Your Details', 'bricks-child' ) . '</h2>';
		self::notice( $status );

		$sticky = self::get_sticky_state( $user_id, 'edit_info' );
		$values = $sticky ? $sticky['posted'] : Agarwal_Profile::get( $user_id );
		$errors = $sticky ? $sticky['errors'] : array();
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" enctype="multipart/form-data">
			<input type="hidden" name="action" value="agarwal_save_info">
			<?php wp_nonce_field( self::NONCE_INFO ); ?>

			<?php foreach ( Agarwal_Profile_Fields::get_fields() as $key => $field ) : ?>
				<?php
				$account_sourced = ! empty( $field['account_sourced'] );
				$stored_upstream = ! empty( $field['readonly_if_set'] )
					? (string) get_user_meta( $user_id, Agarwal_Profile::META_PREFIX . $key, true )
					: '';
				$field_error = $errors[ $key ] ?? '';
				?>
				<div class="agarwal-field<?php echo $field_error ? ' agarwal-field--error' : ''; ?>"<?php echo self::conditional_attrs( $key, $field, $values ); ?>>
					<label for="agarwal_info_<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $field['label'] ); ?><?php echo self::required_marker( $key, $field, $values, $stored_upstream ); ?></label>
					<?php if ( $account_sourced ) : ?>
						<p class="agarwal-field__static"><?php echo esc_html( Agarwal_Profile::account_full_name( $user_id ) ); ?></p>
					<?php elseif ( '' !== $stored_upstream ) : ?>
						<?php $opts = Agarwal_Profile_Fields::get_options( $key ); ?>
						<p class="agarwal-field__static"><?php echo esc_html( $opts[ $stored_upstream ] ?? $stored_upstream ); ?></p>
					<?php else : ?>
						<?php self::render_field( $key, $field, $values[ $key ] ?? '' ); ?>
					<?php endif; ?>
					<?php if ( $field_error ) : ?>
						<p class="agarwal-field-error"><?php echo esc_html( $field_error ); ?></p>
					<?php endif; ?>
				</div>
				<?php
				if ( 'date_of_birth' === $key ) {
					Agarwal_Profile_Picture::render_field( 'agarwal_profile_picture', $user_id );
				}
				?>
			<?php endforeach; ?>

			<div class="agarwal-form-actions">
				<button type="submit" class="agarwal-btn"><?php esc_html_e( 'Save my details', 'bricks-child' ); ?></button>
				<?php self::render_cancel_button(); ?>
			</div>
		</form>
		<?php
	}

	/** Screen: one family member's details (the primary editing someone they added). */
	private static function render_edit_member( $user_id, $member_user_id, $status ) {
		if ( ! self::can_edit_family_member( $user_id, $member_user_id ) ) {
			echo '<h2>' . esc_html__( 'Edit Family Member', 'bricks-child' ) . '</h2>';
			self::notice( 'member_not_editable' );
			return;
		}

		$user    = get_userdata( $member_user_id );
		$profile = Agarwal_Profile::get( $member_user_id );
		$unit    = Agarwal_Family::get_unit_for_user( $user_id );
		$labels  = Agarwal_Family::selectable_relation_labels();
		$relation = '';
		foreach ( Agarwal_Family::get_members( (int) $unit->id ) as $m ) {
			if ( (int) $m->user_id === (int) $member_user_id ) {
				$relation = $m->relation;
			}
		}

		$row = array(
			'first_name'       => $user->first_name,
			'last_name'        => $user->last_name,
			'email'            => $user->user_email,
			'mobile_number'    => $profile['mobile_number'] ?? '',
			'dob'              => $profile['date_of_birth'] ?? '',
			'relation'         => $relation,
			'gender'           => $profile['gender'] ?? '',
			'current_status'   => $profile['current_status'] ?? '',
			'designation_role' => $profile['designation_role'] ?? '',
			'industry'         => $profile['industry'] ?? '',
		);
		// A failed save re-shows what was typed (the relationship is fixed, so keep the stored one).
		$sticky = self::get_sticky_state( $user_id, "edit_member_{$member_user_id}" );
		if ( $sticky && ! empty( $sticky['posted'][0] ) && is_array( $sticky['posted'][0] ) ) {
			$row             = $sticky['posted'][0];
			$row['relation'] = $relation;
		}

		$name = $user->first_name ? $user->first_name : $user->display_name;

		/* translators: %s: the family member's first name */
		echo '<h2>' . esc_html( sprintf( __( 'Edit %s\'s details', 'bricks-child' ), $name ) ) . '</h2>';
		printf( '<p class="agarwal-onboarding__hint">%s</p>', esc_html( $labels[ $relation ] ?? ucfirst( $relation ) ) );
		self::notice( $status );
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" enctype="multipart/form-data">
			<input type="hidden" name="action" value="agarwal_update_family_member">
			<input type="hidden" name="agarwal_member_user_id" value="<?php echo (int) $member_user_id; ?>">
			<?php wp_nonce_field( self::NONCE_UPDATE_FAMILY ); ?>
			<div class="agarwal-family-members">
				<?php self::family_member_row( 0, $row, false, true ); ?>
			</div>
			<div class="agarwal-form-actions">
				<?php /* translators: %s: the family member's first name */ ?>
				<button type="submit" class="agarwal-btn"><?php echo esc_html( sprintf( __( 'Save %s\'s details', 'bricks-child' ), $name ) ); ?></button>
				<?php self::render_cancel_button(); ?>
			</div>
		</form>
		<?php
	}

	/** Screen: add family members. */
	private static function render_edit_add( $user_id, $status ) {
		echo '<h2>' . esc_html__( 'Add a Family Member', 'bricks-child' ) . '</h2>';

		$blocked = self::add_family_block_reason( $user_id );
		if ( 'not_primary' === $blocked ) {
			self::notice( 'not_primary' );
			return;
		}
		if ( 'individual_plan' === $blocked ) {
			printf( '<p class="agarwal-form-notice agarwal-form-notice--error">%s</p>', wp_kses_post( self::individual_plan_block_message() ) );
			return;
		}

		self::notice( $status );

		$sticky = self::get_sticky_state( $user_id, 'edit_family' );
		$rows   = ( $sticky && ! empty( $sticky['posted'] ) && is_array( $sticky['posted'] ) )
			? array_values( $sticky['posted'] )
			: array( array() );
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" enctype="multipart/form-data">
			<input type="hidden" name="action" value="agarwal_add_family_member">
			<?php wp_nonce_field( self::NONCE_ADD_FAMILY ); ?>

			<div class="agarwal-family-members" data-next-index="<?php echo (int) count( $rows ); ?>">
				<?php foreach ( $rows as $i => $row ) : ?>
					<?php self::family_member_row( (int) $i, is_array( $row ) ? $row : array() ); ?>
				<?php endforeach; ?>
				<?php self::family_member_row( '__INDEX__', array(), true ); ?>
				<button type="button" class="agarwal-add-member">+ <?php esc_html_e( 'Add another person', 'bricks-child' ); ?></button>
			</div>

			<div class="agarwal-fairuse-notice" role="note">
				<strong><?php esc_html_e( 'Add only your immediate family: spouse, children, and parents.', 'bricks-child' ); ?></strong>
				<?php esc_html_e( 'Each person you add gets their own membership through your subscription, so every name and relationship must be accurate. Adding anyone who is not close family can result in your membership being permanently cancelled.', 'bricks-child' ); ?>
			</div>

			<div class="agarwal-form-actions">
				<button type="submit" class="agarwal-btn"><?php esc_html_e( 'Add to my membership', 'bricks-child' ); ?></button>
				<?php self::render_cancel_button(); ?>
			</div>
		</form>
		<?php
	}

	/** Whether $user_id's unit is currently locked to individual_annual — adding a member is blocked. */
	private static function individual_plan_blocks_adding_members( $user_id ) {
		if ( ! class_exists( 'Agarwal_Membership' ) ) {
			return false;
		}
		$membership = Agarwal_Membership::active_for_user( $user_id );
		return $membership && 'individual_annual' === $membership->plan;
	}

	/** Single source of the block message's copy — used both proactively here and by notice()'s error mapping. */
	public static function individual_plan_block_message() {
		// No self-serve plan change until the payment gateway is live (the
		// manage-membership button needs it), so say it's paused for now.
		if ( ! Agarwal_Onboarding_State::payment_step_enabled() ) {
			return esc_html__( "Adding family members is temporarily unavailable. We're working on bringing it back soon. Thank you for your patience.", 'bricks-child' );
		}

		return sprintf(
			/* translators: 1: "contact us" mailto link, 2: link to the membership page */
			__( 'Adding family members requires the Family plan. Please %1$s to change your plan, or use the manage-membership button on %2$s.', 'bricks-child' ),
			sprintf( '<a href="%s">%s</a>', esc_url( 'mailto:' . self::CONTACT_EMAIL ), esc_html__( 'contact us', 'bricks-child' ) ),
			sprintf( '<a href="%s">%s</a>', esc_url( apply_filters( 'agarwal_member_account_url', home_url( '/membership/' ) ) ), esc_html__( 'the Membership page', 'bricks-child' ) )
		);
	}

	public static function handle_update_family_member() {
		self::require_login_and_nonce( self::NONCE_UPDATE_FAMILY );

		$user_id = get_current_user_id();
		$member  = isset( $_POST['agarwal_member_user_id'] ) ? (int) $_POST['agarwal_member_user_id'] : 0;
		$raw     = self::collect_raw_member_post_fields();
		$rows    = self::members_from_raw( $raw );

		$result = $rows
			? Agarwal_Family_Registration::update_member( $user_id, $member, $rows[0] )
			: new WP_Error( 'invalid_member', 'empty' );

		if ( is_wp_error( $result ) ) {
			// Keep what was typed for a validation failure; a blank or refused save shows the saved values.
			if ( $rows && ! in_array( $result->get_error_code(), array( 'not_primary', 'member_not_editable' ), true ) ) {
				self::set_sticky_state( $user_id, "edit_member_{$member}", $raw );
			}
			self::redirect_with_status( $result->get_error_code(), array( 'agarwal_edit' => 'member', 'agarwal_edit_member' => $member ) );
		}

		delete_transient( "agarwal_sticky_edit_member_{$member}_{$user_id}" );
		self::finish_edit( $user_id, 'family_member_updated' );
	}

	public static function handle_add_family_member() {
		self::require_login_and_nonce( self::NONCE_ADD_FAMILY );

		$user_id = get_current_user_id();
		$raw     = self::collect_raw_member_post_fields();

		$result = Agarwal_Family_Registration::add_members( $user_id, self::members_from_raw( $raw ) );

		if ( is_wp_error( $result ) ) {
			self::set_sticky_state( $user_id, 'edit_family', $raw );
			self::redirect_with_status( $result->get_error_code(), array( 'agarwal_edit' => 'add' ) );
		}

		self::finish_edit( $user_id, 'family_member_added' );
	}

	/** Drop entirely-empty rows; the rest go to Agarwal_Family_Registration::register() for validation. */
	private static function members_from_raw( array $raw ) {
		$members = array();
		foreach ( $raw as $row ) {
			if ( '' === $row['first_name'] && '' === $row['last_name'] && '' === $row['email'] && '' === $row['relation'] && '' === $row['mobile_number'] && '' === $row['dob'] ) {
				continue;
			}
			$members[] = array(
				'first_name'    => $row['first_name'],
				'last_name'     => $row['last_name'],
				'email'         => $row['email'],
				'relation'      => $row['relation'],
				'dob'           => $row['dob'],
				'gender'        => $row['gender'],
				'current_status'   => $row['current_status'],
				'designation_role' => $row['designation_role'],
				'industry'         => $row['industry'],
				'mobile_number' => $row['mobile_number'],
				'photo'         => self::family_photo_file( $row['row_index'] ),
			);
		}
		return $members;
	}

	/**
	 * The uploaded picture for family row $row_index, as a single $_FILES-shaped
	 * entry (PHP nests multi-file inputs by field, then property, then index),
	 * or null if that row had no file input / nothing chosen.
	 */
	private static function family_photo_file( $row_index ) {
		if ( ! isset( $_FILES['agarwal_family_photo']['name'][ $row_index ] ) ) {
			return null;
		}

		$f = $_FILES['agarwal_family_photo'];

		return array(
			'name'     => $f['name'][ $row_index ],
			'type'     => $f['type'][ $row_index ] ?? '',
			'tmp_name' => $f['tmp_name'][ $row_index ] ?? '',
			'error'    => $f['error'][ $row_index ] ?? UPLOAD_ERR_NO_FILE,
			'size'     => $f['size'][ $row_index ] ?? 0,
		);
	}

	/**
	 * "Sticky" form state: what was actually typed + any field errors,
	 * surviving exactly one redirect-render round trip after a failed
	 * submission. Without this, a validation failure sends the user back to
	 * a blank form (redirect_with_status() is a fresh GET, so nothing
	 * posted survives on its own) — a real reported annoyance, not
	 * theoretical. One-time use, like WP core's own settings-errors
	 * transient pattern: get_sticky_state() deletes it on read, so a plain
	 * page reload afterward shows real saved state, not stale posted data.
	 */
	private static function set_sticky_state( $user_id, $form, array $posted, array $errors = array() ) {
		set_transient( "agarwal_sticky_{$form}_{$user_id}", array( 'posted' => $posted, 'errors' => $errors ), 5 * MINUTE_IN_SECONDS );
	}

	/** @return array{posted: array, errors: array}|null */
	private static function get_sticky_state( $user_id, $form ) {
		$key   = "agarwal_sticky_{$form}_{$user_id}";
		$state = get_transient( $key );
		if ( false === $state ) {
			return null;
		}
		delete_transient( $key );
		return $state;
	}

	// -- shared helpers ---------------------------------------------------

	private static function require_login_and_nonce( $nonce_action ) {
		if ( ! is_user_logged_in() ) {
			wp_die( esc_html__( 'You must be logged in to do this.', 'bricks-child' ), 403 );
		}
		if ( ! isset( $_POST['_wpnonce'] ) || ! wp_verify_nonce( wp_unslash( $_POST['_wpnonce'] ), $nonce_action ) ) {
			wp_die( esc_html__( 'Security check failed. Please go back and try again.', 'bricks-child' ), 403 );
		}
	}

	private static function redirect_with_status( $status, array $extra_args = array() ) {
		$redirect = wp_get_referer() ?: home_url( '/' );
		wp_safe_redirect( add_query_arg( array_merge( array( 'agarwal_step' => $status ), $extra_args ), $redirect ) );
		exit;
	}

	private static function notice( $status ) {
		if ( ! $status ) {
			return;
		}
		$messages = array(
			'otp_sent'          => array( 'success', __( 'A verification code has been sent to your phone.', 'bricks-child' ) ),
			'email_verification_sent' => array( 'success', __( 'Confirmation email sent. Please open the link in it, then return here.', 'bricks-child' ) ),
			'email_verified'    => array( 'success', __( 'Thank you — your email address is confirmed.', 'bricks-child' ) ),
			'email_link_invalid' => array( 'error', __( 'That confirmation link is invalid or has expired. Please request a new one.', 'bricks-child' ) ),
			'email_verification_throttled' => array( 'error', __( 'A confirmation email was just sent. Please check your inbox (and spam folder) before requesting another.', 'bricks-child' ) ),
			'email_not_verified' => array( 'error', __( 'Please confirm your email address before paying.', 'bricks-child' ) ),
			'email_changed'     => array( 'success', __( 'Email updated. We sent a new confirmation link to the new address.', 'bricks-child' ) ),
			'email_mismatch'    => array( 'error', __( 'The two email addresses don\'t match. Please try again.', 'bricks-child' ) ),
			'invalid_email'     => array( 'error', __( 'Please enter a valid email address.', 'bricks-child' ) ),
			'email_exists'      => array( 'error', __( 'An account with that email already exists.', 'bricks-child' ) ),
			'email_locked'      => array( 'error', __( 'Your email address is already confirmed and can\'t be changed here.', 'bricks-child' ) ),
			'gender_relation_mismatch' => array( 'error', __( 'A family member\'s gender doesn\'t match their relationship (for example a Son marked Female). Please correct it.', 'bricks-child' ) ),
			'info_saved'        => array( 'success', __( 'Details saved. Please add your family details next.', 'bricks-child' ) ),
			'invalid_picture'   => array( 'error', __( 'Your profile picture could not be used — please choose a JPG, PNG or WebP image under 3 MB.', 'bricks-child' ) ),
			'invalid_member_photo' => array( 'error', __( 'A family member\'s picture could not be used — please choose a JPG, PNG or WebP image under 3 MB for each, or leave it blank.', 'bricks-child' ) ),
			'info_verified'     => array( 'success', __( 'Phone verified! Please add your family details next.', 'bricks-child' ) ),
			'family_registered' => array( 'success', Agarwal_Onboarding_State::payment_step_enabled() ? __( 'Family details saved. Please select a membership plan next.', 'bricks-child' ) : __( 'Family details saved. Your registration is complete.', 'bricks-child' ) ),
			'membership_active' => array( 'success', __( 'Payment received — your membership is now active. Welcome!', 'bricks-child' ) ),
			'payment_processing' => array( 'info', __( 'Payment received — we\'re finalizing your membership. This can take a few seconds; refresh the page if it doesn\'t update shortly.', 'bricks-child' ) ),
			'checkout_cancelled' => array( 'error', __( 'Checkout was cancelled. You can pick a plan and try again whenever you\'re ready.', 'bricks-child' ) ),
			'payments_unconfigured' => array( 'error', __( 'Online payments are temporarily unavailable. Please try again later or contact the Agarwal Samaj UAE team.', 'bricks-child' ) ),
			'invalid_code'      => array( 'error', __( 'That code is incorrect or has expired.', 'bricks-child' ) ),
			'invalid_phone'     => array( 'error', __( 'Please enter a valid UAE mobile number.', 'bricks-child' ) ),
			'invalid_member_status' => array( 'error', __( 'Please choose a current status for each family member.', 'bricks-child' ) ),
			'invalid_member_designation' => array( 'error', __( 'Please enter a designation/role for each family member who is a salaried professional.', 'bricks-child' ) ),
			'invalid_member_industry' => array( 'error', __( 'Please choose an industry for each family member (students can leave it blank).', 'bricks-child' ) ),
			'invalid_member_dob' => array( 'error', __( 'Please enter a valid date of birth for each family member.', 'bricks-child' ) ),
			'invalid_member_gender' => array( 'error', __( 'Please choose a gender for each family member.', 'bricks-child' ) ),
			'invalid_member'    => array( 'error', __( 'Each family member needs a first name, last name and a valid email address (email is optional for a son or daughter).', 'bricks-child' ) ),
			'invalid_relation'  => array( 'error', __( 'Please choose a relationship for each family member.', 'bricks-child' ) ),
			'duplicate_email'   => array( 'error', __( 'Each family member needs a unique email address.', 'bricks-child' ) ),
			'invalid_member_phone' => array( 'error', __( 'Please enter a valid UAE mobile number for each family member (optional for a son or daughter).', 'bricks-child' ) ),
			'unverified_member_phone' => array( 'error', __( 'Please verify each family member\'s mobile number before continuing.', 'bricks-child' ) ),
			'already_in_family' => array( 'error', __( 'This person is already linked to a family unit.', 'bricks-child' ) ),
			'validation_failed' => array( 'error', __( 'Please correct the highlighted fields.', 'bricks-child' ) ),
			'no_pending_otp'    => array( 'error', __( 'Please request a verification code first.', 'bricks-child' ) ),
			'profile_updated'   => array( 'success', __( 'Your profile has been updated.', 'bricks-child' ) ),
			'family_member_updated' => array( 'success', __( 'Family member updated.', 'bricks-child' ) ),
			'member_not_editable' => array( 'error', __( 'That family member cannot be edited here.', 'bricks-child' ) ),
			'family_member_added' => array( 'success', __( 'Family member added. Their access is now active if your membership is.', 'bricks-child' ) ),
			'no_members'        => array( 'error', __( 'Please add at least one family member.', 'bricks-child' ) ),
			'not_primary'       => array( 'error', __( 'Only the primary member of a family unit can add new family members.', 'bricks-child' ) ),
			'individual_plan_blocks_family' => array( 'error', self::individual_plan_block_message(), true ),
		);

		if ( isset( $messages[ $status ] ) ) {
			list( $type, $text ) = $messages[ $status ];
			$allow_html = ! empty( $messages[ $status ][2] );
			printf(
				'<p class="agarwal-form-notice agarwal-form-notice--%s">%s</p>',
				esc_attr( $type ),
				$allow_html ? wp_kses_post( $text ) : esc_html( $text )
			);
			return;
		}

		// Fallback so an unmapped WP_Error code never fails silently.
		printf(
			'<p class="agarwal-form-notice agarwal-form-notice--error">%s</p>',
			esc_html( sprintf( __( 'Something went wrong (%s). Please try again.', 'bricks-child' ), str_replace( '_', ' ', $status ) ) )
		);
	}
}
