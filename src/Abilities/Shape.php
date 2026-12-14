<?php
/**
 * Small schema and result helpers shared by the abilities.
 *
 * @package TetherPress
 */

declare(strict_types=1);

namespace TetherPress\Abilities;

use WP_Error;

/**
 * JSON schema fragments and common errors.
 */
final class Shape {

	/**
	 * Positive integer id.
	 *
	 * @return array<string, mixed>
	 */
	public static function id( string $description = '' ): array {
		$schema = array(
			'type'    => 'integer',
			'minimum' => 1,
		);
		if ( '' !== $description ) {
			$schema['description'] = $description;
		}
		return $schema;
	}

	/**
	 * Page number.
	 *
	 * @return array<string, mixed>
	 */
	public static function page(): array {
		return array(
			'type'    => 'integer',
			'minimum' => 1,
			'default' => 1,
		);
	}

	/**
	 * Items per page.
	 *
	 * @return array<string, mixed>
	 */
	public static function per_page( int $max = 50, int $fallback = 20 ): array {
		return array(
			'type'    => 'integer',
			'minimum' => 1,
			'maximum' => $max,
			'default' => $fallback,
		);
	}

	/**
	 * Output object schema. Unknown keys are refused so the schema stays honest.
	 *
	 * @param array<string, mixed> $properties Properties.
	 * @param string[]             $required   Required keys.
	 * @return array<string, mixed>
	 */
	public static function out( array $properties, array $required = array() ): array {
		$schema = array(
			'type'                 => 'object',
			'properties'           => $properties,
			'additionalProperties' => false,
		);
		if ( $required ) {
			$schema['required'] = $required;
		}
		return $schema;
	}

	/**
	 * Output of a write: the given properties plus dry_run, change_id and adjusted.
	 *
	 * @param array<string, mixed> $properties Properties.
	 * @param string[]             $required   Required keys besides dry_run.
	 * @return array<string, mixed>
	 */
	public static function write_out( array $properties, array $required = array() ): array {
		return self::out(
			$properties + array(
				'dry_run'   => array( 'type' => 'boolean' ),
				'change_id' => array(
					'type'        => 'string',
					'description' => 'Pass to tetherpress/undo to revert this change.',
				),
				'message'   => array( 'type' => 'string' ),
				'adjusted'  => self::list_of( array( 'type' => 'object' ) ),
			),
			array_merge( array( 'dry_run' ), $required )
		);
	}

	/**
	 * Paged list output.
	 *
	 * @param array<string, mixed> $item Item schema.
	 * @return array<string, mixed>
	 */
	public static function paged( array $item ): array {
		return self::out(
			array(
				'total' => array( 'type' => 'integer' ),
				'pages' => array( 'type' => 'integer' ),
				'items' => self::list_of( $item ),
			),
			array( 'total', 'pages', 'items' )
		);
	}

	/**
	 * Array of items.
	 *
	 * @param array<string, mixed> $item Item schema.
	 * @return array<string, mixed>
	 */
	public static function list_of( array $item ): array {
		return array(
			'type'  => 'array',
			'items' => $item,
		);
	}

	/**
	 * Nullable type.
	 *
	 * @return array<string, mixed>
	 */
	public static function maybe( string $type ): array {
		return array( 'type' => array( $type, 'null' ) );
	}

	/** Not found (404). */
	/**
	 * Permission check for an ability that works on one post: the post-level capability, or,
	 * when no post has that id, the general one. A missing post has nothing to protect, and
	 * the ability then answers "no post with that id" instead of "permission denied".
	 *
	 * @param string $cap   Meta capability, like edit_post or delete_post.
	 * @param mixed  $input Ability input with `id`.
	 */
	public static function can_post( string $cap, $input ): bool {
		$id = is_array( $input ) ? (int) ( $input['id'] ?? 0 ) : 0;
		if ( $id > 0 && ! get_post( $id ) ) {
			return current_user_can( 'edit_posts' );
		}
		return current_user_can( $cap, $id );
	}

	/** Error for a post id that does not exist, with the tool that lists the right ones. */
	public static function no_post(): WP_Error {
		return self::not_found( __( 'No post with that id. Call tetherpress/list-posts (it takes a type, like page) to find the right one.', 'tetherpress' ) );
	}

	public static function not_found( string $message ): WP_Error {
		return new WP_Error( 'tetherpress_not_found', $message, array( 'status' => 404 ) );
	}

	/** Bad input (400). */
	public static function bad( string $code, string $message ): WP_Error {
		return new WP_Error( $code, $message, array( 'status' => 400 ) );
	}

	/** Not allowed (403). */
	public static function forbidden( string $message ): WP_Error {
		return new WP_Error( 'tetherpress_forbidden', $message, array( 'status' => 403 ) );
	}

	/** Shortens long strings in diffs. */
	public static function clip( string $value, int $max = 600 ): string {
		return mb_strlen( $value ) > $max ? mb_substr( $value, 0, $max ) . '…[' . mb_strlen( $value ) . ' chars]' : $value;
	}

	/** ISO 8601 UTC date from a GMT MySQL date, or null. */
	public static function gmt_iso( string $mysql_gmt ): ?string {
		if ( '' === $mysql_gmt || str_starts_with( $mysql_gmt, '0000' ) ) {
			return null;
		}
		return str_replace( ' ', 'T', $mysql_gmt ) . 'Z';
	}
}
