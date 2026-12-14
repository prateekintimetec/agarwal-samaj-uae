<?php
/**
 * Onboarding: a small secondary header button next to the primary dynamic
 * CTA (Agarwal_Header_CTA) — "Log in" for a logged-out visitor, linking to
 * /membership/ (the site's own embedded login form, never wp-login.php
 * directly — see Agarwal_Dashboard_Shortcodes::render_logged_out()); "Membership"
 * for a logged-in one, linking to the member dashboard.
 *
 * Before this fix, the login page was only reachable through a menu item
 * removed in the previous manual-testing batch, or by guessing the URL.
 *
 * Reuses the Header template's existing "Login" button element (id
 * 'ykecaa') rather than inventing a new one or editing the stored
 * template — it already ships with the exact secondary-button styling this
 * fix needs (cream background, amber border), just marked
 * `_hideElementFrontend: true` (never wired up). Same render-time
 * `bricks/element/settings` filter Agarwal_Header_CTA uses to rewrite an
 * existing button's text/link; a `bricks/element/render` filter (both are
 * documented Bricks extension points) additionally overrides the stored
 * hide flag so the element actually renders. Bricks' own CSS generator
 * reads the element's STORED settings (still `_hideElementFrontend: true`)
 * to decide whether to emit that element's style rules, so it skips this
 * button's color/border/radius CSS regardless of the runtime override —
 * assets/header.css restores that look manually (values copied verbatim
 * from the template's own stored settings) and adds the flex-wrap
 * allowance for fix #10.
 */

defined( 'ABSPATH' ) || exit;

class Agarwal_Header_Secondary_CTA {

	/** The button's element id in the current Header template. */
	const BUTTON_ID = 'ykecaa';

	public static function init() {
		add_filter( 'bricks/element/render', array( __CLASS__, 'force_render' ), 10, 2 );
		add_filter( 'bricks/element/settings', array( __CLASS__, 'filter_button_settings' ), 10, 2 );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
	}

	/** Overrides the template's stored `_hideElementFrontend: true` for this one button. */
	public static function force_render( $render_element, $element ) {
		if ( self::is_target_button( $element ) && ! self::is_builder_context() ) {
			return true;
		}
		return $render_element;
	}

	/**
	 * @param array $settings Bricks element settings.
	 * @param mixed $element  The Bricks element instance (has ->name, ->id).
	 * @return array
	 */
	public static function filter_button_settings( $settings, $element ) {
		if ( self::is_builder_context() || ! self::is_target_button( $element ) ) {
			return $settings;
		}

		if ( is_user_logged_in() ) {
			// Logs out, then lands on the membership page (which shows the
			// embedded login form to a logged-out visitor).
			$settings['text'] = __( 'Log out', 'bricks-child' );
			$settings['link'] = array(
				'type' => 'external',
				'url'  => wp_logout_url( apply_filters( 'agarwal_member_account_url', home_url( '/membership/' ) ) ),
			);
		} else {
			$settings['text'] = __( 'Log in', 'bricks-child' );
			$settings['link'] = array(
				'type' => 'external',
				// Never wp-login.php directly — /membership/ shows the
				// site's own embedded login form for a logged-out visitor
				// (Agarwal_Dashboard_Shortcodes::render_logged_out()), and
				// is where a successful login already lands them.
				'url'  => apply_filters( 'agarwal_member_account_url', home_url( '/membership/' ) ),
			);
		}

		return $settings;
	}

	public static function enqueue_assets() {
		if ( self::is_builder_context() ) {
			return;
		}

		$rel  = '/inc/onboarding/assets/header.css';
		$path = get_stylesheet_directory() . $rel;

		wp_enqueue_style(
			'agarwal-header',
			get_stylesheet_directory_uri() . $rel,
			array(),
			file_exists( $path ) ? (string) filemtime( $path ) : null
		);
	}

	private static function is_target_button( $element ) {
		return is_object( $element ) && isset( $element->id ) && self::BUTTON_ID === $element->id;
	}

	private static function is_builder_context() {
		return function_exists( 'bricks_is_builder' ) && ( bricks_is_builder() || bricks_is_builder_call() );
	}
}
