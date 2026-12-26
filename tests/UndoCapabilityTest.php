<?php
/**
 * Undo never lets a user do what they could not do directly: no publishing
 * without the publish right, no handing posts to other authors, no writing
 * fields or moving comments they could not write themselves.
 *
 * @package CordWP
 */

namespace CordWP\Tests;

use CordWP\Journal;
use CordWP\JournalTypes;

/**
 * @covers \CordWP\Journal
 * @covers \CordWP\JournalTypes
 * @covers \CordWP\CoreTypes
 */
final class UndoCapabilityTest extends TestCase {

	/** A role that may edit and trash its published posts, but not publish. */
	private const ROLE = 'cordwp_reviser';

	private int $me;
	private int $post;

	public function set_up(): void {
		parent::set_up();
		add_role( self::ROLE, 'Reviser', array_fill_keys( array( 'read', 'edit_posts', 'edit_published_posts', 'delete_posts', 'delete_published_posts' ), true ) );
		$this->me   = $this->login( self::ROLE );
		$this->post = self::factory()->post->create(
			array(
				'post_author' => $this->me,
				'post_status' => 'publish',
				'post_title'  => 'Live post',
			)
		);
	}

	public function tear_down(): void {
		remove_role( self::ROLE );
		parent::tear_down();
	}

	public function test_undo_refuses_to_republish_for_a_user_who_cannot_publish(): void {
		$this->assertFalse( current_user_can( 'publish_posts' ) );
		$this->assertTrue( current_user_can( 'edit_post', $this->post ) );

		$change = $this->run_ability(
			'cordwp/update-post',
			array(
				'id'     => $this->post,
				'status' => 'draft',
				'title'  => 'Taken offline',
			)
		);
		$this->assertIsArray( $change, is_wp_error( $change ) ? $change->get_error_message() : '' );
		$this->assertSame( 'draft', get_post_status( $this->post ) );

		$undo = Journal::undo( $change['change_id'] );
		$this->assertWPError( $undo );
		$this->assertSame( 'cordwp_forbidden', $undo->get_error_code() );
		$this->assertStringContainsString( 'publish', $undo->get_error_message() );
		$this->assertSame( 'draft', get_post_status( $this->post ), 'nothing was published' );

		$dry = Journal::undo( $change['change_id'], array( 'dry_run' => true ) );
		$this->assertWPError( $dry, 'the dry run refuses too' );

		// Everything except the status can still be undone.
		$partial = Journal::undo( $change['change_id'], array( 'only' => array( 'title' ) ) );
		$this->assertIsArray( $partial, is_wp_error( $partial ) ? $partial->get_error_message() : '' );
		$this->assertSame( 'Live post', get_post( $this->post )->post_title );
		$this->assertSame( 'draft', get_post_status( $this->post ) );
	}

	public function test_an_administrator_can_undo_the_whole_change(): void {
		$change = $this->run_ability(
			'cordwp/update-post',
			array(
				'id'     => $this->post,
				'status' => 'draft',
			)
		);
		$this->assertIsArray( $change, is_wp_error( $change ) ? $change->get_error_message() : '' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$full = Journal::undo( $change['change_id'] );
		$this->assertIsArray( $full, is_wp_error( $full ) ? $full->get_error_message() : '' );
		$this->assertSame( 'publish', get_post_status( $this->post ) );
	}

	public function test_undo_of_a_trash_refuses_to_republish(): void {
		$trashed = $this->run_ability( 'cordwp/delete-post', array( 'id' => $this->post ) );
		$this->assertIsArray( $trashed, is_wp_error( $trashed ) ? $trashed->get_error_message() : '' );
		$this->assertSame( 'trash', get_post_status( $this->post ) );

		$undo = Journal::undo( $trashed['change_id'] );
		$this->assertWPError( $undo );
		$this->assertSame( 'cordwp_forbidden', $undo->get_error_code() );
		$this->assertSame( 'trash', get_post_status( $this->post ) );
	}

	public function test_post_can_checks_status_and_author(): void {
		$draft = self::factory()->post->create(
			array(
				'post_author' => $this->me,
				'post_status' => 'draft',
			)
		);
		$state = JournalTypes::post_current( (string) $draft );

		$this->assertTrue( JournalTypes::post_can( (string) $draft, 'restore', $state ) );
		foreach ( array( 'publish', 'future', 'private' ) as $status ) {
			$this->assertWPError( JournalTypes::post_can( (string) $draft, 'restore', array( 'post_status' => $status ) + $state ), $status );
			// A partial undo that leaves the status alone is fine.
			$this->assertTrue( JournalTypes::post_can( (string) $draft, 'restore', array( 'post_status' => $status ) + $state, array( 'post_title' ) ), $status );
		}
		$other = self::factory()->user->create( array( 'role' => 'author' ) );
		$this->assertWPError( JournalTypes::post_can( (string) $draft, 'restore', array( 'post_author' => (string) $other ) + $state ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertTrue( JournalTypes::post_can( (string) $draft, 'restore', array( 'post_status' => 'publish' ) + $state ) );
		$this->assertTrue( JournalTypes::post_can( (string) $draft, 'restore', array( 'post_author' => (string) $other ) + $state ) );
	}

	public function test_meta_undo_honours_the_field_rule(): void {
		register_post_meta(
			'post',
			'cordwp_locked_field',
			array(
				'single'        => true,
				'type'          => 'string',
				'auth_callback' => '__return_false',
			)
		);
		$can = Journal::adapter( 'meta:post' )['can'];
		$this->assertWPError( $can( $this->post . ':cordwp_locked_field' ) );
		$this->assertTrue( $can( $this->post . ':some_open_field' ) );
		unregister_post_meta( 'post', 'cordwp_locked_field' );
	}

	public function test_comment_undo_never_moves_a_comment_to_a_post_the_user_cannot_edit(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );
		$mine    = self::factory()->post->create(
			array(
				'post_author' => get_current_user_id(),
				'post_status' => 'publish',
			)
		);
		$foreign = self::factory()->post->create(
			array(
				'post_author' => self::factory()->user->create( array( 'role' => 'editor' ) ),
				'post_status' => 'publish',
			)
		);
		$comment = self::factory()->comment->create( array( 'comment_post_ID' => $mine ) );
		$can     = Journal::adapter( 'comment' )['can'];
		$state   = \CordWP\CoreTypes::comment_current( (string) $comment );
		$this->assertTrue( $can( (string) $comment, 'restore', $state ) );
		$this->assertWPError( $can( (string) $comment, 'restore', array( 'comment_post_ID' => (string) $foreign ) + $state ) );
	}

	public function test_option_undo_needs_manage_options(): void {
		$can = Journal::adapter( 'option' )['can'];
		$this->assertWPError( $can( 'blogname', 'restore', 'Old name' ) );
	}
}
