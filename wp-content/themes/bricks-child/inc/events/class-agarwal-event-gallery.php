<?php

/**
 * Events: photo galleries.
 *
 * After an event, staff attach photos to it in wp-admin (the "Event Gallery"
 * field on the event edit screen). The photos then appear:
 *
 *  - on the Single Event page, in a full-width gallery section
 *    (`[agarwal_event_gallery]`, called from single-event.php);
 *  - as albums on the Gallery page / anywhere else (`[agarwal_event_albums]`),
 *    newest event first, each card linking to that event's gallery.
 *
 * Photos are picked in the "Event Gallery" box on the event edit screen
 * (Agarwal_Event_Gallery_Admin) and stored as an array of attachment ids in
 * the `event_gallery` post meta.
 */

defined('ABSPATH') || exit;

class Agarwal_Event_Gallery
{

	const FIELD_NAME   = 'event_gallery';

	public static function init()
	{
		add_shortcode('agarwal_event_gallery', array(__CLASS__, 'render_gallery'));
		add_shortcode('agarwal_event_albums', array(__CLASS__, 'render_albums'));
		add_action('wp_enqueue_scripts', array(__CLASS__, 'maybe_enqueue_assets'));
	}

	public static function maybe_enqueue_assets()
	{
		// Single event pages, plus the pages that host the album listing.
		// Bricks keeps page content in meta (not post_content), so
		// has_shortcode() can't see it: match by page instead.
		$pages = apply_filters('agarwal_event_albums_pages', array('gallery'));

		if (! is_singular('event') && ! is_front_page() && ! is_page($pages)) {
			return;
		}

		$dir = get_stylesheet_directory();
		$uri = get_stylesheet_directory_uri();

		wp_enqueue_style('agarwal-event-gallery', $uri . '/inc/events/assets/events-gallery.css', array(), filemtime($dir . '/inc/events/assets/events-gallery.css'));
		wp_enqueue_script('agarwal-event-gallery', $uri . '/inc/events/assets/events-gallery.js', array(), filemtime($dir . '/inc/events/assets/events-gallery.js'), true);
	}

	/** @return int[] Attachment ids for an event, in order. */
	public static function image_ids($event_id)
	{
		$ids = get_post_meta($event_id, self::FIELD_NAME, true);

		if (! is_array($ids)) {
			return array();
		}

		return array_values(array_filter(array_map('intval', $ids), function ($id) {
			return $id && wp_attachment_is_image($id);
		}));
	}

	// ------------------------------------------------------------ shortcodes

	public static function render_gallery()
	{
		$event_id = (int) get_the_ID();

		if ('event' !== get_post_type($event_id)) {
			return '';
		}

		$ids = self::image_ids($event_id);

		if (! $ids) {
			return '';
		}

		$date  = Agarwal_Event_Registrations::event_date($event_id);
		$label = '' !== $date ? wp_date('j F Y', strtotime($date . ' 12:00:00 UTC'), new DateTimeZone('UTC')) : '';

		ob_start();
		?>
		<section class="agarwal-gal" id="gallery" aria-labelledby="agarwal-gal-title">
			<div class="agarwal-gal__head">
				<div>
					<span class="agarwal-gal__eyebrow"><?php esc_html_e('Event Gallery', 'bricks-child'); ?></span>
					<h2 id="agarwal-gal-title"><?php esc_html_e('Moments from the day', 'bricks-child'); ?></h2>
				</div>
				<p class="agarwal-gal__meta">
					<?php
					/* translators: %d: number of photos */
					echo esc_html(sprintf(_n('%d photo', '%d photos', count($ids), 'bricks-child'), count($ids)));
					echo $label ? ' · ' . esc_html($label) : '';
					?>
				</p>
			</div>
			<div class="agarwal-gal__grid" data-lightbox>
				<?php foreach ($ids as $i => $id) : ?>
					<?php
					$full = wp_get_attachment_image_url($id, 'full');
					$alt  = get_post_meta($id, '_wp_attachment_image_alt', true);
					?>
					<a class="agarwal-gal__item" href="<?php echo esc_url($full); ?>" data-caption="<?php echo esc_attr(wp_get_attachment_caption($id)); ?>">
						<?php
						echo wp_get_attachment_image($id, 'medium_large', false, array(
							'alt'     => $alt ?: get_the_title($event_id),
							'loading' => $i < 6 ? 'eager' : 'lazy',
						));
						?>
					</a>
				<?php endforeach; ?>
			</div>
		</section>
		<?php
		return ob_get_clean();
	}

	/**
	 * Album cards for every event that has photos.
	 *
	 * @param array $atts { limit: max albums (default all); title: optional heading shown only when albums exist }
	 */
	public static function render_albums($atts)
	{
		$atts = shortcode_atts(array('limit' => -1, 'title' => ''), $atts, 'agarwal_event_albums');

		$events = get_posts(array(
			'post_type'      => 'event',
			'post_status'    => 'publish',
			'posts_per_page' => -1,
			'meta_key'       => 'event_date',
			'orderby'        => 'meta_value',
			'order'          => 'DESC',
			'meta_query'     => array(
				array('key' => self::FIELD_NAME, 'value' => '', 'compare' => '!='),
			),
		));

		$albums = array();

		foreach ($events as $event) {
			$ids = self::image_ids($event->ID);

			if ($ids) {
				$albums[] = array('event' => $event, 'ids' => $ids);
			}
		}

		if ((int) $atts['limit'] > 0) {
			$albums = array_slice($albums, 0, (int) $atts['limit']);
		}

		if (! $albums) {
			return '';
		}

		ob_start();
		?>
		<?php if ('' !== $atts['title']) : ?>
			<h2 class="agarwal-albums__title"><?php echo esc_html($atts['title']); ?></h2>
		<?php endif; ?>
		<div class="agarwal-albums">
			<?php foreach ($albums as $album) : ?>
				<?php
				$event = $album['event'];
				$date  = Agarwal_Event_Registrations::event_date($event->ID);
				?>
				<a class="agarwal-albums__card" href="<?php echo esc_url(get_permalink($event) . '#gallery'); ?>">
					<span class="agarwal-albums__cover">
						<?php echo wp_get_attachment_image($album['ids'][0], 'medium_large', false, array('alt' => '')); ?>
						<span class="agarwal-albums__count">
							<?php echo esc_html(sprintf(_n('%d photo', '%d photos', count($album['ids']), 'bricks-child'), count($album['ids']))); ?>
						</span>
					</span>
					<span class="agarwal-albums__body">
						<strong><?php echo esc_html(get_the_title($event)); ?></strong>
						<?php if ('' !== $date) : ?>
							<span><?php echo esc_html(wp_date('j F Y', strtotime($date . ' 12:00:00 UTC'), new DateTimeZone('UTC'))); ?></span>
						<?php endif; ?>
					</span>
				</a>
			<?php endforeach; ?>
		</div>
		<?php
		return ob_get_clean();
	}
}
