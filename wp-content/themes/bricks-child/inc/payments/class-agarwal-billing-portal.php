<?php
/**
 * Payments: member self-service via the Stripe Billing (Customer) Portal.
 *
 * `[agarwal_manage_membership]` renders a "Manage / cancel membership" button
 * for a logged-in member. Clicking it creates a Stripe Billing Portal session
 * (server-side) and redirects the member to Stripe's hosted page, where they
 * can cancel the subscription (immediately or at period end), update their
 * card, and download invoices. The resulting `customer.subscription.*`
 * webhooks are already synced by Agarwal_Membership_Sync.
 *
 * Needs: real Stripe keys (AGARWAL_STRIPE_SECRET_KEY) AND the portal saved
 * once in the Stripe Dashboard (Settings → Billing → Customer portal).
 * Without real keys the button explains that it's unavailable in local mode.
 */

defined( 'ABSPATH' ) || exit;

class Agarwal_Billing_Portal {

	const NONCE  = 'agarwal_open_billing_portal';
	const ACTION = 'agarwal_open_billing_portal';

	public static function init() {
		add_shortcode( 'agarwal_manage_membership', array( __CLASS__, 'render' ) );
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'handle' ) );
		add_action( 'template_redirect', array( __CLASS__, 'maybe_reconcile_on_return' ) );
	}

	private static function base_url() {
		return apply_filters(
			'agarwal_billing_portal_return_url',
			class_exists( 'Agarwal_Membership_CTA' ) ? Agarwal_Membership_CTA::register_url() : home_url( '/' )
		);
	}

	/** Where Stripe sends the member back — tagged so we can re-sync their subscription. */
	private static function return_url() {
		return add_query_arg( 'agarwal_portal', 'back', self::base_url() );
	}

	/**
	 * Member just came back from the Stripe portal (they may have cancelled or
	 * changed their card). Pull their subscription's current state from Stripe
	 * and apply it now, rather than waiting on the webhook — then bounce to a
	 * clean URL.
	 */
	public static function maybe_reconcile_on_return() {
		if ( ! isset( $_GET['agarwal_portal'] ) || 'back' !== sanitize_key( wp_unslash( $_GET['agarwal_portal'] ) ) ) {
			return;
		}
		if ( ! is_user_logged_in() ) {
			return;
		}

		if ( class_exists( 'Agarwal_Stripe_Client' ) && Agarwal_Stripe_Client::is_available() && class_exists( 'Agarwal_Membership' ) ) {
			$row = Agarwal_Membership::latest_for_user( get_current_user_id() );
			if ( $row && ! empty( $row->stripe_subscription_id ) ) {
				$subscription = Agarwal_Stripe_Client_Factory::get()->retrieve_subscription( $row->stripe_subscription_id );
				if ( ! is_wp_error( $subscription ) ) {
					Agarwal_Membership_Sync::reconcile_subscription( $subscription );
				}
			}
		}

		wp_safe_redirect( remove_query_arg( 'agarwal_portal' ) );
		exit;
	}

	/**
	 * @param array $atts Optional: label="Manage membership"
	 */
	public static function render( $atts = array() ) {
		if ( ! is_user_logged_in() ) {
			return '';
		}

		$atts  = shortcode_atts( array( 'label' => __( 'Manage / Cancel Membership', 'bricks-child' ) ), $atts, 'agarwal_manage_membership' );
		$user_id = get_current_user_id();

		if ( ! class_exists( 'Agarwal_Membership' ) || ! Agarwal_Membership::has_any( $user_id ) ) {
			return '';
		}

		$status = isset( $_GET['agarwal_portal'] ) ? sanitize_key( wp_unslash( $_GET['agarwal_portal'] ) ) : '';

		ob_start();

		if ( 'error' === $status ) {
			echo '<p class="agarwal-form-notice agarwal-form-notice--error">'
				. esc_html__( "We couldn't open the membership management page just now. Please try again, or contact the Agarwal Samaj UAE team.", 'bricks-child' )
				. '</p>';
		}

		if ( class_exists( 'Agarwal_Stripe_Client' ) && ! Agarwal_Stripe_Client::is_available() ) {
			// Setup hint for site admins only; members must never see Stripe wording.
			if ( ! current_user_can( 'manage_options' ) ) {
				ob_end_clean();
				return '';
			}

			echo '<p class="agarwal-form-notice agarwal-form-notice--info">'
				. esc_html__( 'Membership management (cancel, update card, invoices) opens the Stripe customer portal — available once real Stripe keys are configured.', 'bricks-child' )
				. '</p>';
			return ob_get_clean();
		}

		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="agarwal-manage-membership">
			<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>">
			<?php wp_nonce_field( self::NONCE ); ?>
			<button type="submit" class="agarwal-btn agarwal-btn--ghost"><?php echo esc_html( $atts['label'] ); ?></button>
		</form>
		<?php
		return ob_get_clean();
	}

	public static function handle() {
		if ( ! is_user_logged_in() ) {
			wp_die( esc_html__( 'You must be logged in to do this.', 'bricks-child' ), 403 );
		}
		if ( ! isset( $_POST['_wpnonce'] ) || ! wp_verify_nonce( wp_unslash( $_POST['_wpnonce'] ), self::NONCE ) ) {
			wp_die( esc_html__( 'Security check failed. Please go back and try again.', 'bricks-child' ), 403 );
		}

		$user_id  = get_current_user_id();
		$back     = self::return_url();                                        // Stripe sends the member here (…?agarwal_portal=back → re-sync).
		$fail_url = add_query_arg( 'agarwal_portal', 'error', self::base_url() ); // Couldn't even open the portal.

		if ( ! class_exists( 'Agarwal_Stripe_Client' ) || ! Agarwal_Stripe_Client::is_available() ) {
			wp_safe_redirect( $fail_url );
			exit;
		}

		$customer_id = Agarwal_Membership::stripe_customer_id( $user_id );
		if ( '' === $customer_id ) {
			wp_safe_redirect( $fail_url );
			exit;
		}

		$session = Agarwal_Stripe_Client_Factory::get()->create_billing_portal_session( $customer_id, $back );

		if ( is_wp_error( $session ) || empty( $session->url ) ) {
			if ( function_exists( 'error_log' ) ) {
				error_log( '[Agarwal billing portal] ' . ( is_wp_error( $session ) ? $session->get_error_message() : 'no url returned' ) );
			}
			agarwal_log_activity(
				'payments',
				'billing_portal_failed',
				array(
					'actor_user_id' => $user_id,
					'object_type'   => 'user',
					'object_id'     => $user_id,
					'description'   => sprintf( 'Billing portal session failed for user #%d: %s', $user_id, is_wp_error( $session ) ? $session->get_error_message() : 'no url' ),
				)
			);
			wp_safe_redirect( $fail_url );
			exit;
		}

		agarwal_log_activity(
			'payments',
			'billing_portal_opened',
			array(
				'actor_user_id' => $user_id,
				'object_type'   => 'user',
				'object_id'     => $user_id,
				'description'   => sprintf( 'Billing portal opened for user #%d', $user_id ),
			)
		);

		wp_redirect( $session->url );
		exit;
	}
}
