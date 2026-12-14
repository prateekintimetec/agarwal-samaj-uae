<?php

/**
 * Events: the "Event Gallery" box on the event edit screen.
 *
 * The site runs the free ACF plugin, which has no gallery field type (that is
 * ACF Pro only), so this is a small native meta box instead: pick photos from
 * the media library, drag to reorder, remove with the cross. It stores the
 * attachment ids as an array in the `event_gallery` post meta, the same shape
 * Agarwal_Event_Gallery::image_ids() reads.
 */

defined('ABSPATH') || exit;

class Agarwal_Event_Gallery_Admin
{

	const NONCE_ACTION = 'agarwal_event_gallery_save';
	const NONCE_FIELD  = '_agarwal_event_gallery_nonce';
	const OLD_FIELD_FLAG = 'agarwal_event_gallery_acf_field_removed_v1';

	public static function init()
	{
		add_action('add_meta_boxes_event', array(__CLASS__, 'add_meta_box'));
		add_action('save_post_event', array(__CLASS__, 'save'), 10, 2);
		add_action('admin_enqueue_scripts', array(__CLASS__, 'enqueue'));
		add_action('acf/init', array(__CLASS__, 'remove_unusable_acf_field'));
	}

	/**
	 * An earlier version added an ACF "gallery" field to the Event Fields
	 * group. Free ACF can't render it (it showed only its instructions), so
	 * remove it once.
	 */
	public static function remove_unusable_acf_field()
	{
		if (get_option(self::OLD_FIELD_FLAG) || ! function_exists('acf_get_field')) {
			return;
		}

		$field = acf_get_field('field_agarwal_event_gallery');

		if ($field && ! empty($field['ID']) && ! acf_get_field_type('gallery')) {
			wp_delete_post((int) $field['ID'], true);
		}

		update_option(self::OLD_FIELD_FLAG, 1);
	}

	public static function add_meta_box()
	{
		add_meta_box('agarwal-event-gallery', __('Event Gallery', 'bricks-child'), array(__CLASS__, 'render'), 'event', 'normal', 'default');
	}

	public static function enqueue($hook)
	{
		$screen = get_current_screen();

		if (! in_array($hook, array('post.php', 'post-new.php'), true) || ! $screen || 'event' !== $screen->post_type) {
			return;
		}

		$dir = get_stylesheet_directory();
		$uri = get_stylesheet_directory_uri();

		wp_enqueue_media();
		wp_enqueue_style('agarwal-event-gallery-admin', $uri . '/inc/events/assets/events-gallery-admin.css', array(), filemtime($dir . '/inc/events/assets/events-gallery-admin.css'));
		wp_enqueue_script('agarwal-event-gallery-admin', $uri . '/inc/events/assets/events-gallery-admin.js', array('jquery', 'jquery-ui-sortable'), filemtime($dir . '/inc/events/assets/events-gallery-admin.js'), true);
		wp_localize_script('agarwal-event-gallery-admin', 'agarwalGalleryAdmin', array(
			'title'  => __('Choose event photos', 'bricks-child'),
			'button' => __('Add to gallery', 'bricks-child'),
		));
	}

	public static function render($post)
	{
		$ids = Agarwal_Event_Gallery::image_ids($post->ID);

		wp_nonce_field(self::NONCE_ACTION, self::NONCE_FIELD);
		?>
		<div class="agarwal-gal-admin" data-gallery-admin>
			<p class="description">
				<?php esc_html_e('Add photos after the event has taken place. They appear on this event page and in the Gallery. Drag to reorder; the first photo is the large one.', 'bricks-child'); ?>
			</p>
			<input type="hidden" name="agarwal_event_gallery_ids" value="<?php echo esc_attr(implode(',', $ids)); ?>" data-ids>
			<ul class="agarwal-gal-admin__list" data-list>
				<?php foreach ($ids as $id) : ?>
					<li data-id="<?php echo esc_attr($id); ?>">
						<?php echo wp_get_attachment_image($id, 'thumbnail'); ?>
						<button type="button" class="agarwal-gal-admin__remove" data-remove aria-label="<?php esc_attr_e('Remove photo', 'bricks-child'); ?>">&times;</button>
					</li>
				<?php endforeach; ?>
			</ul>
			<p>
				<button type="button" class="button button-primary" data-add><?php esc_html_e('Add photos', 'bricks-child'); ?></button>
				<span class="agarwal-gal-admin__count" data-count></span>
			</p>
		</div>
		<?php
	}

	public static function save($post_id, $post)
	{
		if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) {
			return;
		}

		if (! isset($_POST[self::NONCE_FIELD]) || ! wp_verify_nonce(sanitize_text_field(wp_unslash($_POST[self::NONCE_FIELD])), self::NONCE_ACTION)) {
			return;
		}

		if (! current_user_can('edit_post', $post_id)) {
			return;
		}

		$raw = isset($_POST['agarwal_event_gallery_ids']) ? sanitize_text_field(wp_unslash($_POST['agarwal_event_gallery_ids'])) : '';
		$ids = array();

		foreach (array_filter(array_map('intval', explode(',', $raw))) as $id) {
			if (wp_attachment_is_image($id) && ! in_array($id, $ids, true)) {
				$ids[] = $id;
			}
		}

		if ($ids) {
			update_post_meta($post_id, Agarwal_Event_Gallery::FIELD_NAME, $ids);
		} else {
			delete_post_meta($post_id, Agarwal_Event_Gallery::FIELD_NAME);
		}
	}
}
