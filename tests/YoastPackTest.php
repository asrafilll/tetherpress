<?php
/**
 * Yoast SEO pack.
 *
 * @package TetherPress
 */

namespace TetherPress\Tests;

/**
 * @group packs
 * @covers \TetherPress\Packs\Yoast
 * @covers \TetherPress\Packs\MetaFields
 */
final class YoastPackTest extends PackTestCase {

	protected function pack_id(): string {
		return 'yoast';
	}

	public function test_get_and_update_fields_with_undo(): void {
		$this->need_plugin();
		$this->login( 'administrator' );
		$cat  = self::factory()->category->create();
		$post = self::factory()->post->create( array( 'post_category' => array( $cat ) ) );
		$img  = $this->image();
		update_post_meta( $post, '_yoast_wpseo_linkdex', '75' );

		$get = $this->run_ability( 'tetherpress/yoast-get-seo', array( 'id' => $post ) );
		$this->assertSame( '', $get['seo']['title'] );
		$this->assertNull( $get['seo']['noindex'] );
		$this->assertSame( 'good', $get['seo_score']['rating'] );

		$input   = array(
			'id'               => $post,
			'title'            => '%%title%% %%sep%% Shop',
			'description'      => 'A short description.',
			'focus_keyphrase'  => 'blue shoes',
			'canonical'        => 'https://example.com/canonical/',
			'noindex'          => true,
			'nofollow'         => true,
			'og_title'         => 'OG title',
			'og_image_id'      => $img,
			'twitter_title'    => 'Tw title',
			'primary_category' => $cat,
		);
		$preview = $this->run_ability( 'tetherpress/yoast-update-seo', $input + array( 'dry_run' => true ) );
		$this->assertTrue( $preview['dry_run'] );
		$this->assertSame( 'A short description.', $preview['changed']['description']['after'] );
		$this->assertSame( array(), $this->raw_meta( $post, '_yoast_wpseo_metadesc' ), 'dry run saved nothing' );

		$result = $this->run_ability( 'tetherpress/yoast-update-seo', $input );
		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
		$this->assertArrayHasKey( 'change_id', $result );
		$this->assertSame( array( 'A short description.' ), $this->raw_meta( $post, '_yoast_wpseo_metadesc' ) );
		$this->assertSame( array( '1' ), $this->raw_meta( $post, '_yoast_wpseo_meta-robots-noindex' ) );
		$this->assertSame( array( (string) $img ), $this->raw_meta( $post, '_yoast_wpseo_opengraph-image-id' ) );
		$this->assertSame( array( wp_get_attachment_url( $img ) ), $this->raw_meta( $post, '_yoast_wpseo_opengraph-image' ) );
		$this->assertSame( array( (string) $cat ), $this->raw_meta( $post, '_yoast_wpseo_primary_category' ) );
		$this->assertTrue( $result['saved']['noindex'] );
		$this->assertArrayNotHasKey( 'adjusted', $result );

		$again = $this->run_ability( 'tetherpress/yoast-update-seo', $input );
		$this->assertSame( array(), $again['changed'], 'second identical call changes nothing' );

		$undo = $this->undo( $result['change_id'] );
		$this->assertIsArray( $undo, is_wp_error( $undo ) ? $undo->get_error_message() : '' );
		$this->assertSame( array(), $this->raw_meta( $post, '_yoast_wpseo_metadesc' ) );
		$this->assertSame( array(), $this->raw_meta( $post, '_yoast_wpseo_meta-robots-noindex' ) );
		$this->assertSame( array(), $this->raw_meta( $post, '_yoast_wpseo_opengraph-image' ) );
	}

	public function test_undo_detects_later_edit(): void {
		$this->need_plugin();
		$this->login( 'administrator' );
		$post   = self::factory()->post->create();
		$result = $this->run_ability(
			'tetherpress/yoast-update-seo',
			array(
				'id'    => $post,
				'title' => 'Mine',
			)
		);
		update_post_meta( $post, '_yoast_wpseo_title', 'Someone else' );
		$this->assertErrorCode( 'tetherpress_conflict', $this->undo( $result['change_id'] ) );
		$this->assertSame( array( 'Someone else' ), $this->raw_meta( $post, '_yoast_wpseo_title' ) );
	}

	public function test_validation_errors(): void {
		$this->need_plugin();
		$this->login( 'administrator' );
		$post = self::factory()->post->create();
		$cat  = self::factory()->category->create();
		$this->assertErrorCode(
			'tetherpress_bad_url',
			$this->run_ability(
				'tetherpress/yoast-update-seo',
				array(
					'id'        => $post,
					'canonical' => 'not a url',
				)
			)
		);
		$this->assertErrorCode(
			'tetherpress_bad_term',
			$this->run_ability(
				'tetherpress/yoast-update-seo',
				array(
					'id'               => $post,
					'primary_category' => $cat,
				)
			)
		);
		$this->assertErrorCode(
			'tetherpress_bad_image',
			$this->run_ability(
				'tetherpress/yoast-update-seo',
				array(
					'id'          => $post,
					'og_image_id' => $post,
				)
			)
		);
	}

	public function test_permissions(): void {
		// Refused calls carry their reason as a WP_Error, which WP_Ability::execute() reports as incorrect usage.
		$this->setExpectedIncorrectUsage( 'WP_Ability::execute' );
		$this->need_plugin();
		$post = self::factory()->post->create();
		$this->login( 'subscriber' );
		$this->assertWPError( $this->run_ability( 'tetherpress/yoast-get-seo', array( 'id' => $post ) ) );

		// Authors edit their own posts, but Yoast keeps robots and canonical for editors and admins by default.
		$author = $this->login( 'author' );
		$own    = self::factory()->post->create( array( 'post_author' => $author ) );
		$ok     = $this->run_ability(
			'tetherpress/yoast-update-seo',
			array(
				'id'    => $own,
				'title' => 'Fine',
			)
		);
		$this->assertArrayHasKey( 'change_id', $ok );
		$this->assertErrorCode(
			'tetherpress_forbidden',
			$this->run_ability(
				'tetherpress/yoast-update-seo',
				array(
					'id'      => $own,
					'noindex' => true,
				)
			)
		);
		$this->assertWPError( $this->run_ability( 'tetherpress/yoast-update-site-settings', array( 'separator' => 'sc-pipe' ) ) );
	}

	public function test_site_separator_with_undo(): void {
		$this->need_plugin();
		$this->login( 'administrator' );
		$site = $this->run_ability( 'tetherpress/yoast-get-site-settings' );
		$this->assertArrayHasKey( 'sc-pipe', $site['choices'] );
		$old = $site['separator'];
		$new = 'sc-pipe' === $old ? 'sc-dash' : 'sc-pipe';

		$this->assertErrorCode( 'tetherpress_bad_value', $this->run_ability( 'tetherpress/yoast-update-site-settings', array( 'separator' => 'nope' ) ) );
		$result = $this->run_ability( 'tetherpress/yoast-update-site-settings', array( 'separator' => $new ) );
		$this->assertSame( $new, $result['separator'] );
		$this->assertSame( $new, \WPSEO_Options::get( 'separator' ) );
		$undo = $this->undo( $result['change_id'] );
		$this->assertIsArray( $undo, is_wp_error( $undo ) ? $undo->get_error_message() : '' );
		\WPSEO_Options::clear_cache();
		$this->assertSame( $old, \WPSEO_Options::get( 'separator' ) );
	}
}
