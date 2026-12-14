<?php

/**
 * Events: strip the link off Events-archive cards for events with no body
 * content, so a card never sends someone to a page with nothing on it.
 *
 * The archive is a Bricks template (built in the builder, not theme code) —
 * this does not edit it. It removes the `href` from any `<a>` pointing at an
 * empty-content event, leaving the tag itself in place (mirrors how Bricks
 * itself omits `href` when a dynamic-data link resolves empty: no href =
 * not focusable, not clickable, no extra markup needed).
 *
 * Whichever element(s) on the card are wired up as links in Bricks — the
 * featured image, the post title, or both — get the same treatment, so this
 * keeps working even if the card's Bricks markup changes later.
 *
 * Two delivery paths need covering, not just one: a normal page load of
 * /events/ renders through the regular template flow, but page 2+ of the
 * archive's pagination loads via Bricks' own REST endpoint
 * (wp-json/bricks/v1/load_query_page), which returns the cards' HTML as a
 * JSON field and never touches `template_redirect` at all — a fix that only
 * hooks the page render misses every card loaded that way.
 */

defined('ABSPATH') || exit;

class Agarwal_Events_Card_Links
{

	public static function init()
	{
		add_action('template_redirect', array(__CLASS__, 'maybe_start_buffer'));
		add_action('wp_enqueue_scripts', array(__CLASS__, 'maybe_enqueue_assets'));
		add_filter('rest_post_dispatch', array(__CLASS__, 'filter_rest_response'), 10, 3);
	}

	public static function maybe_start_buffer()
	{
		if (is_admin() || ! is_post_type_archive('event')) {
			return;
		}

		ob_start(array(__CLASS__, 'filter_output'));
	}

	public static function filter_rest_response($response, $server, $request)
	{
		if (strpos($request->get_route(), 'load_query_page') === false) {
			return $response;
		}

		$data = $response->get_data();

		if (empty($data['html']) || ! is_string($data['html'])) {
			return $response;
		}

		$data['html'] = self::strip_empty_content_event_links($data['html']);
		$response->set_data($data);

		return $response;
	}

	public static function maybe_enqueue_assets()
	{
		if (! is_post_type_archive('event')) {
			return;
		}

		$dir = get_stylesheet_directory();
		$uri = get_stylesheet_directory_uri();

		wp_enqueue_style(
			'agarwal-events',
			$uri . '/inc/events/assets/events.css',
			array(),
			filemtime($dir . '/inc/events/assets/events.css')
		);
	}

	public static function filter_output($html)
	{
		return self::strip_empty_content_event_links($html);
	}

	private static function strip_empty_content_event_links($html)
	{
		$permalinks = self::get_empty_content_event_permalinks();

		if (empty($permalinks)) {
			return $html;
		}

		foreach ($permalinks as $permalink) {
			$html = preg_replace(
				'/\shref="' . preg_quote($permalink, '/') . '"/i',
				'',
				$html
			);
		}

		return $html;
	}

	private static function get_empty_content_event_permalinks()
	{
		$post_ids = get_posts(array(
			'post_type'      => 'event',
			'post_status'    => 'publish',
			'posts_per_page' => -1,
			'fields'         => 'ids',
		));

		$permalinks = array();

		foreach ($post_ids as $post_id) {
			$content = get_post_field('post_content', $post_id);

			if (trim(wp_strip_all_tags($content)) === '') {
				$permalinks[] = get_permalink($post_id);
			}
		}

		return $permalinks;
	}
}
