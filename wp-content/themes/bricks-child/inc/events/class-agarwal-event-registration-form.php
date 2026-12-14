<?php

/**
 * Events: the registration card on the Single Event page.
 *
 * `[agarwal_event_registration]` renders in the sidebar of single-event.php and
 * shows whichever state applies (rules live in
 * Agarwal_Event_Registrations::access_state()):
 *
 *   closed      -> "This event has ended"
 *   login       -> members-only: Become a member / Log in
 *   needs_plan  -> members-only: "Become a member to register"
 *   registered  -> confirmation: who's coming and what was paid
 *   pending     -> paid event, payment not completed: Complete payment
 *   open        -> the form
 *
 * The form posts to admin-post.php and works without JS (errors come back as
 * a query arg); events-registration.js upgrades it to an inline AJAX submit so
 * nothing is lost on an error. A paid event answers with a Stripe Checkout
 * URL to go to; a free one answers with the confirmation.
 */

defined('ABSPATH') || exit;

class Agarwal_Event_Registration_Form
{

	public static function init()
	{
		add_shortcode('agarwal_event_registration', array(__CLASS__, 'render'));
		add_action('admin_post_nopriv_agarwal_event_register', array(__CLASS__, 'handle_register'));
		add_action('admin_post_agarwal_event_register', array(__CLASS__, 'handle_register'));
		add_action('admin_post_nopriv_agarwal_event_resume', array(__CLASS__, 'handle_resume'));
		add_action('admin_post_agarwal_event_resume', array(__CLASS__, 'handle_resume'));
		add_action('wp_enqueue_scripts', array(__CLASS__, 'maybe_enqueue_assets'));
	}

	public static function maybe_enqueue_assets()
	{
		if (! is_singular('event')) {
			return;
		}

		$dir = get_stylesheet_directory();
		$uri = get_stylesheet_directory_uri();

		wp_enqueue_style('agarwal-event-registration', $uri . '/inc/events/assets/events-registration.css', array(), filemtime($dir . '/inc/events/assets/events-registration.css'));
		wp_enqueue_script('agarwal-event-registration', $uri . '/inc/events/assets/events-registration.js', array(), filemtime($dir . '/inc/events/assets/events-registration.js'), true);
		wp_localize_script('agarwal-event-registration', 'agarwalEventReg', array(
			'maxAttendees' => Agarwal_Event_Registrations::MAX_ATTENDEES,
		));
	}

	// ----------------------------------------------------------- rendering

	public static function render()
	{
		$event_id = (int) get_the_ID();

		if ('event' !== get_post_type($event_id)) {
			return '';
		}

		$user_id = is_user_logged_in() ? get_current_user_id() : 0;
		$state   = Agarwal_Event_Registrations::access_state($event_id, $user_id);

		// Someone returning from checkout (or following their confirmation
		// link) is identified by their registration token, not by a login.
		$token = isset($_GET['reg_token']) ? sanitize_text_field(wp_unslash($_GET['reg_token'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$row   = Agarwal_Event_Registrations::find_by_token($event_id, $token);

		ob_start();
		echo '<div class="agarwal-reg" id="register" data-event="' . esc_attr($event_id) . '">';

		if ($row && Agarwal_Event_Registrations::STATUS_REGISTERED === $row->status) {
			echo self::confirmation_html($row, isset($_GET['payment']) || isset($_GET['registered'])); // phpcs:ignore WordPress.Security.EscapeOutput,WordPress.Security.NonceVerification
		} elseif ($row && Agarwal_Event_Registrations::STATUS_PENDING === $row->status && Agarwal_Event_Registrations::ACCESS_CLOSED !== $state && ! isset($_GET['edit'])) { // phpcs:ignore WordPress.Security.NonceVerification
			self::render_pending($row);
		} else {
			self::render_state($event_id, $user_id, $state);
		}

		echo '</div>';

		return ob_get_clean();
	}

	private static function render_state($event_id, $user_id, $state)
	{
		switch ($state) {
			case Agarwal_Event_Registrations::ACCESS_CLOSED:
				self::render_closed($event_id);
				break;
			case Agarwal_Event_Registrations::ACCESS_LOGIN:
				self::render_members_only($event_id, false);
				break;
			case Agarwal_Event_Registrations::ACCESS_NEEDS_PLAN:
				self::render_members_only($event_id, true);
				break;
			default:
				$existing = $user_id ? Agarwal_Event_Registrations::find_covering_user($event_id, $user_id) : null;

				if ($existing) {
					echo self::confirmation_html($existing, false); // phpcs:ignore WordPress.Security.EscapeOutput
				} else {
					self::render_form($event_id, $user_id);
				}
		}
	}

	private static function price_line($event_id)
	{
		if (! Agarwal_Event_Registrations::is_paid_event($event_id)) {
			return '';
		}

		/* translators: %s: price, e.g. "AED 50" */
		return '<p class="agarwal-reg__price">' . esc_html(sprintf(__('%s per person', 'bricks-child'), Agarwal_Event_Registrations::format_money(Agarwal_Event_Registrations::cost_per_person($event_id)))) . '</p>';
	}

	private static function render_closed($event_id)
	{
		?>
		<div class="agarwal-reg__card agarwal-reg__card--muted">
			<span class="agarwal-reg__badge"><?php esc_html_e('Event ended', 'bricks-child'); ?></span>
			<h4><?php esc_html_e('Registration is closed', 'bricks-child'); ?></h4>
			<p><?php esc_html_e('This event has taken place. Thank you to everyone who joined us.', 'bricks-child'); ?></p>
			<?php if (Agarwal_Event_Gallery::image_ids($event_id)) : ?>
				<a class="agarwal-reg__btn agarwal-reg__btn--block" href="#gallery"><?php esc_html_e('View event photos', 'bricks-child'); ?></a>
			<?php endif; ?>
		</div>
		<?php
	}

	private static function render_members_only($event_id, $logged_in)
	{
		$redirect = get_permalink($event_id);

		if ($logged_in) {
			$cta     = Agarwal_Membership_CTA::resolve();
			$text    = __('This event is exclusive to paid members. Upgrade your membership to reserve your place.', 'bricks-child');
			$primary = array('label' => __('Become a member', 'bricks-child'), 'url' => $cta['url']);
		} else {
			$text    = __('This event is exclusive to paid members. Join the community to reserve your place, or log in if you’re already a member.', 'bricks-child');
			$primary = array('label' => __('Become a member', 'bricks-child'), 'url' => Agarwal_Membership_CTA::request_url());
		}
		?>
		<div class="agarwal-reg__card">
			<span class="agarwal-reg__badge agarwal-reg__badge--lock"><?php esc_html_e('Members only', 'bricks-child'); ?></span>
			<h4><?php esc_html_e('Become a member to register', 'bricks-child'); ?></h4>
			<?php echo self::price_line($event_id); // phpcs:ignore WordPress.Security.EscapeOutput ?>
			<p><?php echo esc_html($text); ?></p>
			<?php self::deadline_line($event_id); ?>
			<div class="agarwal-reg__actions">
				<a class="agarwal-reg__btn" href="<?php echo esc_url($primary['url']); ?>"><?php echo esc_html($primary['label']); ?></a>
				<?php if (! $logged_in) : ?>
					<a class="agarwal-reg__link" href="<?php echo esc_url(wp_login_url($redirect)); ?>"><?php esc_html_e('Member? Log in', 'bricks-child'); ?></a>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}

	private static function deadline_line($event_id)
	{
		$date = Agarwal_Event_Registrations::event_date($event_id);

		if ('' === $date) {
			return;
		}

		$label = wp_date('j F Y', strtotime($date . ' 12:00:00 UTC'), new DateTimeZone('UTC'));

		/* translators: %s: formatted date */
		echo '<p class="agarwal-reg__deadline">' . esc_html(sprintf(__('Registration closes at the end of %s.', 'bricks-child'), $label)) . '</p>';
	}

	/** Paid event, payment started but not finished: offer to carry on. */
	private static function render_pending($row)
	{
		$cancelled = isset($_GET['payment']) && 'cancelled' === $_GET['payment']; // phpcs:ignore WordPress.Security.NonceVerification
		?>
		<div class="agarwal-reg__card">
			<span class="agarwal-reg__badge agarwal-reg__badge--lock"><?php esc_html_e('Payment needed', 'bricks-child'); ?></span>
			<h4><?php esc_html_e('Complete your payment', 'bricks-child'); ?></h4>
			<p>
				<?php
				echo esc_html($cancelled
					? __('Your payment wasn’t completed, so your place isn’t held yet.', 'bricks-child')
					: __('Your place is confirmed once payment goes through.', 'bricks-child'));
				?>
			</p>
			<p class="agarwal-reg__total"><?php esc_html_e('Total:', 'bricks-child'); ?> <strong><?php echo esc_html(Agarwal_Event_Registrations::format_money($row->amount)); ?></strong></p>
			<form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
				<input type="hidden" name="action" value="agarwal_event_resume">
				<input type="hidden" name="reg_token" value="<?php echo esc_attr($row->token); ?>">
				<input type="hidden" name="event_id" value="<?php echo esc_attr($row->event_id); ?>">
				<?php wp_nonce_field('agarwal_event_resume_' . $row->id, '_agarwal_reg_nonce'); ?>
				<button type="submit" class="agarwal-reg__btn agarwal-reg__btn--block">
					<?php /* translators: %s: amount */ echo esc_html(sprintf(__('Pay %s', 'bricks-child'), Agarwal_Event_Registrations::format_money($row->amount))); ?>
				</button>
			</form>
			<p class="agarwal-reg__hint"><a href="<?php echo esc_url(add_query_arg('edit', 1, get_permalink($row->event_id)) . '#register'); ?>"><?php esc_html_e('Change my details', 'bricks-child'); ?></a></p>
		</div>
		<?php
	}

	private static function select_options($values, $placeholder)
	{
		echo '<option value="">' . esc_html($placeholder) . '</option>';
		foreach ($values as $value => $label) {
			echo '<option value="' . esc_attr($value) . '">' . esc_html($label) . '</option>';
		}
	}

	private static function guest_fields($index)
	{
		$i = esc_attr($index);
		?>
		<div class="agarwal-reg__guest" data-guest>
			<div class="agarwal-reg__guest-head">
				<strong><?php esc_html_e('Guest', 'bricks-child'); ?> <span data-guest-number></span></strong>
				<button type="button" class="agarwal-reg__link" data-remove-guest><?php esc_html_e('Remove', 'bricks-child'); ?></button>
			</div>
			<input type="text" name="guests[<?php echo $i; ?>][name]" placeholder="<?php esc_attr_e('Full name', 'bricks-child'); ?>" aria-label="<?php esc_attr_e('Guest full name', 'bricks-child'); ?>" data-guest-name>
			<input type="tel" name="guests[<?php echo $i; ?>][phone]" placeholder="<?php esc_attr_e('Mobile number', 'bricks-child'); ?>" aria-label="<?php esc_attr_e('Guest mobile number', 'bricks-child'); ?>">
			<input type="email" name="guests[<?php echo $i; ?>][email]" placeholder="<?php esc_attr_e('Email (optional)', 'bricks-child'); ?>" aria-label="<?php esc_attr_e('Guest email', 'bricks-child'); ?>">
			<div class="agarwal-reg__two">
				<select name="guests[<?php echo $i; ?>][relation]" aria-label="<?php esc_attr_e('Relation to you', 'bricks-child'); ?>">
					<?php self::select_options(Agarwal_Event_Registrations::guest_relations(), __('Relation to you', 'bricks-child')); ?>
				</select>
				<select name="guests[<?php echo $i; ?>][age_group]" aria-label="<?php esc_attr_e('Age group', 'bricks-child'); ?>">
					<?php self::select_options(Agarwal_Event_Registrations::age_groups(), __('Age group', 'bricks-child')); ?>
				</select>
			</div>
		</div>
		<?php
	}

	private static function render_form($event_id, $user_id)
	{
		$name = $email = $phone = '';
		$household = array();

		if ($user_id) {
			$user  = get_userdata($user_id);
			$name  = Agarwal_Profile::account_full_name($user_id);
			$email = $user ? $user->user_email : '';
			$phone = (string) get_user_meta($user_id, Agarwal_Profile::META_PREFIX . 'mobile_number', true);
			$household = Agarwal_Event_Registrations::household_options($user_id);
		}

		$cost  = Agarwal_Event_Registrations::cost_per_person($event_id);
		$error = isset($_GET['reg_error']) ? sanitize_key(wp_unslash($_GET['reg_error'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		?>
		<div class="agarwal-reg__card">
			<span class="agarwal-reg__badge agarwal-reg__badge--open">
				<?php echo Agarwal_Event_Registrations::is_exclusive($event_id) ? esc_html__('Members', 'bricks-child') : esc_html__('Open to all', 'bricks-child'); ?>
			</span>
			<h4><?php esc_html_e('Register for this event', 'bricks-child'); ?></h4>
			<?php self::deadline_line($event_id); ?>

			<?php if (! $user_id) : ?>
				<p class="agarwal-reg__hint">
					<?php esc_html_e('Already a member?', 'bricks-child'); ?>
					<a href="<?php echo esc_url(wp_login_url(get_permalink($event_id) . '#register')); ?>"><?php esc_html_e('Log in', 'bricks-child'); ?></a>
					<?php esc_html_e('to fill this in for you and bring your family.', 'bricks-child'); ?>
				</p>
			<?php endif; ?>

			<div class="agarwal-reg__error" role="alert" <?php echo $error ? '' : 'hidden'; ?>>
				<?php echo esc_html(self::error_message($error)); ?>
			</div>

			<form class="agarwal-reg__form" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" novalidate
				data-price="<?php echo esc_attr($cost); ?>" data-currency="<?php echo esc_attr(Agarwal_Event_Registrations::currency()); ?>"
				data-free-label="<?php esc_attr_e('Confirm registration', 'bricks-child'); ?>" data-paid-label="<?php esc_attr_e('Pay %s & register', 'bricks-child'); ?>">
				<input type="hidden" name="action" value="agarwal_event_register">
				<input type="hidden" name="event_id" value="<?php echo esc_attr($event_id); ?>">
				<?php wp_nonce_field('agarwal_event_register_' . $event_id, '_agarwal_reg_nonce'); ?>
				<div class="agarwal-reg__trap" aria-hidden="true">
					<label>Leave this empty <input type="text" name="website" tabindex="-1" autocomplete="off"></label>
				</div>

				<div class="agarwal-reg__field">
					<label for="agarwal-reg-name"><?php esc_html_e('Full name', 'bricks-child'); ?></label>
					<input type="text" id="agarwal-reg-name" name="name" value="<?php echo esc_attr($name); ?>" required autocomplete="name" <?php echo $user_id ? 'readonly' : ''; ?>>
				</div>
				<div class="agarwal-reg__field">
					<label for="agarwal-reg-email"><?php esc_html_e('Email', 'bricks-child'); ?></label>
					<input type="email" id="agarwal-reg-email" name="email" value="<?php echo esc_attr($email); ?>" required autocomplete="email" <?php echo $user_id ? 'readonly' : ''; ?>>
				</div>
				<div class="agarwal-reg__field">
					<label for="agarwal-reg-phone"><?php esc_html_e('Mobile number', 'bricks-child'); ?></label>
					<input type="tel" id="agarwal-reg-phone" name="phone" value="<?php echo esc_attr($phone); ?>" required autocomplete="tel" placeholder="+971 50 123 4567">
				</div>

				<?php if (! $user_id) : ?>
					<div class="agarwal-reg__group">
						<span class="agarwal-reg__legend"><?php esc_html_e('About you', 'bricks-child'); ?></span>
						<div class="agarwal-reg__field">
							<label for="agarwal-reg-emirate"><?php esc_html_e('Emirate of residence', 'bricks-child'); ?></label>
							<select id="agarwal-reg-emirate" name="emirate" required>
								<?php $emirates = agarwal_get_uae_emirates(); self::select_options(array_combine($emirates, $emirates), __('Select emirate', 'bricks-child')); ?>
							</select>
						</div>
						<div class="agarwal-reg__field">
							<label for="agarwal-reg-gotra"><?php esc_html_e('Gotra', 'bricks-child'); ?></label>
							<select id="agarwal-reg-gotra" name="gotra" required>
								<?php $gotras = agarwal_get_gotras(); self::select_options(array_combine($gotras, $gotras), __('Select gotra', 'bricks-child')); ?>
							</select>
						</div>
						<div class="agarwal-reg__field">
							<label for="agarwal-reg-city"><?php esc_html_e('Native city or town in India', 'bricks-child'); ?></label>
							<input type="text" id="agarwal-reg-city" name="native_city" required>
						</div>
						<div class="agarwal-reg__field">
							<label for="agarwal-reg-state"><?php esc_html_e('Native state / UT', 'bricks-child'); ?></label>
							<select id="agarwal-reg-state" name="native_state" required>
								<?php $states = agarwal_get_india_states(); self::select_options(array_combine($states, $states), __('Select state', 'bricks-child')); ?>
							</select>
						</div>
					</div>
				<?php endif; ?>

				<div class="agarwal-reg__group" role="group" aria-labelledby="agarwal-reg-who">
					<span class="agarwal-reg__legend" id="agarwal-reg-who"><?php esc_html_e('Who’s coming with you?', 'bricks-child'); ?></span>

					<?php if (! $user_id) : ?>
						<p class="agarwal-reg__note agarwal-reg__note--family">
							<strong><?php esc_html_e('Family members', 'bricks-child'); ?></strong><br>
							<?php esc_html_e('Members can tick their family below to register them too.', 'bricks-child'); ?>
							<a href="<?php echo esc_url(wp_login_url(get_permalink($event_id) . '#register')); ?>"><?php esc_html_e('Log in to add family', 'bricks-child'); ?></a>
						</p>
					<?php elseif (! $household) : ?>
						<p class="agarwal-reg__note agarwal-reg__note--family">
							<strong><?php esc_html_e('Family members', 'bricks-child'); ?></strong><br>
							<?php esc_html_e('No family members are linked to your account yet.', 'bricks-child'); ?>
							<a href="<?php echo esc_url(Agarwal_Membership_CTA::register_url()); ?>"><?php esc_html_e('Add family members', 'bricks-child'); ?></a>
						</p>
					<?php else : ?>
						<p class="agarwal-reg__note"><strong><?php esc_html_e('Family members', 'bricks-child'); ?></strong><br><?php esc_html_e('Tick the family members you’re registering. Nobody is added unless you tick them.', 'bricks-child'); ?></p>
						<div class="agarwal-reg__family">
							<?php foreach ($household as $id => $person) : ?>
								<label class="agarwal-reg__check">
									<input type="checkbox" name="family[]" value="<?php echo esc_attr($id); ?>">
									<span><?php echo esc_html($person['name']); ?><?php echo $person['relation'] ? ' <em>' . esc_html($person['relation']) . '</em>' : ''; ?></span>
								</label>
							<?php endforeach; ?>
						</div>
					<?php endif; ?>

					<p class="agarwal-reg__note"><strong><?php esc_html_e('Guests', 'bricks-child'); ?></strong></p>
					<div class="agarwal-reg__guests" data-guests></div>
					<template data-guest-template><?php self::guest_fields('__i__'); ?></template>
					<button type="button" class="agarwal-reg__add" data-add-guest>+ <?php esc_html_e('Add a guest', 'bricks-child'); ?></button>
				</div>

				<p class="agarwal-reg__total">
					<?php esc_html_e('Total attending:', 'bricks-child'); ?> <strong data-total>1</strong>
					<?php if ($cost > 0) : ?>
						<span class="agarwal-reg__sum"> &middot; <strong data-amount><?php echo esc_html(Agarwal_Event_Registrations::format_money($cost)); ?></strong></span>
					<?php endif; ?>
				</p>

				<button type="submit" class="agarwal-reg__btn agarwal-reg__btn--block" data-submit>
					<?php echo $cost > 0
						? esc_html(sprintf(__('Pay %s & register', 'bricks-child'), Agarwal_Event_Registrations::format_money($cost)))
						: esc_html__('Confirm registration', 'bricks-child'); ?>
				</button>
			</form>
		</div>
		<?php
	}

	/**
	 * The "you're registered" panel.
	 *
	 * @param object $registration
	 * @param bool   $just_registered Adds the "confirmation sent" line.
	 */
	public static function confirmation_html($registration, $just_registered)
	{
		$attendees = Agarwal_Event_Registrations::get_attendees($registration->id);
		$user_id   = is_user_logged_in() ? get_current_user_id() : 0;
		$is_owner  = $user_id && (int) $registration->user_id === $user_id;
		$free      = Agarwal_Event_Registrations::PAY_FREE === $registration->payment_status;
		$relations = Agarwal_Event_Registrations::guest_relations();
		$ages      = Agarwal_Event_Registrations::age_groups();

		ob_start();
		?>
		<div class="agarwal-reg__card agarwal-reg__card--success">
			<span class="agarwal-reg__badge agarwal-reg__badge--open"><?php esc_html_e('Registered', 'bricks-child'); ?></span>
			<h4><?php esc_html_e('You’re registered!', 'bricks-child'); ?></h4>
			<?php if ($user_id && ! $is_owner) : ?>
				<p><?php /* translators: %s: name of the person who registered */ echo esc_html(sprintf(__('%s registered you for this event.', 'bricks-child'), $registration->name)); ?></p>
			<?php elseif ($just_registered) : ?>
				<p><?php esc_html_e('We’ve emailed your confirmation. See you at the event.', 'bricks-child'); ?></p>
			<?php endif; ?>
			<ul class="agarwal-reg__attendees">
				<?php foreach ($attendees as $a) : ?>
					<li>
						<?php echo esc_html($a->name); ?>
						<?php
						if ('guest' === $a->type) {
							$bits = array_filter(array(__('Guest', 'bricks-child'), $relations[$a->relation] ?? '', $ages[$a->age_group] ?? ''));
							echo '<em>' . esc_html(implode(' · ', $bits)) . '</em>';
						} elseif ('family' === $a->type && $a->relation) {
							echo '<em>' . esc_html($a->relation) . '</em>';
						}
						?>
					</li>
				<?php endforeach; ?>
			</ul>
			<?php if (! $free) : ?>
				<p class="agarwal-reg__paid"><?php /* translators: %s: amount */ echo esc_html(sprintf(__('Paid %s', 'bricks-child'), Agarwal_Event_Registrations::format_money($registration->amount))); ?></p>
			<?php endif; ?>
		</div>

		<?php if (! $registration->user_id) : ?>
			<div class="agarwal-reg__card agarwal-reg__card--invite">
				<h4><?php esc_html_e('Enjoy more with membership', 'bricks-child'); ?></h4>
				<p><?php esc_html_e('Members get access to member-only events, the community directory and more.', 'bricks-child'); ?></p>
				<a class="agarwal-reg__btn agarwal-reg__btn--block" href="<?php echo esc_url(Agarwal_Membership_CTA::request_url()); ?>"><?php esc_html_e('Become a member', 'bricks-child'); ?></a>
			</div>
		<?php endif; ?>
		<?php
		return ob_get_clean();
	}

	// ------------------------------------------------------------ handlers

	private static function error_message($code)
	{
		$messages = array(
			'closed'       => __('Registration for this event has closed.', 'bricks-child'),
			'members_only' => __('This event is exclusive to paid members.', 'bricks-child'),
			'name'         => __('Please enter your name.', 'bricks-child'),
			'email'        => __('Please enter a valid email address.', 'bricks-child'),
			'phone'        => __('Please enter a valid mobile number.', 'bricks-child'),
			'emirate'      => __('Please choose your emirate.', 'bricks-child'),
			'gotra'        => __('Please choose your gotra.', 'bricks-child'),
			'native_city'  => __('Please enter your native city or town.', 'bricks-child'),
			'native_state' => __('Please choose your native state.', 'bricks-child'),
			'guest'        => __('Please complete every guest’s details: name, mobile number, relation and age group.', 'bricks-child'),
			'duplicate'    => __('This email is already registered for this event.', 'bricks-child'),
			'too_many'     => sprintf(__('You can register up to %d people at a time.', 'bricks-child'), Agarwal_Event_Registrations::MAX_ATTENDEES),
			'nonce'        => __('Your session expired. Please refresh the page and try again.', 'bricks-child'),
			'rate'         => __('Too many attempts. Please try again in a few minutes.', 'bricks-child'),
			'payment'      => __('We couldn’t start the payment. Please try again.', 'bricks-child'),
		);

		return $messages[$code] ?? ('' === $code ? '' : __('Something went wrong. Please try again.', 'bricks-child'));
	}

	private static function wants_json()
	{
		return isset($_POST['ajax']); // phpcs:ignore WordPress.Security.NonceVerification
	}

	private static function fail($event_id, $code, $message = '')
	{
		if (self::wants_json()) {
			wp_send_json_error(array('message' => '' !== $message ? $message : self::error_message($code), 'code' => $code), 422);
		}

		wp_safe_redirect(add_query_arg('reg_error', $code, get_permalink($event_id)) . '#register');
		exit;
	}

	/** Send the browser to Stripe (or the mock), or tell the AJAX caller where to go. */
	private static function go_to_checkout($registration)
	{
		$url = Agarwal_Event_Payments::start_checkout($registration);

		if (is_wp_error($url)) {
			self::fail((int) $registration->event_id, 'payment', $url->get_error_message());
		}

		if (self::wants_json()) {
			wp_send_json_success(array('redirect' => $url));
		}

		wp_redirect($url); // phpcs:ignore WordPress.Security.SafeRedirect -- Stripe-hosted Checkout URL from our own client.
		exit;
	}

	public static function handle_register()
	{
		$event_id = isset($_POST['event_id']) ? (int) $_POST['event_id'] : 0;

		if (! isset($_POST['_agarwal_reg_nonce']) || ! wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['_agarwal_reg_nonce'])), 'agarwal_event_register_' . $event_id)) {
			self::fail($event_id, 'nonce');
		}

		// Honeypot: bots fill the hidden field. Pretend it worked.
		if (! empty($_POST['website'])) {
			if (self::wants_json()) {
				wp_send_json_success(array('html' => '<div class="agarwal-reg__card agarwal-reg__card--success"><h4>' . esc_html__('You’re registered!', 'bricks-child') . '</h4></div>'));
			}
			wp_safe_redirect(get_permalink($event_id) . '#register');
			exit;
		}

		// Light throttle per IP: 8 submissions / 10 minutes.
		$key  = 'agarwal_evreg_' . md5(isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])) : '');
		$hits = (int) get_transient($key);

		if ($hits >= 8) {
			self::fail($event_id, 'rate');
		}

		set_transient($key, $hits + 1, 10 * MINUTE_IN_SECONDS);

		$user_id = is_user_logged_in() ? get_current_user_id() : 0;

		// Members' name/email come from their account, never from the form.
		$name  = isset($_POST['name']) ? wp_unslash($_POST['name']) : '';
		$email = isset($_POST['email']) ? wp_unslash($_POST['email']) : '';

		if ($user_id) {
			$user  = get_userdata($user_id);
			$name  = Agarwal_Profile::account_full_name($user_id);
			$email = $user ? $user->user_email : '';
		}

		$post = function ($k) {
			return isset($_POST[$k]) ? wp_unslash($_POST[$k]) : ''; // phpcs:ignore WordPress.Security.NonceVerification,WordPress.Security.ValidatedSanitizedInput
		};

		$result = Agarwal_Event_Registrations::register($event_id, array(
			'user_id'         => $user_id,
			'name'            => $name,
			'email'           => $email,
			'phone'           => $post('phone'),
			'emirate'         => $post('emirate'),
			'gotra'           => $post('gotra'),
			'native_city'     => $post('native_city'),
			'native_state'    => $post('native_state'),
			'family_user_ids' => (array) ($_POST['family'] ?? array()),
			'guests'          => is_array($_POST['guests'] ?? null) ? wp_unslash($_POST['guests']) : array(), // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		));

		if (is_wp_error($result)) {
			self::fail($event_id, $result->get_error_code(), $result->get_error_message());
		}

		$registration = Agarwal_Event_Registrations::get($result);

		// Paid: nothing is confirmed (or emailed) until Stripe says it was paid.
		if (Agarwal_Event_Registrations::STATUS_PENDING === $registration->status) {
			self::go_to_checkout($registration);
		}

		Agarwal_Event_Emails::send_confirmation($registration);

		if (self::wants_json()) {
			wp_send_json_success(array('html' => self::confirmation_html($registration, true)));
		}

		wp_safe_redirect(add_query_arg(array('reg_token' => $registration->token, 'registered' => 1), get_permalink($event_id)) . '#register');
		exit;
	}

	/** "Complete payment" on a pending registration. */
	public static function handle_resume()
	{
		$event_id = isset($_POST['event_id']) ? (int) $_POST['event_id'] : 0;
		$token    = isset($_POST['reg_token']) ? sanitize_text_field(wp_unslash($_POST['reg_token'])) : '';
		$row      = Agarwal_Event_Registrations::find_by_token($event_id, $token);

		if (! $row
			|| ! isset($_POST['_agarwal_reg_nonce'])
			|| ! wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['_agarwal_reg_nonce'])), 'agarwal_event_resume_' . $row->id)) {
			wp_die(esc_html__('Your session expired. Please go back and try again.', 'bricks-child'), '', array('response' => 403));
		}

		if (Agarwal_Event_Registrations::STATUS_PENDING !== $row->status) {
			wp_safe_redirect(add_query_arg('reg_token', $token, get_permalink($event_id)) . '#register');
			exit;
		}

		self::go_to_checkout($row);
	}
}
