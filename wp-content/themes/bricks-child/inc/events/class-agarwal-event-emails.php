<?php

/**
 * Events: the registration confirmation email.
 *
 * Written in the same voice as the membership emails (see
 * Agarwal_Request_Emails): plain text, "Dear <name>", a warm sign-off from
 * Agarwal Samaj, UAE and a way to reach us. It is sent once, when a
 * registration is confirmed (immediately for a free event, after payment for
 * a paid one).
 */

defined('ABSPATH') || exit;

class Agarwal_Event_Emails
{

	const FALLBACK_CONTACT = 'uaeagarwalsamaj@gmail.com';

	public static function send_confirmation($registration)
	{
		$mail = self::build($registration);

		return wp_mail($registration->email, $mail['subject'], $mail['body']);
	}

	/**
	 * @param object $registration Row from Agarwal_Event_Registrations.
	 * @return array{subject:string,body:string}
	 */
	public static function build($registration)
	{
		$event_id  = (int) $registration->event_id;
		$title     = html_entity_decode(get_the_title($event_id), ENT_QUOTES, 'UTF-8');
		$is_member = (bool) $registration->user_id;
		$paid      = Agarwal_Event_Registrations::PAY_PAID === $registration->payment_status;
		$first     = self::first_name($registration);

		$lines = array();

		/* translators: %s: first name */
		$lines[] = sprintf(__('Dear %s,', 'bricks-child'), $first);
		$lines[] = '';
		/* translators: %s: event title */
		$lines[] = sprintf(__('Thank you for registering for %s. We are delighted that you will be joining the Agarwal Samaj, UAE family for this occasion, and we can’t wait to celebrate with you.', 'bricks-child'), $title);
		$lines[] = '';
		$lines[] = __('Here is everything you need to know:', 'bricks-child');
		$lines[] = '';

		$lines = array_merge($lines, self::details_lines($event_id));

		$lines[] = '';
		$lines[] = __('Who is coming:', 'bricks-child');
		foreach (self::attendee_lines($registration) as $line) {
			$lines[] = $line;
		}

		if ($paid) {
			$lines[] = '';
			/* translators: %s: amount, e.g. "AED 100" */
			$lines[] = sprintf(__('We have received your payment of %s. Thank you for your support; it helps us bring the community together.', 'bricks-child'), Agarwal_Event_Registrations::format_money($registration->amount));
		}

		$lines[] = '';
		$lines[] = __('You can revisit your registration at any time here:', 'bricks-child');
		$lines[] = add_query_arg('reg_token', $registration->token, get_permalink($event_id)) . '#register';

		$lines[] = '';
		if ($is_member) {
			$lines[] = __('Thank you for being such a valued part of our community. Events like this are what keep our traditions and friendships alive.', 'bricks-child');
		} else {
			$lines[] = __('We would love to see you become a part of the family. Members enjoy member-only events, the community directory and much more. You are always welcome to join us here:', 'bricks-child');
			$lines[] = class_exists('Agarwal_Membership_CTA') ? Agarwal_Membership_CTA::request_url() : home_url('/request-membership/');
		}

		$lines[] = '';
		/* translators: %s: contact email address */
		$lines[] = sprintf(__('If you have any questions or need to change anything, please reach us at %s.', 'bricks-child'), self::contact_email());
		$lines[] = '';
		$lines[] = __('Warm regards,', 'bricks-child');
		$lines[] = __('Agarwal Samaj, UAE', 'bricks-child');

		return array(
			/* translators: %s: event title */
			'subject' => sprintf(__('You’re registered: we’ll see you at %s', 'bricks-child'), $title),
			'body'    => implode("\n", $lines),
		);
	}

	private static function first_name($registration)
	{
		if ($registration->user_id) {
			$user = get_userdata((int) $registration->user_id);

			if ($user && '' !== trim((string) $user->first_name)) {
				return trim($user->first_name);
			}
		}

		$parts = preg_split('/\s+/', trim($registration->name));

		return $parts[0] ?: $registration->name;
	}

	private static function contact_email()
	{
		return class_exists('Agarwal_Request_Emails') ? Agarwal_Request_Emails::CONTACT_EMAIL : self::FALLBACK_CONTACT;
	}

	/** @return string[] */
	private static function details_lines($event_id)
	{
		$lines = array();

		$date = Agarwal_Event_Single::date_label($event_id);
		$time = Agarwal_Event_Single::time_label($event_id);
		$where = trim((string) get_post_meta($event_id, 'location_name', true));
		$addr  = trim((string) get_post_meta($event_id, 'address', true));
		$map   = trim((string) get_post_meta($event_id, 'google_map_url', true));

		if ('' !== $date) {
			$lines[] = __('Date:', 'bricks-child') . ' ' . $date;
		}

		if ('' !== $time) {
			$lines[] = __('Time:', 'bricks-child') . ' ' . $time;
		}

		if ('' !== $where || '' !== $addr) {
			$lines[] = __('Venue:', 'bricks-child') . ' ' . implode(', ', array_filter(array($where, $addr)));
		}

		if ('' !== $map) {
			$lines[] = __('Map:', 'bricks-child') . ' ' . $map;
		}

		return $lines;
	}

	/** @return string[] */
	private static function attendee_lines($registration)
	{
		$lines     = array();
		$relations = Agarwal_Event_Registrations::guest_relations();
		$ages      = Agarwal_Event_Registrations::age_groups();

		foreach (Agarwal_Event_Registrations::get_attendees($registration->id) as $a) {
			$tag = '';

			if ('guest' === $a->type) {
				// "Adult (12+)" -> "Adult": no brackets inside the brackets.
				$age  = preg_replace('/\s*\(.*\)/', '', $ages[$a->age_group] ?? '');
				$bits = array_filter(array(__('guest', 'bricks-child'), $relations[$a->relation] ?? '', $age));
				$tag  = ' (' . implode(', ', $bits) . ')';
			} elseif ('family' === $a->type && $a->relation) {
				$tag = ' (' . $a->relation . ')';
			}

			$lines[] = ' - ' . $a->name . $tag;
		}

		return $lines;
	}
}
