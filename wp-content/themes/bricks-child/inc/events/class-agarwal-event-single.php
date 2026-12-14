<?php

/**
 * Events: helpers for the custom Single Event template (single-event.php).
 *
 * The single event page used to be a Bricks-builder template. It is now a
 * plain theme template so the layout, registration card and gallery can be
 * designed together. This class holds the small bits of presentation logic
 * the template needs (formatting, status chips, icons) and its stylesheet.
 */

defined('ABSPATH') || exit;

class Agarwal_Event_Single
{

	public static function init()
	{
		add_action('wp_enqueue_scripts', array(__CLASS__, 'maybe_enqueue_assets'));
		add_filter('body_class', array(__CLASS__, 'body_class'));
	}

	public static function body_class($classes)
	{
		if (is_singular('event')) {
			$classes[] = 'agarwal-event-page';
		}

		return $classes;
	}

	public static function maybe_enqueue_assets()
	{
		if (! is_singular('event')) {
			return;
		}

		$file = get_stylesheet_directory() . '/inc/events/assets/events-single.css';

		wp_enqueue_style('agarwal-event-single', get_stylesheet_directory_uri() . '/inc/events/assets/events-single.css', array(), filemtime($file));
	}

	/** @return string e.g. "Saturday, 31 October 2026", or '' when the event has no date. */
	public static function date_label($event_id, $format = 'l, j F Y')
	{
		$date = Agarwal_Event_Registrations::event_date($event_id);

		return '' === $date ? '' : wp_date($format, strtotime($date . ' 12:00:00 UTC'), new DateTimeZone('UTC'));
	}

	/** @return string e.g. "1:00 PM – 2:00 PM", "1:00 PM", or ''. */
	public static function time_label($event_id)
	{
		$fmt = function ($t) {
			return '' === $t ? '' : wp_date('g:i A', strtotime($t . ' UTC'), new DateTimeZone('UTC'));
		};

		$start = $fmt((string) get_post_meta($event_id, 'start_time', true));
		$end   = $fmt((string) get_post_meta($event_id, 'end_time', true));

		if ('' !== $start && '' !== $end) {
			return $start . ' – ' . $end;
		}

		return $start ?: $end;
	}

	/** @return WP_Term[] */
	public static function categories($event_id)
	{
		$terms = get_the_terms($event_id, 'event_category');

		return (is_array($terms)) ? $terms : array();
	}

	/**
	 * The status chips shown in the hero.
	 *
	 * @return array<int,array{label:string,tone:string}>
	 */
	public static function status_chips($event_id)
	{
		$chips = array();

		if (! Agarwal_Event_Registrations::is_open($event_id)) {
			$chips[] = array('label' => __('Event ended', 'bricks-child'), 'tone' => 'muted');
		} else {
			$chips[] = array('label' => __('Registration open', 'bricks-child'), 'tone' => 'open');

			if (Agarwal_Event_Registrations::is_exclusive($event_id)) {
				$chips[] = array('label' => __('Members only', 'bricks-child'), 'tone' => 'gold');
			}

			if (Agarwal_Event_Registrations::payments_paused() && Agarwal_Event_Registrations::listed_cost($event_id) > 0) {
				// Priced event while online payments are switched off.
				$chips[] = array('label' => __('No payment needed for now', 'bricks-child'), 'tone' => 'gold');
				return $chips;
			}

			$chips[] = Agarwal_Event_Registrations::is_paid_event($event_id)
				? array('label' => sprintf(__('%s per person', 'bricks-child'), Agarwal_Event_Registrations::format_money(Agarwal_Event_Registrations::cost_per_person($event_id))), 'tone' => 'gold')
				: array('label' => __('Free entry', 'bricks-child'), 'tone' => 'gold');
		}

		return $chips;
	}

	/** Inline SVG icon (24x24 stroke icons; decorative). */
	public static function icon($name)
	{
		$paths = array(
			'calendar' => '<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M16 3v4M8 3v4M3 10h18"/>',
			'clock'    => '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
			'pin'      => '<path d="M12 21s-7-6.2-7-11a7 7 0 0 1 14 0c0 4.8-7 11-7 11z"/><circle cx="12" cy="10" r="2.5"/>',
			'user'     => '<circle cx="12" cy="8" r="4"/><path d="M4 21c1-4 4-6 8-6s7 2 8 6"/>',
			'phone'    => '<path d="M5 4h4l2 5-2.5 1.5a11 11 0 0 0 5 5L15 13l5 2v4a2 2 0 0 1-2 2A16 16 0 0 1 3 6a2 2 0 0 1 2-2z"/>',
			'arrow'    => '<path d="M5 12h14M13 6l6 6-6 6"/>',
			'image'    => '<rect x="3" y="4" width="18" height="16" rx="2"/><circle cx="9" cy="10" r="1.6"/><path d="M21 16l-5-5-8 8"/>',
		);

		return '<svg class="agarwal-ev__icon" viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">'
			. ($paths[$name] ?? '') . '</svg>';
	}
}
