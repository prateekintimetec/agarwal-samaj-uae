<?php

/**
 * Events: category + date-range filter bar for the Events archive.
 *
 * The bar is rendered by the [agarwal_events_filter] shortcode, which sits in
 * a Bricks shortcode element above the card grid. It submits a plain GET form
 * (event_cat, date_from, date_to), so filtered URLs are shareable and need no JS.
 * The Bricks query loop is narrowed in `bricks/posts/query_vars`, which avoids
 * touching the loop's signed query-editor code.
 *
 * A date range matches events whose `event_date` (ACF date_picker, stored
 * `Ymd`) falls inside it, inclusive. Either end may be left blank.
 */

defined('ABSPATH') || exit;

class Agarwal_Events_Filters
{

	public static function init()
	{
		add_shortcode('agarwal_events_filter', array(__CLASS__, 'render'));
		add_filter('bricks/posts/query_vars', array(__CLASS__, 'filter_query_vars'), 20, 3);
		add_action('wp_enqueue_scripts', array(__CLASS__, 'maybe_enqueue_assets'));
	}

	public static function maybe_enqueue_assets()
	{
		if (! is_post_type_archive('event')) {
			return;
		}

		$file = get_stylesheet_directory() . '/inc/events/assets/events-filters.css';

		wp_enqueue_style(
			'agarwal-events-filters',
			get_stylesheet_directory_uri() . '/inc/events/assets/events-filters.css',
			array(),
			filemtime($file)
		);

		$js = get_stylesheet_directory() . '/inc/events/assets/events-filters.js';

		wp_enqueue_script(
			'agarwal-events-filters',
			get_stylesheet_directory_uri() . '/inc/events/assets/events-filters.js',
			array(),
			filemtime($js),
			true
		);
	}

	private static function request_values()
	{
		$cat  = isset($_GET['event_cat']) ? sanitize_title(wp_unslash($_GET['event_cat'])) : '';
		$from = isset($_GET['date_from']) ? sanitize_text_field(wp_unslash($_GET['date_from'])) : '';
		$to   = isset($_GET['date_to']) ? sanitize_text_field(wp_unslash($_GET['date_to'])) : '';

		$valid = function ($d) {
			return preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) === 1;
		};

		return array(
			'cat'  => $cat,
			'from' => $valid($from) ? $from : '',
			'to'   => $valid($to) ? $to : '',
		);
	}

	public static function filter_query_vars($query_vars, $settings, $element_id)
	{
		$post_type = isset($query_vars['post_type']) ? (array) $query_vars['post_type'] : array();

		if (! in_array('event', $post_type, true)) {
			return $query_vars;
		}

		$v = self::request_values();

		if ($v['cat'] !== '') {
			$query_vars['tax_query'][] = array(
				'taxonomy' => 'event_category',
				'field'    => 'slug',
				'terms'    => $v['cat'],
			);
		}

		if ($v['from'] !== '') {
			$query_vars['meta_query'][] = array(
				'key'     => 'event_date',
				'value'   => str_replace('-', '', $v['from']),
				'compare' => '>=',
				'type'    => 'NUMERIC',
			);
		}

		if ($v['to'] !== '') {
			$query_vars['meta_query'][] = array(
				'key'     => 'event_date',
				'value'   => str_replace('-', '', $v['to']),
				'compare' => '<=',
				'type'    => 'NUMERIC',
			);
		}

		return $query_vars;
	}

	public static function render()
	{
		$v     = self::request_values();
		$terms = get_terms(array('taxonomy' => 'event_category', 'hide_empty' => true));
		$base  = get_post_type_archive_link('event');

		ob_start();
		?>
		<form class="agarwal-events-filter" method="get" action="<?php echo esc_url($base); ?>">
			<div class="agarwal-events-filter__field">
				<label for="agarwal-ev-cat"><?php esc_html_e('Category', 'bricks-child'); ?></label>
				<select id="agarwal-ev-cat" name="event_cat">
					<option value=""><?php esc_html_e('All categories', 'bricks-child'); ?></option>
					<?php if (! is_wp_error($terms)) : ?>
						<?php foreach ($terms as $term) : ?>
							<option value="<?php echo esc_attr($term->slug); ?>" <?php selected($v['cat'], $term->slug); ?>>
								<?php echo esc_html($term->name); ?>
							</option>
						<?php endforeach; ?>
					<?php endif; ?>
				</select>
			</div>
			<div class="agarwal-events-filter__field">
				<label for="agarwal-ev-from"><?php esc_html_e('From', 'bricks-child'); ?></label>
				<input type="date" id="agarwal-ev-from" name="date_from" value="<?php echo esc_attr($v['from']); ?>">
			</div>
			<div class="agarwal-events-filter__field">
				<label for="agarwal-ev-to"><?php esc_html_e('To', 'bricks-child'); ?></label>
				<input type="date" id="agarwal-ev-to" name="date_to" value="<?php echo esc_attr($v['to']); ?>">
			</div>
			<div class="agarwal-events-filter__actions">
				<button type="submit"><?php esc_html_e('Filter', 'bricks-child'); ?></button>
				<a href="<?php echo esc_url($base); ?>"><?php esc_html_e('Reset', 'bricks-child'); ?></a>
			</div>
		</form>
		<?php
		return ob_get_clean();
	}
}
