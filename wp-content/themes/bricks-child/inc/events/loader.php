<?php
/**
 * Events module loader.
 *
 * The Events archive is still a Bricks-built template (layered on by
 * class-agarwal-events-card-links.php and class-agarwal-events-filters.php).
 * The Single Event page is a plain theme template (single-event.php, helpers
 * in class-agarwal-event-single.php). The CPT and its fields come from ACF.
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/class-agarwal-events-card-links.php';

require_once __DIR__ . '/class-agarwal-events-filters.php';
require_once __DIR__ . '/class-agarwal-event-single.php';
require_once __DIR__ . '/class-agarwal-event-registrations.php';
require_once __DIR__ . '/class-agarwal-event-emails.php';
require_once __DIR__ . '/class-agarwal-event-payments.php';
require_once __DIR__ . '/class-agarwal-event-registration-form.php';
require_once __DIR__ . '/class-agarwal-event-registrations-admin.php';
require_once __DIR__ . '/class-agarwal-event-gallery.php';
require_once __DIR__ . '/class-agarwal-event-gallery-admin.php';

Agarwal_Events_Card_Links::init();
Agarwal_Events_Filters::init();
Agarwal_Event_Single::init();
Agarwal_Event_Payments::init();
Agarwal_Event_Registration_Form::init();
Agarwal_Event_Registrations_Admin::init();
Agarwal_Event_Gallery::init();
Agarwal_Event_Gallery_Admin::init();
