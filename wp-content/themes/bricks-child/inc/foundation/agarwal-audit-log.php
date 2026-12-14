<?php
/**
 * Foundation: log_activity() helper.
 *
 * Every module instruments its own admin-action call sites using this
 * helper; this module only builds it and the table it writes to
 * (wp_agarwal_audit_log). See build plan Section 2 / Section 5 Phase G.
 */

defined( 'ABSPATH' ) || exit;

/**
 * Record one row in the audit log.
 *
 * @param string $module Owning module slug, e.g. 'membership-requests', 'onboarding', 'payments'.
 * @param string $action Action slug, e.g. 'approved', 'rejected', 'created'.
 * @param array  $args {
 *     Optional.
 *
 *     @type int    $actor_user_id Defaults to the current user (0 if none/system).
 *     @type string $object_type   e.g. 'membership_request', 'membership', 'payment'.
 *     @type int    $object_id     ID of the affected object.
 *     @type string $description  Human-readable summary.
 *     @type array  $meta          Arbitrary extra data, stored as JSON.
 * }
 * @return int|false Insert ID on success, false on failure.
 */
function agarwal_log_activity( $module, $action, $args = array() ) {
	global $wpdb;

	$args = wp_parse_args(
		$args,
		array(
			'actor_user_id' => get_current_user_id(),
			'object_type'   => null,
			'object_id'     => null,
			'description'   => '',
			'meta'          => array(),
		)
	);

	$table = $wpdb->prefix . 'agarwal_audit_log';

	$data = array(
		'actor_user_id' => (int) $args['actor_user_id'],
		'module'        => sanitize_key( $module ),
		'action'        => sanitize_key( $action ),
		'object_type'   => $args['object_type'] ? sanitize_key( $args['object_type'] ) : null,
		'object_id'     => null !== $args['object_id'] ? (int) $args['object_id'] : null,
		'description'   => (string) $args['description'],
		'meta_json'     => ! empty( $args['meta'] ) ? wp_json_encode( $args['meta'] ) : null,
		'created_at'    => current_time( 'mysql' ),
	);

	$formats = array( '%d', '%s', '%s', '%s', '%d', '%s', '%s', '%s' );

	$inserted = $wpdb->insert( $table, $data, $formats );

	return $inserted ? (int) $wpdb->insert_id : false;
}
