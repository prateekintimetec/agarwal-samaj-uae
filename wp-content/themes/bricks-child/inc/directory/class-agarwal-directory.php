<?php
/**
 * Directory: canonical URL of the page carrying [agarwal_directory]. (Module G)
 *
 * Default slug /directory/; overridable via the `agarwal_directory_url` filter
 * for a deployment that places the shortcode elsewhere (e.g. /members/).
 */

defined( 'ABSPATH' ) || exit;

class Agarwal_Directory {

	const PATH = '/directory/';

	/** Query var carrying a member id for the single-profile view. */
	const QV_MEMBER  = 'member';
	const QV_SEARCH  = 'ds';
	const QV_GOTRA   = 'dg';
	const QV_EMIRATE = 'de';
	const QV_INDUSTRY = 'di';
	const QV_PAGE    = 'dpage';

	public static function url() {
		return apply_filters( 'agarwal_directory_url', home_url( self::PATH ) );
	}

	/** Link to one member's profile card within the directory. */
	public static function profile_url( $user_id ) {
		return add_query_arg( self::QV_MEMBER, (int) $user_id, self::url() );
	}
}
