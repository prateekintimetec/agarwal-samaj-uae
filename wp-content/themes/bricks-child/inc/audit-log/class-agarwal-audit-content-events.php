<?php
/**
 * Admin Activity Log expansion — content event listener.
 *
 * Records page/post/menu/reusable-block lifecycle events (created, published,
 * status transitions, updated, trashed, restored, permanently deleted)
 * against the shared audit log. module 'content'.
 *
 * `transition_post_status` is the single source of truth for STATUS facts
 * (it fires on every wp_insert_post()/wp_update_post() call, new or existing,
 * with a reliable old/new status pair) — created, published, trashed,
 * restored, and pending/draft/private transitions all come from there.
 * `post_updated` (which fires immediately after, for existing posts only)
 * is used ONLY to catch a content/title/slug edit that did NOT change
 * status — a per-request flag keyed by post ID stops the same save being
 * logged twice when both hooks fire for it.
 */

defined( 'ABSPATH' ) || exit;

class Agarwal_Audit_Content_Events {

	const MODULE = 'content';

	/** Post types that never represent real editorial content. */
	const EXCLUDED_TYPES = array( 'revision', 'customize_changeset', 'oembed_cache', 'wp_global_styles' );

	/** Post IDs already logged via transition_post_status for the current save (per-request). */
	private static $status_logged = array();

	public static function init() {
		add_action( 'transition_post_status', array( __CLASS__, 'on_transition' ), 10, 3 );
		add_action( 'post_updated', array( __CLASS__, 'on_post_updated' ), 10, 3 );
		add_action( 'before_delete_post', array( __CLASS__, 'on_before_delete' ), 10, 2 );
	}

	/* ------------------------------------------------------------------ */

	public static function on_transition( $new_status, $old_status, $post ) {
		if ( self::skip_autosave() || ! $post instanceof WP_Post || self::is_excluded_type( $post->post_type ) ) {
			return;
		}

		// Not a real post yet (still being drafted by the editor's auto-draft cycle).
		if ( 'auto-draft' === $new_status ) {
			return;
		}

		if ( $old_status === $new_status ) {
			// No status change on this save — leave it to on_post_updated() to
			// decide whether the content itself changed.
			return;
		}

		$is_new_post = ( 'auto-draft' === $old_status || 'new' === $old_status );

		if ( $is_new_post ) {
			$action = ( 'publish' === $new_status ) ? 'published' : 'created';
		} elseif ( 'trash' === $new_status ) {
			$action = 'trashed';
		} elseif ( 'trash' === $old_status ) {
			$action = 'restored';
		} elseif ( 'publish' === $new_status ) {
			$action = 'published';
		} else {
			$action = 'status_changed';
		}

		// post_updated() never fires for a brand-new post ($update is false in
		// wp_insert_post()), so this flag would never get consumed and would
		// wrongly suppress the NEXT real save's content-only "updated" row if
		// set here. Only an existing post's transition is followed by
		// post_updated() in the same call.
		if ( ! $is_new_post ) {
			self::$status_logged[ $post->ID ] = true;
		}

		agarwal_log_activity(
			self::MODULE,
			$action,
			array(
				'object_type' => 'post',
				'object_id'   => $post->ID,
				'description' => sprintf(
					'%s "%s" %s (%s -> %s)',
					self::type_label( $post->post_type ),
					self::title_or_placeholder( $post ),
					self::action_verb( $action ),
					$old_status,
					$new_status
				),
				'meta'        => array(
					'post_type'  => $post->post_type,
					'post_id'    => $post->ID,
					'title'      => $post->post_title,
					'old_status' => $old_status,
					'new_status' => $new_status,
				),
			)
		);
	}

	public static function on_post_updated( $post_id, $post_after, $post_before ) {
		if ( self::skip_autosave() || ! $post_after instanceof WP_Post || ! $post_before instanceof WP_Post ) {
			return;
		}
		if ( self::is_excluded_type( $post_after->post_type ) || 'auto-draft' === $post_after->post_status ) {
			return;
		}

		if ( isset( self::$status_logged[ $post_id ] ) ) {
			unset( self::$status_logged[ $post_id ] );
			return; // Already logged as a status transition for this exact save.
		}

		$changed = array();
		if ( $post_before->post_title !== $post_after->post_title ) {
			$changed['title'] = array( $post_before->post_title, $post_after->post_title );
		}
		if ( $post_before->post_name !== $post_after->post_name ) {
			$changed['slug'] = array( $post_before->post_name, $post_after->post_name );
		}
		if ( $post_before->post_content !== $post_after->post_content ) {
			// Coarse note only — never store the content itself or a diff.
			$changed['content'] = null;
		}

		if ( ! $changed ) {
			return; // A save that touched neither status nor these fields (e.g. meta-only).
		}

		$meta = array(
			'post_type'      => $post_after->post_type,
			'post_id'        => $post_id,
			'title'          => $post_after->post_title,
			'fields_changed' => array_keys( $changed ),
		);
		foreach ( $changed as $field => $pair ) {
			if ( is_array( $pair ) ) {
				$meta[ 'old_' . $field ] = $pair[0];
				$meta[ 'new_' . $field ] = $pair[1];
			}
		}

		agarwal_log_activity(
			self::MODULE,
			'updated',
			array(
				'object_type' => 'post',
				'object_id'   => $post_id,
				'description' => sprintf(
					'%s "%s" updated (%s)',
					self::type_label( $post_after->post_type ),
					self::title_or_placeholder( $post_after ),
					implode( ', ', array_keys( $changed ) )
				),
				'meta'        => $meta,
			)
		);
	}

	public static function on_before_delete( $post_id, $post = null ) {
		if ( ! $post instanceof WP_Post ) {
			$post = get_post( $post_id );
		}
		if ( ! $post instanceof WP_Post || self::is_excluded_type( $post->post_type ) ) {
			return;
		}

		agarwal_log_activity(
			self::MODULE,
			'deleted',
			array(
				'object_type' => 'post',
				'object_id'   => $post_id,
				'description' => sprintf(
					'%s "%s" permanently deleted',
					self::type_label( $post->post_type ),
					self::title_or_placeholder( $post )
				),
				'meta'        => array(
					'post_type' => $post->post_type,
					'post_id'   => $post_id,
					'title'     => $post->post_title,
				),
			)
		);
	}

	/* ------------------------------------------------------------------ */

	private static function skip_autosave() {
		return defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE;
	}

	private static function is_excluded_type( $post_type ) {
		return in_array( $post_type, self::EXCLUDED_TYPES, true );
	}

	private static function title_or_placeholder( WP_Post $post ) {
		return '' !== $post->post_title ? $post->post_title : '(no title)';
	}

	private static function type_label( $post_type ) {
		$labels = array(
			'page'          => 'Page',
			'post'          => 'Post',
			'nav_menu_item' => 'Menu item',
			'wp_block'      => 'Reusable block',
		);
		return $labels[ $post_type ] ?? ucfirst( str_replace( array( '-', '_' ), ' ', (string) $post_type ) );
	}

	private static function action_verb( $action ) {
		$verbs = array(
			'created'        => 'created',
			'published'      => 'published',
			'trashed'        => 'trashed',
			'restored'       => 'restored from trash',
			'status_changed' => 'changed status',
		);
		return $verbs[ $action ] ?? $action;
	}
}
