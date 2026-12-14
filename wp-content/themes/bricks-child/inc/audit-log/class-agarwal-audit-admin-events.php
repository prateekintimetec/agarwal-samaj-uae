<?php
/**
 * Admin Activity Log expansion — site administration event listener.
 *
 * module 'site-admin'. Plugin/theme/core install-update-delete, theme
 * switches, and a whitelisted subset of `wp_options` changes. The whitelist
 * exists because `updated_option` fires constantly for transients, cron
 * state, and per-plugin housekeeping — logging all of it would drown out
 * every other event in the log.
 *
 * `upgrader_process_complete` deliberately skips `type === 'core'`: core
 * updates are already covered, more simply, by `_core_updated_successfully`.
 */

defined( 'ABSPATH' ) || exit;

class Agarwal_Audit_Admin_Events {

	const MODULE = 'site-admin';

	/** The only `wp_options` keys this listener will ever write a row for. */
	const OPTION_WHITELIST = array(
		'blogname',
		'blogdescription',
		'admin_email',
		'siteurl',
		'home',
		'users_can_register',
		'default_role',
		'permalink_structure',
		'timezone_string',
		'WPLANG',
	);

	public static function init() {
		add_action( 'activated_plugin', array( __CLASS__, 'on_plugin_activated' ), 10, 2 );
		add_action( 'deactivated_plugin', array( __CLASS__, 'on_plugin_deactivated' ), 10, 2 );
		add_action( 'deleted_plugin', array( __CLASS__, 'on_plugin_deleted' ), 10, 2 );
		add_action( 'deleted_theme', array( __CLASS__, 'on_theme_deleted' ), 10, 2 );
		add_action( 'switch_theme', array( __CLASS__, 'on_switch_theme' ), 10, 3 );
		add_action( 'upgrader_process_complete', array( __CLASS__, 'on_upgrader_process_complete' ), 10, 2 );
		add_action( '_core_updated_successfully', array( __CLASS__, 'on_core_updated' ), 10, 1 );
		add_action( 'updated_option', array( __CLASS__, 'on_updated_option' ), 10, 3 );
	}

	/* ------------------------------------------------------------------ *
	 * Plugins
	 * ------------------------------------------------------------------ */

	public static function on_plugin_activated( $plugin, $network_wide = false ) {
		agarwal_log_activity(
			self::MODULE,
			'plugin_activated',
			array(
				'object_type' => 'plugin',
				'description' => sprintf( 'Plugin activated: %s', $plugin ),
				'meta'        => array( 'plugin' => $plugin, 'network_wide' => (bool) $network_wide ),
			)
		);
	}

	public static function on_plugin_deactivated( $plugin, $network_deactivating = false ) {
		agarwal_log_activity(
			self::MODULE,
			'plugin_deactivated',
			array(
				'object_type' => 'plugin',
				'description' => sprintf( 'Plugin deactivated: %s', $plugin ),
				'meta'        => array( 'plugin' => $plugin, 'network_wide' => (bool) $network_deactivating ),
			)
		);
	}

	public static function on_plugin_deleted( $plugin_file, $deleted ) {
		if ( ! $deleted ) {
			return;
		}
		agarwal_log_activity(
			self::MODULE,
			'plugin_deleted',
			array(
				'object_type' => 'plugin',
				'description' => sprintf( 'Plugin deleted: %s', $plugin_file ),
				'meta'        => array( 'plugin' => $plugin_file ),
			)
		);
	}

	public static function on_theme_deleted( $stylesheet, $deleted ) {
		if ( ! $deleted ) {
			return;
		}
		agarwal_log_activity(
			self::MODULE,
			'theme_deleted',
			array(
				'object_type' => 'theme',
				'description' => sprintf( 'Theme deleted: %s', $stylesheet ),
				'meta'        => array( 'theme' => $stylesheet ),
			)
		);
	}

	public static function on_switch_theme( $new_name, $new_theme = null, $old_theme = null ) {
		$old_name = ( $old_theme instanceof WP_Theme ) ? $old_theme->get( 'Name' ) : null;

		agarwal_log_activity(
			self::MODULE,
			'theme_switched',
			array(
				'object_type' => 'theme',
				'description' => $old_name
					? sprintf( 'Active theme switched: %s -> %s', $old_name, $new_name )
					: sprintf( 'Active theme switched to: %s', $new_name ),
				'meta'        => array( 'old_theme' => $old_name, 'new_theme' => $new_name ),
			)
		);
	}

	/* ------------------------------------------------------------------ *
	 * Install / update
	 * ------------------------------------------------------------------ */

	public static function on_upgrader_process_complete( $upgrader, $options ) {
		$options = (array) $options;
		$type    = $options['type'] ?? '';
		$action  = $options['action'] ?? 'update';

		if ( ! in_array( $type, array( 'plugin', 'theme' ), true ) ) {
			return; // 'core' -> _core_updated_successfully(); 'translation' -> not user-facing admin action.
		}

		$packages = array();
		if ( 'plugin' === $type ) {
			if ( ! empty( $options['plugins'] ) ) {
				$packages = (array) $options['plugins'];
			} elseif ( ! empty( $options['plugin'] ) ) {
				$packages = array( $options['plugin'] );
			}
		} else {
			if ( ! empty( $options['themes'] ) ) {
				$packages = (array) $options['themes'];
			} elseif ( ! empty( $options['theme'] ) ) {
				$packages = array( $options['theme'] );
			}
		}

		if ( ! $packages ) {
			return;
		}

		$event_action = $type . '_' . ( 'install' === $action ? 'installed' : 'updated' );

		agarwal_log_activity(
			self::MODULE,
			$event_action,
			array(
				'object_type' => $type,
				'description' => sprintf(
					'%s %s %s: %s',
					ucfirst( $type ),
					'install' === $action ? 'installed' : 'updated',
					count( $packages ) > 1 ? '(bulk)' : '',
					implode( ', ', $packages )
				),
				'meta'        => array( 'packages' => array_values( $packages ) ),
			)
		);
	}

	public static function on_core_updated( $wp_version ) {
		agarwal_log_activity(
			self::MODULE,
			'core_updated',
			array(
				'object_type' => 'core',
				'description' => sprintf( 'WordPress core updated to %s', $wp_version ),
				'meta'        => array( 'version' => $wp_version ),
			)
		);
	}

	/* ------------------------------------------------------------------ *
	 * Settings (whitelisted only)
	 * ------------------------------------------------------------------ */

	public static function on_updated_option( $option, $old_value, $value ) {
		if ( ! in_array( $option, self::OPTION_WHITELIST, true ) ) {
			return;
		}

		agarwal_log_activity(
			self::MODULE,
			'setting_changed',
			array(
				'object_type' => 'option',
				'object_id'   => null,
				'description' => sprintf( 'Setting "%s" changed', $option ),
				'meta'        => array(
					'option'    => $option,
					'old_value' => self::stringify_option_value( $old_value ),
					'new_value' => self::stringify_option_value( $value ),
				),
			)
		);
	}

	private static function stringify_option_value( $value ) {
		if ( is_scalar( $value ) || null === $value ) {
			return (string) $value;
		}
		return wp_json_encode( $value );
	}
}
