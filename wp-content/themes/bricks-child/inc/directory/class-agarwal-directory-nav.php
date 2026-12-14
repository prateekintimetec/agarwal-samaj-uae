<?php
/**
 * Directory (Module G) — add a "Directory" item to the primary nav for
 * eligible visitors only.
 *
 * The directory page (/directory/) is deliberately NOT a stored menu item
 * (it would then show to logged-out visitors too, and the directory is a
 * paid-membership benefit). Instead this appends a synthetic menu item at
 * render time when the viewer is eligible — the same "state-aware at render
 * time, stored menu untouched" approach Agarwal_Header_CTA uses for the
 * header button.
 *
 * Eligibility mirrors Agarwal_Directory_Shortcodes::render_eligibility_gate()
 * exactly (paid_member or administrator, via
 * Agarwal_Directory_Visibility::role_for_viewer()) — a non-paid logged-in
 * member has real access to the directory (it just shows a "paid members
 * only" message there), so the nav item is deliberately hidden for them too
 * rather than link to a page that will only turn them away.
 */

defined( 'ABSPATH' ) || exit;

class Agarwal_Directory_Nav {

	/** Only touch this menu (the theme's primary/header menu). */
	const MENU_NAME = 'Header Menu';

	public static function init() {
		add_filter( 'wp_get_nav_menu_items', array( __CLASS__, 'append_directory_item' ), 10, 3 );
	}

	/**
	 * @param array    $items The menu's items (already run through wp_setup_nav_menu_item()).
	 * @param WP_Term  $menu  The menu object.
	 * @param array    $args  wp_get_nav_menu_items() args.
	 * @return array
	 */
	public static function append_directory_item( $items, $menu, $args ) {
		// Never in wp-admin (the Menus editor also calls this).
		if ( is_admin() ) {
			return $items;
		}

		if ( ! is_object( $menu ) || ! isset( $menu->name ) || self::MENU_NAME !== $menu->name ) {
			return $items;
		}

		if ( ! self::is_eligible_viewer() ) {
			return $items;
		}

		$url = self::directory_url();

		// Don't double up if someone later adds a real /directory/ menu item.
		foreach ( (array) $items as $existing ) {
			if ( isset( $existing->url ) && untrailingslashit( $existing->url ) === untrailingslashit( $url ) ) {
				return $items;
			}
		}

		$item = array(
			'ID'               => 0,
			'db_id'            => 0,
			'menu_item_parent' => 0,
			'post_parent'      => 0,
			'object_id'        => 0,
			'object'           => 'custom',
			'type'             => 'custom',
			'type_label'       => __( 'Custom Link', 'bricks-child' ),
			'title'            => __( 'Directory', 'bricks-child' ),
			'url'              => $url,
			'target'           => '',
			'attr_title'       => '',
			'description'      => '',
			'classes'          => array( 'menu-item', 'menu-item-type-custom', 'agarwal-directory-nav-item' ),
			'xfn'              => '',
			'status'           => 'publish',
			'menu_order'       => ( is_array( $items ) && $items ? count( $items ) : 0 ) + 1,
		);

		$items[] = wp_setup_nav_menu_item( (object) $item );

		return $items;
	}

	/** Same gate as the shortcode's own eligibility check — paid_member or administrator only. */
	private static function is_eligible_viewer() {
		if ( ! is_user_logged_in() || ! class_exists( 'Agarwal_Directory_Visibility' ) ) {
			return false;
		}

		$role = Agarwal_Directory_Visibility::role_for_viewer( get_current_user_id() );

		return in_array(
			$role,
			array( Agarwal_Directory_Visibility::ROLE_PAID, Agarwal_Directory_Visibility::ROLE_ADMIN ),
			true
		);
	}

	private static function directory_url() {
		$default = home_url( '/directory/' );
		if ( class_exists( 'Agarwal_Directory' ) && method_exists( 'Agarwal_Directory', 'url' ) ) {
			return Agarwal_Directory::url();
		}
		return apply_filters( 'agarwal_directory_url', $default );
	}
}
