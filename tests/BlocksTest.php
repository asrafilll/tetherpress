<?php
/**
 * Block abilities: tree, single-block edits that keep every other byte, undo, block types.
 *
 * @package TetherPress
 */

namespace TetherPress\Tests;

/**
 * @covers \TetherPress\Abilities\Blocks
 */
final class BlocksTest extends TestCase {

	/** Odd but valid markup: extra spaces, namespaced names, a void block, nesting, freeform text. */
	private const CONTENT = "<!-- wp:heading {\"level\":2} -->\n<h2 class=\"wp-block-heading\">Title</h2>\n<!-- /wp:heading -->\n\n"
		. "<!-- wp:core/paragraph   {\"className\":\"intro\"}   -->\n<p class=\"intro\">Hello &amp; welcome</p>\n<!-- /wp:core/paragraph -->\n\n"
		. "<!-- wp:group {\"layout\":{\"type\":\"constrained\"}} -->\n<div class=\"wp-block-group\">"
		. "<!-- wp:paragraph -->\n<p>Inside</p>\n<!-- /wp:paragraph -->"
		. '<!-- wp:separator /-->'
		. "</div>\n<!-- /wp:group -->\n\nLoose classic text\n\n"
		. "<!-- wp:paragraph -->\n<p>Last</p>\n<!-- /wp:paragraph -->";

	private int $post;

	public function set_up(): void {
		parent::set_up();
		$this->login( 'administrator' );
		$this->post = self::factory()->post->create( array( 'post_content' => wp_slash( self::CONTENT ) ) );
	}

	private function content(): string {
		clean_post_cache( $this->post );
		return (string) get_post_field( 'post_content', $this->post, 'raw' );
	}

	public function test_tree_has_paths_ids_and_nesting(): void {
		$result = $this->run_ability( 'tetherpress/get-blocks', array( 'id' => $this->post ) );
		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
		$names = array_column( $result['blocks'], 'name' );
		$this->assertSame( array( 'core/heading', 'core/paragraph', 'core/group', 'core/freeform', 'core/paragraph' ), $names );
		$this->assertSame( 7, $result['count'] );
		$group = $result['blocks'][2];
		$this->assertSame( '2', $group['path'] );
		$this->assertSame( array( '2.0', '2.1' ), array_column( $group['inner_blocks'], 'path' ) );
		$this->assertSame( 'core/separator', $group['inner_blocks'][1]['name'] );
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{12}$/', $group['block_id'] );
		$this->assertSame( 2, $result['blocks'][0]['attrs']->level );

		$outline = $this->run_ability(
			'tetherpress/get-blocks',
			array(
				'id'           => $this->post,
				'include_html' => false,
			)
		);
		$this->assertArrayNotHasKey( 'inner_html', $outline['blocks'][0] );
	}

	public function test_attrs_edit_keeps_every_other_byte_and_undo_restores_exactly(): void {
		$before = $this->content();
		$result = $this->run_ability(
			'tetherpress/update-block',
			array(
				'id'    => $this->post,
				'path'  => '1',
				'attrs' => array(
					'className' => null,
					'dropCap'   => true,
				),
			)
		);
		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
		$after = $this->content();

		$old_opener = '<!-- wp:core/paragraph   {"className":"intro"}   -->';
		$new_opener = '<!-- wp:paragraph {"dropCap":true} -->';
		$this->assertSame( str_replace( $old_opener, $new_opener, $before ), $after, 'only the opening comment changed' );
		$this->assertTrue( $result['block']['attrs']->dropCap );

		$undo = $this->run_ability( 'tetherpress/undo', array( 'change_id' => $result['change_id'] ) );
		$this->assertIsArray( $undo, is_wp_error( $undo ) ? $undo->get_error_message() : '' );
		$this->assertSame( $before, $this->content() );
	}

	public function test_inner_html_and_markup_edits(): void {
		$before = $this->content();
		$inner  = $this->run_ability(
			'tetherpress/update-block',
			array(
				'id'         => $this->post,
				'path'       => '2.0',
				'inner_html' => "\n<p>Changed inside</p>\n",
			)
		);
		$this->assertIsArray( $inner, is_wp_error( $inner ) ? $inner->get_error_message() : '' );
		$this->assertSame( str_replace( '<p>Inside</p>', '<p>Changed inside</p>', $before ), $this->content() );

		$freeform = $this->run_ability(
			'tetherpress/update-block',
			array(
				'id'         => $this->post,
				'path'       => '3',
				'inner_html' => "\n\nLoose edited text\n\n",
			)
		);
		$this->assertIsArray( $freeform, is_wp_error( $freeform ) ? $freeform->get_error_message() : '' );
		$this->assertStringContainsString( 'Loose edited text', $this->content() );

		$current = $this->content();
		$delete  = $this->run_ability(
			'tetherpress/update-block',
			array(
				'id'     => $this->post,
				'path'   => '0',
				'markup' => '',
			)
		);
		$this->assertIsArray( $delete, is_wp_error( $delete ) ? $delete->get_error_message() : '' );
		$this->assertSame( substr( $current, strpos( $current, "\n\n<!-- wp:core/paragraph" ) ), $this->content() );

		$broken = $this->run_ability(
			'tetherpress/update-block',
			array(
				'id'     => $this->post,
				'path'   => '0',
				'markup' => '<!-- wp:paragraph --><p>never closed</p>',
			)
		);
		$this->assertWPError( $broken );
		$this->assertSame( 'tetherpress_bad_markup', $broken->get_error_code() );
	}

	public function test_bad_targets_and_stale_block_id(): void {
		$tree     = $this->run_ability( 'tetherpress/get-blocks', array( 'id' => $this->post ) );
		$stale_id = $tree['blocks'][4]['block_id'];

		$cases = array(
			array( 'path' => '9' ),
			array(
				'path'       => '2',
				'inner_html' => 'x',
			),
			array(
				'path'       => '2.1',
				'inner_html' => 'x',
			),
			array(
				'path'  => '3',
				'attrs' => array( 'a' => 1 ),
			),
			array(
				'path'   => '0',
				'markup' => '',
				'attrs'  => array( 'a' => 1 ),
			),
			array( 'inner_html' => 'no target' ),
		);
		foreach ( $cases as $case ) {
			$result = $this->run_ability( 'tetherpress/update-block', array( 'id' => $this->post ) + $case + array( 'attrs' => array( 'x' => 1 ) ) );
			$this->assertWPError( $result, wp_json_encode( $case ) );
		}

		$this->run_ability(
			'tetherpress/update-block',
			array(
				'id'         => $this->post,
				'path'       => '4',
				'inner_html' => "\n<p>Edited last</p>\n",
			)
		);
		$stale = $this->run_ability(
			'tetherpress/update-block',
			array(
				'id'         => $this->post,
				'block_id'   => $stale_id,
				'inner_html' => 'x',
			)
		);
		$this->assertWPError( $stale );
		$this->assertSame( 'tetherpress_block_changed', $stale->get_error_code() );

		$schema = $this->run_ability(
			'tetherpress/update-block',
			array(
				'id'   => $this->post,
				'path' => 'first',
			)
		);
		$this->assertSame( 'ability_invalid_input', $schema->get_error_code() );
	}

	public function test_conflict_and_permission(): void {
		// Refused calls carry their reason as a WP_Error, which WP_Ability::execute() reports as incorrect usage.
		$this->setExpectedIncorrectUsage( 'WP_Ability::execute' );
		$result = $this->run_ability(
			'tetherpress/update-block',
			array(
				'id'         => $this->post,
				'path'       => '4',
				'inner_html' => "\n<p>Agent</p>\n",
			)
		);
		wp_update_post(
			array(
				'ID'           => $this->post,
				'post_content' => 'Someone rewrote it',
			)
		);
		$conflict = $this->run_ability( 'tetherpress/undo', array( 'change_id' => $result['change_id'] ) );
		$this->assertWPError( $conflict );
		$this->assertSame( 'tetherpress_conflict', $conflict->get_error_code() );

		$this->login( 'contributor' );
		$this->assertWPError( $this->run_ability( 'tetherpress/get-blocks', array( 'id' => $this->post ) ) );
		$this->assertWPError(
			$this->run_ability(
				'tetherpress/update-block',
				array(
					'id'         => $this->post,
					'path'       => '0',
					'inner_html' => 'x',
				)
			)
		);
	}

	public function test_dry_run_does_not_save(): void {
		$before  = $this->content();
		$preview = $this->run_ability(
			'tetherpress/update-block',
			array(
				'id'      => $this->post,
				'path'    => '0',
				'attrs'   => array( 'level' => 3 ),
				'dry_run' => true,
			)
		);
		$this->assertTrue( $preview['dry_run'] );
		$this->assertStringContainsString( '"level":3', $preview['changed']['after'] );
		$this->assertSame( $before, $this->content() );
	}

	public function test_list_block_types(): void {
		// Refused calls carry their reason as a WP_Error, which WP_Ability::execute() reports as incorrect usage.
		$this->setExpectedIncorrectUsage( 'WP_Ability::execute' );
		$all = $this->run_ability( 'tetherpress/list-block-types', array( 'search' => 'paragraph' ) );
		$this->assertIsArray( $all, is_wp_error( $all ) ? $all->get_error_message() : '' );
		$this->assertContains( 'core/paragraph', array_column( $all['block_types'], 'name' ) );

		$one = $this->run_ability( 'tetherpress/list-block-types', array( 'name' => 'core/heading' ) );
		$this->assertSame( 1, $one['total'] );
		$this->assertObjectHasProperty( 'level', $one['block_types'][0]['attributes'] );

		$this->login( 'subscriber' );
		$this->assertWPError( $this->run_ability( 'tetherpress/list-block-types' ) );
	}
}
