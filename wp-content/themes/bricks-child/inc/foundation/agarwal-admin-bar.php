<?php
/**
 * Foundation: hide the WP core admin bar from the front end for anyone who
 * isn't an administrator.
 *
 * WP shows the black admin bar to every logged-in user by default regardless
 * of role — that's core behaviour, not anything built for this project, and
 * it doesn't belong in front of a member. Role-based and site-wide, so it
 * lives here rather than in any one module.
 *
 * Pulled out as a named function (rather than an inline closure) so tests can
 * call it directly against a given current user.
 */

defined( 'ABSPATH' ) || exit;

function agarwal_hide_admin_bar_for_non_admins() {
	if ( ! current_user_can( 'administrator' ) ) {
		show_admin_bar( false );
	}
}
add_action( 'after_setup_theme', 'agarwal_hide_admin_bar_for_non_admins' );
