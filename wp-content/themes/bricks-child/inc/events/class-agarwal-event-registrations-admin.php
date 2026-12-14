<?php

/**
 * Events: admin view of registrations.
 *
 *  - A "Registrations" column on the Events list (people + headcount).
 *  - A meta box on the event edit screen listing who registered, with a CSV
 *    download for the organisers.
 */

defined('ABSPATH') || exit;

class Agarwal_Event_Registrations_Admin
{

	public static function init()
	{
		add_filter('manage_event_posts_columns', array(__CLASS__, 'add_column'));
		add_action('manage_event_posts_custom_column', array(__CLASS__, 'render_column'), 10, 2);
		add_action('add_meta_boxes_event', array(__CLASS__, 'add_meta_box'));
		add_action('admin_post_agarwal_event_registrations_csv', array(__CLASS__, 'export_csv'));
	}

	public static function add_column($columns)
	{
		$columns['agarwal_registrations'] = __('Registrations', 'bricks-child');
		return $columns;
	}

	public static function render_column($column, $post_id)
	{
		if ('agarwal_registrations' !== $column) {
			return;
		}

		$people = count(Agarwal_Event_Registrations::for_event($post_id));

		if (! $people) {
			echo '&mdash;';
			return;
		}

		/* translators: 1: registrations, 2: total attending */
		printf(esc_html__('%1$d registered (%2$d attending)', 'bricks-child'), $people, Agarwal_Event_Registrations::headcount($post_id));

		$revenue = Agarwal_Event_Registrations::revenue($post_id);

		if ($revenue > 0) {
			echo '<br>' . esc_html(sprintf(__('Collected: %s', 'bricks-child'), Agarwal_Event_Registrations::format_money($revenue)));
		}
	}

	public static function add_meta_box()
	{
		add_meta_box('agarwal-event-registrations', __('Registrations', 'bricks-child'), array(__CLASS__, 'render_meta_box'), 'event', 'normal', 'default');
	}

	public static function render_meta_box($post)
	{
		$rows = Agarwal_Event_Registrations::for_event($post->ID);

		if (! $rows) {
			echo '<p>' . esc_html__('No registrations yet.', 'bricks-child') . '</p>';
			return;
		}

		$csv = wp_nonce_url(
			admin_url('admin-post.php?action=agarwal_event_registrations_csv&event_id=' . (int) $post->ID),
			'agarwal_event_csv_' . $post->ID
		);

		$revenue = Agarwal_Event_Registrations::revenue($post->ID);
		$summary = sprintf(__('%1$d registrations · %2$d people attending', 'bricks-child'), count($rows), Agarwal_Event_Registrations::headcount($post->ID));

		if ($revenue > 0) {
			$summary .= ' · ' . sprintf(__('%s collected', 'bricks-child'), Agarwal_Event_Registrations::format_money($revenue));
		}

		printf(
			'<p><strong>%s</strong> &nbsp; <a class="button" href="%s">%s</a></p>',
			esc_html($summary),
			esc_url($csv),
			esc_html__('Download CSV', 'bricks-child')
		);

		echo '<table class="widefat striped"><thead><tr>';
		foreach (array(__('Name', 'bricks-child'), __('Contact', 'bricks-child'), __('Type', 'bricks-child'), __('Community', 'bricks-child'), __('Attending', 'bricks-child'), __('Payment', 'bricks-child'), __('Registered', 'bricks-child')) as $heading) {
			echo '<th>' . esc_html($heading) . '</th>';
		}
		echo '</tr></thead><tbody>';

		foreach ($rows as $row) {
			$names = array_map(function ($a) {
				$tag = 'guest' === $a->type ? ' (' . __('guest', 'bricks-child') . ($a->phone ? ', ' . $a->phone : '') . ')' : ('family' === $a->type && $a->relation ? ' (' . $a->relation . ')' : '');
				return $a->name . $tag;
			}, Agarwal_Event_Registrations::get_attendees($row->id));

			$community = trim(implode(', ', array_filter(array($row->gotra, $row->emirate, trim($row->native_city . ' ' . $row->native_state)))));
			$payment   = Agarwal_Event_Registrations::PAY_PAID === $row->payment_status
				? Agarwal_Event_Registrations::format_money($row->amount)
				: __('Free', 'bricks-child');

			echo '<tr><td>' . esc_html($row->name) . '</td><td>' . esc_html($row->email) . '<br>' . esc_html($row->phone) . '</td><td>'
				. ($row->user_id ? esc_html__('Member', 'bricks-child') : esc_html__('Non-member', 'bricks-child')) . '</td><td>'
				. esc_html($community) . '</td><td>'
				. esc_html(implode(', ', $names)) . '</td><td>' . esc_html($payment) . '</td><td>' . esc_html(mysql2date('j M Y, g:i a', $row->created_at)) . '</td></tr>';
		}

		echo '</tbody></table>';
	}

	public static function export_csv()
	{
		$event_id = isset($_GET['event_id']) ? (int) $_GET['event_id'] : 0;

		if (! current_user_can('edit_post', $event_id) || ! check_admin_referer('agarwal_event_csv_' . $event_id)) {
			wp_die(esc_html__('You do not have permission to export this.', 'bricks-child'), '', array('response' => 403));
		}

		nocache_headers();
		header('Content-Type: text/csv; charset=utf-8');
		header('Content-Disposition: attachment; filename="event-' . $event_id . '-registrations.csv"');

		$out = fopen('php://output', 'w');
		fwrite($out, "\xEF\xBB\xBF"); // UTF-8 BOM so Excel reads names correctly.
		fputcsv($out, array('Registrant', 'Email', 'Phone', 'Member', 'Gotra', 'Emirate', 'Native city', 'Native state', 'Attendee', 'Attendee type', 'Relation', 'Age group', 'Attendee mobile', 'Attendee email', 'Payment', 'Amount (registration)', 'Registered at'));

		foreach (Agarwal_Event_Registrations::for_event($event_id) as $row) {
			foreach (Agarwal_Event_Registrations::get_attendees($row->id) as $a) {
				fputcsv($out, array(
					self::csv_safe($row->name),
					self::csv_safe($row->email),
					self::csv_safe($row->phone),
					$row->user_id ? 'yes' : 'no',
					self::csv_safe($row->gotra),
					self::csv_safe($row->emirate),
					self::csv_safe($row->native_city),
					self::csv_safe($row->native_state),
					self::csv_safe($a->name),
					$a->type,
					self::csv_safe($a->relation),
					self::csv_safe($a->age_group),
					self::csv_safe($a->phone),
					self::csv_safe($a->email),
					$row->payment_status,
					$row->amount,
					$row->created_at,
				));
			}
		}

		fclose($out);
		exit;
	}

	/** Neutralise spreadsheet formula injection from user-supplied cells. */
	private static function csv_safe($value)
	{
		$value = (string) $value;
		return preg_match('/^[=+\-@\t\r]/', $value) ? "'" . $value : $value;
	}
}
