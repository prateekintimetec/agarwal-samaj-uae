<?php
/**
 * Single Event template.
 *
 * Same structure as the rest of the site: banner hero with title and
 * breadcrumbs, then a 70/30 split (photo + description | bordered sidebar of
 * registration and detail cards), then the photo gallery. Registration rules
 * and the form live in inc/events (Agarwal_Event_Registration_Form); this file
 * is layout only.
 */

defined('ABSPATH') || exit;

get_header();

while (have_posts()) :
	the_post();

	$event_id   = get_the_ID();
	$date_long  = Agarwal_Event_Single::date_label($event_id);
	$time       = Agarwal_Event_Single::time_label($event_id);
	$location   = trim((string) get_post_meta($event_id, 'location_name', true));
	$address    = trim((string) get_post_meta($event_id, 'address', true));
	$map_url    = trim((string) get_post_meta($event_id, 'google_map_url', true));
	$organiser  = trim((string) get_post_meta($event_id, 'organized_by', true));
	$contact    = trim((string) get_post_meta($event_id, 'contact', true));
	$categories = Agarwal_Event_Single::categories($event_id);
	$chips      = Agarwal_Event_Single::status_chips($event_id);
	$has_photos = (bool) Agarwal_Event_Gallery::image_ids($event_id);
	$content    = trim(get_the_content());
	$banner     = wp_get_attachment_image_url(87, 'large'); // the shared inner-page banner
	?>
	<main id="brx-content" class="agarwal-ev">

		<header class="agarwal-ev__hero"<?php echo $banner ? ' style="--ev-banner:url(' . esc_url($banner) . ')"' : ''; ?>>
			<div class="agarwal-ev__wrap">
				<h1 class="agarwal-ev__title"><?php the_title(); ?></h1>
				<nav class="agarwal-ev__crumbs" aria-label="<?php esc_attr_e('Breadcrumb', 'bricks-child'); ?>">
					<a href="<?php echo esc_url(home_url('/')); ?>"><?php esc_html_e('Home', 'bricks-child'); ?></a>
					<span aria-hidden="true">&gt;</span>
					<a href="<?php echo esc_url(get_post_type_archive_link('event')); ?>"><?php esc_html_e('Events', 'bricks-child'); ?></a>
					<span aria-hidden="true">&gt;</span>
					<span aria-current="page"><?php the_title(); ?></span>
				</nav>
			</div>
		</header>

		<div class="agarwal-ev__wrap agarwal-ev__layout">

			<article class="agarwal-ev__main">
				<ul class="agarwal-ev__chips">
					<?php foreach ($chips as $chip) : ?>
						<li class="agarwal-ev__chip agarwal-ev__chip--<?php echo esc_attr($chip['tone']); ?>"><?php echo esc_html($chip['label']); ?></li>
					<?php endforeach; ?>
					<?php foreach ($categories as $term) : ?>
						<li class="agarwal-ev__chip agarwal-ev__chip--outline"><?php echo esc_html($term->name); ?></li>
					<?php endforeach; ?>
				</ul>

				<?php if (has_post_thumbnail()) : ?>
					<figure class="agarwal-ev__figure">
						<?php the_post_thumbnail('large', array('alt' => the_title_attribute(array('echo' => false)))); ?>
					</figure>
				<?php endif; ?>

				<div class="agarwal-ev__infos">
					<?php if ($date_long || $time) : ?>
						<div class="agarwal-ev__info">
							<span class="agarwal-ev__info-icon"><?php echo Agarwal_Event_Single::icon('calendar'); // phpcs:ignore WordPress.Security.EscapeOutput ?></span>
							<div>
								<h4><?php esc_html_e('Date & Time', 'bricks-child'); ?></h4>
								<p><?php echo esc_html($date_long); ?><?php echo ($date_long && $time) ? '<br>' : ''; ?><?php echo esc_html($time); ?></p>
							</div>
						</div>
					<?php endif; ?>

					<?php if ($location || $address) : ?>
						<div class="agarwal-ev__info">
							<span class="agarwal-ev__info-icon"><?php echo Agarwal_Event_Single::icon('pin'); // phpcs:ignore WordPress.Security.EscapeOutput ?></span>
							<div>
								<h4><?php esc_html_e('Location', 'bricks-child'); ?></h4>
								<p><?php echo esc_html($location); ?><?php echo ($location && $address) ? '<br>' : ''; ?><?php echo esc_html($address); ?></p>
								<?php if ($map_url) : ?>
									<a class="agarwal-ev__map" href="<?php echo esc_url($map_url); ?>" target="_blank" rel="noopener"><?php esc_html_e('View on map', 'bricks-child'); ?> &rarr;</a>
								<?php endif; ?>
							</div>
						</div>
					<?php endif; ?>

					<?php if ($organiser) : ?>
						<div class="agarwal-ev__info">
							<span class="agarwal-ev__info-icon"><?php echo Agarwal_Event_Single::icon('user'); // phpcs:ignore WordPress.Security.EscapeOutput ?></span>
							<div>
								<h4><?php esc_html_e('Organized By', 'bricks-child'); ?></h4>
								<p><?php echo esc_html($organiser); ?></p>
							</div>
						</div>
					<?php endif; ?>

					<?php if ($contact) : ?>
						<div class="agarwal-ev__info">
							<span class="agarwal-ev__info-icon"><?php echo Agarwal_Event_Single::icon('phone'); // phpcs:ignore WordPress.Security.EscapeOutput ?></span>
							<div>
								<h4><?php esc_html_e('Contact', 'bricks-child'); ?></h4>
								<p><?php echo esc_html($contact); ?></p>
							</div>
						</div>
					<?php endif; ?>
				</div>

				<?php if ('' !== $content) : ?>
					<div class="agarwal-ev__prose"><?php the_content(); ?></div>
				<?php endif; ?>
			</article>

			<aside class="agarwal-ev__side" aria-label="<?php esc_attr_e('Event registration and details', 'bricks-child'); ?>">

				<?php echo Agarwal_Event_Registration_Form::render(); // phpcs:ignore WordPress.Security.EscapeOutput ?>
			</aside>
		</div>

		<?php if ($has_photos) : ?>
			<div class="agarwal-ev__band">
				<div class="agarwal-ev__wrap">
					<?php echo Agarwal_Event_Gallery::render_gallery(); // phpcs:ignore WordPress.Security.EscapeOutput ?>
				</div>
			</div>
		<?php endif; ?>

	</main>
	<?php
endwhile;

get_footer();
