<?php

/**
 * Directory: front-end shortcode ([agarwal_directory]). (Module G)
 *
 * Read-only member directory — a per-viewer-projected listing with a
 * server-side-gated search + gotra/emirate filters, and a single-member
 * profile view (?member=<id>) that shows the member's relational family unit.
 *
 * Same shortcode + plain-render pattern as Modules B / C / D: drops cleanly
 * into a bare WP page today or a Bricks Shortcode element later (no
 * hand-authored Bricks JSON). Styling reuses the site brand tokens via
 * onboarding.css + a small directory.css.
 *
 * ALL data and ALL visibility gating come from Agarwal_Directory_Data /
 * Agarwal_Directory_Visibility. This class only renders what it is handed and
 * never decides who may see what. No agarwal_log_activity() calls — nothing
 * here changes state, and viewing a directory is not an extraction event
 * (mirrors Module F: on-screen viewing/filtering is not logged, only exports).
 */

defined('ABSPATH') || exit;

class Agarwal_Directory_Shortcodes
{

	public static function init()
	{
		add_shortcode('agarwal_directory', array(__CLASS__, 'render'));
		add_action('wp_enqueue_scripts', array(__CLASS__, 'maybe_enqueue_assets'));
	}

	public static function maybe_enqueue_assets()
	{
		if (! is_singular()) {
			return;
		}
		$post = get_post();
		if (! $post || ! has_shortcode($post->post_content, 'agarwal_directory')) {
			return;
		}

		$dir = get_stylesheet_directory();
		$uri = get_stylesheet_directory_uri();

		wp_enqueue_style(
			'agarwal-onboarding',
			$uri . '/inc/onboarding/assets/onboarding.css',
			array(),
			filemtime($dir . '/inc/onboarding/assets/onboarding.css')
		);
		wp_enqueue_style(
			'agarwal-directory',
			$uri . '/inc/directory/assets/directory.css',
			array('agarwal-onboarding'),
			filemtime($dir . '/inc/directory/assets/directory.css')
		);
	}

	// -----------------------------------------------------------------

	public static function render()
	{
		// The Directory is a paid-membership benefit (build plan) — gated
		// here, before any data assembly, rather than left to fall through
		// to an empty/confusing listing.
		$gate = self::render_eligibility_gate();
		if (null !== $gate) {
			return $gate;
		}

		$member_id = isset($_GET[Agarwal_Directory::QV_MEMBER]) ? (int) $_GET[Agarwal_Directory::QV_MEMBER] : 0;

		ob_start();
		echo '<div class="agarwal-directory">';

		if ($member_id > 0) {
			self::render_profile($member_id);
		} else {
			self::render_listing();
		}

		echo '</div>';
		return ob_get_clean();
	}

	// -----------------------------------------------------------------
	//  Eligibility gate
	// -----------------------------------------------------------------

	/**
	 * @return string|null Rendered HTML to short-circuit render(), or null
	 *                      to let the real directory render normally.
	 */
	private static function render_eligibility_gate()
	{
		if (! is_user_logged_in()) {
			return self::render_login_prompt();
		}

		$role = Agarwal_Directory_Visibility::role_for_viewer(get_current_user_id());
		if (Agarwal_Directory_Visibility::ROLE_NON_PAID === $role) {
			return self::render_paid_members_only_notice();
		}

		return null;
	}

	private static function render_login_prompt()
	{
		$login_failed = isset($_GET[Agarwal_Login_Failure_Redirect::FLAG]);

		ob_start();
?>
		<div class="agarwal-directory">
			<div class="agarwal-directory__profile">
				<?php if ($login_failed) : ?>
					<p class="agarwal-form-notice agarwal-form-notice--error"><?php esc_html_e('That email or password wasn\'t right. Please try again.', 'bricks-child'); ?></p>
				<?php endif; ?>
				<p><?php esc_html_e('Please log in to view the member directory.', 'bricks-child'); ?></p>
				<div class="agarwal-embedded-login">
					<?php echo wp_login_form(array('echo' => false)); ?>
				</div>
				<p class="agarwal-embedded-login__hint">
					<?php
					$request_link = sprintf(
						'<a href="%s">%s</a>',
						esc_url(Agarwal_Membership_CTA::request_url()),
						esc_html__('Request membership', 'bricks-child')
					);
					printf(
						/* translators: %s: "Request membership" link */
						esc_html__('Not a member yet? %s to get started.', 'bricks-child'),
						$request_link
					);
					?>
				</p>
			</div>
		</div>
	<?php
		return ob_get_clean();
	}

	private static function render_paid_members_only_notice()
	{
		ob_start();
	?>
		<div class="agarwal-directory">
			<div class="agarwal-directory__profile">
				<p class="agarwal-form-notice">
					<?php esc_html_e('The Member Directory is available to paid members.', 'bricks-child'); ?>
				</p>
				<p>
					<a class="agarwal-btn" href="<?php echo esc_url(apply_filters('agarwal_member_account_url', home_url('/membership/'))); ?>">
						<?php esc_html_e('See your membership status', 'bricks-child'); ?>
					</a>
				</p>
			</div>
		</div>
	<?php
		return ob_get_clean();
	}

	// -----------------------------------------------------------------
	//  Listing
	// -----------------------------------------------------------------

	private static function render_listing()
	{
		$opts = array(
			'search'  => isset($_GET[Agarwal_Directory::QV_SEARCH]) ? wp_unslash($_GET[Agarwal_Directory::QV_SEARCH]) : '',
			'gotra'   => isset($_GET[Agarwal_Directory::QV_GOTRA]) ? wp_unslash($_GET[Agarwal_Directory::QV_GOTRA]) : '',
						'emirate' => isset($_GET[Agarwal_Directory::QV_EMIRATE]) ? wp_unslash($_GET[Agarwal_Directory::QV_EMIRATE]) : '',
			'industry' => isset($_GET[Agarwal_Directory::QV_INDUSTRY]) ? wp_unslash($_GET[Agarwal_Directory::QV_INDUSTRY]) : '',

			'page'    => isset($_GET[Agarwal_Directory::QV_PAGE]) ? (int) $_GET[Agarwal_Directory::QV_PAGE] : 1,
		);

		$data = Agarwal_Directory_Data::listing($opts);
		$role = $data['role'];
	?>
		<header class="agarwal-directory__header">
			<h2><?php esc_html_e('Member Directory', 'bricks-child'); ?></h2>
			<p class="agarwal-directory__lede">
				<?php
				printf(
					/* translators: %d: number of listed members */
					esc_html(_n('%d member listed.', '%d members listed.', (int) $data['total'], 'bricks-child')),
					(int) $data['total']
				);
				?>
			</p>
							<?php if (! empty($data['includes_family'])) : ?>
					<p class="agarwal-directory__muted"><?php esc_html_e('Results include matching family members as well as primary members.', 'bricks-child'); ?></p>
				<?php endif; ?>
				<?php self::render_visibility_hint($role, $data['visible_fields']); ?>
			</header>

		<?php self::render_filter_form($data); ?>

		<?php if (empty($data['entries'])) : ?>
			<p class="agarwal-directory__empty agarwal-form-notice">
				<?php esc_html_e('No members match your search.', 'bricks-child'); ?>
			</p>
		<?php else : ?>
			<ul class="agarwal-directory__grid">
				<?php foreach ($data['entries'] as $entry) : ?>
					<li class="agarwal-directory__card">
						<a class="agarwal-directory__card-link" href="<?php echo esc_url(Agarwal_Directory::profile_url($entry['user_id'])); ?>">
														<span class="agarwal-directory__name"><?php echo esc_html($entry['name']); ?></span>
						</a>
						<?php if (! empty($entry['is_dependent'])) : ?>
							<span class="agarwal-directory__badge"><?php esc_html_e('Family member', 'bricks-child'); ?></span>
						<?php endif; ?>
						<dl class="agarwal-directory__meta">
							<?php
							self::meta_row(__('Gotra', 'bricks-child'), $entry['gotra'] ?? null);
							self::meta_row(__('Emirate', 'bricks-child'), $entry['emirate'] ?? null);
							self::meta_row(__('Native place', 'bricks-child'), $entry['native_place'] ?? null);
														self::meta_row(__('Current status', 'bricks-child'), $entry['current_status'] ?? null);
							self::meta_row(__('Industry', 'bricks-child'), $entry['industry'] ?? null);
							if (isset($entry['designation']) || isset($entry['company'])) {
								self::meta_row(
									__('Profession', 'bricks-child'),
									trim(implode(' · ', array_filter(array($entry['designation'] ?? '', $entry['company'] ?? ''))))
								);
							}
							if (isset($entry['family']) && ! empty($entry['family']['in_family'])) {
								self::meta_row(
									__('Family', 'bricks-child'),
									sprintf(
										/* translators: %d: number of people in the family unit */
										_n('Family of %d', 'Family of %d', (int) $entry['family']['size'], 'bricks-child'),
										(int) $entry['family']['size']
									)
								);
							}
							?>
						</dl>
						<a class="agarwal-directory__more" href="<?php echo esc_url(Agarwal_Directory::profile_url($entry['user_id'])); ?>">
							<?php esc_html_e('View profile', 'bricks-child'); ?> &rarr;
						</a>
					</li>
				<?php endforeach; ?>
			</ul>

			<?php self::render_pagination($data); ?>
		<?php endif; ?>
	<?php
	}

	private static function render_filter_form(array $data)
	{
		$role        = $data['role'];
		$can_gotra   = Agarwal_Directory_Visibility::can_see($role, 'gotra');
				$can_emirate = Agarwal_Directory_Visibility::can_see($role, 'emirate');
		// Only industries somebody in the directory has actually chosen, so a
		// pick can never come back empty.
		$industry_options = Agarwal_Directory_Visibility::can_see($role, 'profession') ? Agarwal_Directory_Data::industry_options() : array();
	?>
		<form class="agarwal-directory__filters" method="get" action="<?php echo esc_url(Agarwal_Directory::url()); ?>">
			<p class="agarwal-directory__filter">
				<label for="agarwal-directory-search"><?php esc_html_e('Search', 'bricks-child'); ?></label>
				<input type="search" id="agarwal-directory-search" name="<?php echo esc_attr(Agarwal_Directory::QV_SEARCH); ?>"
					value="<?php echo esc_attr($data['search']); ?>"
					placeholder="<?php echo esc_attr(self::search_placeholder($data['searchable_fields'])); ?>">
			</p>

			<?php if ($can_gotra) : ?>
				<p class="agarwal-directory__filter">
					<label for="agarwal-directory-gotra"><?php esc_html_e('Gotra', 'bricks-child'); ?></label>
					<select id="agarwal-directory-gotra" name="<?php echo esc_attr(Agarwal_Directory::QV_GOTRA); ?>">
						<option value=""><?php esc_html_e('All', 'bricks-child'); ?></option>
						<?php foreach (self::gotra_options() as $g) : ?>
							<option value="<?php echo esc_attr($g); ?>" <?php selected($data['gotra'], $g); ?>><?php echo esc_html($g); ?></option>
						<?php endforeach; ?>
					</select>
				</p>
			<?php endif; ?>

			<?php if ($can_emirate) : ?>
				<p class="agarwal-directory__filter">
					<label for="agarwal-directory-emirate"><?php esc_html_e('Emirate', 'bricks-child'); ?></label>
					<select id="agarwal-directory-emirate" name="<?php echo esc_attr(Agarwal_Directory::QV_EMIRATE); ?>">
						<option value=""><?php esc_html_e('All', 'bricks-child'); ?></option>
						<?php foreach (self::emirate_options() as $e) : ?>
							<option value="<?php echo esc_attr($e); ?>" <?php selected($data['emirate'], $e); ?>><?php echo esc_html($e); ?></option>
						<?php endforeach; ?>
					</select>
				</p>
			<?php endif; ?>

						<?php if ($industry_options) : ?>
				<p class="agarwal-directory__filter">
					<label for="agarwal-directory-industry"><?php esc_html_e('Industry', 'bricks-child'); ?></label>
					<select id="agarwal-directory-industry" name="<?php echo esc_attr(Agarwal_Directory::QV_INDUSTRY); ?>">
						<option value=""><?php esc_html_e('All', 'bricks-child'); ?></option>
						<?php foreach ($industry_options as $ind) : ?>
							<option value="<?php echo esc_attr($ind); ?>" <?php selected($data['industry'], $ind); ?>><?php echo esc_html($ind); ?></option>
						<?php endforeach; ?>
					</select>
				</p>
			<?php endif; ?>

			<p class="agarwal-directory__filter agarwal-directory__filter--actions">
				<button type="submit" class="agarwal-btn"><?php esc_html_e('Apply', 'bricks-child'); ?></button>
				<?php if ('' !== $data['search'] || '' !== $data['gotra'] || '' !== $data['emirate'] || '' !== $data['industry']) : ?>
					<a class="agarwal-btn agarwal-btn--ghost" href="<?php echo esc_url(Agarwal_Directory::url()); ?>"><?php esc_html_e('Reset', 'bricks-child'); ?></a>
				<?php endif; ?>
			</p>
		</form>
	<?php
	}

	private static function render_pagination(array $data)
	{
		if ((int) $data['pages'] < 2) {
			return;
		}
		$base = Agarwal_Directory::url();
		$args = array_filter(
			array(
				Agarwal_Directory::QV_SEARCH  => $data['search'],
				Agarwal_Directory::QV_GOTRA   => $data['gotra'],
									Agarwal_Directory::QV_EMIRATE => $data['emirate'],
					Agarwal_Directory::QV_INDUSTRY => $data['industry'],

			),
			static function ($v) {
				return '' !== $v;
			}
		);
		echo '<nav class="agarwal-directory__pagination" aria-label="' . esc_attr__('Directory pages', 'bricks-child') . '">';
		for ($p = 1; $p <= (int) $data['pages']; $p++) {
			$url = add_query_arg(array_merge($args, array(Agarwal_Directory::QV_PAGE => $p)), $base);
			if ($p === (int) $data['page']) {
				echo '<span class="agarwal-directory__page is-current">' . esc_html($p) . '</span>';
			} else {
				echo '<a class="agarwal-directory__page" href="' . esc_url($url) . '">' . esc_html($p) . '</a>';
			}
		}
		echo '</nav>';
	}

	// -----------------------------------------------------------------
	//  Single profile
	// -----------------------------------------------------------------

	private static function render_profile($member_id)
	{
		$entry = Agarwal_Directory_Data::profile($member_id);

		echo '<p class="agarwal-directory__back"><a href="' . esc_url(Agarwal_Directory::url()) . '">&larr; ' . esc_html__('Back to the directory', 'bricks-child') . '</a></p>';

		if (is_wp_error($entry)) {
			echo '<p class="agarwal-form-notice agarwal-form-notice--error">' . esc_html($entry->get_error_message()) . '</p>';
			return;
		}
	?>
		<article class="agarwal-directory__profile">
			<header>
				<?php if (! empty($entry['picture_url'])) : ?>
					<img class="agarwal-directory__picture" src="<?php echo esc_url($entry['picture_url']); ?>" alt="<?php echo esc_attr($entry['name']); ?>" width="120" height="120">
				<?php endif; ?>
				<h2><?php echo esc_html($entry['name']); ?></h2>
			</header>

			<dl class="agarwal-directory__deflist">
				<?php
				self::def_row(__('Gotra', 'bricks-child'), $entry['gotra'] ?? null);
				self::def_row(__('Emirate of residence', 'bricks-child'), $entry['emirate'] ?? null);
				self::def_row(__('Native place', 'bricks-child'), $entry['native_place'] ?? null);
				self::def_row(__('Current status', 'bricks-child'), $entry['current_status'] ?? null);
									self::def_row(__('Industry', 'bricks-child'), $entry['industry'] ?? null);
					if (isset($entry['designation']) || isset($entry['company'])) {
						self::def_row(__('Designation / role', 'bricks-child'), $entry['designation'] ?? null);
					self::def_row(__('Company / business', 'bricks-child'), $entry['company'] ?? null);
				}
				if (isset($entry['linkedin']) && '' !== (string) $entry['linkedin']) {
					printf(
						'<div><dt>%s</dt><dd><a href="%s" rel="nofollow noopener" target="_blank">%s</a></dd></div>',
						esc_html__('LinkedIn', 'bricks-child'),
						esc_url($entry['linkedin']),
						esc_html($entry['linkedin'])
					);
				}
				if (isset($entry['email'])) {
					self::def_row(__('Email', 'bricks-child'), $entry['email']);
				}
				if (isset($entry['age']) && null !== $entry['age']) {
					self::def_row(__('Age', 'bricks-child'), (string) $entry['age']);
				}
				// "Member since" (the start date) is deliberately not shown.
				if (isset($entry['hobbies'])) {
					self::def_row(__('Hobbies / interests', 'bricks-child'), $entry['hobbies']);
				}
				?>
			</dl>

			<?php if (isset($entry['family']) && ! empty($entry['family']['in_family'])) : ?>
				<section class="agarwal-directory__family">
					<h3><?php esc_html_e('Family', 'bricks-child'); ?></h3>
					<?php if (empty($entry['family']['members'])) : ?>
						<p class="agarwal-directory__muted">
							<?php
							printf(
								/* translators: %d: family size */
								esc_html(_n('A family unit of %d member.', 'A family unit of %d members.', (int) $entry['family']['size'], 'bricks-child')),
								(int) $entry['family']['size']
							);
							?>
						</p>
					<?php else : ?>
						<ul class="agarwal-directory__family-list">
							<?php foreach ($entry['family']['members'] as $m) : ?>
								<li>
									<a class="agarwal-directory__family-name" href="<?php echo esc_url(Agarwal_Directory::profile_url($m['user_id'])); ?>"><?php echo esc_html($m['name']); ?></a>
									<span class="agarwal-directory__family-relation"><?php echo esc_html($m['relation_label']); ?></span>
								</li>
							<?php endforeach; ?>
						</ul>
					<?php endif; ?>
				</section>
			<?php endif; ?>

			<?php if (isset($entry['private']) && ! empty($entry['private'])) : ?>
				<section class="agarwal-directory__private">
					<h3><?php esc_html_e('Administrative details', 'bricks-child'); ?></h3>
					<p class="agarwal-directory__muted"><?php esc_html_e('Visible to administrators only.', 'bricks-child'); ?></p>
					<dl class="agarwal-directory__deflist">
						<?php foreach ($entry['private'] as $f) : ?>
							<div>
								<dt><?php echo esc_html($f['label']); ?></dt>
								<dd><?php echo esc_html($f['value']); ?></dd>
							</div>
						<?php endforeach; ?>
					</dl>
				</section>
			<?php endif; ?>
		</article>
	<?php
	}

	// -----------------------------------------------------------------
	//  helpers
	// -----------------------------------------------------------------

	private static function render_visibility_hint($role, array $visible)
	{
		if (Agarwal_Directory_Visibility::ROLE_PAID === $role || Agarwal_Directory_Visibility::ROLE_ADMIN === $role) {
			return;
		}
		$labels  = Agarwal_Directory_Visibility::field_labels();
		$shown   = array();
		foreach ($visible as $f) {
			if (isset($labels[$f])) {
				$shown[] = $labels[$f];
			}
		}
	?>
		<p class="agarwal-directory__hint agarwal-form-notice">
			<?php
			if (Agarwal_Directory_Visibility::ROLE_LOGGED_OUT === $role) {
				printf(
					/* translators: %s: comma-separated field names */
					esc_html__('You are viewing the public roll-call (%s). Log in as a member to see more, or become a paying member for full profiles and contact details.', 'bricks-child'),
					esc_html(implode(', ', $shown))
				);
			} else {
				printf(
					/* translators: %s: comma-separated field names */
					esc_html__('As a non-paying member you can see: %s. A paid membership unlocks profession, contact details and family links.', 'bricks-child'),
					esc_html(implode(', ', $shown))
				);
			}
			?>
		</p>
<?php
	}

	private static function search_placeholder(array $searchable)
	{
		if (in_array('contact', $searchable, true)) {
			return __('Name, gotra, city…', 'bricks-child');
		}
		if (in_array('gotra', $searchable, true)) {
			return __('Name or gotra…', 'bricks-child');
		}
		return __('Name…', 'bricks-child');
	}

	private static function gotra_options()
	{
		return function_exists('agarwal_get_gotras') ? agarwal_get_gotras() : array();
	}

	private static function emirate_options()
	{
		return function_exists('agarwal_get_uae_emirates') ? agarwal_get_uae_emirates() : array();
	}

	private static function meta_row($label, $value)
	{
		$value = trim((string) $value);
		if ('' === $value) {
			return;
		}
		echo '<div><dt>' . esc_html($label) . '</dt><dd>' . esc_html($value) . '</dd></div>';
	}

	private static function def_row($label, $value)
	{
		$value = trim((string) $value);
		if ('' === $value) {
			return;
		}
		echo '<div><dt>' . esc_html($label) . '</dt><dd>' . esc_html($value) . '</dd></div>';
	}
}
