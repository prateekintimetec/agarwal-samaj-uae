<?php
/**
 * Agarwal Samaj UAE — wp-login.php screen branding.
 *
 * Presentation only. Swaps the WordPress logo on wp-login.php for the site
 * logo and applies the brand's maroon primary color to the submit button and
 * link states, across every wp-login.php screen (login, register,
 * lost-password, reset-password). Also points the logo link + its text at the
 * site homepage instead of wordpress.org.
 *
 * Uses ONLY WordPress's standard login-screen hooks:
 *   - login_enqueue_scripts  (enqueue the stylesheet)
 *   - login_headerurl        (logo link target)
 *   - login_headertext       (logo link text / alt)
 *
 * Deliberately self-contained: the logo image is a copy kept in this
 * module's own assets/ folder, and the brand color values are hardcoded in
 * assets/login.css (originally extracted into
 * inc/onboarding/assets/onboarding.css from the live Bricks theme). Nothing
 * here reads another module's files, the database, or any wp_agarwal_* table,
 * and it does not touch login redirect / post-login destination logic.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action(
	'login_enqueue_scripts',
	static function () {
		$rel  = '/inc/login-branding/assets/login.css';
		$path = get_stylesheet_directory() . $rel;

		wp_enqueue_style(
			'agarwal-login-branding',
			get_stylesheet_directory_uri() . $rel,
			array( 'login' ),
			file_exists( $path ) ? (string) filemtime( $path ) : null
		);
	}
);

/**
 * Logo links to the site homepage, not wordpress.org.
 */
add_filter(
	'login_headerurl',
	static function () {
		return home_url( '/' );
	}
);

/**
 * Logo link text (used as the accessible name / title on the login logo).
 */
add_filter(
	'login_headertext',
	static function () {
		$name = get_bloginfo( 'name' );

		return $name ? $name : __( 'Agarwal Samaj UAE', 'bricks' );
	}
);
