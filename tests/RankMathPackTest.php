<?php
/**
 * Rank Math pack.
 *
 * @package TetherPress
 */

namespace TetherPress\Tests;

/**
 * @group packs
 * @covers \TetherPress\Packs\RankMath
 */
final class RankMathPackTest extends PackTestCase {

	protected function pack_id(): string {
		return 'rankmath';
	}

	public function test_get_and_update_fields_with_undo(): void {
		$this->need_plugin();
		$this->login( 'editor' );
		$post = self::factory()->post->create();
		update_post_meta( $post, 'rank_math_seo_score', '82' );

		$get = $this->run_ability( 'tetherpress/rankmath-get-seo', array( 'id' => $post ) );
		$this->assertSame( 82, $get['seo_score']['score'] );
		$this->assertSame( 'good', $get['seo_score']['rating'] );
		$this->assertSame( array(), $get['seo']['robots'] );

		$result = $this->run_ability(
			'tetherpress/rankmath-update-seo',
			array(
				'id'            => $post,
				'title'         => '%title% %sep% Shop',
				'description'   => 'Rank Math description',
				'focus_keyword' => ' blue shoes , red shoes ',
				'robots'        => array( 'noindex', 'nofollow' ),
				'canonical'     => 'https://example.com/x',
				'twitter_title' => 'Tweet',
			)
		);
		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
		$this->assertSame( array( 'blue shoes,red shoes' ), $this->raw_meta( $post, 'rank_math_focus_keyword' ) );
		$this->assertSame( array( 'noindex', 'nofollow' ), get_post_meta( $post, 'rank_math_robots', true ) );
		$this->assertSame( array( 'off' ), $this->raw_meta( $post, 'rank_math_twitter_use_facebook' ) );
		$this->assertSame( array( 'noindex', 'nofollow' ), $result['saved']['robots'] );

		$undo = $this->undo( $result['change_id'] );
		$this->assertIsArray( $undo, is_wp_error( $undo ) ? $undo->get_error_message() : '' );
		foreach ( array( 'rank_math_title', 'rank_math_description', 'rank_math_focus_keyword', 'rank_math_robots', 'rank_math_canonical_url', 'rank_math_twitter_use_facebook' ) as $key ) {
			$this->assertSame( array(), $this->raw_meta( $post, $key ), $key );
		}
	}

	public function test_robots_validation(): void {
		$this->need_plugin();
		$this->login( 'administrator' );
		$post = self::factory()->post->create();
		$this->assertErrorCode(
			'tetherpress_bad_value',
			$this->run_ability(
				'tetherpress/rankmath-update-seo',
				array(
					'id'     => $post,
					'robots' => array( 'index', 'noindex' ),
				)
			)
		);
	}

	public function test_permission_denied_for_others_post(): void {
		// Refused calls carry their reason as a WP_Error, which WP_Ability::execute() reports as incorrect usage.
		$this->setExpectedIncorrectUsage( 'WP_Ability::execute' );
		$this->need_plugin();
		$post = self::factory()->post->create();
		$this->login( 'author' );
		$this->assertWPError(
			$this->run_ability(
				'tetherpress/rankmath-update-seo',
				array(
					'id'    => $post,
					'title' => 'x',
				)
			)
		);
		$this->assertSame( array(), $this->raw_meta( $post, 'rank_math_title' ) );
	}
}
