<?php
/**
 * User abilities: read only, private fields only for people who can list users.
 *
 * @package TetherPress
 */

namespace TetherPress\Tests;

/**
 * @covers \TetherPress\Abilities\Users
 */
final class UsersTest extends TestCase {

	public function test_admin_sees_emails_and_roles_but_never_secrets(): void {
		$this->login( 'administrator' );
		$author = self::factory()->user->create(
			array(
				'role'       => 'author',
				'user_email' => 'writer@example.test',
			)
		);
		$list   = $this->run_ability( 'tetherpress/list-users', array( 'per_page' => 50 ) );
		$this->assertIsArray( $list, is_wp_error( $list ) ? $list->get_error_message() : '' );
		$found = wp_list_filter( $list['items'], array( 'id' => $author ) );
		$this->assertCount( 1, $found );
		$item = reset( $found );
		$this->assertSame( 'writer@example.test', $item['email'] );
		$this->assertSame( array( 'author' ), $item['roles'] );

		$json = (string) wp_json_encode( $list );
		$this->assertStringNotContainsString( 'user_pass', $json );
		$this->assertStringNotContainsString( '$P$', $json );
		$this->assertStringNotContainsString( '$wp$', $json );
		$this->assertStringNotContainsString( 'activation', $json );

		$get = $this->run_ability( 'tetherpress/get-user', array( 'id' => $author ) );
		$this->assertSame( 'writer@example.test', $get['email'] );
	}

	public function test_authors_see_only_published_authors_without_private_fields(): void {
		$writer = self::factory()->user->create( array( 'role' => 'author' ) );
		$silent = self::factory()->user->create( array( 'role' => 'editor' ) );
		self::factory()->post->create(
			array(
				'post_author' => $writer,
				'post_status' => 'publish',
			)
		);
		$me = $this->login( 'author' );

		$list = $this->run_ability( 'tetherpress/list-users' );
		$this->assertIsArray( $list, is_wp_error( $list ) ? $list->get_error_message() : '' );
		$ids = array_column( $list['items'], 'id' );
		$this->assertContains( $writer, $ids );
		$this->assertNotContains( $silent, $ids );
		foreach ( $list['items'] as $item ) {
			$this->assertArrayNotHasKey( 'email', $item );
			$this->assertArrayNotHasKey( 'username', $item );
		}

		$hidden = $this->run_ability( 'tetherpress/get-user', array( 'id' => $silent ) );
		$this->assertWPError( $hidden );

		$self = $this->run_ability( 'tetherpress/get-user' );
		$this->assertSame( $me, $self['id'] );
		$this->assertTrue( $self['is_me'] );
		$this->assertArrayHasKey( 'email', $self, 'you may see your own email' );
	}

	public function test_permission_and_bad_input(): void {
		// Refused calls carry their reason as a WP_Error, which WP_Ability::execute() reports as incorrect usage.
		$this->setExpectedIncorrectUsage( 'WP_Ability::execute' );
		$this->login( 'subscriber' );
		$this->assertWPError( $this->run_ability( 'tetherpress/list-users' ) );

		$this->login( 'editor' );
		$bad = $this->run_ability( 'tetherpress/get-user', array( 'id' => 0 ) );
		$this->assertWPError( $bad );
		$this->assertSame( 'ability_invalid_input', $bad->get_error_code() );
		$missing = $this->run_ability( 'tetherpress/get-user', array( 'id' => 999999 ) );
		$this->assertWPError( $missing );
	}
}
