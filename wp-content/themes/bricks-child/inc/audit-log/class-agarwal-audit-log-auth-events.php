<?php
/**
 * Admin Activity Log (Module 7) — authentication event listener.
 *
 * Records sign-in / sign-out / failed-sign-in against the shared audit log so
 * the Activity Log viewer can show "who signed in when" alongside every other
 * tracked action. This is the ONE write path this module owns (the CSV export
 * being the other); every other module instruments its own call sites.
 *
 *   wp_login         -> module 'auth', action 'login'         (actor = the user)
 *   wp_logout        -> module 'auth', action 'logout'        (actor = the user)
 *   wp_login_failed  -> module 'auth', action 'login_failed'  (actor = 0 / System;
 *                       the attempted username goes in meta, never as the actor)
 */

defined( 'ABSPATH' ) || exit;

class Agarwal_Audit_Log_Auth_Events {

	public static function init() {
		add_action( 'wp_login', array( __CLASS__, 'on_login' ), 10, 2 );
		add_action( 'wp_logout', array( __CLASS__, 'on_logout' ), 10, 1 );
		add_action( 'wp_login_failed', array( __CLASS__, 'on_login_failed' ), 10, 1 );
	}

	/**
	 * @param string        $user_login
	 * @param WP_User|null   $user
	 */
	public static function on_login( $user_login, $user = null ) {
		if ( ! $user instanceof WP_User ) {
			$user = get_user_by( 'login', $user_login );
		}
		if ( ! $user instanceof WP_User ) {
			return;
		}

		agarwal_log_activity(
			'auth',
			'login',
			array(
				'actor_user_id' => $user->ID,
				'object_type'   => 'user',
				'object_id'     => $user->ID,
				'description'   => sprintf( 'Signed in: %s <%s>', $user->display_name ?: $user->user_login, $user->user_email ),
			)
		);
	}

	/**
	 * @param int $user_id Passed by WP core since 5.5.
	 */
	public static function on_logout( $user_id = 0 ) {
		$user_id = (int) $user_id;
		if ( ! $user_id ) {
			return; // Older WP without the arg — nothing reliable to attribute.
		}

		$user = get_userdata( $user_id );

		agarwal_log_activity(
			'auth',
			'logout',
			array(
				'actor_user_id' => $user_id,
				'object_type'   => 'user',
				'object_id'     => $user_id,
				'description'   => $user
					? sprintf( 'Signed out: %s <%s>', $user->display_name ?: $user->user_login, $user->user_email )
					: sprintf( 'Signed out: user #%d', $user_id ),
			)
		);
	}

	/**
	 * @param string $username The username / email that was tried.
	 */
	public static function on_login_failed( $username = '' ) {
		$username = (string) $username;

		agarwal_log_activity(
			'auth',
			'login_failed',
			array(
				'actor_user_id' => 0,
				'object_type'   => null,
				'description'   => '' !== $username
					? sprintf( 'Failed sign-in attempt for "%s"', $username )
					: 'Failed sign-in attempt',
				'meta'          => array( 'attempted_username' => $username ),
			)
		);
	}
}
