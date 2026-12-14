<?php
/**
 * Kadence Blocks pack and the block path helper.
 *
 * @package TetherPress
 */

namespace TetherPress\Tests;

use TetherPress\Packs\BlockPath;

/**
 * @group packs
 * @covers \TetherPress\Packs\Kadence
 * @covers \TetherPress\Packs\BlockPath
 */
final class KadencePackTest extends PackTestCase {

	private const CONTENT = "<!-- wp:paragraph -->\n<p>Intro &amp; \"quotes\"</p>\n<!-- /wp:paragraph -->\n\n"
		. "<!-- wp:kadence/rowlayout {\"uniqueID\":\"_row1\",\"columns\":2} -->\n<div class=\"kb-row\">"
		. "<!-- wp:kadence/column {\"uniqueID\":\"_col1\"} -->\n<div class=\"kb-col\">"
		. "<!-- wp:kadence/advancedheading {\"uniqueID\":\"_h1\",\"level\":2,\"color\":\"#111\"} -->\n<h2 class=\"kt-adv-heading_h1\">Big title</h2>\n<!-- /wp:kadence/advancedheading -->"
		. '<!-- wp:kadence/spacer {"uniqueID":"_sp"} /-->'
		. "</div>\n<!-- /wp:kadence/column --></div>\n<!-- /wp:kadence/rowlayout -->\n\n"
		. "<!-- wp:kadence/advancedbtn {\"uniqueID\":\"_btn\"} -->\n<div class=\"kb-btns\">Buy</div>\n<!-- /wp:kadence/advancedbtn -->";

	protected function pack_id(): string {
		return 'kadence';
	}

	public function test_paths_match_core_get_blocks(): void {
		$this->login( 'editor' );
		$content = "<p>classic intro</p>\n\n" . self::CONTENT;
		$post    = self::factory()->post->create( array( 'post_content' => $content ) );
		$core    = $this->run_ability( 'tetherpress/get-blocks', array( 'id' => $post ) );
		$this->assertIsArray( $core, is_wp_error( $core ) ? $core->get_error_message() : '' );
		$flat = array();
		$walk = static function ( array $blocks ) use ( &$walk, &$flat ): void {
			foreach ( $blocks as $block ) {
				$flat[ $block['path'] ] = $block['name'];
				$walk( $block['inner_blocks'] ?? array() );
			}
		};
		$walk( $core['blocks'] );
		foreach ( BlockPath::locate( $content ) as $block ) {
			$this->assertSame( $flat[ $block['path'] ] ?? null, $block['name'], "path {$block['path']}" );
		}
		$this->assertSame( 'kadence/advancedheading', BlockPath::find( $content, '2.0.0' )['name'] );
	}

	public function test_paths_match_parse_blocks(): void {
		$blocks = BlockPath::locate( self::CONTENT );
		$paths  = array_column( $blocks, 'name', 'path' );
		$this->assertSame(
			array(
				'0'     => 'core/paragraph',
				'1'     => 'kadence/rowlayout',
				'1.0'   => 'kadence/column',
				'1.0.0' => 'kadence/advancedheading',
				'1.0.1' => 'kadence/spacer',
				'2'     => 'kadence/advancedbtn',
			),
			$paths
		);
		$parsed = array_values( array_filter( parse_blocks( self::CONTENT ), static fn( $b ) => null !== $b['blockName'] ) );
		$this->assertSame( 'kadence/advancedheading', $parsed[1]['innerBlocks'][0]['innerBlocks'][0]['blockName'] );
		$this->assertSame( $parsed[1]['innerBlocks'][0]['innerBlocks'][0]['attrs'], BlockPath::find( self::CONTENT, '1.0.0' )['attrs'] );
	}

	public function test_replace_keeps_every_other_byte(): void {
		$new    = BlockPath::replace_attrs(
			self::CONTENT,
			'1.0.0',
			array(
				'uniqueID' => '_h1',
				'level'    => 3,
				'color'    => '<b>&"--',
			)
		);
		$block  = BlockPath::find( self::CONTENT, '1.0.0' );
		$prefix = substr( self::CONTENT, 0, $block['start'] );
		$suffix = substr( self::CONTENT, $block['start'] + $block['length'] );
		$this->assertStringStartsWith( $prefix, $new );
		$this->assertStringEndsWith( $suffix, $new );
		$this->assertSame( '<b>&"--', BlockPath::find( $new, '1.0.0' )['attrs']['color'] );

		$void = BlockPath::replace_attrs( self::CONTENT, '1.0.1', array( 'height' => 40 ) );
		$this->assertStringContainsString( '<!-- wp:kadence/spacer {"height":40} /-->', $void );
		$this->assertWPError( BlockPath::replace_attrs( self::CONTENT, '9', array() ) );
	}

	public function test_list_get_update_with_undo(): void {
		$this->need_plugin();
		$this->login( 'editor' );
		$post = self::factory()->post->create( array( 'post_content' => self::CONTENT ) );
		$raw  = $this->raw_post( $post )['post_content'];

		$list = $this->run_ability( 'tetherpress/kadence-list-blocks', array( 'id' => $post ) );
		$this->assertSame( 5, $list['kadence'] );
		$this->assertSame( 6, $list['total_blocks'] );
		$this->assertSame( 'Big title', $list['blocks'][2]['preview'] );

		$get = $this->run_ability(
			'tetherpress/kadence-get-block',
			array(
				'id'   => $post,
				'path' => '1.0',
			)
		);
		$this->assertSame( array( '1.0.0', '1.0.1' ), array_column( $get['inner_blocks'], 'path' ) );

		$this->assertErrorCode(
			'tetherpress_not_kadence',
			$this->run_ability(
				'tetherpress/kadence-update-block',
				array(
					'id'         => $post,
					'path'       => '0',
					'attributes' => array( 'x' => 1 ),
				)
			)
		);

		$input   = array(
			'id'         => $post,
			'path'       => '1.0.0',
			'attributes' => array(
				'level' => 3,
				'color' => null,
			),
		);
		$preview = $this->run_ability( 'tetherpress/kadence-update-block', $input + array( 'dry_run' => true ) );
		$this->assertSame( 2, $preview['changed']['level']['before'] );
		$this->assertSame( $raw, $this->raw_post( $post )['post_content'] );

		$result = $this->run_ability( 'tetherpress/kadence-update-block', $input );
		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
		$saved = $this->raw_post( $post )['post_content'];
		$this->assertStringContainsString( '<!-- wp:kadence/advancedheading {"uniqueID":"_h1","level":3} -->', $saved );
		$this->assertSame( strlen( $raw ) - strlen( ',"level":2,"color":"#111"' ) + strlen( ',"level":3' ), strlen( $saved ) );
		$this->assertArrayNotHasKey( 'adjusted', $result );

		$undo = $this->undo( $result['change_id'] );
		$this->assertIsArray( $undo, is_wp_error( $undo ) ? $undo->get_error_message() : '' );
		$this->assertSame( $raw, $this->raw_post( $post )['post_content'] );
	}

	public function test_permission_denied(): void {
		// Refused calls carry their reason as a WP_Error, which WP_Ability::execute() reports as incorrect usage.
		$this->setExpectedIncorrectUsage( 'WP_Ability::execute' );
		$this->need_plugin();
		$post = self::factory()->post->create( array( 'post_content' => self::CONTENT ) );
		$this->login( 'contributor' );
		$this->assertWPError( $this->run_ability( 'tetherpress/kadence-list-blocks', array( 'id' => $post ) ) );
	}
}
