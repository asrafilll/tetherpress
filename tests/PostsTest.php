<?php
/**
 * Post abilities: validation, saved values, adjusted values, dry run parity, content types.
 *
 * @package TetherPress
 */

namespace TetherPress\Tests;

use TetherPress\Abilities\Posts;

/**
 * @covers \TetherPress\Abilities\Posts
 * @covers \TetherPress\Abilities\Site
 */
final class PostsTest extends TestCase {

	public function set_up(): void {
		parent::set_up();
		$this->login( 'administrator' );
	}

	public function test_create_returns_saved_values_and_change_id(): void {
		$result = $this->run_ability(
			'tetherpress/create-post',
			array(
				'title'  => 'Hello',
				'status' => 'publish',
				'slug'   => 'hello-world-x',
			)
		);
		$this->assertIsArray( $result );
		$this->assertSame( 'publish', $result['status'] );
		$this->assertSame( 'hello-world-x', $result['slug'] );
		$this->assertNotEmpty( $result['date'] );
		$this->assertArrayNotHasKey( 'adjusted', $result );
		$this->assertSame( 1, $this->journal_rows( $result['change_id'] ) );
	}

	public function test_future_status_needs_future_date(): void {
		$no_date = $this->run_ability(
			'tetherpress/create-post',
			array(
				'title'  => 'Later',
				'status' => 'future',
			)
		);
		$this->assertWPError( $no_date );
		$this->assertSame( 'tetherpress_bad_date', $no_date->get_error_code() );

		$past = $this->run_ability(
			'tetherpress/create-post',
			array(
				'title'  => 'Later',
				'status' => 'future',
				'date'   => '2001-01-01T10:00',
			)
		);
		$this->assertWPError( $past );

		$date   = wp_date( 'Y-m-d\TH:i', time() + WEEK_IN_SECONDS );
		$future = $this->run_ability(
			'tetherpress/create-post',
			array(
				'title'  => 'Later',
				'status' => 'future',
				'date'   => $date,
			)
		);
		$this->assertIsArray( $future );
		$this->assertSame( 'future', $future['status'] );
		$this->assertSame( str_replace( 'T', ' ', $date ) . ':00', get_post( $future['id'] )->post_date );

		// Existing draft with a past date cannot be scheduled without a new date.
		$draft   = self::factory()->post->create(
			array(
				'post_status' => 'draft',
				'post_date'   => '2020-01-01 10:00:00',
			)
		);
		$refused = $this->run_ability(
			'tetherpress/update-post',
			array(
				'id'     => $draft,
				'status' => 'future',
			)
		);
		$this->assertWPError( $refused );

		$bad = $this->run_ability(
			'tetherpress/create-post',
			array(
				'title' => 'x',
				'date'  => '2026-02-31',
			)
		);
		$this->assertWPError( $bad );
	}

	public function test_publish_with_future_date_reports_adjusted_status(): void {
		$result = $this->run_ability(
			'tetherpress/create-post',
			array(
				'title'  => 'Soon',
				'status' => 'publish',
				'date'   => wp_date( 'Y-m-d\TH:i:s', time() + DAY_IN_SECONDS ),
			)
		);
		$this->assertSame( 'future', $result['status'] );
		$this->assertSame( 'status', $result['adjusted'][0]['field'] );
	}

	public function test_taken_slug_is_reported_as_adjusted(): void {
		$first  = $this->run_ability(
			'tetherpress/create-post',
			array(
				'title'  => 'One',
				'status' => 'publish',
				'slug'   => 'same-slug',
			)
		);
		$second = $this->run_ability(
			'tetherpress/create-post',
			array(
				'title'  => 'Two',
				'status' => 'publish',
				'slug'   => 'same-slug',
			)
		);
		$this->assertSame( 'same-slug', $first['slug'] );
		$this->assertSame( 'same-slug-2', $second['slug'] );
		$slug = wp_list_filter( $second['adjusted'], array( 'field' => 'slug' ) );
		$this->assertCount( 1, $slug );
		$this->assertSame( 'same-slug', reset( $slug )['asked'] );
		$this->assertSame( 'same-slug-2', reset( $slug )['saved'] );
	}

	public function test_dry_run_runs_the_same_validation_and_diff(): void {
		foreach ( array( true, false ) as $dry ) {
			$empty = $this->run_ability(
				'tetherpress/create-post',
				array(
					'title'   => '  ',
					'content' => '',
					'dry_run' => $dry,
				)
			);
			$this->assertWPError( $empty );
			$this->assertSame( 'tetherpress_empty', $empty->get_error_code() );
		}

		$id      = self::factory()->post->create(
			array(
				'post_title'   => 'Before',
				'post_content' => 'Body',
			)
		);
		$input   = array(
			'id'      => $id,
			'title'   => 'After',
			'content' => 'New body',
		);
		$preview = $this->run_ability( 'tetherpress/update-post', $input + array( 'dry_run' => true ) );
		$real    = $this->run_ability( 'tetherpress/update-post', $input );
		$this->assertSame( $preview['changed'], $real['changed'] );
		$this->assertNotEmpty( $real['change_id'] );

		$cleared = $this->run_ability(
			'tetherpress/update-post',
			array(
				'id'      => $id,
				'title'   => '',
				'content' => '',
				'excerpt' => '',
				'dry_run' => true,
			)
		);
		$this->assertWPError( $cleared );
	}

	public function test_update_records_old_slug_for_undo(): void {
		$id     = self::factory()->post->create(
			array(
				'post_status' => 'publish',
				'post_name'   => 'original-slug',
			)
		);
		$result = $this->run_ability(
			'tetherpress/update-post',
			array(
				'id'   => $id,
				'slug' => 'renamed-slug',
			)
		);
		$this->assertSame( 'renamed-slug', $result['slug'] );
		$this->assertContains( 'original-slug', get_post_meta( $id, '_wp_old_slug' ) );

		$undo = $this->run_ability( 'tetherpress/undo', array( 'change_id' => $result['change_id'] ) );
		$this->assertIsArray( $undo, is_wp_error( $undo ) ? $undo->get_error_message() : '' );
		clean_post_cache( $id );
		$this->assertSame( 'original-slug', get_post( $id )->post_name );
		$this->assertSame( array(), get_post_meta( $id, '_wp_old_slug' ), 'old-slug redirect removed again' );

		$redo = $this->run_ability( 'tetherpress/undo', array( 'change_id' => $undo['redo_id'] ) );
		$this->assertIsArray( $redo, is_wp_error( $redo ) ? $redo->get_error_message() : '' );
		clean_post_cache( $id );
		$this->assertSame( 'renamed-slug', get_post( $id )->post_name );
		$this->assertSame( array( 'original-slug' ), get_post_meta( $id, '_wp_old_slug' ) );
	}

	public function test_internal_types_are_refused_and_site_info_lists_the_same_set(): void {
		$list = $this->run_ability( 'tetherpress/list-posts', array( 'post_type' => 'wp_template' ) );
		$this->assertWPError( $list );
		$create = $this->run_ability(
			'tetherpress/create-post',
			array(
				'post_type' => 'attachment',
				'title'     => 'x',
			)
		);
		$this->assertWPError( $create );

		$info  = $this->run_ability( 'tetherpress/site-info' );
		$names = array_column( $info['post_types'], 'name' );
		$this->assertSame( array_keys( Posts::post_types() ), $names );
		$this->assertContains( 'post', $names );
		$this->assertContains( 'page', $names );
		$this->assertNotContains( 'attachment', $names );
		$this->assertNotContains( 'wp_block', $names );
	}

	public function test_list_uses_readable_permission(): void {
		$admin = get_current_user_id();
		self::factory()->post->create(
			array(
				'post_status' => 'private',
				'post_title'  => 'Admin private',
				'post_author' => $admin,
			)
		);
		self::factory()->post->create( array( 'post_title' => 'Public one' ) );

		$this->login( 'author' );
		$result = $this->run_ability( 'tetherpress/list-posts', array() );
		$titles = array_column( $result['items'], 'title' );
		$this->assertContains( 'Public one', $titles );
		$this->assertNotContains( 'Admin private', $titles );
		$this->assertFalse( $result['items'][0]['can_edit'] );
	}
}
