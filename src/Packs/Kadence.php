<?php
/**
 * Kadence Blocks pack: list Kadence blocks in a post, read one, change its attributes.
 *
 * Works on the saved block markup (kadence/* blocks). An update rewrites only the
 * block's opening comment, so the rest of the post content stays byte-identical.
 *
 * @package TetherPress
 */

declare(strict_types=1);

namespace TetherPress\Packs;

use TetherPress\ChangeSet;
use TetherPress\Journal;
use WP_Error;

/**
 * Kadence Blocks.
 */
final class Kadence extends BasePack {

	private const NAMESPACE_PREFIX = 'kadence/';

	public function id(): string {
		return 'kadence';
	}

	public function label(): string {
		return 'Kadence Blocks';
	}

	public function description(): string {
		return __( 'Find Kadence blocks in a page, read their settings and change them without touching the rest of the page.', 'tetherpress' );
	}

	public function detect(): bool {
		return defined( 'KADENCE_BLOCKS_VERSION' );
	}

	protected function definitions(): array {
		$path = array(
			'type'        => 'string',
			'pattern'     => '^\d+(\.\d+)*$',
			'description' => 'Block path from tetherpress/kadence-list-blocks, like 0 or 2.1.',
		);
		$read = array(
			'readonly'   => true,
			'idempotent' => true,
		);
		return array(
			'list-blocks'  => array(
				'label'       => __( 'List Kadence blocks', 'tetherpress' ),
				'description' => __( 'Kadence blocks in a post, in page order, with their path, name, attributes and a short text preview.', 'tetherpress' ),
				'input'       => Support::schema( array( 'id' => Support::id_property() ), array( 'id' ) ),
				'execute'     => array( $this, 'list_blocks' ),
				'permission'  => array( Support::class, 'can_edit_post' ),
				'annotations' => $read,
			),
			'get-block'    => array(
				'label'       => __( 'Get Kadence block', 'tetherpress' ),
				'description' => __( 'One Kadence block by path: all attributes, its inner HTML and its inner blocks.', 'tetherpress' ),
				'input'       => Support::schema(
					array(
						'id'   => Support::id_property(),
						'path' => $path,
					),
					array( 'id', 'path' )
				),
				'execute'     => array( $this, 'get_block' ),
				'permission'  => array( Support::class, 'can_edit_post' ),
				'annotations' => $read,
			),
			'update-block' => array(
				'label'       => __( 'Update Kadence block', 'tetherpress' ),
				'description' => __( 'Change attributes of one Kadence block. Pass only the attributes to change; null removes one. The rest of the page stays exactly as it was. Returns a diff and a change_id for tetherpress/undo.', 'tetherpress' ),
				'input'       => Support::schema(
					array(
						'id'         => Support::id_property(),
						'path'       => $path,
						'attributes' => array(
							'type'        => 'object',
							'description' => 'Attribute name => new value (null removes it).',
						),
						'dry_run'    => Support::dry_run_property(),
					),
					array( 'id', 'path', 'attributes' )
				),
				'execute'     => array( $this, 'update_block' ),
				'permission'  => array( Support::class, 'can_edit_post' ),
				'annotations' => array( 'idempotent' => true ),
			),
		);
	}

	private static function is_kadence( string $name ): bool {
		return str_starts_with( $name, self::NAMESPACE_PREFIX );
	}

	/**
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|WP_Error
	 */
	public function list_blocks( array $input ) {
		$post = Support::post( (int) $input['id'] );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$content = $post->post_content;
		$items   = array();
		$total   = 0;
		foreach ( BlockPath::locate( $content ) as $block ) {
			++$total;
			if ( ! self::is_kadence( $block['name'] ) ) {
				continue;
			}
			$text    = trim( (string) preg_replace( '/\s+/', ' ', wp_strip_all_tags( BlockPath::inner( $content, $block ) ) ) );
			$items[] = array(
				'path'    => $block['path'],
				'name'    => $block['name'],
				'depth'   => $block['depth'],
				'attrs'   => (object) $block['attrs'],
				'preview' => Support::clip( $text, 120 ),
			);
		}
		return array(
			'id'           => $post->ID,
			'blocks'       => $items,
			'kadence'      => count( $items ),
			'total_blocks' => $total,
		);
	}

	/**
	 * A Kadence block by path in a post the user may edit.
	 *
	 * @param array<string, mixed> $input Input.
	 * @return array{0: \WP_Post, 1: array<string, mixed>}|WP_Error
	 */
	private static function block( array $input ) {
		$post = Support::post( (int) $input['id'] );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$path = (string) $input['path'];
		if ( ! BlockPath::valid_path( $path ) ) {
			return Support::error( 'tetherpress_bad_path', __( 'A block path looks like 0 or 2.1.', 'tetherpress' ) );
		}
		$block = BlockPath::find( $post->post_content, $path );
		if ( null === $block ) {
			/* translators: %s: block path. */
			return Support::error( 'tetherpress_block_not_found', sprintf( __( 'No block at path %s. tetherpress/kadence-list-blocks shows the paths.', 'tetherpress' ), $path ), 404 );
		}
		if ( ! self::is_kadence( $block['name'] ) ) {
			/* translators: %s: block name. */
			return Support::error( 'tetherpress_not_kadence', sprintf( __( 'The block at that path is %s, not a Kadence block.', 'tetherpress' ), $block['name'] ) );
		}
		return array( $post, $block );
	}

	/**
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|WP_Error
	 */
	public function get_block( array $input ) {
		$found = self::block( $input );
		if ( is_wp_error( $found ) ) {
			return $found;
		}
		list( $post, $block ) = $found;
		$inner                = array();
		foreach ( BlockPath::locate( $post->post_content ) as $candidate ) {
			if ( $candidate['depth'] === $block['depth'] + 1 && str_starts_with( $candidate['path'], $block['path'] . '.' ) ) {
				$inner[] = array(
					'path' => $candidate['path'],
					'name' => $candidate['name'],
				);
			}
		}
		return array(
			'id'           => $post->ID,
			'path'         => $block['path'],
			'name'         => $block['name'],
			'attrs'        => (object) $block['attrs'],
			'inner_html'   => Support::clip( BlockPath::inner( $post->post_content, $block ), 4000 ),
			'inner_blocks' => $inner,
		);
	}

	/**
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|WP_Error
	 */
	public function update_block( array $input ) {
		$found = self::block( $input );
		if ( is_wp_error( $found ) ) {
			return $found;
		}
		list( $post, $block ) = $found;
		$changes              = is_array( $input['attributes'] ?? null ) ? $input['attributes'] : array();
		if ( ! $changes ) {
			return Support::error( 'tetherpress_nothing_to_change', __( 'Pass at least one attribute to change.', 'tetherpress' ) );
		}

		$attrs = $block['attrs'];
		$diff  = array();
		foreach ( $changes as $key => $value ) {
			$key    = (string) $key;
			$before = $attrs[ $key ] ?? null;
			if ( null === $value ) {
				unset( $attrs[ $key ] );
			} else {
				$attrs[ $key ] = $value;
			}
			if ( $before !== $value ) {
				$diff[ $key ] = array(
					'before' => $before,
					'after'  => $value,
				);
			}
		}
		if ( ! $diff ) {
			return array(
				'dry_run' => ! empty( $input['dry_run'] ),
				'id'      => $post->ID,
				'path'    => $block['path'],
				'changed' => array(),
				'message' => 'Nothing to change: the block already has those attributes.',
			);
		}

		$content = BlockPath::replace_attrs( $post->post_content, $block['path'], $attrs );
		if ( is_wp_error( $content ) ) {
			return $content;
		}
		$check = BlockPath::find( $content, $block['path'] );
		if ( null === $check || $check['name'] !== $block['name'] || json_decode( (string) wp_json_encode( $attrs ), true ) !== $check['attrs'] ) {
			return Support::error( 'tetherpress_block_mismatch', __( 'The new attributes could not be written into the block markup.', 'tetherpress' ), 500 );
		}

		if ( ! empty( $input['dry_run'] ) ) {
			return array(
				'dry_run' => true,
				'id'      => $post->ID,
				'path'    => $block['path'],
				'name'    => $block['name'],
				'changed' => $diff,
			);
		}

		$id   = $post->ID;
		$path = $block['path'];
		$name = $block['name'];
		return Journal::write(
			$this->name( 'update-block' ),
			static function ( ChangeSet $cs ) use ( $id, $content, $path, $name, $diff, $check ) {
				$cs->post_before( $id );
				$result = wp_update_post(
					wp_slash(
						array(
							'ID'           => $id,
							'post_content' => $content,
						)
					),
					true
				);
				if ( is_wp_error( $result ) ) {
					return $result;
				}
				clean_post_cache( $id );
				$saved = get_post( $id );
				$now   = $saved ? BlockPath::find( $saved->post_content, $path ) : null;
				$out   = array(
					'dry_run' => false,
					'id'      => $id,
					'path'    => $path,
					'name'    => $name,
					'changed' => $diff,
					'attrs'   => (object) ( $now['attrs'] ?? array() ),
				);
				if ( null === $now || $now['attrs'] !== $check['attrs'] ) {
					$out['adjusted'] = array(
						array(
							'field' => 'attributes',
							'why'   => 'WordPress filtered the content when saving (for example, removed code your role may not add).',
						),
					);
				}
				return $out;
			}
		);
	}
}
