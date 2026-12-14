<?php
/**
 * Dashboard: front-end shortcode ([agarwal_dashboard]).
 *
 * Read-only member dashboard — My Profile, Membership status & validity,
 * Payment history (owner-only), My Family. All data + all visibility gating
 * comes from Agarwal_Dashboard_Data; this class only renders what it's
 * handed and never decides who may see what.
 *
 * Same shortcode + plain-render pattern as Modules B and C: drops cleanly
 * into a bare WP page today or a Bricks Shortcode element later. Styling
 * reuses the site brand tokens via onboarding.css + a small dashboard.css.
 *
 * No agarwal_log_activity() calls — nothing here changes state.
 */

defined( 'ABSPATH' ) || exit;

class Agarwal_Dashboard_Shortcodes {

	const CONTACT_EMAIL = 'uaeagarwalsamaj@gmail.com';

	public static function init() {
		add_shortcode( 'agarwal_dashboard', array( __CLASS__, 'render' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'maybe_enqueue_assets' ) );
	}

	/** Only loads on pages that actually use [agarwal_dashboard]. */
	public static function maybe_enqueue_assets() {
		if ( ! is_singular() ) {
			return;
		}
		$post = get_post();
		if ( ! $post || ! has_shortcode( $post->post_content, 'agarwal_dashboard' ) ) {
			return;
		}

		$dir = get_stylesheet_directory();
		$uri = get_stylesheet_directory_uri();

		// onboarding.css carries the shared .agarwal-btn / .agarwal-field /
		// .agarwal-form-notice tokens the dashboard and the nested
		// [agarwal_manage_membership] button both use.
		wp_enqueue_style(
			'agarwal-onboarding',
			$uri . '/inc/onboarding/assets/onboarding.css',
			array(),
			filemtime( $dir . '/inc/onboarding/assets/onboarding.css' )
		);
		wp_enqueue_style(
			'agarwal-dashboard',
			$uri . '/inc/dashboard/assets/dashboard.css',
			array( 'agarwal-onboarding' ),
			filemtime( $dir . '/inc/dashboard/assets/dashboard.css' )
		);
	}

	public static function render() {
		if ( ! is_user_logged_in() ) {
			return self::render_logged_out();
		}

		$data = Agarwal_Dashboard_Data::for_user();

		if ( is_wp_error( $data ) ) {
			return '<div class="agarwal-dashboard"><div class="agarwal-dashboard__card"><p class="agarwal-form-notice agarwal-form-notice--error">'
				. esc_html( $data->get_error_message() )
				. '</p></div></div>';
		}

		ob_start();
		?>
		<div class="agarwal-dashboard">
			<header class="agarwal-dashboard__header">
				<p class="agarwal-dashboard__greeting">
					<?php echo get_avatar( get_current_user_id(), 48, '', '', array( 'class' => 'agarwal-dashboard__avatar', 'extra_attr' => 'style="border-radius:50%;vertical-align:middle;margin-right:10px;"' ) ); ?>
					<?php
					/* translators: %s: member's name */
					printf( esc_html__( 'Welcome, %s.', 'bricks-child' ), '<strong>' . esc_html( $data['display_name'] ) . '</strong>' );
					?>
				</p>
			</header>

			<?php self::render_saved_notice(); ?>

			<?php
			// While registration is incomplete, "My Profile" IS "your
			// registration" — there's no separate profile step in this data
			// model yet, so show the ONE incomplete-registration card, not a
			// second "profile incomplete" warning + CTA pointing at the same
			// onboarding flow. Once onboarding_complete is true, the profile
			// section becomes the real standalone "My Profile" view again
			// (and its own incomplete-state warning is meaningful there, for
			// the genuine edge case of a complete-onboarding-but-incomplete-
			// profile record).
			if ( ! $data['onboarding_complete'] ) {
				self::render_onboarding_incomplete_notice( $data );
			}

			self::render_membership_section( $data['membership'], $data['can_manage_billing'] );

			if ( $data['onboarding_complete'] ) {
				self::render_profile_section( $data['profile'] );
			}

			// No payment history until the payment gateway is live (same switch as the payment step).
			if ( ! class_exists( 'Agarwal_Onboarding_State' ) || Agarwal_Onboarding_State::payment_step_enabled() ) {
				self::render_payments_section( $data['payments'] );
			}

			if ( $data['family'] ) {
				self::render_family_section( $data['family'] );
			}
			?>
		</div>
		<?php
		return ob_get_clean();
	}

	// -- logged out ------------------------------------------------------

	/**
	 * A member who just set a password via `wp-login.php?action=resetpass`
	 * is redirected here by Agarwal_Password_Reset_Redirect, but isn't
	 * logged in yet — this shows the "password set" notice plus the
	 * styled embedded login form (wraps wp_login_form(); the actual
	 * styling lives in onboarding.css under .agarwal-embedded-login).
	 */
	private static function render_logged_out() {
		$password_just_set = isset( $_GET[ Agarwal_Password_Reset_Redirect::FLAG ] );
		$login_failed       = isset( $_GET[ Agarwal_Login_Failure_Redirect::FLAG ] );

		ob_start();
		?>
		<div class="agarwal-dashboard">
			<div class="agarwal-dashboard__card">
				<?php if ( $password_just_set ) : ?>
					<p class="agarwal-form-notice agarwal-form-notice--success"><?php esc_html_e( 'Password set — log in below.', 'bricks-child' ); ?></p>
				<?php endif; ?>
				<?php if ( $login_failed ) : ?>
					<p class="agarwal-form-notice agarwal-form-notice--error"><?php esc_html_e( 'That email or password wasn\'t right. Please try again.', 'bricks-child' ); ?></p>
				<?php endif; ?>
				<p><?php esc_html_e( 'Please log in to view your membership dashboard.', 'bricks-child' ); ?></p>
				<div class="agarwal-embedded-login">
					<?php echo wp_login_form( array( 'echo' => false, 'redirect' => self::login_redirect_target() ) ); ?>
				</div>
				<?php self::render_pending_approval_hint(); ?>
			</div>
		</div>
		<?php
		return ob_get_clean();
	}

	/**
	 * Where the embedded login form sends a member after a successful
	 * login. Defaults to /membership/ itself (wp_login_form()'s own
	 * default), but honours a same-site `?redirect_to=` deep link — used by
	 * Agarwal_Payment_Return / Agarwal_Mock_Checkout so a member whose
	 * session lapsed mid-checkout logs in here (never wp-login.php) and
	 * lands back exactly where the payment flow needs them, instead of
	 * losing that context.
	 */
	private static function login_redirect_target() {
		$default = apply_filters( 'agarwal_member_account_url', home_url( '/membership/' ) );

		if ( ! isset( $_GET['redirect_to'] ) || ! is_string( $_GET['redirect_to'] ) ) {
			return $default;
		}

		return wp_validate_redirect( wp_unslash( $_GET['redirect_to'] ), $default );
	}

	/** Quiet secondary note for an applicant still waiting on the approval/set-password email. */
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

	// -- sections ------------------------------------------------------

	private static function render_onboarding_incomplete_notice( array $data ) {
		?>
		<div class="agarwal-dashboard__card agarwal-dashboard__card--flag">
			<h2><?php esc_html_e( 'Your registration isn\'t finished', 'bricks-child' ); ?></h2>
			<?php if ( $data['is_primary'] ) : ?>
				<p><?php esc_html_e( 'A few steps of your membership registration are still outstanding.', 'bricks-child' ); ?></p>
				<a class="agarwal-btn" href="<?php echo esc_url( $data['profile']['complete_url'] ); ?>">
					<?php esc_html_e( 'Continue registration', 'bricks-child' ); ?>
				</a>
			<?php else : ?>
				<p><?php esc_html_e( 'The primary member of your household is completing your family\'s membership. Once it\'s active, your access is set up automatically — there\'s nothing you need to do here.', 'bricks-child' ); ?></p>
			<?php endif; ?>
		</div>
		<?php
	}

	private static function render_membership_section( $membership, $can_manage_billing ) {
		if ( ! $membership || empty( $membership['has_row'] ) ) {
			self::render_membership_empty( $membership );
			return;
		}
		?>
		<section class="agarwal-dashboard__card">
			<h2><?php esc_html_e( 'Membership status &amp; validity', 'bricks-child' ); ?></h2>

			<?php if ( empty( $membership['is_own'] ) && ! empty( $membership['held_by'] ) ) : ?>
				<p class="agarwal-dashboard__familyline">
					<?php
					/* translators: %s: primary member's name */
					printf( esc_html__( 'This is a family membership held by %s. Your access is included in it.', 'bricks-child' ), '<strong>' . esc_html( $membership['held_by'] ) . '</strong>' );
					?>
				</p>
			<?php endif; ?>

			<dl class="agarwal-dashboard__deflist">
				<div>
					<dt><?php esc_html_e( 'Status', 'bricks-child' ); ?></dt>
					<dd>
						<span class="agarwal-badge agarwal-badge--<?php echo $membership['is_active'] ? 'ok' : 'off'; ?>">
							<?php echo esc_html( $membership['status_label'] ); ?>
						</span>
						<?php if ( $membership['is_active'] ) : ?>
							<span class="agarwal-badge agarwal-badge--ok"><?php esc_html_e( 'Paid', 'bricks-child' ); ?></span>
						<?php endif; ?>
					</dd>
				</div>
				<?php // The plan and the start date are deliberately not shown; members see one expiry date. ?>
				<?php if ( ! empty( $membership['expiry_date'] ) ) : ?>
					<div>
						<dt><?php esc_html_e( 'Membership expiry date', 'bricks-child' ); ?></dt>
						<dd><?php echo esc_html( date_i18n( 'j F Y', strtotime( $membership['expiry_date'] ) ) ); ?></dd>
					</div>
				<?php endif; ?>
			</dl>

			<?php if ( $can_manage_billing ) : ?>
				<div class="agarwal-dashboard__actions">
					<?php
					// Cancellation (and card updates / invoices) happen in the
					// Stripe customer portal — this button opens it. Labelled
					// "Cancel Membership" because that's what a member comes to
					// this page to do; the portal also covers the rest.
					echo do_shortcode( '[agarwal_manage_membership label="' . esc_attr__( 'Cancel Membership', 'bricks-child' ) . '"]' );
					?>
				</div>
			<?php endif; ?>
		</section>
		<?php
	}

	/** No membership row for this household — primary/solo vs. a waiting family member. */
	private static function render_membership_empty( $membership ) {
		?>
		<section class="agarwal-dashboard__card">
			<h2><?php esc_html_e( 'Membership status &amp; validity', 'bricks-child' ); ?></h2>
			<?php if ( $membership && empty( $membership['is_own'] ) ) : ?>
				<p class="agarwal-dashboard__muted">
					<?php
					if ( ! empty( $membership['held_by'] ) ) {
						/* translators: %s: primary member's name */
						printf( esc_html__( 'Your household\'s membership is held by %s. It isn\'t active yet.', 'bricks-child' ), '<strong>' . esc_html( $membership['held_by'] ) . '</strong>' );
					} else {
						esc_html_e( 'Your household\'s membership isn\'t active yet.', 'bricks-child' );
					}
					?>
				</p>
			<?php else : ?>
				<p class="agarwal-dashboard__muted"><?php esc_html_e( 'You don\'t have a membership on file yet.', 'bricks-child' ); ?></p>
			<?php endif; ?>
		</section>
		<?php
	}

	private static function render_profile_section( array $profile ) {
		?>
		<section class="agarwal-dashboard__card">
			<h2><?php esc_html_e( 'My Profile', 'bricks-child' ); ?></h2>

			<?php if ( ! $profile['is_complete'] ) : ?>
				<div class="agarwal-dashboard__incomplete" role="note">
					<strong><?php esc_html_e( 'Your profile is incomplete.', 'bricks-child' ); ?></strong>
					<?php if ( ! empty( $profile['missing_labels'] ) ) : ?>
						<p>
							<?php
							printf(
								/* translators: %s: comma-separated list of missing field names */
								esc_html__( 'Still needed: %s.', 'bricks-child' ),
								esc_html( implode( ', ', $profile['missing_labels'] ) )
							);
							?>
						</p>
					<?php endif; ?>
					<?php if ( $profile['can_self_complete'] && class_exists( 'Agarwal_Onboarding_Shortcodes' ) ) : ?>
						<?php // A plain link lands on the "You're all set" page; edit mode only starts via this POST. ?>
						<?php self::render_edit_profile_button( __( 'Complete your profile', 'bricks-child' ) ); ?>
					<?php elseif ( $profile['can_self_complete'] ) : ?>
						<a class="agarwal-btn agarwal-btn--ghost" href="<?php echo esc_url( $profile['complete_url'] ); ?>">
							<?php esc_html_e( 'Complete your profile', 'bricks-child' ); ?>
						</a>
					<?php else : ?>
						<p class="agarwal-dashboard__muted"><?php esc_html_e( 'Some of your details are managed by your family\'s primary member.', 'bricks-child' ); ?></p>
					<?php endif; ?>
				</div>
			<?php endif; ?>

			<?php if ( empty( $profile['fields'] ) ) : ?>
				<p class="agarwal-dashboard__muted"><?php esc_html_e( 'No profile details on file yet.', 'bricks-child' ); ?></p>
			<?php else : ?>
				<dl class="agarwal-dashboard__deflist agarwal-dashboard__deflist--profile">
					<?php foreach ( $profile['fields'] as $field ) : ?>
						<div>
							<dt><?php echo esc_html( $field['label'] ); ?></dt>
							<dd><?php echo esc_html( $field['value'] ); ?></dd>
						</div>
					<?php endforeach; ?>
				</dl>
			<?php endif; ?>

			<?php if ( $profile['can_self_complete'] && class_exists( 'Agarwal_Onboarding_Shortcodes' ) ) : ?>
				<div class="agarwal-dashboard__actions">
					<?php self::render_edit_profile_button(); ?>
				</div>
			<?php endif; ?>
		</section>
		<?php
	}

	/**
	 * Re-enters the existing onboarding Info step in edit mode
	 * (Agarwal_Onboarding_State::start_editing() + Agarwal_Onboarding_Shortcodes)
	 * rather than a second, separate profile-editing form. Works for every
	 * family member, not just the primary/solo member — start_editing() gates
	 * on the household's registration OWNER (the primary, for a non-primary),
	 * not the viewer's own onboarding step, which never leaves STEP_INFO for
	 * a dependent. A non-primary's edit-mode view omits Family Members
	 * management (primary-only) — see Agarwal_Onboarding_Shortcodes::render_edit().
	 */
	private static function render_edit_profile_button( $label = '' ) {
		if ( '' === $label ) {
			$label = __( 'Edit Profile', 'bricks-child' );
		}
		self::render_start_edit_form( $label );
	}

	/**
	 * A button that opens one Edit Profile screen: the member's own details
	 * (no $view), one family member's ($view 'member') or the add form ($view 'add').
	 *
	 * @param string $aria Optional accessible name, for several identical-looking buttons.
	 */
	private static function render_start_edit_form( $label, $view = '', $member_user_id = 0, $aria = '' ) {
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="agarwal-dashboard__startedit">
			<input type="hidden" name="action" value="agarwal_start_edit_profile">
			<?php if ( '' !== $view ) : ?>
				<input type="hidden" name="agarwal_edit_view" value="<?php echo esc_attr( $view ); ?>">
			<?php endif; ?>
			<?php if ( $member_user_id ) : ?>
				<input type="hidden" name="agarwal_edit_member" value="<?php echo (int) $member_user_id; ?>">
			<?php endif; ?>
			<?php wp_nonce_field( Agarwal_Onboarding_Shortcodes::NONCE_EDIT_START ); ?>
			<button type="submit" class="agarwal-btn agarwal-btn--ghost"<?php echo '' !== $aria ? ' aria-label="' . esc_attr( $aria ) . '"' : ''; ?>><?php echo esc_html( $label ); ?></button>
		</form>
		<?php
	}

	/** "Saved" confirmation after an Edit Profile screen returns here (?agarwal_saved=…); unknown values show nothing. */
	private static function render_saved_notice() {
		$saved = isset( $_GET['agarwal_saved'] ) ? sanitize_key( wp_unslash( $_GET['agarwal_saved'] ) ) : '';
		$messages = array(
			'profile_updated'       => __( 'Your details were saved.', 'bricks-child' ),
			'family_member_updated' => __( 'The family member\'s details were saved.', 'bricks-child' ),
			'family_member_added'   => __( 'Family member added. Their access is now active if your membership is.', 'bricks-child' ),
		);
		if ( ! isset( $messages[ $saved ] ) ) {
			return;
		}
		printf( '<p class="agarwal-form-notice agarwal-form-notice--success" role="status">%s</p>', esc_html( $messages[ $saved ] ) );
	}

	private static function render_payments_section( array $payments ) {
		?>
		<section class="agarwal-dashboard__card">
			<h2><?php esc_html_e( 'Payment history', 'bricks-child' ); ?></h2>

			<?php if ( ! $payments['visible'] ) : ?>
				<p class="agarwal-dashboard__muted">
					<?php
					if ( ! empty( $payments['billed_to'] ) ) {
						/* translators: %s: primary member's name */
						printf( esc_html__( 'This membership is billed to %s. Invoice details are visible to them only.', 'bricks-child' ), '<strong>' . esc_html( $payments['billed_to'] ) . '</strong>' );
					} else {
						esc_html_e( 'Payment history isn\'t available for your account.', 'bricks-child' );
					}
					?>
				</p>
			<?php elseif ( empty( $payments['rows'] ) ) : ?>
				<p class="agarwal-dashboard__muted"><?php esc_html_e( 'No payments have been recorded yet.', 'bricks-child' ); ?></p>
			<?php else : ?>
				<div class="agarwal-dashboard__tablewrap">
					<table class="agarwal-dashboard__table">
						<thead>
							<tr>
								<th><?php esc_html_e( 'Date', 'bricks-child' ); ?></th>
								<th><?php esc_html_e( 'Amount', 'bricks-child' ); ?></th>
								<th><?php esc_html_e( 'Status', 'bricks-child' ); ?></th>
								<th><?php esc_html_e( 'Invoice', 'bricks-child' ); ?></th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ( $payments['rows'] as $row ) : ?>
								<tr>
									<td><?php echo esc_html( $row['date'] ? self::format_date( $row['date'] ) : '—' ); ?></td>
									<td><?php echo esc_html( number_format( $row['amount'], 2 ) . ' ' . $row['currency'] ); ?></td>
									<td>
										<span class="agarwal-badge agarwal-badge--<?php echo 'succeeded' === $row['status'] ? 'ok' : ( 'failed' === $row['status'] ? 'off' : 'neutral' ); ?>">
											<?php echo esc_html( $row['status_label'] ); ?>
										</span>
									</td>
									<td class="agarwal-dashboard__invoiceid"><?php echo esc_html( $row['invoice_id'] ? $row['invoice_id'] : '—' ); ?></td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				</div>
			<?php endif; ?>
		</section>
		<?php
	}

	private static function render_family_section( array $family ) {
		$viewer_id = is_user_logged_in() ? (int) get_current_user_id() : 0;
		?>
		<section class="agarwal-dashboard__card">
			<h2><?php esc_html_e( 'My Family', 'bricks-child' ); ?></h2>
			<?php if ( empty( $family['members'] ) ) : ?>
				<p class="agarwal-dashboard__muted"><?php esc_html_e( 'No family members are linked to your account.', 'bricks-child' ); ?></p>
			<?php else : ?>
				<ul class="agarwal-dashboard__family">
					<?php foreach ( $family['members'] as $member ) : ?>
						<li>
							<span class="agarwal-dashboard__family-name">
								<?php echo esc_html( $member['name'] ); ?>
								<?php if ( $member['is_you'] ) : ?>
									<span class="agarwal-dashboard__you"><?php esc_html_e( '(you)', 'bricks-child' ); ?></span>
								<?php endif; ?>
							</span>
							<span class="agarwal-dashboard__family-relation"><?php echo esc_html( $member['relation_label'] ); ?></span>
							<?php if ( $viewer_id && class_exists( 'Agarwal_Onboarding_Shortcodes' ) && Agarwal_Onboarding_Shortcodes::can_edit_family_member( $viewer_id, $member['user_id'] ) ) : ?>
								<?php
								/* translators: %s: family member's name */
								self::render_start_edit_form( __( 'Edit', 'bricks-child' ), 'member', (int) $member['user_id'], sprintf( __( 'Edit %s', 'bricks-child' ), $member['name'] ) );
								?>
							<?php endif; ?>
						</li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>

			<?php
			$add_block = ( $viewer_id && class_exists( 'Agarwal_Onboarding_Shortcodes' ) ) ? Agarwal_Onboarding_Shortcodes::add_family_block_reason( $viewer_id ) : 'not_primary';
			if ( '' === $add_block ) :
				?>
				<div class="agarwal-dashboard__actions">
					<?php self::render_start_edit_form( '+ ' . __( 'Add a family member', 'bricks-child' ), 'add' ); ?>
				</div>
			<?php elseif ( 'individual_plan' === $add_block ) : ?>
				<p class="agarwal-dashboard__muted"><?php echo wp_kses_post( Agarwal_Onboarding_Shortcodes::individual_plan_block_message() ); ?></p>
			<?php endif; ?>
		</section>
		<?php
	}

	// -- helpers ------------------------------------------------------

	/** Localised date display; falls back to the raw string if it doesn't parse. */
	private static function format_date( $value ) {
		$ts = strtotime( (string) $value );
		if ( ! $ts ) {
			return (string) $value;
		}
		return date_i18n( get_option( 'date_format' ) ?: 'j M Y', $ts );
	}
}
