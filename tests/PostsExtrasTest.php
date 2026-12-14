<?php
/**
 * delete-post, featured images and registered meta on posts, pages and custom types.
 *
 * @package TetherPress
 */

namespace TetherPress\Tests;

use TetherPress\Abilities\Registry;

/**
 * @covers \TetherPress\Abilities\Posts
 * @covers \TetherPress\Abilities\Registry
 */
final class PostsExtrasTest extends TestCase {

	public function set_up(): void {
		parent::set_up();
		$this->login( 'administrator' );
		register_post_meta(
			'post',
			'tp_mood',
			array(
				'type'         => 'string',
				'single'       => true,
				'show_in_rest' => true,
			)
		);
		register_post_meta(
			'post',
			'tp_rating',
			array(
				'type'         => 'integer',
				'single'       => true,
				'show_in_rest' => true,
			)
		);
		register_post_type(
			'tp_recipe',
			array(
				'public'   => true,
				'show_ui'  => true,
				'supports' => array( 'title', 'editor', 'thumbnail' ),
			)
		);
	}

	public function tear_down(): void {
		unregister_post_meta( 'post', 'tp_mood' );
		unregister_post_meta( 'post', 'tp_rating' );
		unregister_post_type( 'tp_recipe' );
		parent::tear_down();
	}

	public function test_delete_trashes_and_undo_brings_back_post_and_comments(): void {
		$id      = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$comment = self::factory()->comment->create(
			array(
				'comment_post_ID'  => $id,
				'comment_approved' => '1',
			)
		);

		$result = $this->run_ability( 'tetherpress/delete-post', array( 'id' => $id ) );
		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
		$this->assertSame( 'trash', get_post_status( $id ) );
		$this->assertSame( 1, $result['comments'] );
		clean_comment_cache( $comment );
		$this->assertSame( 'post-trashed', get_comment( $comment )->comment_approved );

		$twice = $this->run_ability( 'tetherpress/delete-post', array( 'id' => $id ) );
		$this->assertWPError( $twice );

		$undo = $this->run_ability( 'tetherpress/undo', array( 'change_id' => $result['change_id'] ) );
		$this->assertIsArray( $undo, is_wp_error( $undo ) ? $undo->get_error_message() : '' );
		clean_post_cache( $id );
		clean_comment_cache( $comment );
		$this->assertSame( 'publish', get_post_status( $id ) );
		$this->assertSame( '1', get_comment( $comment )->comment_approved );
		$this->assertSame( array(), get_post_meta( $id, '_wp_trash_meta_status' ) );
	}

	public function test_delete_conflict_permission_and_bad_input(): void {
		// Refused calls carry their reason as a WP_Error, which WP_Ability::execute() reports as incorrect usage.
		$this->setExpectedIncorrectUsage( 'WP_Ability::execute' );
		$id     = self::factory()->post->create( array( 'post_status' => 'draft' ) );
		$result = $this->run_ability( 'tetherpress/delete-post', array( 'id' => $id ) );
		wp_untrash_post( $id );
		$conflict = $this->run_ability( 'tetherpress/undo', array( 'change_id' => $result['change_id'] ) );
		$this->assertWPError( $conflict );
		$this->assertSame( 'tetherpress_conflict', $conflict->get_error_code() );

		$attachment = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		$media      = $this->run_ability( 'tetherpress/delete-post', array( 'id' => $attachment ) );
		$this->assertWPError( $media, 'media goes through delete-media' );

		$schema = $this->run_ability( 'tetherpress/delete-post', array() );
		$this->assertSame( 'ability_invalid_input', $schema->get_error_code() );

		$admin_post = self::factory()->post->create( array( 'post_author' => get_current_user_id() ) );
		$this->login( 'author' );
		$this->assertWPError( $this->run_ability( 'tetherpress/delete-post', array( 'id' => $admin_post ) ) );
	}

	public function test_featured_image_and_meta_round_trip(): void {
		$image = (int) self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		$id    = self::factory()->post->create();
		update_post_meta( $id, 'tp_mood', 'calm' );

		$result = $this->run_ability(
			'tetherpress/update-post',
			array(
				'id'             => $id,
				'featured_image' => $image,
				'meta'           => array(
					'tp_mood'   => 'happy',
					'tp_rating' => 5,
				),
			)
		);
		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
		$this->assertSame( $image, (int) get_post_thumbnail_id( $id ) );
		$this->assertSame( 'happy', get_post_meta( $id, 'tp_mood', true ) );
		$this->assertSame( 5, $result['meta']['tp_rating'] + 0 );
		$this->assertArrayHasKey( 'featured_image', $result['changed'] );

		$undo = $this->run_ability( 'tetherpress/undo', array( 'change_id' => $result['change_id'] ) );
		$this->assertIsArray( $undo, is_wp_error( $undo ) ? $undo->get_error_message() : '' );
		$this->assertSame( 0, (int) get_post_thumbnail_id( $id ) );
		$this->assertSame( array( 'calm' ), $this->raw_meta( $id, 'tp_mood' ) );
		$this->assertSame( array(), $this->raw_meta( $id, 'tp_rating' ) );

		$cleared = $this->run_ability(
			'tetherpress/update-post',
			array(
				'id'   => $id,
				'meta' => array( 'tp_mood' => null ),
			)
		);
		$this->assertIsArray( $cleared, is_wp_error( $cleared ) ? $cleared->get_error_message() : '' );
		$this->assertSame( array(), $this->raw_meta( $id, 'tp_mood' ) );
	}

	public function test_create_on_custom_type_with_extras_and_bad_input(): void {
		$image  = (int) self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		$result = $this->run_ability(
			'tetherpress/create-post',
			array(
				'post_type'      => 'tp_recipe',
				'title'          => 'Soup',
				'featured_image' => $image,
			)
		);
		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
		$this->assertSame( 'tp_recipe', get_post_type( $result['id'] ) );
		$this->assertSame( $image, $result['featured_image'] );

		$id      = self::factory()->post->create();
		$unknown = $this->run_ability(
			'tetherpress/update-post',
			array(
				'id'   => $id,
				'meta' => array( '_secret_internal' => 'x' ),
			)
		);
		$this->assertWPError( $unknown );
		$this->assertSame( 'tetherpress_bad_meta', $unknown->get_error_code() );

		$wrong_type = $this->run_ability(
			'tetherpress/update-post',
			array(
				'id'   => $id,
				'meta' => array( 'tp_rating' => 'five' ),
			)
		);
		$this->assertWPError( $wrong_type );

		$not_image = $this->run_ability(
			'tetherpress/update-post',
			array(
				'id'             => $id,
				'featured_image' => $id,
			)
		);
		$this->assertWPError( $not_image );
		$this->assertSame( 'tetherpress_bad_image', $not_image->get_error_code() );
	}

	public function test_core_tools_are_registered_and_small(): void {
		$this->assertLessThanOrEqual( 12, count( Registry::CORE ) );
		foreach ( Registry::CORE as $name ) {
			$this->assertNotNull( wp_get_ability( $name ), $name );
		}
		$this->assertContains( 'tetherpress/update-block', Registry::CORE );
	}
}
