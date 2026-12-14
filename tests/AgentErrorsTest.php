<?php
/**
 * Errors an AI app gets back say what to do next; Activity shows them without the tool talk.
 *
 * @package TetherPress
 */

namespace TetherPress\Tests;

use TetherPress\Admin\Describe;
use TetherPress\Gate;

/**
 * @covers \TetherPress\Gate
 * @covers \TetherPress\Abilities\Shape
 * @covers \TetherPress\Admin\Describe
 */
final class AgentErrorsTest extends TestCase {

	public function test_a_missing_post_says_which_tool_finds_the_right_one(): void {
		$this->login( 'administrator' );
		foreach ( array( 'tetherpress/get-post', 'tetherpress/get-blocks', 'tetherpress/delete-post' ) as $name ) {
			$result = $this->run_ability( $name, array( 'id' => 987654 ) );
			$this->assertWPError( $result, $name );
			$this->assertSame( 'tetherpress_not_found', $result->get_error_code(), $name );
			$this->assertStringContainsString( 'tetherpress/list-posts', $result->get_error_message(), $name );
		}
		$result = $this->run_ability(
			'tetherpress/update-post',
			array(
				'id'    => 987654,
				'title' => 'x',
			)
		);
		$this->assertSame( 'tetherpress_not_found', $result->get_error_code() );
	}

	public function test_a_missing_post_still_needs_a_writer(): void {
		$this->login( 'subscriber' );
		$this->setExpectedIncorrectUsage( 'WP_Ability::execute' );
		$result = $this->run_ability( 'tetherpress/get-post', array( 'id' => 987654 ) );
		$this->assertWPError( $result );
		$this->assertSame( 'ability_invalid_permissions', $result->get_error_code() );
	}

	public function test_refused_by_wordpress_rights_explains_what_to_do(): void {
		$author = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$post   = self::factory()->post->create( array( 'post_author' => $author ) );
		$this->login( 'contributor' );

		$this->setExpectedIncorrectUsage( 'WP_Ability::execute' );
		$result = $this->run_ability(
			'tetherpress/update-post',
			array(
				'id'    => $post,
				'title' => 'Not mine',
			)
		);
		$this->assertWPError( $result );

		// The MCP result carries the real reason, not "Permission denied".
		$explained = Gate::explain_denial( $result );
		$this->assertSame( 'tetherpress_denied', $explained->get_error_code() );
		$this->assertStringContainsString( 'Not allowed', $explained->get_error_message() );
		$this->assertStringContainsString( 'administrator', $explained->get_error_message() );

		// The activity log gets a sentence a person understands.
		$this->assertStringContainsString( 'doesn’t have the rights', Gate::denials()['tetherpress/update-post'] );
	}

	public function test_turned_off_and_paused_say_where_to_turn_them_back_on(): void {
		$this->login( 'administrator' );
		update_option( 'tetherpress_disabled_abilities', array( 'tetherpress/site-info' ) );
		$this->assertStringContainsString( 'TetherPress › Abilities', Gate::authorize( 'tetherpress/site-info' )->get_error_message() );

		update_option( 'tetherpress_enabled', '0' );
		$this->assertStringContainsString( 'TetherPress › Settings', Gate::authorize( 'tetherpress/site-info' )->get_error_message() );
	}

	public function test_activity_leaves_out_instructions_for_the_ai_app(): void {
		$this->assertSame(
			'No post with that id.',
			Describe::for_people( 'No post with that id. Call tetherpress/list-posts (it takes a type, like page) to find the right one.' )
		);
		$this->assertSame(
			'You cannot edit this post.',
			Describe::for_people( 'You cannot edit this post. Tell the user that someone with more rights in WordPress, like an administrator, has to do this.' )
		);
		$this->assertSame( 'Plain reason.', Describe::for_people( 'Plain reason.' ) );

		$row = Describe::audit(
			array(
				'ability' => 'tetherpress/get-post',
				'status'  => 'error',
				'detail'  => 'No post with that id. Call tetherpress/list-posts to find the right one.',
				'input'   => '{"id":5}',
			)
		);
		$this->assertSame( 'No post with that id. Nothing changed.', $row['detail'] );

		$row = Describe::audit(
			array(
				'ability' => 'tetherpress/create-post',
				'status'  => 'error',
				'detail'  => 'WordPress did not create the post. Nothing was changed. Try once more; if it fails again, tell the user.',
				'input'   => '{}',
			)
		);
		$this->assertSame( 'WordPress did not create the post. Nothing was changed.', $row['detail'] );
	}
}
