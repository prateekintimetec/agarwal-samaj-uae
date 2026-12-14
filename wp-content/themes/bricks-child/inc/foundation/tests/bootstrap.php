<?php
/**
 * PHPUnit bootstrap for the Foundation module.
 *
 * Loads WordPress directly against the site's actual dev database rather
 * than an isolated WP-core test suite (that would need an SVN checkout of
 * wordpress-develop, which this environment doesn't have). Acceptable per
 * ENVIRONMENT.md: dev/QA data here is dummy data only. Tests are
 * self-cleaning — each test removes any row/user it creates.
 */

define( 'WP_USE_THEMES', false );

$wp_load = dirname( __DIR__, 6 ) . '/wp-load.php';

if ( ! file_exists( $wp_load ) ) {
	fwrite( STDERR, "wp-load.php not found at: $wp_load\n" );
	exit( 1 );
}

require_once $wp_load;

require_once ABSPATH . 'wp-admin/includes/upgrade.php';
require_once ABSPATH . 'wp-admin/includes/user.php';

require_once __DIR__ . '/../class-agarwal-foundation-tables.php';
require_once __DIR__ . '/../class-agarwal-foundation-roles.php';
require_once __DIR__ . '/../agarwal-audit-log.php';
require_once __DIR__ . '/../agarwal-datasets.php';
require_once __DIR__ . '/../agarwal-admin-bar.php';
