<?php
/**
 * Blocks: read a post as a block tree, change one block, list block types.
 *
 * Offsets come from WordPress 6.9's WP_Block_Processor, so an edit replaces only the
 * bytes of the block it targets (its opening comment for attributes, its inner HTML
 * for content) and leaves every other byte of the post untouched. Nothing is
 * re-serialized from a parsed tree.
 *
 * @package TetherPress
 */

declare(strict_types=1);

namespace TetherPress\Abilities;

use TetherPress\ChangeSet;
use TetherPress\Journal;
use WP_Block_Processor;
use WP_Error;
use WP_Post;

/**
 * Block abilities.
 */
final class Blocks {

	/** Extra post types whose content is blocks: synced patterns and block-theme navigation. */
	private const EXTRA_TYPES = array( 'wp_block', 'wp_navigation' );

	/** Registers the abilities. */
	public static function register(): void {
		$block = Shape::out(
			array(
				'path'         => array( 'type' => 'string' ),
				'block_id'     => array( 'type' => 'string' ),
				'name'         => array( 'type' => 'string' ),
				'attrs'        => array( 'type' => 'object' ),
				'inner_html'   => array( 'type' => 'string' ),
				'inner_blocks' => Shape::list_of( array( 'type' => 'object' ) ),
			),
			array( 'path', 'block_id', 'name', 'attrs' )
		);

		Registry::add(
			'tetherpress/get-blocks',
			__( 'Get blocks', 'tetherpress' ),
			__( 'Read a post, page, pattern or navigation as a tree of blocks. Each block has a path (like "2" or "2.0") and a block_id for tetherpress/update-block.', 'tetherpress' ),
			Registry::schema(
				array(
					'id'           => Shape::id( 'Post id.' ),
					'include_html' => array(
						'type'        => 'boolean',
						'default'     => true,
						'description' => 'Include each block\'s inner HTML. Turn off for a quick outline of long pages.',
					),
				),
				array( 'id' )
			),
			array( self::class, 'get' ),
			static fn( $input = array() ): bool => current_user_can( 'edit_post', (int) ( $input['id'] ?? 0 ) ),
			array(
				'readonly'   => true,
				'idempotent' => true,
			),
			Shape::out(
				array(
					'id'     => array( 'type' => 'integer' ),
					'type'   => array( 'type' => 'string' ),
					'title'  => array( 'type' => 'string' ),
					'count'  => array( 'type' => 'integer' ),
					'blocks' => Shape::list_of( $block ),
				),
				array( 'id', 'count', 'blocks' )
			)
		);

		Registry::add(
			'tetherpress/update-block',
			__( 'Update block', 'tetherpress' ),
			__( 'Change one block of a post without touching the rest. Find it by path or block_id from tetherpress/get-blocks. Pass attrs (merged; null removes a key), inner_html (text and HTML of a block without inner blocks), or markup (replaces the whole block; "" deletes it). Returns a change_id for tetherpress/undo.', 'tetherpress' ),
			Registry::schema(
				array(
					'id'         => Shape::id( 'Post id.' ),
					'path'       => array(
						'type'        => 'string',
						'pattern'     => '^\d+(\.\d+)*$',
						'description' => 'Block path like "2" or "2.0.1".',
					),
					'block_id'   => array(
						'type'        => 'string',
						'pattern'     => '^[0-9a-f]{12}$',
						'description' => 'block_id from tetherpress/get-blocks. Refused if the block changed since.',
					),
					'attrs'      => array(
						'type'        => 'object',
						'description' => 'Block settings to set, like {"level": 3} or {"align": "wide"}. Text usually lives in inner_html.',
					),
					'inner_html' => array( 'type' => 'string' ),
					'markup'     => array(
						'type'        => 'string',
						'description' => 'Block markup that replaces the whole block (it may hold several blocks). Empty string deletes the block.',
					),
					'dry_run'    => Registry::dry_run_property(),
				),
				array( 'id' )
			),
			array( self::class, 'update' ),
			static fn( $input = array() ): bool => current_user_can( 'edit_post', (int) ( $input['id'] ?? 0 ) ),
			array( 'idempotent' => true ),
			Shape::write_out(
				array(
					'id'      => array( 'type' => 'integer' ),
					'path'    => array( 'type' => 'string' ),
					'block'   => Shape::maybe( 'object' ),
					'changed' => array( 'type' => 'object' ),
				),
				array( 'id', 'path' )
			)
		);

		Registry::add(
			'tetherpress/list-block-types',
			__( 'List block types', 'tetherpress' ),
			__( 'List the block types this site can use (core and plugin blocks). Pass name for one block with its attributes.', 'tetherpress' ),
			Registry::schema(
				array(
					'search'             => array( 'type' => 'string' ),
					'name'               => array(
						'type'        => 'string',
						'description' => 'Exact block name, like core/heading.',
					),
					'include_attributes' => array(
						'type'    => 'boolean',
						'default' => false,
					),
				)
			),
			array( self::class, 'types' ),
			static fn(): bool => current_user_can( 'edit_posts' ),
			array(
				'readonly'   => true,
				'idempotent' => true,
			),
			Shape::out(
				array(
					'total'       => array( 'type' => 'integer' ),
					'block_types' => Shape::list_of(
						Shape::out(
							array(
								'name'        => array( 'type' => 'string' ),
								'title'       => array( 'type' => 'string' ),
								'description' => array( 'type' => 'string' ),
								'category'    => array( 'type' => 'string' ),
								'parent'      => Shape::list_of( array( 'type' => 'string' ) ),
								'attributes'  => array( 'type' => 'object' ),
							),
							array( 'name' )
						)
					),
				),
				array( 'total', 'block_types' )
			)
		);
	}

	/**
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function get( array $input ) {
		$post = self::post( (int) $input['id'] );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$tree = self::tree( $post->post_content );
		if ( is_wp_error( $tree ) ) {
			return $tree;
		}
		$html  = ! isset( $input['include_html'] ) || ! empty( $input['include_html'] );
		$count = 0;
		return array(
			'id'     => $post->ID,
			'type'   => $post->post_type,
			'title'  => $post->post_title,
			'count'  => count( $tree['nodes'] ),
			'blocks' => self::view( $tree, $tree['roots'], $post->post_content, $html, $count ),
		);
	}

	/**
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function update( array $input ) {
		$post = self::post( (int) $input['id'] );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$path     = isset( $input['path'] ) ? (string) $input['path'] : '';
		$block_id = isset( $input['block_id'] ) ? (string) $input['block_id'] : '';
		if ( '' === $path && '' === $block_id ) {
			return Shape::bad( 'tetherpress_no_block', __( 'Pass path or block_id from tetherpress/get-blocks.', 'tetherpress' ) );
		}
		$has_markup = array_key_exists( 'markup', $input );
		if ( ! $has_markup && ! array_key_exists( 'attrs', $input ) && ! array_key_exists( 'inner_html', $input ) ) {
			return Shape::bad( 'tetherpress_nothing_to_do', __( 'Pass attrs, inner_html or markup.', 'tetherpress' ) );
		}
		if ( $has_markup && ( array_key_exists( 'attrs', $input ) || array_key_exists( 'inner_html', $input ) ) ) {
			return Shape::bad( 'tetherpress_bad_input', __( 'markup replaces the whole block; do not combine it with attrs or inner_html.', 'tetherpress' ) );
		}

		$content = $post->post_content;
		$tree    = self::tree( $content );
		if ( is_wp_error( $tree ) ) {
			return $tree;
		}
		$index = self::find( $tree, $content, $path, $block_id );
		if ( is_wp_error( $index ) ) {
			return $index;
		}
		$node = $tree['nodes'][ $index ];
		$path = $node['path'];

		$edits = array();
		if ( $has_markup ) {
			$markup = (string) $input['markup'];
			if ( '' !== $markup ) {
				$check = self::tree( $markup );
				if ( is_wp_error( $check ) ) {
					return $check;
				}
				if ( $check['unclosed'] ) {
					return Shape::bad( 'tetherpress_bad_markup', __( 'The markup has a block that is opened but never closed.', 'tetherpress' ) );
				}
			}
			$edits[] = array( $node['start'], $node['end'], $markup );
		} else {
			if ( array_key_exists( 'inner_html', $input ) ) {
				if ( $node['children'] ) {
					return Shape::bad( 'tetherpress_has_inner_blocks', __( 'This block holds other blocks. Change those by their own path, or replace the whole block with markup.', 'tetherpress' ) );
				}
				if ( $node['void'] ) {
					return Shape::bad( 'tetherpress_void_block', __( 'This block has no inner HTML (it is self-closing). Change its attrs, or replace it with markup.', 'tetherpress' ) );
				}
				$edits[] = array( $node['open_end'], $node['close_start'], (string) $input['inner_html'] );
			}
			if ( array_key_exists( 'attrs', $input ) ) {
				if ( $node['freeform'] ) {
					return Shape::bad( 'tetherpress_freeform', __( 'This is classic (freeform) content without block settings. Change its inner_html instead.', 'tetherpress' ) );
				}
				$attrs = $node['attrs'];
				foreach ( (array) $input['attrs'] as $key => $value ) {
					if ( null === $value ) {
						unset( $attrs[ $key ] );
					} else {
						$attrs[ (string) $key ] = $value;
					}
				}
				$edits[] = array( $node['start'], $node['open_end'], self::opener( $node['name'], $attrs, $node['void'] ) );
			}
		}//end if

		// Apply from the end of the document backwards so earlier offsets stay valid.
		usort( $edits, static fn( array $a, array $b ): int => $b[0] <=> $a[0] );
		$new = $content;
		foreach ( $edits as $edit ) {
			$new = substr( $new, 0, $edit[0] ) . $edit[2] . substr( $new, $edit[1] );
		}
		$old_block = substr( $content, $node['start'], $node['end'] - $node['start'] );
		$new_block = substr( $new, $node['start'], strlen( $new ) - strlen( $content ) + $node['end'] - $node['start'] );
		$changed   = array(
			'before' => Shape::clip( $old_block, 2000 ),
			'after'  => Shape::clip( $new_block, 2000 ),
		);

		if ( $new === $content ) {
			return array(
				'dry_run' => ! empty( $input['dry_run'] ),
				'id'      => $post->ID,
				'path'    => $path,
				'block'   => self::block_at( $new, $path ),
				'changed' => (object) array(),
				'message' => 'Nothing to change: the block already looks like that.',
			);
		}
		if ( ! empty( $input['dry_run'] ) ) {
			return array(
				'dry_run' => true,
				'id'      => $post->ID,
				'path'    => $path,
				'block'   => self::block_at( $new, $path ),
				'changed' => $changed,
			);
		}

		$id = $post->ID;
		return Journal::write(
			'tetherpress/update-block',
			static function ( ChangeSet $cs ) use ( $id, $new, $path, $changed ) {
				$cs->post_before( $id );
				$result = wp_update_post(
					wp_slash(
						array(
							'ID'           => $id,
							'post_content' => $new,
						)
					),
					true
				);
				if ( is_wp_error( $result ) ) {
					return $result;
				}
				clean_post_cache( $id );
				$saved = (string) get_post_field( 'post_content', $id, 'raw' );
				$out   = array(
					'dry_run' => false,
					'id'      => $id,
					'path'    => $path,
					'block'   => self::block_at( $saved, $path ),
					'changed' => $changed,
				);
				if ( $saved !== $new ) {
					$out['adjusted'] = array(
						array(
							'field' => 'content',
							'why'   => 'WordPress filtered the content when saving (for example, removed code your role may not add).',
						),
					);
				}
				return $out;
			}
		);
	}

	/**
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>
	 */
	public static function types( array $input = array() ): array {
		$search = strtolower( trim( (string) ( $input['search'] ?? '' ) ) );
		$name   = (string) ( $input['name'] ?? '' );
		$attrs  = ! empty( $input['include_attributes'] ) || '' !== $name;
		$out    = array();
		foreach ( \WP_Block_Type_Registry::get_instance()->get_all_registered() as $type ) {
			if ( '' !== $name && $type->name !== $name ) {
				continue;
			}
			$haystack = strtolower( $type->name . ' ' . $type->title . ' ' . $type->description . ' ' . implode( ' ', (array) $type->keywords ) );
			if ( '' !== $search && ! str_contains( $haystack, $search ) ) {
				continue;
			}
			$item = array(
				'name'        => $type->name,
				'title'       => (string) $type->title,
				'description' => (string) $type->description,
				'category'    => (string) $type->category,
			);
			if ( $type->parent ) {
				$item['parent'] = array_values( array_map( 'strval', (array) $type->parent ) );
			}
			if ( $attrs ) {
				$indexes = array();
				foreach ( (array) $type->attributes as $key => $schema ) {
					$indexes[ $key ] = array_intersect_key( (array) $schema, array_flip( array( 'type', 'enum', 'default', 'source' ) ) );
				}
				$item['attributes'] = (object) $indexes;
			}
			$out[] = $item;
		}//end foreach
		usort( $out, static fn( array $a, array $b ): int => strcmp( $a['name'], $b['name'] ) );
		return array(
			'total'       => count( $out ),
			'block_types' => $out,
		);
	}

	/* --------------------------------------------------------------- internals */

	/**
	 * The post when its content may be read as blocks, or an error.
	 *
	 * @return WP_Post|WP_Error
	 */
	private static function post( int $id ) {
		$post = get_post( $id );
		if ( ! $post ) {
			return Shape::not_found( __( 'Post not found.', 'tetherpress' ) );
		}
		$types = array_merge( array_keys( Posts::post_types( false ) ), self::EXTRA_TYPES );
		if ( ! in_array( $post->post_type, $types, true ) ) {
			return Shape::bad( 'tetherpress_bad_type', __( 'This content type has no blocks you can edit here.', 'tetherpress' ) );
		}
		return $post;
	}

	/**
	 * Block tree with byte offsets.
	 *
	 * Each node: name, attrs, start, open_end, close_start, end, void, freeform, children (node indexes),
	 * html (inner HTML without inner blocks), path. Top-level whitespace between blocks is not a node.
	 *
	 * @return array{nodes: array<int, array<string, mixed>>, roots: int[], unclosed: bool}|WP_Error
	 */
	private static function tree( string $content ) {
		$processor = new WP_Block_Processor( $content );
		$nodes     = array();
		$roots     = array();
		$stack     = array();
		$length    = strlen( $content );

		while ( $processor->next_token() ) {
			$span = $processor->get_span();
			if ( null === $span ) {
				continue;
			}
			$start = (int) $span->start;
			$end   = $start + (int) $span->length;

			if ( $processor->is_html() ) {
				$text = substr( $content, $start, $end - $start );
				if ( $stack ) {
					$nodes[ end( $stack ) ]['html'] .= $text;
				} elseif ( '' !== trim( $text ) ) {
					$roots[] = count( $nodes );
					$nodes[] = self::node( 'core/freeform', array(), $start, $start, $end, $end, false, true ) + array( 'html' => $text );
				}
				continue;
			}

			$type = $processor->get_delimiter_type();
			if ( WP_Block_Processor::CLOSER === $type ) {
				if ( $stack ) {
					$index                          = array_pop( $stack );
					$nodes[ $index ]['close_start'] = $start;
					$nodes[ $index ]['end']         = $end;
				}
				continue;
			}

			$void  = WP_Block_Processor::VOID === $type;
			$attrs = $processor->allocate_and_return_parsed_attributes();
			$index = count( $nodes );
			$node  = self::node( (string) $processor->get_block_type(), is_array( $attrs ) ? $attrs : array(), $start, $end, $void ? $end : $length, $void ? $end : $length, $void, false );

			$nodes[] = $node + array( 'html' => '' );
			if ( $stack ) {
				$nodes[ end( $stack ) ]['children'][] = $index;
			} else {
				$roots[] = $index;
			}
			if ( ! $void ) {
				$stack[] = $index;
			}
		}//end while

		if ( null !== $processor->get_last_error() ) {
			return Shape::bad( 'tetherpress_unparseable', __( 'The block markup could not be read (it ends in the middle of a block comment).', 'tetherpress' ) );
		}

		// Paths: indexes among siblings.
		$assign = static function ( array $indexes, string $prefix ) use ( &$assign, &$nodes ): void {
			foreach ( array_values( $indexes ) as $i => $index ) {
				$nodes[ $index ]['path'] = '' === $prefix ? (string) $i : $prefix . '.' . $i;
				$assign( $nodes[ $index ]['children'], $nodes[ $index ]['path'] );
			}
		};
		$assign( $roots, '' );

		return array(
			'nodes'    => $nodes,
			'roots'    => $roots,
			'unclosed' => (bool) $stack,
		);
	}

	/**
	 * One tree node.
	 *
	 * @param string               $name        Block name.
	 * @param array<string, mixed> $attrs       Attributes.
	 * @param int                  $start       Offset of the opening delimiter.
	 * @param int                  $open_end    Offset after the opening delimiter.
	 * @param int                  $close_start Offset of the closing delimiter.
	 * @param int                  $end         Offset after the closing delimiter.
	 * @param bool                 $is_void     Self-closing block.
	 * @param bool                 $freeform    Classic content without delimiters.
	 * @return array<string, mixed>
	 */
	private static function node( string $name, array $attrs, int $start, int $open_end, int $close_start, int $end, bool $is_void, bool $freeform ): array {
		return array(
			'name'        => $name,
			'attrs'       => $attrs,
			'start'       => $start,
			'open_end'    => $open_end,
			'close_start' => $close_start,
			'end'         => $end,
			'void'        => $is_void,
			'freeform'    => $freeform,
			'children'    => array(),
			'path'        => '',
		);
	}

	/**
	 * Stable id for a block in its current state: hash of its path and exact bytes.
	 *
	 * @param array<string, mixed> $node Node.
	 */
	private static function block_id( array $node, string $content ): string {
		return substr( md5( $node['path'] . "\0" . substr( $content, (int) $node['start'], (int) $node['end'] - (int) $node['start'] ) ), 0, 12 );
	}

	/**
	 * Node index by path and/or block_id.
	 *
	 * @param array{nodes: array<int, array<string, mixed>>, roots: int[], unclosed: bool} $tree Tree.
	 * @return int|WP_Error
	 */
	private static function find( array $tree, string $content, string $path, string $block_id ) {
		foreach ( $tree['nodes'] as $index => $node ) {
			if ( '' !== $path && $node['path'] !== $path ) {
				continue;
			}
			if ( '' !== $block_id && self::block_id( $node, $content ) !== $block_id ) {
				if ( '' !== $path ) {
					return new WP_Error( 'tetherpress_block_changed', __( 'The block at that path changed since you read it. Call tetherpress/get-blocks again.', 'tetherpress' ), array( 'status' => 409 ) );
				}
				continue;
			}
			return (int) $index;
		}
		if ( '' !== $path ) {
			return Shape::not_found( __( 'No block at that path. Call tetherpress/get-blocks to see the paths.', 'tetherpress' ) );
		}
		return new WP_Error( 'tetherpress_block_changed', __( 'No block has that block_id any more (the post changed). Call tetherpress/get-blocks again.', 'tetherpress' ), array( 'status' => 409 ) );
	}

	/**
	 * Agent view of a list of nodes.
	 *
	 * @param array{nodes: array<int, array<string, mixed>>, roots: int[], unclosed: bool} $tree Tree.
	 * @param int[]                                                                        $indexes Node indexes.
	 * @return array<int, array<string, mixed>>
	 */
	private static function view( array $tree, array $indexes, string $content, bool $html, int &$count ): array {
		$out = array();
		foreach ( $indexes as $index ) {
			$node = $tree['nodes'][ $index ];
			++$count;
			$item = array(
				'path'     => $node['path'],
				'block_id' => self::block_id( $node, $content ),
				'name'     => $node['name'],
				'attrs'    => (object) $node['attrs'],
			);
			if ( $html ) {
				$item['inner_html'] = (string) $node['html'];
			}
			if ( $node['children'] ) {
				$item['inner_blocks'] = self::view( $tree, $node['children'], $content, $html, $count );
			}
			$out[] = $item;
		}
		return $out;
	}

	/**
	 * Agent view of the block at a path in some content, or null (deleted).
	 *
	 * @return array<string, mixed>|null
	 */
	private static function block_at( string $content, string $path ): ?array {
		$tree = self::tree( $content );
		if ( is_wp_error( $tree ) ) {
			return null;
		}
		foreach ( $tree['nodes'] as $index => $node ) {
			if ( $node['path'] === $path ) {
				$count = 0;
				return self::view( $tree, array( $index ), $content, true, $count )[0];
			}
		}
		return null;
	}

	/**
	 * Opening delimiter for a block, with attributes encoded the way WordPress encodes them.
	 *
	 * @param string               $name    Block name.
	 * @param array<string, mixed> $attrs   Attributes.
	 * @param bool                 $is_void Self-closing block.
	 */
	private static function opener( string $name, array $attrs, bool $is_void ): string {
		$short = str_starts_with( $name, 'core/' ) ? substr( $name, 5 ) : $name;
		$json  = $attrs ? serialize_block_attributes( $attrs ) . ' ' : '';
		return '<!-- wp:' . $short . ' ' . $json . ( $is_void ? '/-->' : '-->' );
	}
}
