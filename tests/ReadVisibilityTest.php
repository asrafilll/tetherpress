<?php
/**
 * Read abilities never show other people's unpublished work to roles that may
 * not read it: list-posts, get-post, get-blocks, list-media, get-media,
 * list-comments and list-changes.
 *
 * @package CordWP
 */

namespace CordWP\Tests;

/**
 * @covers \CordWP\Abilities\Visibility
 * @covers \CordWP\Abilities\Posts
 * @covers \CordWP\Abilities\Media
 * @covers \CordWP\Abilities\Comments
 * @covers \CordWP\Abilities\Changes
 * @covers \CordWP\Journal
 */
final class ReadVisibilityTest extends TestCase {

	private int $other;

	/** @var array<string, int> */
	private array $posts = array();

	public function set_up(): void {
		parent::set_up();
		$this->other = self::factory()->user->create( array( 'role' => 'editor' ) );
		foreach ( array( 'publish', 'draft', 'pending', 'private', 'future' ) as $status ) {
			$this->posts[ $status ] = self::factory()->post->create(
				array(
					'post_author' => $this->other,
					'post_status' => $status,
					'post_title'  => "Secret {$status} of someone else",
					'post_date'   => 'future' === $status ? gmdate( 'Y-m-d H:i:s', time() + WEEK_IN_SECONDS ) : gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS ),
				)
			);
		}
	}

	/** @return string[] */
	private function listed_titles( array $input = array() ): array {
		$list = $this->run_ability( 'cordwp/list-posts', $input );
		$this->assertIsArray( $list, is_wp_error( $list ) ? $list->get_error_message() : '' );
		return array_column( $list['items'], 'title' );
	}

	/**
	 * @return array<string, array{0: string, 1: string[]}>
	 */
	public function roles(): array {
		return array(
			'contributor' => array( 'contributor', array( 'publish' ) ),
			'author'      => array( 'author', array( 'publish' ) ),
			'editor'      => array( 'editor', array( 'publish', 'draft', 'pending', 'private', 'future' ) ),
		);
	}

	/**
	 * @dataProvider roles
	 * @param string   $role    Role.
	 * @param string[] $visible Statuses of the other person's posts this role may see.
	 */
	public function test_list_posts_hides_other_peoples_unpublished_posts( string $role, array $visible ): void {
		$me  = $this->login( $role );
		$own = self::factory()->post->create(
			array(
				'post_author' => $me,
				'post_status' => 'draft',
				'post_title'  => 'My own draft',
			)
		);

		$titles = $this->listed_titles();
		$this->assertContains( 'My own draft', $titles );
		foreach ( $this->posts as $status => $id ) {
			$title = "Secret {$status} of someone else";
			if ( in_array( $status, $visible, true ) ) {
				$this->assertContains( $title, $titles, "{$role} sees {$status}" );
			} else {
				$this->assertNotContains( $title, $titles, "{$role} must not see {$status}" );
			}
		}

		// Asking for one status, or searching, does not get around it.
		foreach ( array( 'draft', 'pending', 'private', 'future' ) as $status ) {
			$only = $this->listed_titles( array( 'status' => $status ) );
			$this->assertSame( in_array( $status, $visible, true ), in_array( "Secret {$status} of someone else", $only, true ), "{$role} status={$status}" );
		}
		$search = $this->listed_titles( array( 'search' => 'Secret' ) );
		$this->assertSame( count( $visible ), count( $search ), "{$role} search" );
		unset( $own );
	}

	public function test_list_total_counts_only_visible_posts(): void {
		$this->login( 'contributor' );
		$list = $this->run_ability( 'cordwp/list-posts', array( 'search' => 'Secret' ) );
		$this->assertSame( 1, $list['total'] );
	}

	public function test_get_post_and_blocks_refuse_other_peoples_drafts(): void {
		// Refused calls carry their reason as a WP_Error, which WP_Ability::execute() reports as incorrect usage.
		$this->setExpectedIncorrectUsage( 'WP_Ability::execute' );
		$this->login( 'contributor' );
		foreach ( array( 'draft', 'pending', 'private', 'future' ) as $status ) {
			$this->assertWPError( $this->run_ability( 'cordwp/get-post', array( 'id' => $this->posts[ $status ] ) ), $status );
			$this->assertWPError( $this->run_ability( 'cordwp/get-blocks', array( 'id' => $this->posts[ $status ] ) ), $status );
		}
	}

	public function test_media_attached_to_other_peoples_drafts_is_hidden(): void {
		$file    = DIR_TESTDATA . '/images/canola.jpg';
		$hidden  = self::factory()->attachment->create_upload_object( $file, $this->posts['draft'] );
		$visible = self::factory()->attachment->create_upload_object( $file, $this->posts['publish'] );
		$loose   = self::factory()->attachment->create_upload_object( $file, 0 );

		$this->login( 'author' );
		$list = $this->run_ability( 'cordwp/list-media', array( 'per_page' => 50 ) );
		$this->assertIsArray( $list, is_wp_error( $list ) ? $list->get_error_message() : '' );
		$ids = array_column( $list['items'], 'id' );
		$this->assertNotContains( $hidden, $ids );
		$this->assertContains( $visible, $ids );
		$this->assertContains( $loose, $ids );
	}

	public function test_comments_on_posts_the_user_cannot_edit_are_hidden(): void {
		add_role( 'cordwp_moderator', 'Moderator', array_fill_keys( array( 'read', 'edit_posts', 'moderate_comments' ), true ) );
		$me     = $this->login( 'cordwp_moderator' );
		$mine   = self::factory()->post->create(
			array(
				'post_author' => $me,
				'post_status' => 'draft',
			)
		);
		$hidden = self::factory()->comment->create(
			array(
				'comment_post_ID'  => $this->posts['draft'],
				'comment_content'  => 'On a secret draft',
				'comment_approved' => 1,
			)
		);
		$shown  = self::factory()->comment->create(
			array(
				'comment_post_ID'  => $mine,
				'comment_content'  => 'On my draft',
				'comment_approved' => 1,
			)
		);
		$list   = $this->run_ability( 'cordwp/list-comments', array( 'per_page' => 50 ) );
		$this->assertIsArray( $list, is_wp_error( $list ) ? $list->get_error_message() : '' );
		$ids = array_column( $list['items'], 'id' );
		$this->assertNotContains( $hidden, $ids );
		$this->assertContains( $shown, $ids );
		remove_role( 'cordwp_moderator' );
	}

	public function test_list_changes_hides_sets_for_posts_the_user_can_no_longer_edit(): void {
		$me      = $this->login( 'contributor' );
		$created = $this->run_ability(
			'cordwp/create-post',
			array(
				'title'   => 'Will be handed over',
				'content' => 'x',
			)
		);
		$this->assertIsArray( $created, is_wp_error( $created ) ? $created->get_error_message() : '' );
		$ids = array_column( $this->run_ability( 'cordwp/list-changes' )['changes'], 'change_id' );
		$this->assertContains( $created['change_id'], $ids );

		// The post now belongs to someone else: the contributor can no longer edit it.
		wp_update_post(
			array(
				'ID'          => $created['id'],
				'post_author' => $this->other,
			)
		);
		$ids = array_column( $this->run_ability( 'cordwp/list-changes' )['changes'], 'change_id' );
		$this->assertNotContains( $created['change_id'], $ids );
		$this->assertSame( $me, get_current_user_id() );
	}
}
