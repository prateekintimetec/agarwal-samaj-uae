<?php
/**
 * Onboarding: make the site header's "Join Community" button state-aware for
 * every visitor.
 *
 * CROSS-MODULE NOTE: the header is a Bricks template ("Header", post 9,
 * meta `_bricks_page_header_2`) and nominally belongs to the not-yet-started
 * Module H (UI polish). Rather than edit that shared template's serialized
 * JSON, this hooks Bricks' own `bricks/element/settings` filter at render
 * time and only rewrites the one button — so the stored template is
 * untouched and H can restyle/rebuild the header freely.
 *
 * The button always gets the resolved Agarwal_Membership_CTA label + URL now.
 * Logged-out visitors used to keep a static external Google Form link (a
 * static-site-launch placeholder from before Module B's request-membership
 * flow existed) — that flow is live now, so logged-out visitors get "Request
 * Membership" -> /request-membership/ instead of the stale form.
 */

defined( 'ABSPATH' ) || exit;

class Agarwal_Header_CTA {

	/** The button's element id in the current Header template (fast path). */
	const HEADER_BUTTON_ID = 'jcvjxb';

	public static function init() {
		add_filter( 'bricks/element/settings', array( __CLASS__, 'filter_button_settings' ), 10, 2 );
	}

	/**
	 * @param array $settings Bricks element settings.
	 * @param mixed $element  The Bricks element instance (has ->name, ->id).
	 * @return array
	 */
	public static function filter_button_settings( $settings, $element ) {
		// Only in real front-end rendering — never rewrite the label inside the
		// Bricks builder/editor.
		if ( function_exists( 'bricks_is_builder' ) && ( bricks_is_builder() || bricks_is_builder_call() ) ) {
			return $settings;
		}

		if ( ! is_object( $element ) || ( isset( $element->name ) && 'button' !== $element->name ) ) {
			return $settings;
		}

		if ( ! self::is_join_community_button( $settings, $element ) ) {
			return $settings;
		}

		if ( ! function_exists( 'agarwal_membership_cta' ) ) {
			return $settings;
		}

		$cta = agarwal_membership_cta();

		$settings['text'] = $cta['label'];
		$settings['link'] = array(
			'type' => 'external',
			'url'  => $cta['url'],
		);

		return $settings;
	}

	private static function is_join_community_button( $settings, $element ) {
		if ( isset( $element->id ) && self::HEADER_BUTTON_ID === $element->id ) {
			return true;
		}

		// Fallback for any other "Join Community" button — H rebuilding the
		// header and changing the id, or a second one added elsewhere (e.g.
		// the footer template): match on label alone. No longer requires a
		// Google-form link, since that was only ever an artifact of the old
		// static placeholder, not a defining trait of the button.
		$text = isset( $settings['text'] ) ? strtolower( trim( wp_strip_all_tags( $settings['text'] ) ) ) : '';
		return in_array( $text, array( 'join community', 'join us', 'join now' ), true );
	}
}
