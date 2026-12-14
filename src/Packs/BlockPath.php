<?php
/**
 * Finds blocks in post content by path and rewrites one block's attributes in place.
 *
 * A path is the block's position among its siblings, level by level, joined with
 * dots: "0" is the first top-level block, "2.1" the second inner block of the third
 * top-level block. Like core's tetherpress/get-blocks, a run of non-blank classic
 * HTML between top-level blocks counts as one (freeform) block, and whitespace does
 * not, so the same path means the same block in both abilities.
 *
 * Changing attributes replaces only the block's opening comment, so every other
 * byte of the content stays exactly as it was.
 *
 * @package TetherPress
 */

declare(strict_types=1);

namespace TetherPress\Packs;

use WP_Error;

/**
 * Block delimiters with their byte offsets, read with core's WP_Block_Parser tokenizer.
 */
final class BlockPath {

	/**
	 * Every block in document order.
	 *
	 * @return array<int, array{path: string, name: string, attrs: array<string, mixed>, start: int, length: int, void: bool, depth: int, end: int}>
	 */
	public static function locate( string $content ): array {
		$parser           = new \WP_Block_Parser();
		$parser->document = $content;
		$parser->offset   = 0;

		$blocks   = array();
		$stack    = array();
		$counters = array( 0 );

		$cursor = 0;
		while ( true ) {
			list( $type, $name, $attrs, $start, $length ) = $parser->next_token();
			if ( 'no-more-tokens' === $type ) {
				break;
			}
			// Classic HTML between top-level blocks counts as one freeform block.
			if ( ! $stack && $start > $cursor && '' !== trim( substr( $content, $cursor, $start - $cursor ) ) ) {
				++$counters[0];
			}
			$parser->offset = $start + $length;
			$cursor         = $start + $length;

			if ( 'block-closer' === $type ) {
				if ( $stack ) {
					$index                   = array_pop( $stack );
					$blocks[ $index ]['end'] = $start + $length;
					array_pop( $counters );
				}
				continue;
			}

			$depth    = count( $stack );
			$position = $counters[ $depth ]++;
			$parent   = $depth ? $blocks[ $stack[ $depth - 1 ] ]['path'] . '.' : '';
			$blocks[] = array(
				'path'   => $parent . $position,
				'name'   => (string) $name,
				'attrs'  => is_array( $attrs ) ? $attrs : array(),
				'start'  => (int) $start,
				'length' => (int) $length,
				'void'   => 'void-block' === $type,
				'depth'  => $depth,
				'end'    => (int) ( $start + $length ),
			);
			$index    = count( $blocks ) - 1;
			if ( 'block-opener' === $type ) {
				$stack[]    = $index;
				$counters[] = 0;
			}
		}//end while
		return $blocks;
	}

	/**
	 * One block by path, or null.
	 *
	 * @return array{path: string, name: string, attrs: array<string, mixed>, start: int, length: int, void: bool, depth: int, end: int}|null
	 */
	public static function find( string $content, string $path ): ?array {
		foreach ( self::locate( $content ) as $block ) {
			if ( $block['path'] === $path ) {
				return $block;
			}
		}
		return null;
	}

	/** Whether a path looks like 0, 2.1, 3.0.4. */
	public static function valid_path( string $path ): bool {
		return 1 === preg_match( '/^\d+(\.\d+)*$/', $path );
	}

	/**
	 * The content with one block's attributes replaced. Only its opening comment changes.
	 *
	 * @param string               $content Post content.
	 * @param string               $path    Block path.
	 * @param array<string, mixed> $attrs   New attributes (all of them).
	 * @return string|WP_Error
	 */
	public static function replace_attrs( string $content, string $path, array $attrs ) {
		$block = self::find( $content, $path );
		if ( null === $block ) {
			/* translators: %s: block path. */
			return Support::error( 'tetherpress_block_not_found', sprintf( __( 'No block at path %s.', 'tetherpress' ), $path ), 404 );
		}
		$name   = strip_core_block_namespace( $block['name'] );
		$opener = '<!-- wp:' . $name . ' ' . ( $attrs ? serialize_block_attributes( $attrs ) . ' ' : '' ) . ( $block['void'] ? '/-->' : '-->' );
		return substr( $content, 0, $block['start'] ) . $opener . substr( $content, $block['start'] + $block['length'] );
	}

	/**
	 * Inner HTML of a block (between its delimiters), '' for void blocks.
	 *
	 * @param string               $content Post content.
	 * @param array<string, mixed> $block   Block from locate().
	 */
	public static function inner( string $content, array $block ): string {
		if ( $block['void'] ) {
			return '';
		}
		$from   = $block['start'] + $block['length'];
		$closer = strrpos( substr( $content, 0, $block['end'] ), '<!--' );
		return false === $closer || $closer < $from ? '' : substr( $content, $from, $closer - $from );
	}
}
