<?php
/**
 * Payments: plan selection front-end + checkout redirect.
 *
 * `[agarwal_plan_selection]` — logged-in members on the 'plan' onboarding
 * step pick a plan and get redirected to Stripe Checkout (or, locally with
 * no real Stripe keys, the fake client's mock URL). Styled with the site's
 * brand tokens (see assets/payments.css); usable standalone or nested
 * inside [agarwal_onboarding]'s plan step (which is how it's used today).
 */

defined( 'ABSPATH' ) || exit;

class Agarwal_Payment_Shortcodes {

	const NONCE_CHECKOUT = 'agarwal_start_checkout';

	public static function init() {
		add_shortcode( 'agarwal_plan_selection', array( __CLASS__, 'render' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'maybe_enqueue_assets' ) );
		add_action( 'admin_post_agarwal_start_checkout', array( __CLASS__, 'handle_start_checkout' ) );
	}

	/** Loads on pages using [agarwal_plan_selection] / [agarwal_manage_membership] directly, or [agarwal_onboarding] (which nests them). */
	public static function maybe_enqueue_assets() {
		if ( ! is_singular() ) {
			return;
		}
		$content = get_post()->post_content;
		$needs   = has_shortcode( $content, 'agarwal_plan_selection' )
			|| has_shortcode( $content, 'agarwal_onboarding' )
			|| has_shortcode( $content, 'agarwal_manage_membership' );
		if ( ! $needs ) {
			return;
		}

		$dir = get_stylesheet_directory();
		$uri = get_stylesheet_directory_uri();
		// onboarding.css carries the shared .agarwal-btn / .agarwal-form-notice styles.
		wp_enqueue_style( 'agarwal-onboarding', $uri . '/inc/onboarding/assets/onboarding.css', array(), filemtime( $dir . '/inc/onboarding/assets/onboarding.css' ) );
		wp_enqueue_style( 'agarwal-payments', $uri . '/inc/payments/assets/payments.css', array( 'agarwal-onboarding' ), filemtime( $dir . '/inc/payments/assets/payments.css' ) );
	}

	public static function render() {
		if ( ! is_user_logged_in() ) {
			return '<p>' . esc_html__( 'Please log in to select a membership plan.', 'bricks-child' ) . '</p>';
		}

		// Payment step switched off (Agarwal_Payments_Switch): nothing to subscribe to yet.
		if ( ! Agarwal_Payments_Switch::enabled() ) {
			return '<p class="agarwal-form-notice agarwal-form-notice--info">' . esc_html__( 'Online membership payments are not open yet. We will let you know as soon as they are.', 'bricks-child' ) . '</p>';
		}

		$status = isset( $_GET['agarwal_step'] ) ? sanitize_key( wp_unslash( $_GET['agarwal_step'] ) ) : '';

		ob_start();

		if ( 'invalid_plan' === $status ) {
			echo '<p class="agarwal-form-notice agarwal-form-notice--error">' . esc_html__( 'Please choose a valid plan.', 'bricks-child' ) . '</p>';
		}

		$has_dependents = self::has_dependents( get_current_user_id() );

		echo '<div class="agarwal-plans">';
		foreach ( Agarwal_Plans::available_for( $has_dependents ) as $plan ) {
			?>
			<div class="agarwal-plan-card">
				<div class="agarwal-plan-card__info">
					<h3><?php echo esc_html( $plan['name'] ); ?></h3>
					<div class="agarwal-plan-card__price">
						<?php echo esc_html( number_format( $plan['amount'], 2 ) . ' ' . $plan['currency'] . ' / ' . $plan['interval'] ); ?>
					</div>
				</div>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="agarwal_start_checkout">
					<input type="hidden" name="agarwal_plan_id" value="<?php echo esc_attr( $plan['id'] ); ?>">
					<?php wp_nonce_field( self::NONCE_CHECKOUT ); ?>
					<button type="submit" class="agarwal-btn"><?php esc_html_e( 'Subscribe', 'bricks-child' ); ?></button>
				</form>
			</div>
			<?php
		}
		echo '</div>';

		return ob_get_clean();
	}

	/**
	 * Whether this registrant's family unit already has 1+ members beyond
	 * themselves (added on the Family step just completed). Every registrant
	 * has a unit by the time they reach the Plan step — even a solo one,
	 * with just their own 'self' row (Agarwal_Family_Registration::register()
	 * always creates the unit) — so "has dependents" is simply "more than
	 * one row in it."
	 */
	private static function has_dependents( $user_id ) {
		if ( ! class_exists( 'Agarwal_Family' ) ) {
			return false;
		}

		$unit = Agarwal_Family::get_unit_for_user( $user_id );
		if ( ! $unit ) {
			return false;
		}

		return count( Agarwal_Family::get_members( (int) $unit->id ) ) > 1;
	}

	public static function handle_start_checkout() {
		if ( ! is_user_logged_in() ) {
			wp_die( esc_html__( 'You must be logged in to do this.', 'bricks-child' ), 403 );
		}
		if ( ! isset( $_POST['_wpnonce'] ) || ! wp_verify_nonce( wp_unslash( $_POST['_wpnonce'] ), self::NONCE_CHECKOUT ) ) {
			wp_die( esc_html__( 'Security check failed. Please go back and try again.', 'bricks-child' ), 403 );
		}

		// Payment step switched off: never start a checkout, even from a stale form.
		if ( ! Agarwal_Payments_Switch::enabled() ) {
			wp_safe_redirect( add_query_arg( 'agarwal_step', 'payments_unconfigured', wp_get_referer() ?: home_url( '/' ) ) );
			exit;
		}

		$user_id = get_current_user_id();
		$plan_id = isset( $_POST['agarwal_plan_id'] ) ? sanitize_key( wp_unslash( $_POST['agarwal_plan_id'] ) ) : '';

		$url = Agarwal_Checkout::start( $user_id, $plan_id );

		if ( is_wp_error( $url ) ) {
			$redirect = wp_get_referer() ?: home_url( '/' );
			wp_safe_redirect( add_query_arg( 'agarwal_step', $url->get_error_code(), $redirect ) );
			exit;
		}

		wp_redirect( $url );
		exit;
	}
}
