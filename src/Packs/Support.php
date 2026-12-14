<?php
/**
 * Small helpers shared by the built-in packs.
 *
 * @package TetherPress
 */

declare(strict_types=1);

namespace TetherPress\Packs;

use TetherPress\Abilities\Posts;
use WP_Error;
use WP_Post;

/**
 * Schemas, errors and post checks.
 */
final class Support {

	/**
	 * Object schema. Without required fields it gets a default so an empty call validates.
	 *
	 * @param array<string, mixed> $properties
	 * @param string[]             $required
	 * @return array<string, mixed>
	 */
	public static function schema( array $properties, array $required = array() ): array {
		$schema = array(
			'type'                 => 'object',
			'properties'           => $properties,
			'additionalProperties' => false,
		);
		if ( $required ) {
			$schema['required'] = $required;
		} else {
			$schema['default'] = array();
		}
		return $schema;
	}

	/** @return array<string, mixed> */
	public static function id_property( string $description = 'Post id.' ): array {
		return array(
			'type'        => 'integer',
			'minimum'     => 1,
			'description' => $description,
		);
	}

	/** @return array<string, mixed> */
	public static function dry_run_property(): array {
		return array(
			'type'        => 'boolean',
			'default'     => false,
			'description' => 'Preview the change without saving it.',
		);
	}

	public static function error( string $code, string $message, int $status = 400 ): WP_Error {
		return new WP_Error( $code, $message, array( 'status' => $status ) );
	}

	/** The plugin's code is not loaded (deactivated, or a version without this API). */
	public static function unavailable( string $plugin ): WP_Error {
		return self::error(
			'tetherpress_pack_unavailable',
			/* translators: %s: plugin name. */
			sprintf( __( '%s is not active, or this version does not offer what TetherPress needs.', 'tetherpress' ), $plugin ),
			501
		);
	}

	public static function forbidden( string $message = '' ): WP_Error {
		return self::error( 'tetherpress_forbidden', '' !== $message ? $message : __( 'You cannot change this. Tell the user that someone with more rights in WordPress, like an administrator, has to do this.', 'tetherpress' ), 403 );
	}

	/** Permission callback for abilities that take a post id. No side effects. */
	public static function can_edit_post( mixed $input = array() ): bool {
		$id = is_array( $input ) ? (int) ( $input['id'] ?? 0 ) : 0;
		return $id > 0 && current_user_can( 'edit_post', $id );
	}

	/**
	 * A post agents may work with: it exists, is a content type (not internal) and the user can edit it.
	 *
	 * @return WP_Post|WP_Error
	 */
	public static function post( int $id ) {
		$post = get_post( $id );
		if ( ! $post ) {
			return self::error( 'tetherpress_not_found', __( 'No post with that id. Call tetherpress/list-posts (it takes a type, like page or product) to find the right one.', 'tetherpress' ), 404 );
		}
		if ( ! isset( Posts::post_types( false )[ $post->post_type ] ) ) {
			return self::error( 'tetherpress_bad_type', __( 'Unknown or internal content type. tetherpress/site-info lists the types you can use.', 'tetherpress' ) );
		}
		if ( ! current_user_can( 'edit_post', $post->ID ) ) {
			return self::forbidden( __( 'You cannot edit this post. Tell the user that someone with more rights in WordPress, like an administrator, has to do this.', 'tetherpress' ) );
		}
		return $post;
	}

	/** Cuts long strings for diffs and previews. */
	public static function clip( mixed $value, int $max = 600 ): mixed {
		if ( ! is_string( $value ) ) {
			return $value;
		}
		return mb_strlen( $value ) > $max ? mb_substr( $value, 0, $max ) . '…[' . mb_strlen( $value ) . ' chars]' : $value;
	}

	/**
	 * A valid http(s) URL, '' to clear, or an error.
	 *
	 * @return string|WP_Error
	 */
	public static function url( mixed $value, string $field ) {
		$value = trim( (string) $value );
		if ( '' === $value ) {
			return '';
		}
		if ( ! preg_match( '#^https?://[^/\s]+#i', $value ) ) {
			/* translators: %s: field name. */
			return self::error( 'tetherpress_bad_url', sprintf( __( '%s must be a full http(s) URL, or empty to clear it.', 'tetherpress' ), $field ) );
		}
		$clean = esc_url_raw( $value, array( 'http', 'https' ) );
		if ( '' === $clean || ( ! wp_http_validate_url( $clean ) && ! filter_var( $clean, FILTER_VALIDATE_URL ) ) ) {
			/* translators: %s: field name. */
			return self::error( 'tetherpress_bad_url', sprintf( __( '%s must be a full http(s) URL, or empty to clear it.', 'tetherpress' ), $field ) );
		}
		return $clean;
	}

	/**
	 * An image in the media library (0 clears), or an error.
	 *
	 * @return int|WP_Error
	 */
	public static function image_id( mixed $value, string $field ) {
		$id = (int) $value;
		if ( 0 === $id ) {
			return 0;
		}
		if ( $id < 0 || 'attachment' !== get_post_type( $id ) || ! wp_attachment_is_image( $id ) ) {
			/* translators: %s: field name. */
			return self::error( 'tetherpress_bad_image', sprintf( __( '%s must be the id of an image in the media library (0 clears it).', 'tetherpress' ), $field ) );
		}
		return $id;
	}

	/**
	 * A category the post is in (0 clears), or an error. Used for "primary category" fields.
	 *
	 * @return int|WP_Error
	 */
	public static function primary_category( int $post_id, mixed $value ) {
		$term_id = (int) $value;
		if ( 0 === $term_id ) {
			return 0;
		}
		if ( ! is_object_in_taxonomy( (string) get_post_type( $post_id ), 'category' ) ) {
			return self::error( 'tetherpress_bad_term', __( 'This content type has no categories.', 'tetherpress' ) );
		}
		if ( ! has_term( $term_id, 'category', $post_id ) ) {
			return self::error( 'tetherpress_bad_term', __( 'The primary category must be one of the categories the post is in.', 'tetherpress' ) );
		}
		return $term_id;
	}

	/** Plain one-line text, as SEO plugins store titles and descriptions. */
	public static function text( mixed $value ): string {
		return sanitize_text_field( (string) $value );
	}
}
