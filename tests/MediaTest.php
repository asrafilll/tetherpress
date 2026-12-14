<?php
/**
 * Media abilities: list, get, upload from URL, update, delete, with undo.
 *
 * @package TetherPress
 */

namespace TetherPress\Tests;

/**
 * @covers \TetherPress\Abilities\Media
 */
final class MediaTest extends TestCase {

	private const HOST = 'http://93.184.215.14';

	public function set_up(): void {
		parent::set_up();
		$this->login( 'administrator' );
		add_filter( 'pre_http_request', array( $this, 'fake_download' ), 10, 3 );
	}

	public function tear_down(): void {
		remove_filter( 'pre_http_request', array( $this, 'fake_download' ), 10 );
		parent::tear_down();
	}

	/**
	 * Serves a test image for our fake host, 404 for paths with "missing".
	 *
	 * @param mixed                $pre  Short-circuit value.
	 * @param array<string, mixed> $args Request args.
	 * @param string               $url  URL.
	 * @return mixed
	 */
	public function fake_download( $pre, $args, $url ) {
		if ( ! str_starts_with( $url, self::HOST ) ) {
			return $pre;
		}
		$ok = ! str_contains( $url, 'missing' );
		if ( $ok && ! empty( $args['filename'] ) ) {
			copy( DIR_TESTDATA . '/images/canola.jpg', $args['filename'] );
		}
		return array(
			'headers'  => array(),
			'body'     => '',
			'response' => array(
				'code'    => $ok ? 200 : 404,
				'message' => $ok ? 'OK' : 'Not Found',
			),
			'cookies'  => array(),
			'filename' => $args['filename'] ?? null,
		);
	}

	private function attachment(): int {
		return (int) self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
	}

	public function test_upload_sets_text_fields_and_undo_trashes_redo_restores(): void {
		$result = $this->run_ability(
			'tetherpress/upload-media',
			array(
				'url'     => self::HOST . '/photos/canola.jpg',
				'title'   => 'Canola field',
				'alt'     => 'Yellow canola flowers',
				'caption' => 'Spring',
			)
		);
		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
		$id = $result['id'];
		$this->assertSame( 'attachment', get_post_type( $id ) );
		$this->assertSame( 'Canola field', get_post( $id )->post_title );
		$this->assertSame( 'Spring', get_post( $id )->post_excerpt );
		$this->assertSame( 'Yellow canola flowers', get_post_meta( $id, '_wp_attachment_image_alt', true ) );
		$this->assertSame( 'image/jpeg', $result['mime_type'] );
		$this->assertNotEmpty( $result['change_id'] );

		$undo = $this->run_ability( 'tetherpress/undo', array( 'change_id' => $result['change_id'] ) );
		$this->assertIsArray( $undo, is_wp_error( $undo ) ? $undo->get_error_message() : '' );
		clean_post_cache( $id );
		$this->assertSame( 'trash', get_post( $id )->post_status );

		$redo = $this->run_ability( 'tetherpress/undo', array( 'change_id' => $undo['redo_id'] ) );
		$this->assertIsArray( $redo, is_wp_error( $redo ) ? $redo->get_error_message() : '' );
		clean_post_cache( $id );
		$this->assertSame( 'inherit', get_post( $id )->post_status );
	}

	public function test_upload_dry_run_and_bad_input(): void {
		$preview = $this->run_ability(
			'tetherpress/upload-media',
			array(
				'url'     => self::HOST . '/a.jpg',
				'dry_run' => true,
			)
		);
		$this->assertTrue( $preview['dry_run'] );
		$this->assertSame( 'a.jpg', $preview['will_upload']['filename'] );

		$private = $this->run_ability( 'tetherpress/upload-media', array( 'url' => 'http://127.0.0.1/a.jpg' ) );
		$this->assertWPError( $private );
		$this->assertSame( 'tetherpress_bad_url', $private->get_error_code() );

		$type = $this->run_ability( 'tetherpress/upload-media', array( 'url' => self::HOST . '/run.exe' ) );
		$this->assertWPError( $type );
		$this->assertSame( 'tetherpress_bad_file_type', $type->get_error_code() );

		$missing = $this->run_ability( 'tetherpress/upload-media', array( 'url' => self::HOST . '/missing.jpg' ) );
		$this->assertWPError( $missing );
		$this->assertSame( 'tetherpress_download_failed', $missing->get_error_code() );

		$schema = $this->run_ability( 'tetherpress/upload-media', array( 'title' => 'no url' ) );
		$this->assertWPError( $schema );
		$this->assertSame( 'ability_invalid_input', $schema->get_error_code() );
	}

	public function test_permission_denied_without_upload_files(): void {
		// Refused calls carry their reason as a WP_Error, which WP_Ability::execute() reports as incorrect usage.
		$this->setExpectedIncorrectUsage( 'WP_Ability::execute' );
		$id = $this->attachment();
		$this->login( 'contributor' );
		$this->assertWPError( $this->run_ability( 'tetherpress/upload-media', array( 'url' => self::HOST . '/a.jpg' ) ) );
		$this->assertWPError( $this->run_ability( 'tetherpress/list-media' ) );
		$this->assertWPError(
			$this->run_ability(
				'tetherpress/update-media',
				array(
					'id'  => $id,
					'alt' => 'x',
				)
			)
		);
		$this->assertWPError( $this->run_ability( 'tetherpress/delete-media', array( 'id' => $id ) ) );
	}

	public function test_list_and_get(): void {
		$id   = $this->attachment();
		$list = $this->run_ability( 'tetherpress/list-media', array( 'media_type' => 'image' ) );
		$this->assertIsArray( $list, is_wp_error( $list ) ? $list->get_error_message() : '' );
		$this->assertContains( $id, array_column( $list['items'], 'id' ) );

		$get = $this->run_ability( 'tetherpress/get-media', array( 'id' => $id ) );
		$this->assertIsArray( $get, is_wp_error( $get ) ? $get->get_error_message() : '' );
		$this->assertSame( $id, $get['id'] );
		$this->assertGreaterThan( 0, $get['width'] );

		$post = self::factory()->post->create();
		$this->assertWPError( $this->run_ability( 'tetherpress/get-media', array( 'id' => $post ) ), 'a post is not media' );
	}

	public function test_update_round_trip_and_conflict(): void {
		$id = $this->attachment();
		update_post_meta( $id, '_wp_attachment_image_alt', 'Old alt' );
		$title = get_post( $id )->post_title;

		$preview = $this->run_ability(
			'tetherpress/update-media',
			array(
				'id'      => $id,
				'alt'     => 'New alt',
				'title'   => 'New title',
				'dry_run' => true,
			)
		);
		$real    = $this->run_ability(
			'tetherpress/update-media',
			array(
				'id'    => $id,
				'alt'   => 'New alt',
				'title' => 'New title',
			)
		);
		$this->assertIsArray( $real, is_wp_error( $real ) ? $real->get_error_message() : '' );
		$this->assertSame( $preview['changed'], $real['changed'] );
		$this->assertSame( 'New alt', get_post_meta( $id, '_wp_attachment_image_alt', true ) );

		$undo = $this->run_ability( 'tetherpress/undo', array( 'change_id' => $real['change_id'] ) );
		$this->assertIsArray( $undo, is_wp_error( $undo ) ? $undo->get_error_message() : '' );
		clean_post_cache( $id );
		$this->assertSame( 'Old alt', get_post_meta( $id, '_wp_attachment_image_alt', true ) );
		$this->assertSame( $title, get_post( $id )->post_title );

		// Someone edits the alt text after an agent change: undo asks first.
		$again = $this->run_ability(
			'tetherpress/update-media',
			array(
				'id'  => $id,
				'alt' => 'Agent alt',
			)
		);
		update_post_meta( $id, '_wp_attachment_image_alt', 'Human alt' );
		$conflict = $this->run_ability( 'tetherpress/undo', array( 'change_id' => $again['change_id'] ) );
		$this->assertWPError( $conflict );
		$this->assertSame( 'tetherpress_conflict', $conflict->get_error_code() );
		$this->assertSame( 'Human alt', get_post_meta( $id, '_wp_attachment_image_alt', true ) );
	}

	public function test_delete_moves_to_trash_and_undo_restores(): void {
		$id     = $this->attachment();
		$result = $this->run_ability( 'tetherpress/delete-media', array( 'id' => $id ) );
		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
		$this->assertSame( 'trash', get_post( $id )->post_status );
		$this->assertFileExists( get_attached_file( $id ), 'file kept on disk' );

		$again = $this->run_ability( 'tetherpress/delete-media', array( 'id' => $id ) );
		$this->assertWPError( $again );

		$undo = $this->run_ability( 'tetherpress/undo', array( 'change_id' => $result['change_id'] ) );
		$this->assertIsArray( $undo, is_wp_error( $undo ) ? $undo->get_error_message() : '' );
		clean_post_cache( $id );
		$this->assertSame( 'inherit', get_post( $id )->post_status );
		$this->assertSame( array(), get_post_meta( $id, '_wp_trash_meta_status' ) );
	}
}
