<?php

use PHPUnit\Framework\TestCase;

/**
 * Content event listener (audit-log-expansion): real transitions land a row
 * with module 'content'; revisions and auto-drafts never do.
 *
 * The DOING_AUTOSAVE guard itself is a one-line early return mirroring the
 * already-tested is_excluded_type() pattern (defining that constant here
 * would leak into every other test file sharing this PHP process, since it
 * cannot be undefined) — verified by code review rather than simulated.
 */
final class AuditContentEventsTest extends TestCase {

	private array $post_ids = array();

	protected function setUp(): void {
		parent::setUp();
		Agarwal_Audit_Content_Events::init();
	}

	protected function tearDown(): void {
		global $wpdb;

		remove_action( 'transition_post_status', array( 'Agarwal_Audit_Content_Events', 'on_transition' ), 10 );
		remove_action( 'post_updated', array( 'Agarwal_Audit_Content_Events', 'on_post_updated' ), 10 );
		remove_action( 'before_delete_post', array( 'Agarwal_Audit_Content_Events', 'on_before_delete' ), 10 );

		foreach ( $this->post_ids as $id ) {
			wp_delete_post( $id, true );
		}
		$this->post_ids = array();

		$wpdb->query( "DELETE FROM {$wpdb->prefix}agarwal_audit_log WHERE module = 'content'" );
		parent::tearDown();
	}

	private function rows_for( int $post_id ): array {
		global $wpdb;
		return $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$wpdb->prefix}agarwal_audit_log WHERE module = 'content' AND object_id = %d ORDER BY id ASC",
				$post_id
			),
			ARRAY_A
		);
	}

	public function test_creating_and_publishing_a_post_logs_published() {
		$id = wp_insert_post(
			array(
				'post_title'   => 'Audit Content Test Post',
				'post_content' => 'Hello world',
				'post_status'  => 'publish',
				'post_type'    => 'post',
			)
		);
		$this->post_ids[] = $id;

		$rows = $this->rows_for( $id );
		$this->assertCount( 1, $rows );
		$this->assertSame( 'published', $rows[0]['action'] );

		$meta = json_decode( $rows[0]['meta_json'], true );
		$this->assertSame( 'post', $meta['post_type'] );
		$this->assertSame( 'publish', $meta['new_status'] );
	}

	public function test_creating_a_draft_logs_created_not_published() {
		$id = wp_insert_post(
			array(
				'post_title'  => 'Audit Content Draft',
				'post_status' => 'draft',
				'post_type'   => 'page',
			)
		);
		$this->post_ids[] = $id;

		$rows = $this->rows_for( $id );
		$this->assertCount( 1, $rows );
		$this->assertSame( 'created', $rows[0]['action'] );
	}

	public function test_content_only_edit_with_no_status_change_logs_updated_without_storing_content() {
		$id = wp_insert_post(
			array(
				'post_title'   => 'Original Title',
				'post_content' => 'Original content',
				'post_status'  => 'publish',
				'post_type'    => 'post',
			)
		);
		$this->post_ids[] = $id;

		wp_update_post(
			array(
				'ID'           => $id,
				'post_content' => 'Changed content',
			)
		);

		$rows = $this->rows_for( $id );
		$this->assertCount( 2, $rows ); // [0] published on create, [1] updated.
		$this->assertSame( 'updated', $rows[1]['action'] );

		$meta = json_decode( $rows[1]['meta_json'], true );
		$this->assertContains( 'content', $meta['fields_changed'] );
		$this->assertArrayNotHasKey( 'old_content', $meta, 'the content itself must never be stored' );
		$this->assertArrayNotHasKey( 'new_content', $meta, 'the content itself must never be stored' );
	}

	public function test_title_and_slug_change_are_captured_old_to_new() {
		$id = wp_insert_post(
			array(
				'post_title'  => 'Before Title',
				'post_name'   => 'before-title',
				'post_status' => 'publish',
				'post_type'   => 'post',
			)
		);
		$this->post_ids[] = $id;

		wp_update_post(
			array(
				'ID'         => $id,
				'post_title' => 'After Title',
				'post_name'  => 'after-title',
			)
		);

		$rows = $this->rows_for( $id );
		$last = end( $rows );
		$this->assertSame( 'updated', $last['action'] );

		$meta = json_decode( $last['meta_json'], true );
		$this->assertSame( 'Before Title', $meta['old_title'] );
		$this->assertSame( 'After Title', $meta['new_title'] );
		$this->assertSame( 'before-title', $meta['old_slug'] );
		$this->assertSame( 'after-title', $meta['new_slug'] );
	}

	public function test_trash_and_restore_are_logged_as_distinct_actions() {
		$id = wp_insert_post(
			array(
				'post_title'  => 'Trash Me',
				'post_status' => 'publish',
				'post_type'   => 'post',
			)
		);
		$this->post_ids[] = $id;

		wp_trash_post( $id );
		wp_untrash_post( $id );

		$rows    = $this->rows_for( $id );
		$actions = array_column( $rows, 'action' );

		$this->assertSame( array( 'published', 'trashed', 'restored' ), $actions );
	}

	public function test_permanent_delete_is_logged() {
		$id = wp_insert_post(
			array(
				'post_title'  => 'Delete Me',
				'post_status' => 'draft',
				'post_type'   => 'post',
			)
		);

		wp_delete_post( $id, true );

		$rows    = $this->rows_for( $id );
		$actions = array_column( $rows, 'action' );

		$this->assertSame( array( 'created', 'deleted' ), $actions );
	}

	public function test_revisions_are_never_logged() {
		$id = wp_insert_post(
			array(
				'post_title'   => 'Revision Source',
				'post_content' => 'v1',
				'post_status'  => 'publish',
				'post_type'    => 'post',
			)
		);
		$this->post_ids[] = $id;

		global $wpdb;
		$before = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}agarwal_audit_log WHERE module = 'content'" );

		wp_save_post_revision( $id );

		$after = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}agarwal_audit_log WHERE module = 'content'" );

		$this->assertSame( $before, $after, 'saving a revision must not write an audit row' );
	}

	public function test_a_meta_only_save_with_no_tracked_field_change_logs_nothing_extra() {
		$id = wp_insert_post(
			array(
				'post_title'  => 'Meta Only',
				'post_status' => 'publish',
				'post_type'   => 'post',
			)
		);
		$this->post_ids[] = $id;

		// wp_update_post() re-saving with identical title/content/slug/status —
		// no tracked field actually changed.
		wp_update_post(
			array(
				'ID'         => $id,
				'post_title' => 'Meta Only',
			)
		);

		$rows = $this->rows_for( $id );
		$this->assertCount( 1, $rows, 'no-op resave of unchanged fields should not add a second row' );
	}
}
