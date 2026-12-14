<?php

/**
 * Events: paying for a registration through the existing Stripe integration.
 *
 * Flow for an event with a cost:
 *   1. The form saves the registration as `pending` (no seat held yet).
 *   2. start_checkout() creates a one-off Stripe Checkout Session for
 *      cost x people and the browser is sent there.
 *   3. Stripe tells us it was paid via the `checkout.session.completed`
 *      webhook (primary path), and also redirects the browser back to the
 *      event page, where we reconcile against the session in case the
 *      webhook is late. Either path calls
 *      Agarwal_Event_Registrations::mark_paid(), which is idempotent and
 *      reports whether *it* made the transition so the confirmation email
 *      is sent exactly once.
 *
 * Without Stripe keys (local/staging) the fake client is used and
 * `?agarwal_mock_event_checkout=<id>` renders a stand-in "pay / cancel"
 * screen, mirroring Agarwal_Mock_Checkout for memberships. That stand-in is
 * never registered on a production site.
 *
 * The cost lives in an ACF number field (`event_cost`) added once to the
 * existing Event Fields group, like the gallery field.
 */

defined('ABSPATH') || exit;

class Agarwal_Event_Payments
{

	const COST_FIELD_NAME = 'event_cost';
	const COST_FIELD_KEY  = 'field_agarwal_event_cost';
	const GROUP_KEY       = 'group_6a4b747258dcf';
	const OPTION_FLAG     = 'agarwal_event_cost_field_v1';

	const MOCK_QUERY_VAR  = 'agarwal_mock_event_checkout';
	const NONCE_COMPLETE  = 'agarwal_mock_event_complete';
	const NONCE_CANCEL    = 'agarwal_mock_event_cancel';

	public static function init()
	{
		add_action('acf/init', array(__CLASS__, 'ensure_field'));
		add_action('template_redirect', array(__CLASS__, 'maybe_handle_return'));
		add_filter('agarwal_stripe_webhook_event', array(__CLASS__, 'handle_webhook_event'), 10, 2);

		if (self::mock_enabled()) {
			add_action('template_redirect', array(__CLASS__, 'maybe_render_mock_landing'));
			add_action('admin_post_nopriv_agarwal_mock_event_complete', array(__CLASS__, 'handle_mock_complete'));
			add_action('admin_post_agarwal_mock_event_complete', array(__CLASS__, 'handle_mock_complete'));
			add_action('admin_post_nopriv_agarwal_mock_event_cancel', array(__CLASS__, 'handle_mock_cancel'));
			add_action('admin_post_agarwal_mock_event_cancel', array(__CLASS__, 'handle_mock_cancel'));
		}
	}

	private static function stripe_live()
	{
		return class_exists('Agarwal_Stripe_Client') && Agarwal_Stripe_Client::is_available();
	}

	private static function mock_enabled()
	{
		if (self::stripe_live()) {
			return false;
		}

		return ! (function_exists('wp_get_environment_type') && 'production' === wp_get_environment_type());
	}

	/** Adds the cost field to the Event Fields group once. */
	public static function ensure_field()
	{
		if (get_option(self::OPTION_FLAG) || ! function_exists('acf_get_field_group') || ! function_exists('acf_update_field')) {
			return;
		}

		$group = acf_get_field_group(self::GROUP_KEY);

		if (! $group || acf_get_field(self::COST_FIELD_KEY) || acf_get_field(self::COST_FIELD_NAME)) {
			update_option(self::OPTION_FLAG, 1);
			return;
		}

		acf_update_field(array(
			'key'          => self::COST_FIELD_KEY,
			'label'        => 'Cost per person (AED)',
			'name'         => self::COST_FIELD_NAME,
			'type'         => 'number',
			'instructions' => 'Flat price for each person attending (members and guests alike). Leave empty or 0 for a free event; registrants then pay online by card before their place is confirmed.',
			'min'          => 0,
			'step'         => 0.01,
			'prepend'      => 'AED',
			'parent'       => $group['ID'],
			'menu_order'   => 10,
		));

		update_option(self::OPTION_FLAG, 1);
	}

	// ------------------------------------------------------------- checkout

	/**
	 * Create a Checkout Session for a pending registration.
	 *
	 * @param object $registration Row from Agarwal_Event_Registrations.
	 * @return string|WP_Error URL to send the browser to.
	 */
	public static function start_checkout($registration)
	{
		global $wpdb;

		if (Agarwal_Event_Registrations::STATUS_PENDING !== $registration->status) {
			return new WP_Error('not_pending', __('This registration does not need payment.', 'bricks-child'));
		}

		if (function_exists('wp_get_environment_type') && 'production' === wp_get_environment_type() && ! self::stripe_live()) {
			return new WP_Error('payments_unconfigured', __('Online payments are temporarily unavailable. Please try again later or contact the Agarwal Samaj UAE team.', 'bricks-child'));
		}

		$event_id = (int) $registration->event_id;
		$people   = count(Agarwal_Event_Registrations::get_attendees($registration->id));
		$permalink = get_permalink($event_id);

		$client = Agarwal_Stripe_Client_Factory::get();

		if (! method_exists($client, 'create_event_checkout_session')) {
			return new WP_Error('payments_unavailable', __('Online payments are temporarily unavailable.', 'bricks-child'));
		}

		$session = $client->create_event_checkout_session(array(
			'registration_id' => (int) $registration->id,
			'event_id'        => $event_id,
			'event_title'     => get_the_title($event_id),
			'customer_email'  => $registration->email,
			'unit_amount'     => Agarwal_Event_Registrations::cost_per_person($event_id),
			'quantity'        => $people,
			'currency'        => $registration->currency,
			'success_url'     => add_query_arg(array('agarwal_event_pay' => 'success', 'reg_token' => $registration->token), $permalink) . '&session_id={CHECKOUT_SESSION_ID}',
			'cancel_url'      => add_query_arg(array('agarwal_event_pay' => 'cancelled', 'reg_token' => $registration->token), $permalink),
		));

		if (is_wp_error($session)) {
			return $session;
		}

		$wpdb->update(Agarwal_Event_Registrations::table(), array('stripe_session_id' => $session->id), array('id' => (int) $registration->id));

		return $session->url;
	}

	/**
	 * Browser returning from Stripe (or the mock): reconcile if needed, then
	 * land on the event page showing the right state. Public by design (a
	 * non-member has no account); the random per-registration token is the
	 * only thing it trusts, and it never reveals more than the attendee names.
	 */
	public static function maybe_handle_return()
	{
		$status = isset($_GET['agarwal_event_pay']) ? sanitize_key(wp_unslash($_GET['agarwal_event_pay'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification

		if ('' === $status || ! is_singular('event')) {
			return;
		}

		$event_id = get_queried_object_id();
		$token    = isset($_GET['reg_token']) ? sanitize_text_field(wp_unslash($_GET['reg_token'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$row      = Agarwal_Event_Registrations::find_by_token($event_id, $token);

		if (! $row) {
			return;
		}

		if ('success' === $status && Agarwal_Event_Registrations::STATUS_PENDING === $row->status && self::stripe_live()) {
			$session_id = isset($_GET['session_id']) ? sanitize_text_field(wp_unslash($_GET['session_id'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification
			$client     = Agarwal_Stripe_Client_Factory::get();

			if ($session_id && 0 === strpos($session_id, 'cs_') && method_exists($client, 'retrieve_checkout_session')) {
				$session = $client->retrieve_checkout_session($session_id);

				if (! is_wp_error($session)
					&& isset($session->metadata->registration_id)
					&& (int) $session->metadata->registration_id === (int) $row->id
					&& 'paid' === ($session->payment_status ?? '')
				) {
					self::finalize($row->id, $session->id, (string) ($session->payment_intent ?? ''));
				}
			}
		}

		wp_safe_redirect(add_query_arg(
			array('reg_token' => $token, 'payment' => $status),
			get_permalink($event_id)
		) . '#register');
		exit;
	}

	/** Mark paid and, only if this call did it, send the confirmation. */
	private static function finalize($registration_id, $session_id, $payment_intent)
	{
		if (Agarwal_Event_Registrations::mark_paid($registration_id, $session_id, $payment_intent)) {
			Agarwal_Event_Emails::send_confirmation(Agarwal_Event_Registrations::get($registration_id));
			return true;
		}

		return false;
	}

	/** Filter on `agarwal_stripe_webhook_event`: claim event-registration sessions. */
	public static function handle_webhook_event($handled, $event)
	{
		if ($handled || empty($event->type) || 'checkout.session.completed' !== $event->type || ! isset($event->data->object)) {
			return $handled;
		}

		$object = $event->data->object;

		if (($object->metadata->type ?? '') !== 'event_registration') {
			return $handled;
		}

		if ('paid' === ($object->payment_status ?? 'paid')) {
			self::finalize((int) ($object->metadata->registration_id ?? 0), (string) ($object->id ?? ''), (string) ($object->payment_intent ?? ''));
		}

		return true;
	}

	// ------------------------------------------------------- mock checkout

	public static function maybe_render_mock_landing()
	{
		$session_id = isset($_GET[self::MOCK_QUERY_VAR]) ? sanitize_text_field(wp_unslash($_GET[self::MOCK_QUERY_VAR])) : ''; // phpcs:ignore WordPress.Security.NonceVerification

		if ('' === $session_id) {
			return;
		}

		$session = Agarwal_Stripe_Client_Fake::get_event_session($session_id);

		$dir = get_stylesheet_directory();
		wp_enqueue_style('agarwal-event-registration', get_stylesheet_directory_uri() . '/inc/events/assets/events-registration.css', array(), filemtime($dir . '/inc/events/assets/events-registration.css'));

		status_header(200);
		nocache_headers();
		get_header();
		echo '<main id="brx-content" style="max-width:560px;margin:60px auto;padding:0 20px;">';
		echo '<div class="agarwal-reg__card">';

		if (! $session) {
			echo '<h4>' . esc_html__('Checkout session not found', 'bricks-child') . '</h4><p>' . esc_html__('This test checkout link has expired. Please register again from the event page.', 'bricks-child') . '</p>';
		} else {
			$total = $session['unit_amount'] * $session['quantity'];
			?>
			<p class="agarwal-reg__deadline"><?php esc_html_e('Test mode: no real payment is taken. This screen stands in for Stripe Checkout while Stripe keys are not configured.', 'bricks-child'); ?></p>
			<h4><?php echo esc_html($session['event_title']); ?></h4>
			<p>
				<?php
				/* translators: 1: number of people, 2: price each, 3: total */
				echo esc_html(sprintf(__('%1$d × %2$s = %3$s', 'bricks-child'), $session['quantity'], Agarwal_Event_Registrations::format_money($session['unit_amount']), Agarwal_Event_Registrations::format_money($total)));
				?>
			</p>
			<form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
				<input type="hidden" name="action" value="agarwal_mock_event_complete">
				<input type="hidden" name="session_id" value="<?php echo esc_attr($session_id); ?>">
				<?php wp_nonce_field(self::NONCE_COMPLETE); ?>
				<button type="submit" class="agarwal-reg__btn agarwal-reg__btn--block"><?php esc_html_e('Simulate successful payment', 'bricks-child'); ?></button>
			</form>
			<form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="margin-top:12px">
				<input type="hidden" name="action" value="agarwal_mock_event_cancel">
				<input type="hidden" name="session_id" value="<?php echo esc_attr($session_id); ?>">
				<?php wp_nonce_field(self::NONCE_CANCEL); ?>
				<button type="submit" class="agarwal-reg__link"><?php esc_html_e('Cancel', 'bricks-child'); ?></button>
			</form>
			<?php
		}

		echo '</div></main>';
		get_footer();
		exit;
	}

	public static function handle_mock_complete()
	{
		$session_id = self::verified_mock_session(self::NONCE_COMPLETE);
		$session    = Agarwal_Stripe_Client_Fake::get_event_session($session_id);

		if (! $session) {
			wp_die(esc_html__('This test checkout session has expired.', 'bricks-child'), '', array('response' => 410));
		}

		self::finalize((int) $session['registration_id'], $session_id, 'pi_mock_' . wp_generate_password(16, false));
		Agarwal_Stripe_Client_Fake::forget_event_session($session_id);

		wp_safe_redirect(str_replace('{CHECKOUT_SESSION_ID}', $session_id, $session['success_url']));
		exit;
	}

	public static function handle_mock_cancel()
	{
		$session_id = self::verified_mock_session(self::NONCE_CANCEL);
		$session    = Agarwal_Stripe_Client_Fake::get_event_session($session_id);
		Agarwal_Stripe_Client_Fake::forget_event_session($session_id);

		wp_safe_redirect($session ? $session['cancel_url'] : home_url('/'));
		exit;
	}

	private static function verified_mock_session($nonce_action)
	{
		if (! isset($_POST['_wpnonce']) || ! wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['_wpnonce'])), $nonce_action)) {
			wp_die(esc_html__('Security check failed. Please go back and try again.', 'bricks-child'), '', array('response' => 403));
		}

		return isset($_POST['session_id']) ? sanitize_text_field(wp_unslash($_POST['session_id'])) : '';
	}
}
