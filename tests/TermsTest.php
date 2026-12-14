<?php
/**
 * Term abilities: list, create, update, delete, assign, with undo.
 *
 * @package TetherPress
 */

namespace TetherPress\Tests;

/**
 * @covers \TetherPress\Abilities\Terms
 * @covers \TetherPress\CoreTypes
 */
final class TermsTest extends TestCase {

	public function set_up(): void {
		parent::set_up();
		$this->login( 'administrator' );
	}

	public function test_list_and_bad_taxonomy(): void {
		self::factory()->category->create( array( 'name' => 'Recipes' ) );
		$list = $this->run_ability( 'tetherpress/list-terms', array( 'search' => 'Reci' ) );
		$this->assertIsArray( $list, is_wp_error( $list ) ? $list->get_error_message() : '' );
		$this->assertSame( array( 'Recipes' ), array_column( $list['items'], 'name' ) );
		$this->assertContains( 'post_tag', $list['taxonomies'] );

		$bad = $this->run_ability( 'tetherpress/list-terms', array( 'taxonomy' => 'nav_menu' ) );
		$this->assertWPError( $bad );
		$this->assertSame( 'tetherpress_bad_taxonomy', $bad->get_error_code() );
	}

	public function test_create_and_undo_deletes(): void {
		$result = $this->run_ability(
			'tetherpress/create-term',
			array(
				'name'        => 'Travel',
				'description' => 'Trips',
			)
		);
		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
		$this->assertSame( 'category', $result['taxonomy'] );
		$this->assertInstanceOf( \WP_Term::class, get_term( $result['id'] ) );

		$dupe = $this->run_ability( 'tetherpress/create-term', array( 'name' => 'Travel' ) );
		$this->assertWPError( $dupe );
		$this->assertSame( 'tetherpress_term_exists', $dupe->get_error_code() );

		$undo = $this->run_ability( 'tetherpress/undo', array( 'change_id' => $result['change_id'] ) );
		$this->assertIsArray( $undo, is_wp_error( $undo ) ? $undo->get_error_message() : '' );
		$this->assertNull( get_term( $result['id'], 'category' ) );

		$empty = $this->run_ability( 'tetherpress/create-term', array( 'name' => '   ' ) );
		$this->assertWPError( $empty );
	}

	public function test_permissions(): void {
		// Refused calls carry their reason as a WP_Error, which WP_Ability::execute() reports as incorrect usage.
		$this->setExpectedIncorrectUsage( 'WP_Ability::execute' );
		$cat = self::factory()->category->create();
		$this->login( 'author' );
		$this->assertWPError( $this->run_ability( 'tetherpress/create-term', array( 'name' => 'Nope' ) ), 'authors cannot create categories' );
		$tag = $this->run_ability(
			'tetherpress/create-term',
			array(
				'name'     => 'author-tag',
				'taxonomy' => 'post_tag',
			)
		);
		$this->assertIsArray( $tag, 'authors may create tags, like in the editor' );
		$this->assertWPError(
			$this->run_ability(
				'tetherpress/update-term',
				array(
					'id'   => $cat,
					'name' => 'x',
				)
			)
		);
		$this->assertWPError( $this->run_ability( 'tetherpress/delete-term', array( 'id' => $cat ) ) );

		$this->login( 'subscriber' );
		$this->assertWPError( $this->run_ability( 'tetherpress/list-terms' ) );
	}

	public function test_update_round_trip_and_conflict(): void {
		$parent = self::factory()->category->create( array( 'name' => 'Parent' ) );
		$id     = self::factory()->category->create(
			array(
				'name' => 'Old name',
				'slug' => 'old-name',
			)
		);
		$result = $this->run_ability(
			'tetherpress/update-term',
			array(
				'id'     => $id,
				'name'   => 'New name',
				'slug'   => 'new-name',
				'parent' => $parent,
			)
		);
		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
		$this->assertSame( 'new-name', get_term( $id )->slug );

		$undo = $this->run_ability( 'tetherpress/undo', array( 'change_id' => $result['change_id'] ) );
		$this->assertIsArray( $undo, is_wp_error( $undo ) ? $undo->get_error_message() : '' );
		clean_term_cache( $id );
		$term = get_term( $id );
		$this->assertSame( array( 'Old name', 'old-name', 0 ), array( $term->name, $term->slug, $term->parent ) );

		$loop = $this->run_ability(
			'tetherpress/update-term',
			array(
				'id'     => $parent,
				'parent' => $parent,
			)
		);
		$this->assertWPError( $loop );

		$again = $this->run_ability(
			'tetherpress/update-term',
			array(
				'id'   => $id,
				'name' => 'Agent name',
			)
		);
		wp_update_term( $id, 'category', array( 'name' => 'Human name' ) );
		$conflict = $this->run_ability( 'tetherpress/undo', array( 'change_id' => $again['change_id'] ) );
		$this->assertWPError( $conflict );
		$this->assertSame( 'tetherpress_conflict', $conflict->get_error_code() );
	}

	public function test_delete_and_undo_restores_links_children_and_default_category(): void {
		// Refused calls carry their reason as a WP_Error, which WP_Ability::execute() reports as incorrect usage.
		$this->setExpectedIncorrectUsage( 'WP_Ability::execute' );
		$default = (int) get_option( 'default_category' );
		$id      = self::factory()->category->create( array( 'name' => 'Gone' ) );
		$child   = self::factory()->category->create(
			array(
				'name'   => 'Child',
				'parent' => $id,
			)
		);
		$post    = self::factory()->post->create();
		wp_set_object_terms( $post, array( $id ), 'category' );

		$refused = $this->run_ability( 'tetherpress/delete-term', array( 'id' => $default ) );
		$this->assertWPError( $refused, 'the default category cannot be deleted' );

		$result = $this->run_ability( 'tetherpress/delete-term', array( 'id' => $id ) );
		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
		$this->assertSame( 1, $result['posts'] );
		$this->assertSame( array( $default ), wp_get_object_terms( $post, 'category', array( 'fields' => 'ids' ) ) );

		$undo = $this->run_ability( 'tetherpress/undo', array( 'change_id' => $result['change_id'] ) );
		$this->assertIsArray( $undo, is_wp_error( $undo ) ? $undo->get_error_message() : '' );
		clean_term_cache( array( $id, $child ) );
		wp_cache_delete( $post, 'category_relationships' );
		$this->assertSame( 'Gone', get_term( $id )->name );
		$this->assertSame( array( $id ), wp_get_object_terms( $post, 'category', array( 'fields' => 'ids' ) ) );
		$this->assertSame( $id, get_term( $child )->parent );
	}

	public function test_assign_modes_create_missing_and_undo(): void {
		$post = self::factory()->post->create();
		$news = self::factory()->tag->create( array( 'name' => 'news' ) );
		wp_set_object_terms( $post, array( $news ), 'post_tag' );

		$add = $this->run_ability(
			'tetherpress/assign-terms',
			array(
				'post_id'  => $post,
				'taxonomy' => 'post_tag',
				'terms'    => array( 'brand new tag', $news ),
			)
		);
		$this->assertIsArray( $add, is_wp_error( $add ) ? $add->get_error_message() : '' );
		$this->assertSame( array( 'brand new tag' ), $add['created'] );
		$this->assertCount( 2, $add['terms'] );
		$created = get_term_by( 'name', 'brand new tag', 'post_tag' );
		$this->assertInstanceOf( \WP_Term::class, $created );

		$undo = $this->run_ability( 'tetherpress/undo', array( 'change_id' => $add['change_id'] ) );
		$this->assertIsArray( $undo, is_wp_error( $undo ) ? $undo->get_error_message() : '' );
		wp_cache_delete( $post, 'post_tag_relationships' );
		$this->assertSame( array( $news ), wp_get_object_terms( $post, 'post_tag', array( 'fields' => 'ids' ) ) );
		$this->assertFalse( get_term_by( 'name', 'brand new tag', 'post_tag' ), 'created term removed again' );

		$remove = $this->run_ability(
			'tetherpress/assign-terms',
			array(
				'post_id'  => $post,
				'taxonomy' => 'post_tag',
				'terms'    => array( 'news' ),
				'mode'     => 'remove',
			)
		);
		$this->assertSame( array(), $remove['terms'] );

		// Conflict: someone tags the post after the agent changed its tags.
		wp_set_object_terms( $post, array( $news ), 'post_tag' );
		$conflict = $this->run_ability( 'tetherpress/undo', array( 'change_id' => $remove['change_id'] ) );
		$this->assertWPError( $conflict );
		$this->assertSame( 'tetherpress_conflict', $conflict->get_error_code() );

		$bad = $this->run_ability(
			'tetherpress/assign-terms',
			array(
				'post_id' => $post,
				'terms'   => array( 999999 ),
			)
		);
		$this->assertWPError( $bad );
		$this->assertSame( 'tetherpress_bad_term', $bad->get_error_code() );

		$page = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$this->assertWPError(
			$this->run_ability(
				'tetherpress/assign-terms',
				array(
					'post_id' => $page,
					'terms'   => array( 'x' ),
				)
			),
			'pages have no categories'
		);
	}
}
