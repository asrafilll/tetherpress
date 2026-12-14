<?php
/**
 * Comment abilities: list, moderate, reply, edit, with undo.
 *
 * @package TetherPress
 */

namespace TetherPress\Tests;

/**
 * @covers \TetherPress\Abilities\Comments
 * @covers \TetherPress\CoreTypes
 */
final class CommentsTest extends TestCase {

	private int $post;

	public function set_up(): void {
		parent::set_up();
		$this->login( 'administrator' );
		$this->post = self::factory()->post->create( array( 'post_status' => 'publish' ) );
	}

	private function comment( string $approved = '0', string $content = 'Nice post' ): int {
		return (int) self::factory()->comment->create(
			array(
				'comment_post_ID'      => $this->post,
				'comment_approved'     => $approved,
				'comment_content'      => $content,
				'comment_author'       => 'Visitor',
				'comment_author_email' => 'visitor@example.test',
			)
		);
	}

	public function test_list_filters_by_status(): void {
		$pending  = $this->comment( '0' );
		$approved = $this->comment( '1' );
		$list     = $this->run_ability( 'tetherpress/list-comments', array( 'status' => 'pending' ) );
		$this->assertIsArray( $list, is_wp_error( $list ) ? $list->get_error_message() : '' );
		$ids = array_column( $list['items'], 'id' );
		$this->assertContains( $pending, $ids );
		$this->assertNotContains( $approved, $ids );
		$this->assertSame( 'pending', $list['items'][0]['status'] );

		$bad = $this->run_ability( 'tetherpress/list-comments', array( 'status' => 'deleted' ) );
		$this->assertWPError( $bad );
	}

	public function test_permission_denied_without_moderate_comments(): void {
		// Refused calls carry their reason as a WP_Error, which WP_Ability::execute() reports as incorrect usage.
		$this->setExpectedIncorrectUsage( 'WP_Ability::execute' );
		$id = $this->comment();
		$this->login( 'author' );
		$this->assertWPError( $this->run_ability( 'tetherpress/list-comments' ) );
		$this->assertWPError(
			$this->run_ability(
				'tetherpress/moderate-comments',
				array(
					'ids'    => array( $id ),
					'action' => 'approve',
				)
			)
		);
		$this->assertWPError(
			$this->run_ability(
				'tetherpress/update-comment',
				array(
					'id'      => $id,
					'content' => 'x',
				)
			)
		);
	}

	public function test_moderate_round_trip_for_each_action(): void {
		foreach ( array( 'approve', 'spam', 'trash' ) as $action ) {
			$id     = $this->comment( '0' );
			$result = $this->run_ability(
				'tetherpress/moderate-comments',
				array(
					'ids'    => array( $id ),
					'action' => $action,
				)
			);
			$this->assertIsArray( $result, $action . ': ' . ( is_wp_error( $result ) ? $result->get_error_message() : '' ) );
			$expected = array(
				'approve' => '1',
				'spam'    => 'spam',
				'trash'   => 'trash',
			)[ $action ];
			$this->assertSame( $expected, get_comment( $id )->comment_approved, $action );

			$undo = $this->run_ability( 'tetherpress/undo', array( 'change_id' => $result['change_id'] ) );
			$this->assertIsArray( $undo, $action . ' undo: ' . ( is_wp_error( $undo ) ? $undo->get_error_message() : '' ) );
			clean_comment_cache( $id );
			$this->assertSame( '0', get_comment( $id )->comment_approved, $action . ' undone' );
			$this->assertSame( array(), get_comment_meta( $id, '_wp_trash_meta_status' ), $action . ' trash meta removed' );
		}

		$unapprove = $this->run_ability(
			'tetherpress/moderate-comments',
			array(
				'ids'    => array( $this->comment( '1' ) ),
				'action' => 'unapprove',
			)
		);
		$this->assertSame( 'pending', $unapprove['comments'][0]['status'] );

		$bad = $this->run_ability(
			'tetherpress/moderate-comments',
			array(
				'ids'    => array( $this->comment() ),
				'action' => 'delete',
			)
		);
		$this->assertWPError( $bad );
		$this->assertSame( 'ability_invalid_input', $bad->get_error_code() );
	}

	public function test_reply_and_undo_trashes_it(): void {
		$parent = $this->comment( '1' );
		$reply  = $this->run_ability(
			'tetherpress/reply-to-comment',
			array(
				'id'      => $parent,
				'content' => 'Thank you!',
			)
		);
		$this->assertIsArray( $reply, is_wp_error( $reply ) ? $reply->get_error_message() : '' );
		$this->assertSame( $parent, $reply['parent'] );
		$this->assertSame( 'approved', $reply['status'] );

		$undo = $this->run_ability( 'tetherpress/undo', array( 'change_id' => $reply['change_id'] ) );
		$this->assertIsArray( $undo, is_wp_error( $undo ) ? $undo->get_error_message() : '' );
		clean_comment_cache( $reply['id'] );
		$this->assertSame( 'trash', get_comment( $reply['id'] )->comment_approved );

		$empty = $this->run_ability(
			'tetherpress/reply-to-comment',
			array(
				'id'      => $parent,
				'content' => '   ',
			)
		);
		$this->assertWPError( $empty );
	}

	public function test_edit_round_trip_and_conflict(): void {
		$id     = $this->comment( '1', 'Original text' );
		$result = $this->run_ability(
			'tetherpress/update-comment',
			array(
				'id'      => $id,
				'content' => 'Edited text',
			)
		);
		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
		$this->assertSame( 'Edited text', get_comment( $id )->comment_content );

		$undo = $this->run_ability( 'tetherpress/undo', array( 'change_id' => $result['change_id'] ) );
		$this->assertIsArray( $undo, is_wp_error( $undo ) ? $undo->get_error_message() : '' );
		clean_comment_cache( $id );
		$this->assertSame( 'Original text', get_comment( $id )->comment_content );

		$again = $this->run_ability(
			'tetherpress/update-comment',
			array(
				'id'      => $id,
				'content' => 'Agent text',
			)
		);
		wp_update_comment(
			array(
				'comment_ID'      => $id,
				'comment_content' => 'Human text',
			)
		);
		$conflict = $this->run_ability( 'tetherpress/undo', array( 'change_id' => $again['change_id'] ) );
		$this->assertWPError( $conflict );
		$this->assertSame( 'tetherpress_conflict', $conflict->get_error_code() );

		$blank = $this->run_ability(
			'tetherpress/update-comment',
			array(
				'id'      => $id,
				'content' => '',
			)
		);
		$this->assertWPError( $blank );
	}
}
