<?php

/**
 * Events: registration rules and storage.
 *
 * Rules (the single source of truth the form, the handlers and the admin use):
 *
 *  - Registration is open until the END of the event day, in the site's event
 *    timezone (Asia/Dubai by default; the site's WP timezone is UTC, which
 *    would close registration at 4am Dubai time). An event with no date has
 *    no cutoff.
 *  - "Exclusive to Paid Members" is the ACF checkbox `exclusive_to_paid_members`.
 *    Its choices are "Yes"/"No", so the event is exclusive when "Yes" is ticked.
 *  - A paid member is anyone with the `paid_member` role or an active
 *    membership row. Household members inherit the role from the primary's
 *    subscription (see Agarwal_Membership_Sync), so family are covered too.
 *  - Family members are never added automatically: the registrant ticks each
 *    one. Guests must give name, mobile, relation and age group.
 *  - Cost is a flat price per person (ACF `event_cost`, everyone pays, members
 *    included). 0 / empty means free. A paid registration is saved as
 *    `pending` and only becomes `registered` once payment succeeds
 *    (Agarwal_Event_Payments); pending rows hold no seat and never count.
 *  - One registration per email per event. Cancelling frees the slot.
 */

defined('ABSPATH') || exit;

class Agarwal_Event_Registrations
{

	const STATUS_PENDING    = 'pending';
	const STATUS_REGISTERED = 'registered';
	const STATUS_CANCELLED  = 'cancelled';

	const PAY_FREE    = 'free';
	const PAY_PENDING = 'pending';
	const PAY_PAID    = 'paid';

	/** Max people (registrant + family + guests) on one registration. */
	const MAX_ATTENDEES = 10;

	// Access states returned by access_state().
	const ACCESS_OPEN       = 'open';        // May register.
	const ACCESS_CLOSED     = 'closed';      // Event day has passed.
	const ACCESS_LOGIN      = 'login';       // Paid-only, visitor logged out.
	const ACCESS_NEEDS_PLAN = 'needs_plan';  // Paid-only, logged in but not a paid member.

	public static function table()
	{
		global $wpdb;
		return $wpdb->prefix . 'agarwal_event_registrations';
	}

	public static function attendees_table()
	{
		global $wpdb;
		return $wpdb->prefix . 'agarwal_event_attendees';
	}

	/** @return array<string,string> slug => label */
	public static function guest_relations()
	{
		// The same relations offered for family members come first, so a
		// logged-out registrant can bring family as guests; then the rest.
		$family = class_exists('Agarwal_Family') ? Agarwal_Family::selectable_relation_labels() : array();

		return $family + array(
			'friend'    => __('Friend', 'bricks-child'),
			'relative'  => __('Relative', 'bricks-child'),
			'colleague' => __('Colleague', 'bricks-child'),
			'neighbour' => __('Neighbour', 'bricks-child'),
			'other'     => __('Other', 'bricks-child'),
		);
	}

	/** @return array<string,string> slug => label */
	public static function age_groups()
	{
		return array(
			'adult' => __('Adult (12+)', 'bricks-child'),
			'child' => __('Child (under 12)', 'bricks-child'),
		);
	}

	// ---------------------------------------------------------------- rules

	public static function timezone()
	{
		$tz = apply_filters('agarwal_events_timezone', 'Asia/Dubai');
		try {
			return new DateTimeZone($tz);
		} catch (Exception $e) {
			return wp_timezone();
		}
	}

	/** @return string Event date as Y-m-d, or '' if the event has none. */
	public static function event_date($event_id)
	{
		$raw = (string) get_post_meta($event_id, 'event_date', true);

		if (! preg_match('/^(\d{4})(\d{2})(\d{2})$/', $raw, $m)) {
			return '';
		}

		return $m[1] . '-' . $m[2] . '-' . $m[3];
	}

	/**
	 * Registration is open through the end of the event day.
	 *
	 * @param int      $event_id
	 * @param int|null $now Unix timestamp; defaults to time(). Injectable for tests.
	 */
	public static function is_open($event_id, $now = null)
	{
		$date = self::event_date($event_id);

		if ('' === $date) {
			return true;
		}

		$now   = null === $now ? time() : (int) $now;
		$today = (new DateTimeImmutable('@' . $now))->setTimezone(self::timezone())->format('Y-m-d');

		return $today <= $date;
	}

	public static function is_exclusive($event_id)
	{
		$value = get_post_meta($event_id, 'exclusive_to_paid_members', true);

		if (is_string($value) && '' !== $value && ! is_serialized($value)) {
			$value = array($value);
		}

		if (! is_array($value)) {
			return false;
		}

		foreach ($value as $choice) {
			if (is_string($choice) && 'yes' === strtolower(trim($choice))) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether online payments are switched off site-wide (Agarwal_Payments_Switch,
	 * the same switch as the membership payment step). While paused, every event
	 * registers WITHOUT payment: the stored `event_cost` is kept untouched, it just
	 * isn't charged. Switching payments back on restores paid events as they were.
	 */
	public static function payments_paused()
	{
		return class_exists('Agarwal_Payments_Switch') && ! Agarwal_Payments_Switch::enabled();
	}

	/** @return float The price saved on the event, whether or not payments are currently switched on. */
	public static function listed_cost($event_id)
	{
		$cost = (float) get_post_meta($event_id, 'event_cost', true);
		return $cost > 0 ? round($cost, 2) : 0.0;
	}

	/** @return float Flat price actually charged per person (0 = free, or payments paused). */
	public static function cost_per_person($event_id)
	{
		return self::payments_paused() ? 0.0 : self::listed_cost($event_id);
	}

	public static function is_paid_event($event_id)
	{
		return self::cost_per_person($event_id) > 0;
	}

	public static function currency()
	{
		return apply_filters('agarwal_events_currency', 'AED');
	}

	public static function format_money($amount)
	{
		$amount = (float) $amount;
		$text   = (floor($amount) === $amount) ? number_format($amount, 0) : number_format($amount, 2);
		return self::currency() . ' ' . $text;
	}

	public static function is_paid_member($user_id)
	{
		$user_id = (int) $user_id;

		if (! $user_id) {
			return false;
		}

		$user = get_userdata($user_id);

		// Site administrators get everything a paid member gets.
		if ($user && (in_array('paid_member', (array) $user->roles, true) || user_can($user, 'manage_options'))) {
			return true;
		}

		return class_exists('Agarwal_Membership') && Agarwal_Membership::has_active($user_id);
	}

	/**
	 * What the current visitor may do on this event's registration card.
	 *
	 * @return string One of the ACCESS_* constants.
	 */
	public static function access_state($event_id, $user_id = 0, $now = null)
	{
		if (! self::is_open($event_id, $now)) {
			return self::ACCESS_CLOSED;
		}

		if (! self::is_exclusive($event_id)) {
			return self::ACCESS_OPEN;
		}

		if (! $user_id) {
			return self::ACCESS_LOGIN;
		}

		return self::is_paid_member($user_id) ? self::ACCESS_OPEN : self::ACCESS_NEEDS_PLAN;
	}

	// -------------------------------------------------------------- queries

	/** @return object|null The registered (non-cancelled, paid-up) registration for this email. */
	public static function find_active($event_id, $email)
	{
		global $wpdb;

		return $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM ' . self::table() . ' WHERE event_id = %d AND email = %s AND status = %s',
				(int) $event_id,
				strtolower($email),
				self::STATUS_REGISTERED
			)
		);
	}

	/** @return object|null The registration this user made themselves. */
	public static function find_for_user($event_id, $user_id)
	{
		global $wpdb;

		return $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM ' . self::table() . ' WHERE event_id = %d AND user_id = %d AND status = %s ORDER BY id DESC LIMIT 1',
				(int) $event_id,
				(int) $user_id,
				self::STATUS_REGISTERED
			)
		);
	}

	/**
	 * A registration that includes this user, whether they made it or a
	 * household member added them. Lets a family member see "you're going"
	 * instead of registering a second time.
	 *
	 * @return object|null
	 */
	public static function find_covering_user($event_id, $user_id)
	{
		global $wpdb;

		return $wpdb->get_row(
			$wpdb->prepare(
				'SELECT r.* FROM ' . self::table() . ' r
				 LEFT JOIN ' . self::attendees_table() . ' a ON a.registration_id = r.id
				 WHERE r.event_id = %d AND r.status = %s AND (r.user_id = %d OR a.user_id = %d)
				 ORDER BY r.id DESC LIMIT 1',
				(int) $event_id,
				self::STATUS_REGISTERED,
				(int) $user_id,
				(int) $user_id
			)
		);
	}

	/** @return object|null */
	public static function find_by_token($event_id, $token)
	{
		global $wpdb;

		if ('' === (string) $token) {
			return null;
		}

		return $wpdb->get_row(
			$wpdb->prepare('SELECT * FROM ' . self::table() . ' WHERE event_id = %d AND token = %s', (int) $event_id, $token)
		);
	}

	public static function get($registration_id)
	{
		global $wpdb;

		return $wpdb->get_row(
			$wpdb->prepare('SELECT * FROM ' . self::table() . ' WHERE id = %d', (int) $registration_id)
		);
	}

	/** @return object[] */
	public static function get_attendees($registration_id)
	{
		global $wpdb;

		return $wpdb->get_results(
			$wpdb->prepare('SELECT * FROM ' . self::attendees_table() . ' WHERE registration_id = %d ORDER BY id ASC', (int) $registration_id)
		);
	}

	/** @return object[] Registrations for an event (newest first), each with `attendee_count`. */
	public static function for_event($event_id, $include_cancelled = false)
	{
		global $wpdb;

		$where = $include_cancelled
			? $wpdb->prepare(' AND r.status <> %s', self::STATUS_PENDING)
			: $wpdb->prepare(' AND r.status = %s', self::STATUS_REGISTERED);

		return $wpdb->get_results(
			$wpdb->prepare(
				'SELECT r.*, (SELECT COUNT(*) FROM ' . self::attendees_table() . ' a WHERE a.registration_id = r.id) AS attendee_count
				 FROM ' . self::table() . ' r WHERE r.event_id = %d' . $where . ' ORDER BY r.id DESC',
				(int) $event_id
			)
		);
	}

	/** @return int Total people attending (across registered registrations). */
	public static function headcount($event_id)
	{
		global $wpdb;

		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM ' . self::attendees_table() . ' a
				 INNER JOIN ' . self::table() . ' r ON r.id = a.registration_id
				 WHERE r.event_id = %d AND r.status = %s',
				(int) $event_id,
				self::STATUS_REGISTERED
			)
		);
	}

	/** @return float Money collected for an event. */
	public static function revenue($event_id)
	{
		global $wpdb;

		return (float) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COALESCE(SUM(amount), 0) FROM ' . self::table() . ' WHERE event_id = %d AND status = %s AND payment_status = %s',
				(int) $event_id,
				self::STATUS_REGISTERED,
				self::PAY_PAID
			)
		);
	}

	// ------------------------------------------------------------- mutation

	/**
	 * Validate and store a registration.
	 *
	 * Free events come back `registered`. Paid events come back `pending`:
	 * the caller must then send the registrant to checkout (see
	 * Agarwal_Event_Payments); the seat is only held once payment succeeds.
	 *
	 * @param int   $event_id
	 * @param array $data {
	 *     @type string $name, $email, $phone       Registrant (phone required).
	 *     @type string $emirate, $gotra, $native_city, $native_state
	 *                                               Required for non-members.
	 *     @type int    $user_id                     0 for a non-member.
	 *     @type int[]  $family_user_ids             Household members attending.
	 *     @type array  $guests                      Each: name, phone, relation, age_group, email?.
	 * }
	 * @return int|WP_Error Registration id.
	 */
	public static function register($event_id, array $data)
	{
		global $wpdb;

		$event_id = (int) $event_id;
		$user_id  = (int) ($data['user_id'] ?? 0);

		if ('event' !== get_post_type($event_id) || 'publish' !== get_post_status($event_id)) {
			return new WP_Error('invalid_event', __('This event could not be found.', 'bricks-child'));
		}

		$state = self::access_state($event_id, $user_id);

		if (self::ACCESS_CLOSED === $state) {
			return new WP_Error('closed', __('Registration for this event has closed.', 'bricks-child'));
		}

		if (self::ACCESS_OPEN !== $state) {
			return new WP_Error('members_only', __('This event is exclusive to paid members.', 'bricks-child'));
		}

		$name  = trim(sanitize_text_field($data['name'] ?? ''));
		$email = strtolower(trim(sanitize_email($data['email'] ?? '')));
		$phone = trim(sanitize_text_field($data['phone'] ?? ''));

		if ('' === $name) {
			return new WP_Error('name', __('Please enter your name.', 'bricks-child'));
		}

		if (! is_email($email)) {
			return new WP_Error('email', __('Please enter a valid email address.', 'bricks-child'));
		}

		if (! self::valid_phone($phone)) {
			return new WP_Error('phone', __('Please enter a valid mobile number.', 'bricks-child'));
		}

		$community = self::community_details($user_id, $data);

		if (is_wp_error($community)) {
			return $community;
		}

		// Attendees: the registrant first, then household members, then guests.
		$attendees = array(
			array('type' => 'self', 'user_id' => $user_id ?: null, 'name' => $name, 'relation' => '', 'age_group' => '', 'phone' => $phone, 'email' => $email),
		);

		if ($user_id) {
			$household = self::household_options($user_id);

			foreach (array_unique(array_map('intval', (array) ($data['family_user_ids'] ?? array()))) as $family_id) {
				if ($family_id === $user_id || ! isset($household[$family_id])) {
					continue;
				}

				$attendees[] = array(
					'type'      => 'family',
					'user_id'   => $family_id,
					'name'      => $household[$family_id]['name'],
					'relation'  => $household[$family_id]['relation'],
					'age_group' => '',
					'phone'     => '',
					'email'     => '',
				);
			}
		}

		$guests = self::clean_guests((array) ($data['guests'] ?? array()));

		if (is_wp_error($guests)) {
			return $guests;
		}

		$attendees = array_merge($attendees, $guests);

		if (count($attendees) > self::MAX_ATTENDEES) {
			return new WP_Error(
				'too_many',
				/* translators: %d: maximum number of attendees */
				sprintf(__('You can register up to %d people at a time.', 'bricks-child'), self::MAX_ATTENDEES)
			);
		}

		if (self::find_active($event_id, $email)) {
			return new WP_Error('duplicate', __('This email is already registered for this event.', 'bricks-child'));
		}

		$paid    = self::is_paid_event($event_id);
		$amount  = $paid ? round(self::cost_per_person($event_id) * count($attendees), 2) : 0;
		$fields  = array(
			'user_id'        => $user_id ?: null,
			'name'           => $name,
			'phone'          => $phone,
			'emirate'        => $community['emirate'],
			'gotra'          => $community['gotra'],
			'native_city'    => $community['native_city'],
			'native_state'   => $community['native_state'],
			'status'         => $paid ? self::STATUS_PENDING : self::STATUS_REGISTERED,
			'token'          => wp_generate_password(32, false),
			'amount'         => $amount,
			'currency'       => self::currency(),
			'payment_status' => $paid ? self::PAY_PENDING : self::PAY_FREE,
			'created_at'     => current_time('mysql'),
			'cancelled_at'   => null,
			'stripe_session_id'        => null,
			'stripe_payment_intent_id' => null,
			'paid_at'        => null,
		);

		// A cancelled or still-pending row holds the (event, email) unique key; reuse it.
		$existing = $wpdb->get_row(
			$wpdb->prepare('SELECT id FROM ' . self::table() . ' WHERE event_id = %d AND email = %s', $event_id, $email)
		);

		if ($existing) {
			$registration_id = (int) $existing->id;
			$wpdb->update(self::table(), $fields, array('id' => $registration_id));
			$wpdb->delete(self::attendees_table(), array('registration_id' => $registration_id), array('%d'));
		} else {
			$inserted = $wpdb->insert(self::table(), array_merge($fields, array('event_id' => $event_id, 'email' => $email)));

			if (! $inserted) {
				return new WP_Error('db', __('Something went wrong. Please try again.', 'bricks-child'));
			}

			$registration_id = (int) $wpdb->insert_id;
		}

		foreach ($attendees as $attendee) {
			$wpdb->insert(
				self::attendees_table(),
				array(
					'registration_id' => $registration_id,
					'type'            => $attendee['type'],
					'user_id'         => $attendee['user_id'],
					'name'            => $attendee['name'],
					'relation'        => $attendee['relation'],
					'age_group'       => $attendee['age_group'],
					'phone'           => $attendee['phone'],
					'email'           => $attendee['email'],
				)
			);
		}

		if (! $paid) {
			self::log_registered($registration_id, $user_id, $name, $event_id, count($attendees), 0);
		}

		return $registration_id;
	}

	/**
	 * Move a pending paid registration to registered once payment succeeded.
	 * Idempotent: a second call (webhook + browser return) is a no-op.
	 *
	 * @return bool True only on the call that actually made the transition
	 *              (the caller sends the confirmation email then).
	 */
	public static function mark_paid($registration_id, $session_id = '', $payment_intent = '')
	{
		global $wpdb;

		$row = self::get($registration_id);

		if (! $row || self::STATUS_PENDING !== $row->status) {
			return false;
		}

		$updated = $wpdb->update(
			self::table(),
			array(
				'status'                   => self::STATUS_REGISTERED,
				'payment_status'           => self::PAY_PAID,
				'paid_at'                  => current_time('mysql'),
				'stripe_session_id'        => $session_id ?: $row->stripe_session_id,
				'stripe_payment_intent_id' => $payment_intent ?: null,
			),
			array('id' => (int) $registration_id, 'status' => self::STATUS_PENDING)
		);

		if (! $updated) {
			return false;
		}

		self::log_registered(
			(int) $registration_id,
			(int) $row->user_id,
			$row->name,
			(int) $row->event_id,
			count(self::get_attendees($registration_id)),
			(float) $row->amount
		);

		return true;
	}

	private static function log_registered($registration_id, $user_id, $name, $event_id, $people, $amount)
	{
		if (! function_exists('agarwal_log_activity')) {
			return;
		}

		agarwal_log_activity(
			'events',
			'registered',
			array(
				'actor_user_id' => (int) $user_id,
				'object_type'   => 'event_registration',
				'object_id'     => (int) $registration_id,
				'description'   => sprintf(
					'%1$s registered for "%2$s" (%3$d attending%4$s)',
					$name,
					get_the_title($event_id),
					$people,
					$amount > 0 ? ', paid ' . self::format_money($amount) : ''
				),
				'meta'          => array('event_id' => (int) $event_id, 'attendees' => $people, 'amount' => $amount),
			)
		);
	}

	/**
	 * Cancel a registration. The owning user may cancel a free registration;
	 * a paid one needs an admin (refunds are handled by hand in Stripe).
	 *
	 * @return true|WP_Error
	 */
	public static function cancel($registration_id, $acting_user_id)
	{
		global $wpdb;

		$row = self::get($registration_id);

		if (! $row || self::STATUS_REGISTERED !== $row->status) {
			return new WP_Error('not_found', __('Registration not found.', 'bricks-child'));
		}

		$is_admin = user_can($acting_user_id, 'manage_options');
		$owns     = $row->user_id && (int) $row->user_id === (int) $acting_user_id;

		if (! $owns && ! $is_admin) {
			return new WP_Error('forbidden', __('You can’t cancel this registration.', 'bricks-child'));
		}

		if (self::PAY_PAID === $row->payment_status && ! $is_admin) {
			return new WP_Error('paid_cancel', __('This registration was paid for online. Please contact the organiser to cancel and arrange a refund.', 'bricks-child'));
		}

		$wpdb->update(
			self::table(),
			array('status' => self::STATUS_CANCELLED, 'cancelled_at' => current_time('mysql')),
			array('id' => (int) $registration_id)
		);

		if (function_exists('agarwal_log_activity')) {
			agarwal_log_activity(
				'events',
				'registration_cancelled',
				array(
					'actor_user_id' => (int) $acting_user_id,
					'object_type'   => 'event_registration',
					'object_id'     => (int) $registration_id,
					'description'   => sprintf('Registration for "%s" cancelled (%s)', get_the_title($row->event_id), $row->name),
					'meta'          => array('event_id' => (int) $row->event_id, 'payment_status' => $row->payment_status),
				)
			);
		}

		return true;
	}

	// ----------------------------------------------------------- validation

	public static function valid_phone($phone)
	{
		return 1 === preg_match('/^[0-9+()\-\s]{6,20}$/', (string) $phone);
	}

	/**
	 * Members' community details come from their profile (never asked again);
	 * everyone else must give them.
	 *
	 * @return array|WP_Error emirate, gotra, native_city, native_state
	 */
	private static function community_details($user_id, array $data)
	{
		if ($user_id) {
			$get = function ($key) use ($user_id) {
				return (string) get_user_meta($user_id, '_agarwal_profile_' . $key, true);
			};

			return array(
				'emirate'      => $get('uae_emirate'),
				'gotra'        => $get('gotra'),
				'native_city'  => $get('native_city'),
				'native_state' => $get('native_state'),
			);
		}

		$emirate = sanitize_text_field($data['emirate'] ?? '');
		$gotra   = sanitize_text_field($data['gotra'] ?? '');
		$city    = trim(sanitize_text_field($data['native_city'] ?? ''));
		$state   = sanitize_text_field($data['native_state'] ?? '');

		$emirates = function_exists('agarwal_get_uae_emirates') ? agarwal_get_uae_emirates() : array();
		$gotras   = function_exists('agarwal_get_gotras') ? agarwal_get_gotras() : array();
		$states   = function_exists('agarwal_get_india_states') ? agarwal_get_india_states() : array();

		if (! in_array($emirate, $emirates, true)) {
			return new WP_Error('emirate', __('Please choose your emirate.', 'bricks-child'));
		}

		if (! in_array($gotra, $gotras, true)) {
			return new WP_Error('gotra', __('Please choose your gotra.', 'bricks-child'));
		}

		if ('' === $city) {
			return new WP_Error('native_city', __('Please enter your native city or town.', 'bricks-child'));
		}

		if (! in_array($state, $states, true)) {
			return new WP_Error('native_state', __('Please choose your native state.', 'bricks-child'));
		}

		return array('emirate' => $emirate, 'gotra' => $gotra, 'native_city' => $city, 'native_state' => $state);
	}

	/**
	 * A guest row left completely blank is ignored; a started row must be
	 * complete (name, mobile, relation, age group; email optional).
	 *
	 * @return array[]|WP_Error attendee rows
	 */
	private static function clean_guests(array $guests)
	{
		$out       = array();
		$relations = self::guest_relations();
		$ages      = self::age_groups();
		$n         = 0;

		foreach ($guests as $guest) {
			if (! is_array($guest)) {
				continue;
			}

			$name  = trim(sanitize_text_field($guest['name'] ?? ''));
			$phone = trim(sanitize_text_field($guest['phone'] ?? ''));
			$email = strtolower(trim(sanitize_email($guest['email'] ?? '')));

			if ('' === $name && '' === $phone && '' === trim((string) ($guest['email'] ?? ''))) {
				continue;
			}

			$n++;
			$relation = sanitize_key($guest['relation'] ?? '');
			$age      = sanitize_key($guest['age_group'] ?? '');

			if ('' === $name || ! self::valid_phone($phone) || ! isset($relations[$relation]) || ! isset($ages[$age])) {
				return new WP_Error(
					'guest',
					/* translators: %d: guest number */
					sprintf(__('Please complete guest %d: name, mobile number, relation and age group are all required.', 'bricks-child'), $n)
				);
			}

			if ('' !== trim((string) ($guest['email'] ?? '')) && ! is_email($email)) {
				/* translators: %d: guest number */
				return new WP_Error('guest', sprintf(__('Guest %d has an invalid email address.', 'bricks-child'), $n));
			}

			$out[] = array(
				'type'      => 'guest',
				'user_id'   => null,
				'name'      => $name,
				'relation'  => $relation,
				'age_group' => $age,
				'phone'     => $phone,
				'email'     => $email,
			);
		}

		return $out;
	}

	// ------------------------------------------------------------ household

	/**
	 * Other people in the user's household who could be brought along, with
	 * how they relate to the user (e.g. "Wife", "Son").
	 *
	 * @return array<int,array{name:string,relation:string}> user id => details
	 */
	public static function household_options($user_id)
	{
		$out = array();

		if (! class_exists('Agarwal_Family')) {
			return $out;
		}

		$unit = Agarwal_Family::get_unit_for_user((int) $user_id);

		if (! $unit) {
			return $out;
		}

		$members = Agarwal_Family::get_members($unit->id);
		$viewer  = null;

		foreach ($members as $m) {
			if ((int) $m->user_id === (int) $user_id) {
				$viewer = $m->relation;
			}
		}

		$primary_gender = Agarwal_Family::infer_primary_gender($unit->id);

		foreach ($members as $m) {
			$id = (int) $m->user_id;

			if ($id === (int) $user_id) {
				continue;
			}

			$name = class_exists('Agarwal_Profile') ? Agarwal_Profile::account_full_name($id) : '';

			if ('' === $name) {
				continue;
			}

			// The primary sees the stored relation as-is; everyone else gets the
			// label relative to themselves (see relation_label_for_viewer()).
			if (null === $viewer) {
				$label = '';
			} elseif (Agarwal_Family::RELATION_SELF === $viewer) {
				$label = Agarwal_Family::selectable_relation_labels()[$m->relation] ?? '';
			} else {
				$label = Agarwal_Family::relation_label_for_viewer($viewer, $m->relation, $primary_gender);
			}

			$out[$id] = array('name' => $name, 'relation' => $label);
		}

		return $out;
	}
}
