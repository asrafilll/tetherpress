<?php
/**
 * Slim SEO pack.
 *
 * @package TetherPress
 */

namespace TetherPress\Tests;

/**
 * @group packs
 * @covers \TetherPress\Packs\SlimSeo
 */
final class SlimSeoPackTest extends PackTestCase {

	protected function pack_id(): string {
		return 'slimseo';
	}

	public function test_update_keeps_other_keys_and_undo_restores_bytes(): void {
		$this->need_plugin();
		$this->login( 'administrator' );
		$post = self::factory()->post->create();
		update_post_meta(
			$post,
			'slim_seo',
			array(
				'facebook_image' => 'https://example.com/fb.jpg',
				'title'          => 'Old',
			)
		);
		$raw_before = $this->raw_meta( $post, 'slim_seo' );

		$result = $this->run_ability(
			'tetherpress/slimseo-update-seo',
			array(
				'id'          => $post,
				'title'       => 'New title',
				'description' => 'New description',
				'noindex'     => true,
				'canonical'   => 'https://example.com/c',
			)
		);
		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
		$data = get_post_meta( $post, 'slim_seo', true );
		$this->assertSame( 'https://example.com/fb.jpg', $data['facebook_image'] );
		$this->assertSame( 'New title', $data['title'] );
		$this->assertSame( 1, $data['noindex'] );
		$this->assertTrue( $result['saved']['noindex'] );

		$get = $this->run_ability( 'tetherpress/slimseo-get-seo', array( 'id' => $post ) );
		$this->assertSame( 'https://example.com/c', $get['seo']['canonical'] );

		$this->assertIsArray( $this->undo( $result['change_id'] ) );
		$this->assertSame( $raw_before, $this->raw_meta( $post, 'slim_seo' ) );
	}

	public function test_clearing_every_field_removes_the_row(): void {
		$this->need_plugin();
		$this->login( 'administrator' );
		$post = self::factory()->post->create();
		update_post_meta( $post, 'slim_seo', array( 'title' => 'Only' ) );
		$result = $this->run_ability(
			'tetherpress/slimseo-update-seo',
			array(
				'id'    => $post,
				'title' => '',
			)
		);
		$this->assertArrayHasKey( 'change_id', $result );
		$this->assertSame( array(), $this->raw_meta( $post, 'slim_seo' ) );
	}

	public function test_permission_denied(): void {
		// Refused calls carry their reason as a WP_Error, which WP_Ability::execute() reports as incorrect usage.
		$this->setExpectedIncorrectUsage( 'WP_Ability::execute' );
		$this->need_plugin();
		$post = self::factory()->post->create();
		$this->login( 'contributor' );
		$this->assertWPError( $this->run_ability( 'tetherpress/slimseo-get-seo', array( 'id' => $post ) ) );
	}
}
